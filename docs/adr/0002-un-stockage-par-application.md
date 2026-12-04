# ADR-0002 — Un stockage par application : `acl.storages`

- **Statut** : Accepted — 2026-12-04 (tranché par jul6art : « acl-bundle multi-royaume », puis « publie
  acl-bundle et porte-le partout »)
- **Décideurs** : jul6art
- **Origine** : l'hébergement d'une application dans le noyau d'une autre (DEV IN THE CODE héberge devinthehood,
  ADR-0073 de devinthecode, ADR-0017 de devinthehood)

## Contexte

L'ADR-0001 a donné au bundle **un** stockage Doctrine : `acl.storage`, une classe de compte, une grille, une
table de dérogations, un catalogue. Le bundle résout `AclUserInterface` vers `acl.storage.user_class`
(`doctrine.orm.resolve_target_entities`), et le voter décide avec un seul `PermissionDecisionService`.

Une plateforme qui héberge des applications dans son propre noyau en compte plusieurs : la sienne, et celle
de chaque application hébergée, chacune avec ses comptes, sa grille et ses dérogations dans ses tables et
sous son gestionnaire d'entités. Avec un seul stockage :

- la seconde application ne peut pas déclarer le sien : la clé `acl.storage` est déjà prise ;
- Doctrine ne résout `AclUserInterface` que vers **une** classe : la dérogation de la seconde application
  pointerait vers les comptes de la première ;
- le voter déciderait d'un compte de la seconde application avec la grille de la première.

## Décision

### 1. `acl.storages` : des stockages nommés, à côté du stockage par défaut

```yaml
acl:
    storage:                 # le stockage par défaut, inchangé
        enabled: true
        user_class: App\Entity\User
        # …
    storages:
        devinthehood:        # un stockage nommé : mêmes clés, sans `enabled`
            user_class: Apps\Devinthehood\Entity\User
            role_permission_class: Apps\Devinthehood\Entity\RolePermission
            user_permission_override_class: Apps\Devinthehood\Entity\UserPermissionOverride
            catalog: Apps\Devinthehood\Security\PermissionCatalog
            multi_tenant: false
```

Un stockage nommé prend les clés et les défauts d'`acl.storage` (portées, propriété du locataire,
hiérarchie des rôles), plus `multi_tenant` (faux par défaut) : sa décision ne suit pas le réglage
multi-locataire de la plateforme. Ses trois classes sont obligatoires ; le catalogue est facultatif.

### 2. Ses services, sous son nom

Pour chaque stockage `<nom>` : `acl.storage.<nom>.store`, `.provider`, `.read`, `.decision`, et, avec un
catalogue, `.catalog` et `.seeder`. L'application les reçoit par des arguments nommés :
`PermissionStoreInterface $<nom>PermissionStore` (et `DoctrinePermissionStore`),
`PermissionSetProviderInterface $<nom>PermissionSetProvider`, `PermissionCatalogInterface
$<nom>PermissionCatalog`, `PermissionSeeder $<nom>PermissionSeeder`. Les services du stockage par défaut
gardent leurs identifiants et leurs alias.

### 3. La dérogation déclare son compte : `AbstractPermissionOverride`

`AbstractUserPermissionOverride` se coupe en deux : `AbstractPermissionOverride` (la permission et la
décision, `getUser()`/`setUser()` abstraites) et `AbstractUserPermissionOverride`, qui l'étend et garde
l'association vers `AclUserInterface`. L'entité d'un stockage nommé étend la première et déclare son
association vers sa propre classe de compte. Les colonnes ne bougent pas : aucune migration chez les
applications existantes.

### 4. Le voter décide avec le stockage du compte

`PermissionVoter` reçoit la décision de chaque stockage nommé, par classe de compte : un compte d'une
classe nommée est décidé par son stockage, tout autre par le stockage par défaut. Rien ne change pour une
application sans `acl.storages`.

### 5. La graine sème tout, ou un seul

`acl:permissions:seed` sème le stockage par défaut puis chaque stockage nommé ; `--storage=<nom>` (ou
`default`) n'en sème qu'un. La commande existe dès qu'un stockage a un catalogue.

## Ce qui ne change pas

- Une application à un seul stockage : sa configuration, ses entités, ses services et ses décisions.
- L'écran de la grille (admin-bundle) reste branché sur le stockage par défaut ; l'application hébergée
  câble le sien sur ses services nommés.

## Tests exigés

- La configuration : défauts d'un stockage nommé, `multi_tenant` faux par défaut, refus d'un stockage sans
  ses classes (`ConfigurationTest`).
- Deux applications dans un noyau : chaque compte décidé par sa grille et ses dérogations, rien d'écrit dans
  les tables de l'autre, la grille par défaut intacte ; la graine de tous et d'un seul, le refus d'un nom
  inconnu ; les arguments nommés (`RealmStorageTest`).

## Conséquences

- 1.5.0, mineure : rien ne casse chez un consommateur ; la version est portée à chacun (règle des
  consommateurs).
- devinthehood déclare son stockage sous `acl.storages.devinthehood` quand le noyau de DEV IN THE CODE
  l'héberge.
