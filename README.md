<p align="center">
    <a href="https://devinthehood.com"><img src="https://github.com/jul6art/symfony-skeleton-generator/blob/master/public/img/logo.png?raw=true" alt="logo dev in the hood" width="400"></a>
</p>

Symfony ACL bundle
==================

<p align="left">
    <a href="https://opensource.org/licenses/MIT" target="_blank"><img src="https://img.shields.io/badge/License-MIT-yellow.svg" alt="License"></a>
    <img src="https://img.shields.io/static/v1?label=stable&message=v1.5.1&color=0ea5e9" alt="Version">
</p>

Symfony ACL bundle

Requirements
------------

- PHP ^8.6
- Symfony ^7.4 || ^8.0

Installation
------------

```shell
composer require jul6art/acl-bundle
```

Then register it in `config/bundles.php` (Flex does this for you):

```php
Jul6Art\AclBundle\AclBundle::class => ['all' => true],
```

Configuration
-------------

```yaml
# config/packages/acl.yaml
acl:
    # Leaves the bundle installed and inert when false.
    enabled: true
```

`acl.enabled` is also exposed as a container parameter.

> ⚠️ **`multi_tenant: false` in a single-tenant application, or nothing works.**
>
> Rule 3 of the decision refuses any `/api/` check whose tenant was not resolved. In a
> multi-tenant application that is vital: a forgotten header would otherwise answer across tenants,
> with a 200 indistinguishable from a correct response.
>
> In an application that has no tenants there is nothing to resolve — `TenantResolver` can only
> ever answer `null` — so that same rule refuses **every** `/api/` permission check for anyone who
> is not a super admin. The symptom is an empty datatable and a 403 in the console for an
> administrator who does hold the permission, and nothing in a test suite points at it.

Usage
-----

A permission engine — parsing, tenant resolution, decision, voter, delegation, two attributes. It
carries the **mechanism**, never the catalogue: which permission codes exist and what each role
gets by default is business policy and stays in your application, next to the screens it protects.

### Step 1 — implement the contracts

Two are needed to get a voter working, two more unlock the rest. All four are plain interfaces over
things your application already has.

```php
// Your existing User entity — five accessors, four of which it probably already has.
class User implements UserInterface, AclUserInterface
{
    public function getId(): ?int { return $this->id; }
    public function getRoles(): array { return $this->roles; }
    public function isActive(): bool { return $this->active; }
    public function isSuperAdmin(): bool { return \in_array('ROLE_SUPER_ADMIN', $this->getRoles(), true); }
    public function getTenant(): ?AclTenantInterface { return $this->organization; }
}

// Your existing Organization / Workspace / Account entity.
class Organization implements AclTenantInterface
{
    public function getId(): ?int { return $this->id; }
    public function getSlug(): ?string { return $this->slug; }
}

// Where permissions are stored — the bundle's Doctrine storage (below), or your own provider.
final class DoctrinePermissionSetProvider implements PermissionSetProviderInterface
{
    public function overridesFor(AclUserInterface $user): array
    {
        return $this->overrides->findAllForUser($user);          // ['cms:page:publish' => false, …]
    }

    public function grantedByRolesFor(AclUserInterface $user): array
    {
        return $this->rolePermissions->findGrantedForRoles($user->getRoles(), $user->getTenant());
    }
}
```

Register the provider and alias the interface to it — the ordinary Symfony pattern is what the
bundle looks for:

```yaml
services:
    App\Security\DoctrinePermissionSetProvider: ~
    Jul6Art\AclBundle\Contract\PermissionSetProviderInterface: '@App\Security\DoctrinePermissionSetProvider'
```

> ⚠️ **Both provider methods are called once per user per request, not once per check.** That is
> what keeps a page with twenty permission checks at two queries instead of forty. So a full read
> is fine; a lazy per-permission implementation defeats the point.

> ⚠️ **With no provider registered the engine denies.** No override and no role grant is ever
> found, so only a super admin or a tenant administrator gets through. That is deliberate: an ACL
> whose storage is missing must refuse, and one that allowed instead would be a hole invisible in a
> green test suite.

`PermissionStoreInterface` (six write methods) is needed only for delegation, and
`FeatureCheckerInterface` only for `#[RequiresFeature]`. Each missing implementation removes its
service rather than breaking the container.

`RoleRefusalProviderInterface` (1.3) is optional, on the same provider: `refusedToRoleFor($role, $user)`
lists what a role was **explicitly** refused in the account's tenant — a row kept at `false`. The
engine reads it for the tenant administrator alone (rule 6 below), once per request, and only when a
decision gets that far. A provider without it keeps the tenant administrator's former reach.

### Or let the bundle store them: `acl.storage` (1.2)

The provider and the store above were the same Doctrine code in every application — so the bundle
ships them (ADR-0001). Your application keeps what is **its schema**: two thin entities.

```php
#[ORM\Entity]
#[ORM\Table(name: 'role_permission')]
#[ORM\UniqueConstraint(name: 'uniq_role_permission', columns: ['role_code', 'permission'])]
class RolePermission extends AbstractRolePermission      // role_code, permission, granted
{
    use IdTrait;
}

#[ORM\Entity]
#[ORM\Table(name: 'user_permission_override')]
#[ORM\UniqueConstraint(name: 'uniq_user_permission', columns: ['user_id', 'permission'])]
class UserPermissionOverride extends AbstractUserPermissionOverride   // user_id, permission, granted
{
    use IdTrait;
}
```

```yaml
acl:
    storage:
        enabled: true
        user_class: App\Entity\User
        role_permission_class: App\Entity\RolePermission
        user_permission_override_class: App\Entity\UserPermissionOverride
        catalog: App\Security\PermissionCatalog   # your PermissionCatalogInterface: the seed's defaults
        role_scope: global            # tenant: a tenant's row wins over the platform's, both ways
        override_scope: global        # tenant: an override belongs to the account's current tenant
        tenant_property: organization # the tenant association of your thin entities, when a scope is tenant
        role_hierarchy: false         # true: the roles an account reaches grant too
```

- **No method flushes**: the caller owns the transaction, and saving a grid of fifty cells stays one.
- **`acl:permissions:seed`** (alias `app:permissions:seed`, the name deployment hooks call) writes the
  catalog's defaults **where nobody has decided yet**, and only there: a cell an administrator
  unticked keeps its row at `false`, and replaying the seed at every deployment never reopens it.
  `PermissionSeeder::seed()` does the same from your fixtures.
- **A tenant's row is written even to refuse**: taking back at one tenant what the platform grants
  needs a row at `false`, or the default would keep applying.
- **The bundle's provider reads the refusals too** (1.3): a cell unticked in the tenant
  administrator's column binds them, whether the platform or their tenant unticked it.
- Off by default: an application keeps its own provider until it turns the key on — two providers
  would compete for the engine.

### Several applications in one kernel: `acl.storages` (1.5)

A platform that hosts applications in its own kernel has several sets of accounts, each with its grid and
its overrides in its own tables. Next to the default storage, each one is a **named storage** (ADR-0002):

```yaml
acl:
    storages:
        portfolio:
            user_class: Apps\Portfolio\Entity\Member
            role_permission_class: Apps\Portfolio\Entity\RolePermission
            user_permission_override_class: Apps\Portfolio\Entity\PermissionOverride
            catalog: Apps\Portfolio\Security\PermissionCatalog
            multi_tenant: false   # its own, not the platform's
```

Doctrine resolves `AclUserInterface` to one class only, so a named storage's override extends
`AbstractPermissionOverride` and declares its account itself:

```php
#[ORM\Entity]
#[ORM\Table(name: 'permission_override')]
#[ORM\UniqueConstraint(name: 'uniq_permission_override', columns: ['user_id', 'permission'])]
class PermissionOverride extends AbstractPermissionOverride
{
    use IdTrait;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private ?Member $user = null;

    public function getUser(): ?AclUserInterface { return $this->user; }

    public function setUser(?AclUserInterface $user): static
    {
        if ($user instanceof AclUserInterface && !$user instanceof Member) {
            throw new \InvalidArgumentException('An override of the portfolio belongs to one of its members.');
        }
        $this->user = $user;

        return $this;
    }
}
```

- **The voter decides with the account's storage**: a `Member` by the portfolio's grid and overrides,
  any other account by the default storage.
- **Its services, under its name**: `acl.storage.portfolio.store` (`.provider`, `.decision`, `.seeder`,
  `.catalog`), and the arguments `PermissionStoreInterface $portfolioPermissionStore`,
  `PermissionSetProviderInterface $portfolioPermissionSetProvider`,
  `PermissionCatalogInterface $portfolioPermissionCatalog`, `PermissionSeeder $portfolioPermissionSeeder`.
- **`acl:permissions:seed`** seeds every storage; `--storage=portfolio` (or `default`) one only.

### Step 2 — configure

```yaml
# config/packages/acl.yaml
acl:
    super_admin_role: ROLE_SUPER_ADMIN
    tenant_admin_role: ROLE_ORGANIZATION_ADMIN

    # false in an application that has NO tenants. See the warning below.
    multi_tenant: true
    tenant_header: '%api.tenant_header%'          # the same header your API documents
    tenant_request_attribute: _api_organization   # where your tenant listener puts the entity
    tenant_route_parameters: ['organization', 'organizationSlug', 'domain']
    route_permissions:
        app_security_login: 'auth:login'          # for controllers you cannot annotate
```

Both role names are configuration on purpose: this bundle never assumes `ROLE_SUPER_ADMIN` exists.

### Step 3 — protect a controller

```php
#[CheckPermission('cms:page:read')]
final class CmsPageController extends AbstractController
{
    #[IsGranted('cms:page:read')]
    #[Route('/pages', methods: ['GET'])]
    public function index(): Response { … }

    #[CheckPermission('cms:page:update')]        // wins over the class, no merging
    #[IsGranted('cms:page:update')]
    public function edit(Page $page): Response { … }
}
```

> ⚠️ **`#[CheckPermission]` does not deny anything by itself.** It only resolves the context that
> the voter then decides on. The refusal comes from `#[IsGranted]`, `isGranted()` or
> `denyAccessUnlessGranted()`. A controller carrying `#[CheckPermission]` and nothing else is
> **open** — which is precisely the mistake it looks like it prevents. The reason the attribute
> exists anyway is the API rule below: without a resolved context, an API request never gets
> checked for which tenant it names.

Codes are `resource:action`, with as many namespace segments as you like — `user:read`,
`cms:page:read`, `erp:invoice:line:update`. Lowercase, plus `.`, `_` and `-`. No wildcards: `cms:*`
is refused rather than silently ignored, because nothing in the engine implements one.

### How a decision is made

In order, and the order is the security model:

| # | Rule | Why it is where it is |
|---|---|---|
| 1 | A super admin passes | Before the activity check, so support can reach a broken tenant |
| 2 | A deactivated account is refused | Deactivating must be enough on its own |
| 3 | **An API request with no resolved tenant is refused** | See below |
| 4 | A user override decides, grant or deny | Makes "everyone in this role except this person" expressible |
| 5 | A role grant passes | |
| 6 | A tenant admin passes — unless their role is explicitly refused the permission in their tenant; on the API, only for their own tenant | A new code works before it is seeded; a cell the grid unticked is not a lie; the line between an admin and a cross-tenant reader |
| 7 | Otherwise refused | Absence of a rule is never a pass |

> ⚠️ **Rule 6 reads the grid's refusals since 1.3.** A permission nobody decided for the tenant
> administrator's role still passes; one taken back from that role — a row at `false`, the
> tenant's over the platform's — refuses, as the grid shows it. Before 1.3 the administrator passed
> anyway, and an unticked cell in their column said "refused" for nothing. Only that role's column
> counts: a refusal written for `ROLE_USER` does not bound an administrator who also holds it.

> ⚠️ **Rule 3 is the one to understand.** An API request whose tenant could not be resolved is
> *refused*, not scoped to the caller's own tenant. Falling back would turn a forgotten header into
> a cross-tenant collection, answered with a 200 that is indistinguishable from a correct one.

A tenant is resolved from three places, in decreasing order of trust: a validated tenant object on
a request attribute, then a route parameter, then the request header — which is only the client's
claim.

### Feature flags

```php
#[RequiresFeature('cms')]
final class CmsPageController extends AbstractController { … }

#[RequiresFeature('crm.manage', 'erp.manage', 'sirh.manage')]   // OR — one enabled is enough
public function customFields(): Response { … }
```

Unlike `#[CheckPermission]`, this one **does** refuse by itself: a feature flag has nothing to vote
on. Super admins bypass it; anonymous requests pass through, because a feature gate is not
authentication and a 403 here would hide the login redirect the firewall is about to issue.

The default refusal is a 403, right for an API and unhelpful in a browser. Subscribe to decide what
a person sees — the page, the message and its translation are yours:

```php
#[AsEventListener]
public function onFeatureDenied(FeatureAccessDeniedEvent $event): void
{
    if (FeatureDenialReason::NoTenant === $event->reason) {
        $event->setResponse(new RedirectResponse($this->urls->generate('app_no_organization')));

        return;
    }

    $event->setResponse(new RedirectResponse($this->urls->generate('app_access_denied')));
}
```

> ⚠️ **Without a `FeatureCheckerInterface` implementation, `#[RequiresFeature]` is inert.** That is
> the one place absence relaxes a check, and it is the honest reading: the attribute has nothing to
> check against, and refusing every gated page in an application with no feature system would break
> it outright.

### Delegating a permission

```php
$delegation->grantToUser($actor, $target, 'cms:page:publish');
$delegation->denyToUser($actor, $target, 'erp:invoice:validate');   // an explicit refusal
$delegation->removeUserOverride($actor, $target, 'cms:page:publish');
$delegation->grantToRole($actor, 'ROLE_EDITOR', 'cms:page:publish', $tenant);
```

Every method throws `\DomainException` when the actor may not, and the message says which rule
stopped them. Throwing rather than returning false is the point: "did not happen" and "was refused"
must not be the same value, or a UI reports success for an escalation it just blocked.

The five rules: a super admin may do anything; nobody delegates to themselves; only a tenant
administrator delegates; only inside their own tenant (and two users *without* a tenant are not in
the same one); and only a permission the actor holds. Role templates are stricter still — a tenant
must be named, and the super-admin role is untouchable.

### Cache invalidation

`AclPermissionReadService` caches per user for the life of the instance: the request on the web, the
**process** on the CLI. A long-running command that grants a permission and then checks it needs
`$readService->flush($user)`; on the web the mutation and the next check are two requests and this
is unnecessary.

### What stays in your application

The catalogue — the list of permission codes, and each role's defaults. Nothing inside the engine
reads it; the storage's seed and the roles' grid do, through `PermissionCatalogInterface` (1.2), which
your application implements once over those tables. Keep them where they can be reviewed next to
the features they describe.

Quality assurance
-----------------

```shell
composer qa            # cs-check + rector-check + phpstan (level max) + phpunit
```

Run `composer qa`, not the single tool you have in mind: the CI's "Coding standards" job runs
Rector too, and its `lowest deps` job installs the minimum of every constraint — which is where
this ecosystem has repeatedly found what a local run could not.

`extra.symfony.require` states which Symfony line this bundle targets; the CI enforces it with
`SYMFONY_REQUIRE` on both the highest and the lowest job. A local `composer install` may still
resolve a newer Symfony, which broadens what you exercise rather than narrowing it — but it means
the toolchain can propose something that only makes sense on one branch. `rector.php` skips one
such rule already, with the reason written next to it.

Whatever you do, keep the code free of classes that exist on only one of the declared branches.
A bundle promising `^7.4 || ^8.0` has to hold both.

License
-------

The ACL bundle is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

&copy; 2026 [jul6art](https://devinthehood.com)
