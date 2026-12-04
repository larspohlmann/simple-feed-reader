<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\EntryMedia;
use App\Service\Foundation\Sanitize\ServedHtmlSanitizer;
use App\Service\Ingestion\Ingest\Support\EntrySnippet;
use App\Service\Social\Social\Model\ThreadPostModel;

/**
 * @phpstan-import-type LinkCardRow from LinkCardJson
 * @phpstan-type ThreadPostRow array{
 *   url: string|null, publishedAt: string|null, html: string, text: string,
 *   media: list<array<string, string|int|true>>, linkCard: LinkCardRow|null
 * }
 */
final readonly class ThreadPostJson
{
    public function __construct(
        private LinkCardJson $linkCardJson,
        private ServedHtmlSanitizer $servedHtmlSanitizer,
    ) {
    }

    /** @return ThreadPostRow */
    public function from(ThreadPostModel $post): array
    {
        $html = $this->servedHtmlSanitizer->sanitize($post->html);

        return [
            'url' => $post->url,
            'publishedAt' => $post->publishedAt?->format(\DateTimeInterface::ATOM),
            'html' => $html,
            'text' => EntrySnippet::fromPost($html) ?? '',
            'media' => EntryMedia::toJsonList($post->media),
            'linkCard' => $this->linkCardJson->fromOptional($post->linkCard),
        ];
    }
}
