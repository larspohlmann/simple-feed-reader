<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

final readonly class DigestPartModel
{
    /** @param non-empty-list<DigestGroupModel> $groups */
    public function __construct(
        public string $titleKey,
        public array $groups,
    ) {
    }
}
