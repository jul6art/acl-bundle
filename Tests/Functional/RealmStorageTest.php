<?php

declare(strict_types=1);

namespace Jul6Art\AclBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Jul6Art\AclBundle\Command\SeedPermissionsCommand;
use Jul6Art\AclBundle\Contract\PermissionCatalogInterface;
use Jul6Art\AclBundle\Doctrine\AbstractPermissionOverride;
use Jul6Art\AclBundle\Doctrine\DoctrinePermissionStore;
use Jul6Art\AclBundle\Security\PermissionVoter;
use Jul6Art\AclBundle\Tests\Fixtures\Entity\Account;
use Jul6Art\AclBundle\Tests\Fixtures\Entity\Member;
use Jul6Art\AclBundle\Tests\Fixtures\Entity\MemberPermissionOverride;
use Jul6Art\AclBundle\Tests\Fixtures\Entity\MemberRolePermission;
use Jul6Art\AclBundle\Tests\Fixtures\Entity\RolePermission;
use Jul6Art\AclBundle\Tests\Fixtures\Entity\UserPermissionOverride;
use Jul6Art\AclBundle\Tests\Fixtures\Storage\Catalog;
use Jul6Art\AclBundle\Tests\Fixtures\Storage\PortfolioCatalog;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Named storages (ADR-0002): two applications in one kernel, each with its accounts, its grid and its overrides in its
 * own tables. The voter decides with the storage whose accounts the user is, the default storage otherwise; each is
 * seeded, together or alone; each answers its application's services under its name.
 */
#[CoversClass(PermissionVoter::class)]
#[CoversClass(SeedPermissionsCommand::class)]
#[CoversClass(AbstractPermissionOverride::class)]
final class RealmStorageTest extends AbstractFunctionalTestCase
{
    private EntityManagerInterface $entityManager;

    public function testEachAccountIsDecidedByItsOwnStorage(): void
    {
        $container = $this->realms();
        $this->seed($container, ['--storage' => 'portfolio']);
        $member = new Member(['ROLE_USER']);
        $account = new Account(['ROLE_USER']);
        $this->entityManager->persist($member);
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        $portfolio = $container->get('acl.storage.portfolio.store');
        self::assertInstanceOf(DoctrinePermissionStore::class, $portfolio);
        self::assertTrue($portfolio->revokeFromRole('ROLE_USER', 'portfolio:invoice:read', null));
        self::assertTrue($portfolio->grantToUser($member, 'portfolio:user:update'));
        $this->entityManager->flush();

        $voter = $container->get(PermissionVoter::class);
        self::assertInstanceOf(PermissionVoter::class, $voter);
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($this->token($member), null, ['portfolio:invoice:read']), 'Its grid took it back.');
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($this->token($member), null, ['portfolio:user:update']), 'Its own override.');
        self::assertSame(['portfolio:user:update' => true], $portfolio->overridesFor($member));
        self::assertSame(1, $this->entityManager->getRepository(MemberPermissionOverride::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(UserPermissionOverride::class)->count([]), 'Nothing written in the other application\'s tables.');
        $default = $container->get(DoctrinePermissionStore::class);
        self::assertInstanceOf(DoctrinePermissionStore::class, $default);
        self::assertSame([], $default->grantedForRoles(['ROLE_USER']), 'The default grid, never seeded, does not move.');
    }

    public function testEachStorageIsSeededTogetherOrAlone(): void
    {
        $container = $this->realms();

        $this->seed($container, ['--storage' => 'portfolio']);
        self::assertSame(4, $this->entityManager->getRepository(MemberRolePermission::class)->count([]));
        self::assertSame(0, $this->entityManager->getRepository(RolePermission::class)->count([]), 'One storage only.');

        $display = $this->seed($container, []);
        self::assertStringContainsString('4 default permission(s) written', $display, 'The default storage, then nothing left for the named one.');
        self::assertSame(4, $this->entityManager->getRepository(RolePermission::class)->count([]));

        self::assertStringContainsString('No storage "elsewhere"', $this->seed($container, ['--storage' => 'elsewhere']));
    }

    public function testItsApplicationReachesItUnderItsName(): void
    {
        $container = $this->realms();

        self::assertSame($container->get('acl.storage.portfolio.store'), $container->get(DoctrinePermissionStore::class.' $portfolioPermissionStore'));
        self::assertInstanceOf(PortfolioCatalog::class, $container->get(PermissionCatalogInterface::class.' $portfolioPermissionCatalog'));
        self::assertInstanceOf(Catalog::class, $container->get(PermissionCatalogInterface::class), 'The default catalog stays the default.');
        self::assertNotSame($container->get(DoctrinePermissionStore::class), $container->get('acl.storage.portfolio.store'), 'The default storage stays the default.');
    }

    private function realms(): ContainerInterface
    {
        $container = $this->boot('test', [
            'storage' => [
                'enabled' => true,
                'user_class' => Account::class,
                'role_permission_class' => RolePermission::class,
                'user_permission_override_class' => UserPermissionOverride::class,
                'catalog' => Catalog::class,
            ],
            'storages' => [
                'portfolio' => [
                    'user_class' => Member::class,
                    'role_permission_class' => MemberRolePermission::class,
                    'user_permission_override_class' => MemberPermissionOverride::class,
                    'catalog' => PortfolioCatalog::class,
                ],
            ],
        ], withOrm: true, withSecurity: true, contracts: [
            PermissionCatalogInterface::class => Catalog::class,
            PortfolioCatalog::class => PortfolioCatalog::class,
        ]);

        $entityManager = $container->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        new SchemaTool($entityManager)->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        return $container;
    }

    /**
     * @param array<string, string> $options
     */
    private function seed(ContainerInterface $container, array $options): string
    {
        $loader = $container->get('console.command_loader');
        self::assertInstanceOf(CommandLoaderInterface::class, $loader);
        $lazy = $loader->get('acl:permissions:seed');
        self::assertInstanceOf(LazyCommand::class, $lazy);
        $command = $lazy->getCommand();
        self::assertInstanceOf(SeedPermissionsCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute($options);

        return $tester->getDisplay();
    }

    private function token(Member $member): TokenInterface
    {
        $token = self::createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($member);

        return $token;
    }
}
