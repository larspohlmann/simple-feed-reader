<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Service\Foundation\Html\ImageVersions;
use App\Service\Foundation\Html\Model\SrcsetCandidateModel;
use App\Service\Foundation\Html\Support\HtmlDocumentParser;
use App\Service\Outbound\Fetch\Pass\PageUrls;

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

        $entryPage = new PageUrls($baseUrl ?? '');
        foreach ($body->getElementsByTagName('img') as $image) {
            $this->imageVersions->writeInto(
                $image,
                self::resolveVersions($this->imageVersions->collectFor($image), $entryPage),
            );
        }

        return $body->innerHTML;
    }

    /**
     * @param list<SrcsetCandidateModel> $candidates
     * @return list<SrcsetCandidateModel>
     */
    private static function resolveVersions(array $candidates, PageUrls $entryPage): array
    {
        $resolved = [];
        foreach ($candidates as $candidate) {
            $url = $entryPage->httpUrl($candidate->url);
            if ($url !== null) {
                $resolved[] = $candidate->withUrl($url);
            }
        }

        return $resolved;
    }
}
