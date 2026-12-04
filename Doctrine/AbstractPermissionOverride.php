<?php

declare(strict_types=1);

namespace Jul6Art\AclBundle\Doctrine;

use Doctrine\ORM\Mapping as ORM;
use Jul6Art\AclBundle\Contract\AclUserInterface;

/**
 * A decision for one account, which wins over what its roles say (ADR-0001): the permission and the decision, without
 * the account's association.
 *
 * The entity of a named storage (`acl.storages`, ADR-0002) extends this one and declares its own `user` association,
 * to its own account class: several storages live in one kernel, and Doctrine resolves `AclUserInterface` to one class
 * only. The default storage's entity extends {@see AbstractUserPermissionOverride}, which declares it for them.
 */
#[ORM\MappedSuperclass]
abstract class AbstractPermissionOverride
{
    #[ORM\Column(length: 120)]
    protected string $permission = '';

    #[ORM\Column]
    protected bool $granted = true;

    abstract public function getUser(): ?AclUserInterface;

    abstract public function setUser(?AclUserInterface $user): static;

    public function getPermission(): string
    {
        return $this->permission;
    }

    public function setPermission(string $permission): static
    {
        $this->permission = $permission;

        return $this;
    }

    public function isGranted(): bool
    {
        return $this->granted;
    }

    public function setGranted(bool $granted): static
    {
        $this->granted = $granted;

        return $this;
    }
}
