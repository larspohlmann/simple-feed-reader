<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Model;

final readonly class EpubArticleModel
{
    public function __construct(
        public string $title,
        public ?string $author,
        public \DateTimeImmutable $publishedAt,
        public ?string $url,
        public ?EpubNote $note,
        public string $bodyXhtml,
    ) {
    }
}
