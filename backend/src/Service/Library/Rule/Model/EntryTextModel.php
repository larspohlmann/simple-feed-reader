<?php

declare(strict_types=1);

namespace App\Service\Library\Rule\Model;

use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;

final readonly class EntryTextModel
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
