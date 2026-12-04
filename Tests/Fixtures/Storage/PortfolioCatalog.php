<?php

declare(strict_types=1);

namespace Jul6Art\AclBundle\Tests\Fixtures\Storage;

use Jul6Art\AclBundle\Contract\PermissionCatalogInterface;

/** The catalog of a second application mounted in the same kernel, a named storage's (ADR-0002). */
final class PortfolioCatalog implements PermissionCatalogInterface
{
    public const array DEFAULTS = [
        'ROLE_ADMIN' => ['portfolio:user:read', 'portfolio:user:update', 'portfolio:invoice:read'],
        'ROLE_USER' => ['portfolio:invoice:read'],
    ];

    #[\Override]
    public function all(): array
    {
        return ['portfolio:user:read', 'portfolio:user:update', 'portfolio:invoice:read', 'portfolio:invoice:cancel'];
    }

    #[\Override]
    public function grouped(): array
    {
        return [
            'user' => ['portfolio:user:read', 'portfolio:user:update'],
            'invoice' => ['portfolio:invoice:read', 'portfolio:invoice:cancel'],
        ];
    }

    #[\Override]
    public function defaults(): array
    {
        return self::DEFAULTS;
    }

    #[\Override]
    public function superAdminOnly(): array
    {
        return ['portfolio:invoice:cancel'];
    }
}
