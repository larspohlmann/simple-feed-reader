<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

final readonly class MutedEntryTextModel
{
    public function __construct(
        public int $entryId,
        public string $words,
        public ?AuthorHandleModel $handle,
    ) {
    }
}
