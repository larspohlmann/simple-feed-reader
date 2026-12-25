<?php

declare(strict_types=1);

namespace App\Dto\Rule;

final readonly class UpdateRuleDigestRequest
{
    public function __construct(
        public bool $includeInDigest,
    ) {
    }
}
