<?php

declare(strict_types=1);

namespace Jul6Art\AclBundle\DependencyInjection;

use Jul6Art\AclBundle\Command\SeedPermissionsCommand;
use Jul6Art\AclBundle\Contract\AclUserInterface;
use Jul6Art\AclBundle\Contract\FeatureCheckerInterface;
use Jul6Art\AclBundle\Contract\PermissionCatalogInterface;
use Jul6Art\AclBundle\Contract\PermissionSetProviderInterface;
use Jul6Art\AclBundle\Contract\PermissionStoreInterface;
use Jul6Art\AclBundle\Doctrine\DoctrinePermissionSetProvider;
use Jul6Art\AclBundle\Doctrine\DoctrinePermissionStore;
use Jul6Art\AclBundle\Doctrine\PermissionSeeder;
use Jul6Art\AclBundle\Security\AclPermissionReadService;
use Jul6Art\AclBundle\Security\FeatureAccessListener;
use Jul6Art\AclBundle\Security\PermissionContextListener;
use Jul6Art\AclBundle\Security\PermissionDecisionService;
use Jul6Art\AclBundle\Security\PermissionDelegationService;
use Jul6Art\AclBundle\Security\PermissionRouteMap;
use Jul6Art\AclBundle\Security\PermissionVoter;
use Jul6Art\AclBundle\Security\TenantResolver;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Wires the permission engine, and only the parts the application has given it what to work with.
 *
 * Three services are conditional, and each is absent rather than broken:
 *
 * - **the read service and the voter's storage** need a {@see PermissionSetProviderInterface}.
 *   Without one, {@see PermissionDecisionService} runs with no storage: overrides and role grants
 *   are simply never found, so only a super admin or a tenant administrator gets through. That is
 *   the safe direction, and it is stated out loud rather than left to be discovered.
 * - **delegation** needs a {@see PermissionStoreInterface}. An application that reads permissions
 *   but never hands them out does not implement six mutation methods to get a voter working.
 * - **the feature gate** needs a {@see FeatureCheckerInterface}. Without one, `#[RequiresFeature]`
 *   is inert — which is the honest behaviour: refusing every gated page in an application that has
 *   no feature system would break it, while the attribute plainly has nothing to check.
 *
 * The checks are `interface_exists()`-free on purpose: these interfaces always exist, since the
 * bundle ships them. What is uncertain is whether the *application* registered an implementation,
 * and that is a service question — so it is settled in a compiler pass, not here. An extension
 * runs before the other bundles have configured anything, so `$container->has()` at this point
 * always answers false.
 */
class AclExtension extends Extension implements PrependExtensionInterface
{
    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../Resources/config'));
        $loader->load('services.yaml');

        $config = $this->processConfiguration(new Configuration(), $configs);

        if (false === ($config['enabled'] ?? true)) {
            return;
        }

        $superAdminRole = self::asString($config['super_admin_role'] ?? null, 'ROLE_SUPER_ADMIN');
        $tenantAdminRole = self::asString($config['tenant_admin_role'] ?? null, 'ROLE_ORGANIZATION_ADMIN');

        $container->setParameter('acl.enabled', true);
        $container->setParameter('acl.super_admin_role', $superAdminRole);
        $container->setParameter('acl.tenant_admin_role', $tenantAdminRole);

        $container->getDefinition(TenantResolver::class)
            ->setArgument('$tenantHeader', self::asString($config['tenant_header'] ?? null, 'X-TENANT'))
            ->setArgument('$tenantAttribute', self::asString($config['tenant_request_attribute'] ?? null, '_tenant'))
            ->setArgument('$routeParameters', self::stringList($config['tenant_route_parameters'] ?? []));

        $container->getDefinition(PermissionRouteMap::class)
            ->setArgument('$routePermissions', self::stringMap($config['route_permissions'] ?? []));

        $container->getDefinition(PermissionDecisionService::class)
            ->setArgument('$tenantAdminRole', $tenantAdminRole)
            ->setArgument('$multiTenant', false !== ($config['multi_tenant'] ?? true));

        $container->getDefinition(PermissionDelegationService::class)
            ->setArgument('$tenantAdminRole', $tenantAdminRole)
            ->setArgument('$superAdminRole', $superAdminRole);

        // ⚠️ La priorité n'est pas décorative : ce listener doit passer APRÈS celui qui charge et
        // valide le tenant, sinon TenantResolver retombe sur l'en-tête fourni par le client alors
        // qu'un objet vérifié allait être disponible un listener plus loin.
        $priority = \is_int($config['context_listener_priority'] ?? null) ? $config['context_listener_priority'] : -10;
        $container->getDefinition(PermissionContextListener::class)
            ->addTag('kernel.event_listener', [
                'event' => KernelEvents::CONTROLLER,
                'method' => 'onKernelController',
                'priority' => $priority,
            ]);

        $container->getDefinition(FeatureAccessListener::class)
            ->addTag('kernel.event_listener', [
                'event' => KernelEvents::CONTROLLER,
                'method' => 'onKernelController',
            ]);

        // Utilisé par le pass de compilation pour savoir s'il doit retirer le service de lecture :
        // un `Definition` inspecté après coup ne dit pas ce que la configuration valait.
        $container->setParameter('acl.read_service_class', AclPermissionReadService::class);

        $storage = $config['storage'] ?? null;
        if (\is_array($storage) && true === ($storage['enabled'] ?? false)) {
            $this->registerStorage($container, $storage);
        }

        $realms = [];
        $realmSeeders = [];
        foreach (\is_array($config['storages'] ?? null) ? $config['storages'] : [] as $name => $realm) {
            if (\is_string($name) && \is_array($realm)) {
                [$userClass, $decision, $seeder] = $this->registerRealm($container, $name, $realm, $tenantAdminRole);
                $realms[$userClass] = new Reference($decision);
                if (null !== $seeder) {
                    $realmSeeders[$name] = new Reference($seeder);
                }
            }
        }
        if ([] !== $realms) {
            $container->getDefinition(PermissionVoter::class)->setArgument('$realms', $realms);
        }
        $this->registerSeedCommand($container, $realmSeeders);
    }

    /**
     * Doctrine must see the mapped superclasses — the bundle's `Doctrine/` is no `Entity/` directory that
     * auto-mapping finds — and resolve the override's account to the application's class. Prepended, so the
     * application's own `doctrine` configuration keeps the last word.
     */
    #[\Override]
    public function prepend(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('doctrine')) {
            return;
        }

        $userClass = null;
        foreach ($container->getExtensionConfig($this->getAlias()) as $config) {
            $storage = $config['storage'] ?? null;
            if (\is_array($storage) && false !== ($storage['enabled'] ?? true) && \is_string($storage['user_class'] ?? null)) {
                $userClass = $storage['user_class'];
            }
        }
        if (null === $userClass) {
            return;
        }

        $container->prependExtensionConfig('doctrine', ['orm' => [
            'resolve_target_entities' => [AclUserInterface::class => $userClass],
            'mappings' => [
                'Jul6ArtAclStorage' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => __DIR__.'/../Doctrine',
                    'prefix' => 'Jul6Art\\AclBundle\\Doctrine',
                ],
            ],
        ]]);
    }

    /**
     * The store, the provider the engine reads, and — given a catalog — the seed and its command. The two
     * contracts are aliased to them, which is what the compiler pass looks for.
     *
     * @param array<mixed> $storage
     */
    private function registerStorage(ContainerBuilder $container, array $storage): void
    {
        $roleClass = self::asString($storage['role_permission_class'] ?? null, '');

        $container->register(DoctrinePermissionStore::class, DoctrinePermissionStore::class)
            ->setArguments([
                new Reference('doctrine'),
                $roleClass,
                self::asString($storage['user_permission_override_class'] ?? null, ''),
                self::asString($storage['user_class'] ?? null, ''),
                self::asString($storage['role_scope'] ?? null, DoctrinePermissionStore::SCOPE_GLOBAL),
                self::asString($storage['override_scope'] ?? null, DoctrinePermissionStore::SCOPE_GLOBAL),
                self::asString($storage['tenant_property'] ?? null, 'organization'),
            ])
            ->setPublic(true);
        $container->setAlias(PermissionStoreInterface::class, DoctrinePermissionStore::class)->setPublic(true);

        $container->register(DoctrinePermissionSetProvider::class, DoctrinePermissionSetProvider::class)
            ->setArguments([
                new Reference(DoctrinePermissionStore::class),
                true === ($storage['role_hierarchy'] ?? false) ? new Reference('security.role_hierarchy') : null,
            ])
            ->setPublic(true);
        $container->setAlias(PermissionSetProviderInterface::class, DoctrinePermissionSetProvider::class)->setPublic(true);

        $catalog = $storage['catalog'] ?? null;
        if (!\is_string($catalog) || '' === $catalog) {
            return;
        }

        $container->setAlias(PermissionCatalogInterface::class, $catalog)->setPublic(true);
        $container->register(PermissionSeeder::class, PermissionSeeder::class)
            ->setArguments([
                new Reference(DoctrinePermissionStore::class),
                new Reference(PermissionCatalogInterface::class),
                new Reference('doctrine'),
                $roleClass,
            ])
            ->setPublic(true);
    }

    /**
     * A named storage (ADR-0002): its store, provider, reading and decision, its catalog and seed under its name — and
     * the arguments `PermissionStoreInterface $<name>PermissionStore`, `PermissionCatalogInterface
     * $<name>PermissionCatalog`, `PermissionSetProviderInterface $<name>PermissionSetProvider` for its application's
     * services. No resolution of `AclUserInterface`: its override entity declares its own account association.
     *
     * @param array<mixed> $realm
     *
     * @return array{string, string, string|null} its account class, its decision's id, its seed's id
     */
    private function registerRealm(ContainerBuilder $container, string $name, array $realm, string $tenantAdminRole): array
    {
        $prefix = 'acl.storage.'.$name;
        $userClass = self::asString($realm['user_class'] ?? null, '');
        $roleClass = self::asString($realm['role_permission_class'] ?? null, '');

        $container->register($prefix.'.store', DoctrinePermissionStore::class)
            ->setArguments([
                new Reference('doctrine'),
                $roleClass,
                self::asString($realm['user_permission_override_class'] ?? null, ''),
                $userClass,
                self::asString($realm['role_scope'] ?? null, DoctrinePermissionStore::SCOPE_GLOBAL),
                self::asString($realm['override_scope'] ?? null, DoctrinePermissionStore::SCOPE_GLOBAL),
                self::asString($realm['tenant_property'] ?? null, 'organization'),
            ])
            ->setPublic(true);
        $container->registerAliasForArgument($prefix.'.store', PermissionStoreInterface::class, $name.'PermissionStore')->setPublic(true);
        $container->registerAliasForArgument($prefix.'.store', DoctrinePermissionStore::class, $name.'PermissionStore')->setPublic(true);

        $container->register($prefix.'.provider', DoctrinePermissionSetProvider::class)
            ->setArguments([
                new Reference($prefix.'.store'),
                true === ($realm['role_hierarchy'] ?? false) ? new Reference('security.role_hierarchy') : null,
            ])
            ->setPublic(true);
        $container->registerAliasForArgument($prefix.'.provider', PermissionSetProviderInterface::class, $name.'PermissionSetProvider')->setPublic(true);

        $container->register($prefix.'.read', AclPermissionReadService::class)
            ->setArguments([new Reference($prefix.'.provider')]);
        $container->register($prefix.'.decision', PermissionDecisionService::class)
            ->setArguments([$tenantAdminRole, new Reference($prefix.'.read'), true === ($realm['multi_tenant'] ?? false)])
            ->setPublic(true);

        $catalog = $realm['catalog'] ?? null;
        if (!\is_string($catalog) || '' === $catalog) {
            return [$userClass, $prefix.'.decision', null];
        }

        $container->setAlias($prefix.'.catalog', $catalog)->setPublic(true);
        $container->registerAliasForArgument($catalog, PermissionCatalogInterface::class, $name.'PermissionCatalog')->setPublic(true);
        $container->register($prefix.'.seeder', PermissionSeeder::class)
            ->setArguments([new Reference($prefix.'.store'), new Reference($catalog), new Reference('doctrine'), $roleClass])
            ->setPublic(true);
        $container->registerAliasForArgument($prefix.'.seeder', PermissionSeeder::class, $name.'PermissionSeeder')->setPublic(true);

        return [$userClass, $prefix.'.decision', $prefix.'.seeder'];
    }

    /**
     * The seed's command, once there is something to seed: the default storage's catalog, or a named storage's.
     *
     * @param array<string, Reference> $realmSeeders
     */
    private function registerSeedCommand(ContainerBuilder $container, array $realmSeeders): void
    {
        $default = $container->hasDefinition(PermissionSeeder::class);
        if (!class_exists(Command::class) || (!$default && [] === $realmSeeders)) {
            return;
        }

        $container->register(SeedPermissionsCommand::class, SeedPermissionsCommand::class)
            ->setArguments([$default ? new Reference(PermissionSeeder::class) : null, $realmSeeders])
            ->addTag('console.command');
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $map = [];
        foreach ($value as $key => $item) {
            if (\is_string($key) && \is_string($item)) {
                $map[$key] = $item;
            }
        }

        return $map;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, \is_string(...)));
    }

    private static function asString(mixed $value, string $fallback): string
    {
        return \is_string($value) && '' !== $value ? $value : $fallback;
    }
}
