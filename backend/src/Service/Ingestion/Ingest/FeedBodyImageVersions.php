<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Service\Foundation\Html\ImageVersions;
use App\Service\Foundation\Html\Support\HtmlDocumentParser;

/** Writes the versions each feed image offers into data-srcset, resolved against the entry URL. */
final readonly class FeedBodyImageVersions
{
    public function __construct(private ImageVersions $imageVersions)
    {
    }

    public function resolveVersionsIn(?string $contentHtml, ?string $baseUrl): ?string
    {
        if ($contentHtml === null || stripos($contentHtml, 'srcset') === false) {
            return $contentHtml;
        }

        $body = HtmlDocumentParser::parseFragment($contentHtml)->body;
        if ($body === null) {
            return $contentHtml;
        }

        foreach ($body->getElementsByTagName('img') as $image) {
            $this->imageVersions->writeInto(
                $image,
                $this->imageVersions->resolveAgainst($this->imageVersions->collectFor($image), $baseUrl),
            );
        }

        return $body->innerHTML;
    }
}
