<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Enum\MutedTermKind;

final readonly class MutedTermSliceModel
{
    public function __construct(
        public int $userId,
        public MutedTermKind $kind,
        public ?string $prefilterFragment,
        public int $afterEntryId,
        public int $upToEntryId,
    ) {
    }

    public static function forTerm(MutedTermModel $term, int $afterEntryId, int $upToEntryId): self
    {
        return new self(
            $term->userId,
            $term->kind,
            $term->findPrefilterFragment(),
            $afterEntryId,
            $upToEntryId,
        );
    }
}
