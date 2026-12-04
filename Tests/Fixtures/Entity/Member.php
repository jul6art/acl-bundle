<?php

declare(strict_types=1);

namespace Jul6Art\AclBundle\Tests\Fixtures\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Jul6Art\AclBundle\Contract\AclTenantInterface;
use Jul6Art\AclBundle\Contract\AclUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** The account of a second application mounted in the same kernel: a named storage's (ADR-0002). */
#[ORM\Entity]
#[ORM\Table(name: 'acl_test_member')]
class Member implements AclUserInterface, UserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param list<string> $roles
     */
    public function __construct(
        #[ORM\Column(type: Types::JSON)]
        private array $roles = [],
    ) {
    }

    #[\Override]
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function getRoles(): array
    {
        return $this->roles;
    }

    #[\Override]
    public function isActive(): bool
    {
        return true;
    }

    #[\Override]
    public function isSuperAdmin(): bool
    {
        return false;
    }

    #[\Override]
    public function getTenant(): ?AclTenantInterface
    {
        return null;
    }

    #[\Override]
    public function getUserIdentifier(): string
    {
        return 'member-'.($this->id ?? 0);
    }

    #[\Override]
    public function eraseCredentials(): void
    {
    }
}
