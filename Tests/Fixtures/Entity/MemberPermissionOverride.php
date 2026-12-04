<?php

declare(strict_types=1);

namespace Jul6Art\AclBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;
use Jul6Art\AclBundle\Contract\AclUserInterface;
use Jul6Art\AclBundle\Doctrine\AbstractPermissionOverride;

/**
 * The override of the second application (ADR-0002): its own table, and its own account association — Doctrine
 * resolves `AclUserInterface` to the default storage's account only.
 */
#[ORM\Entity]
#[ORM\Table(name: 'acl_test_member_permission_override')]
#[ORM\UniqueConstraint(name: 'uniq_acl_test_member_permission', columns: ['user_id', 'permission'])]
class MemberPermissionOverride extends AbstractPermissionOverride
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private ?Member $user = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    #[\Override]
    public function getUser(): ?AclUserInterface
    {
        return $this->user;
    }

    #[\Override]
    public function setUser(?AclUserInterface $user): static
    {
        if ($user instanceof AclUserInterface && !$user instanceof Member) {
            throw new \InvalidArgumentException('An override of the second application belongs to one of its members.');
        }
        $this->user = $user;

        return $this;
    }
}
