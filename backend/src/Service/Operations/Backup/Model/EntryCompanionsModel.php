<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Model;

use App\Entity\EntryOrigin;
use App\Entity\LinkCardContent;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;

/** What an entry line carries besides the entry: its link cards, its declared categories and, for a saved copy, its origin. */
final readonly class EntryCompanionsModel
{
    /**
     * @param list<LinkCardContent> $linkCards
     * @param list<ParsedCategoryModel> $categories
     */
    public function __construct(
        public array $linkCards = [],
        public ?EntryOrigin $origin = null,
        public array $categories = [],
    ) {
    }
}
