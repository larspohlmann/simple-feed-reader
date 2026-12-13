<?php

declare(strict_types=1);

namespace App\Service\Content\ArticleSite\Model;

final readonly class ArticleSiteModel
{
    public function __construct(
        public string $name,
        public string $url,
        public ?string $iconUrl,
    ) {
    }
}
