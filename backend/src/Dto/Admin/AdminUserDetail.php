<?php

declare(strict_types=1);

namespace App\Dto\Admin;

/**
 * The payload of GET /api/admin/users/{id}. JsonResponse encodes its public properties and those of every nested
 * DTO, so these classes are the wire shape.
 */
final readonly class AdminUserDetail
{
    public function __construct(
        public AdminUserAccount $user,
        public AdminUserFootprint $footprint,
        public AdminUserLimits $limits,
    ) {
    }
}
