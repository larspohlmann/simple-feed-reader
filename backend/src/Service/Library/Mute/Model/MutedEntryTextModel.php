<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;

final readonly class MutedEntryTextModel
{
    public function __construct(
        public int $entryId,
        public string $title,
        public string $summary,
        public ?AuthorHandleModel $handle,
        /** @var list<string> */
        public array $categories,
    ) {
    }
}
