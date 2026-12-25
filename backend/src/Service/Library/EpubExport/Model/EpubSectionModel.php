<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Model;

final readonly class EpubSectionModel
{
    /** @param list<EpubArticleModel> $articles */
    public function __construct(
        public string $feedTitle,
        public array $articles,
    ) {
    }
}
