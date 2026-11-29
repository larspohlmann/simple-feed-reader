<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\Support;

use App\Entity\DiscussionCounts;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Foundation\Text\Support\HtmlEscape;
use App\Service\Ingestion\Parser\Model\ParsedEntryMediaModel;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedMediaBundleModel;
use App\Service\Ingestion\Parser\Model\ParsedMediumModel;
use App\Service\Ingestion\Parser\Model\VisualMediaKind;
use App\Service\Ingestion\Parser\Support\DateParser;
use App\Service\Ingestion\Parser\Support\EntryTitle;
use App\Service\Outbound\Image\Model\DeclaredImageModel;
use App\Service\Social\Social\Support\ShareAttribution;

/** One status, or the original a boost carries, as an entry. */
final class MastodonStatusEntry
{
    public static function parse(JsonNodeModel $status): ?ParsedEntryModel
    {
        $post = self::resolveOriginal($status);
        $uri = $post->string('uri');
        $url = MastodonStatusUrl::resolveUrl($post);
        if (null === $uri || null === $url) {
            return null;
        }
        $body = self::buildBody($post);
        $account = $post->node('account');

        $entry = (new ParsedEntryModel(
            guid: $uri,
            url: $url,
            headline: EntryTitle::buildHeadline(null, $body),
            author: MastodonAuthor::name($account),
            summary: null,
            contentHtml: self::withBoostAttribution($body, $status),
            publishedAt: DateParser::parse($status->string('created_at')),
            media: self::buildMedia($post->nodes('media_attachments')),
            authorUrl: MastodonAuthor::profile($account),
            authorAvatarUrl: MastodonAuthor::avatar($account),
            statedLanguage: $post->string('language'),
        ))->withDiscussionCounts(
            DiscussionCounts::fromCommentsAndLikes($post->int('replies_count'), $post->int('favourites_count')),
        );

        return $entry->withReplyParent($post->string('in_reply_to_id'));
    }

    public static function resolveOriginal(JsonNodeModel $status): JsonNodeModel
    {
        return self::isBoost($status) ? $status->node('reblog') : $status;
    }

    public static function isBoost(JsonNodeModel $status): bool
    {
        return null !== $status->node('reblog')->string('uri');
    }

    private static function buildBody(JsonNodeModel $post): ?string
    {
        $warning = $post->string('spoiler_text');
        $html = (null === $warning ? '' : sprintf('<p><strong>CW: %s</strong></p>', HtmlEscape::text($warning)))
            . ($post->string('content') ?? '');

        return '' === $html ? null : $html;
    }

    private static function withBoostAttribution(?string $body, JsonNodeModel $status): ?string
    {
        if (!self::isBoost($status)) {
            return $body;
        }
        $booster = $status->node('account');

        return ($body ?? '') . ShareAttribution::line(
            'Boosted by',
            MastodonAuthor::mention($booster) ?? MastodonAuthor::name($booster),
            MastodonAuthor::profile($booster),
        );
    }

    /** @param list<JsonNodeModel> $attachments */
    private static function buildMedia(array $attachments): ParsedEntryMediaModel
    {
        $media = MastodonAttachments::parseMedia($attachments);
        if ([] === $media) {
            return new ParsedEntryMediaModel();
        }

        return new ParsedEntryMediaModel(self::pickLeadImage($media), new ParsedMediaBundleModel($media));
    }

    /** @param list<ParsedMediumModel> $media */
    private static function pickLeadImage(array $media): ?DeclaredImageModel
    {
        foreach ($media as $medium) {
            if (VisualMediaKind::Image === $medium->kind) {
                return new DeclaredImageModel($medium->url, $medium->width, $medium->height);
            }
        }

        return null;
    }

    private function __construct()
    {
    }
}
