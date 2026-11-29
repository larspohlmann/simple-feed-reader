<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Enum\MutedTermKind;

final readonly class MutedTermSliceModel
{
    /**
     * @param list<int>|null $feedIds the feeds to read; null reads every feed the user subscribes to
     */
    public function __construct(
        public int $userId,
        public MutedTermKind $kind,
        public ?string $prefilterFragment,
        public int $afterEntryId,
        public int $upToEntryId,
        public ?array $feedIds,
    ) {
    }

    /** @param list<int>|null $feedIds */
    public static function forTerm(MutedTermModel $term, int $afterEntryId, int $upToEntryId, ?array $feedIds): self
    {
        return new self(
            $term->userId,
            $term->kind,
            $term->findPrefilterFragment(),
            $afterEntryId,
            $upToEntryId,
            $feedIds,
        );
    }
}
