<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Outbound\Image\Model\DeclaredImageModel;

final class ReaderJson
{
    /**
     * `originalHero` rides on both branches: the original view shows the feed image even when extraction failed.
     *
     * @return array{status: 'ok', url: string, title: string, byline: string|null,
     *   siteName: string|null, siteIconUrl: string|null, contentHtml: string, excerpt: string|null, paywalled: bool,
     *   originalHero: array{url: string, width: int|null, height: int|null}|null,
     *   publishedAt: string|null, extractedAt: string}
     *  |array{status: 'failed', url: string|null, reason: string, detail: string|null,
     *   originalHero: array{url: string, width: int|null, height: int|null}|null}
     */
    public static function one(
        ExtractionResultModel $result,
        ?DeclaredImageModel $originalHero,
        \DateTimeImmutable $now,
    ): array {
        if ($result->reason !== null) {
            return [
                'status' => 'failed',
                'url' => $result->url,
                'reason' => $result->reason->value,
                'detail' => $result->detail,
                'originalHero' => self::hero($originalHero),
            ];
        }

        return [
            'status' => 'ok',
            'url' => (string) $result->url,
            'title' => (string) $result->title,
            'byline' => $result->byline,
            'siteName' => $result->siteName,
            'siteIconUrl' => $result->preview?->iconUrl,
            'contentHtml' => (string) $result->contentHtml,
            'excerpt' => $result->excerpt,
            'paywalled' => $result->paywalled,
            'originalHero' => self::hero($originalHero),
            'publishedAt' => $result->publishedAt?->format(\DateTimeInterface::ATOM),
            'extractedAt' => $now->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array{url: string, width: int|null, height: int|null}|null */
    private static function hero(?DeclaredImageModel $hero): ?array
    {
        return $hero === null
            ? null
            : ['url' => $hero->url, 'width' => $hero->width, 'height' => $hero->height];
    }
}
