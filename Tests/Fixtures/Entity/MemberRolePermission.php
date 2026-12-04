<?php

declare(strict_types=1);

namespace Jul6Art\AclBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;
use Jul6Art\AclBundle\Doctrine\AbstractRolePermission;

/** The grid of the second application (ADR-0002): its own table. */
#[ORM\Entity]
#[ORM\Table(name: 'acl_test_member_role_permission')]
#[ORM\UniqueConstraint(name: 'uniq_acl_test_member_role_permission', columns: ['role_code', 'permission'])]
class MemberRolePermission extends AbstractRolePermission
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function getId(): ?int
    {
        return $this->id;
    }
}
