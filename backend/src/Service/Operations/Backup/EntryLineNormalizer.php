<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup;

use App\Entity\EntryAuthor;
use App\Entity\EntryChapters;
use App\Entity\EntryMedia;
use App\Entity\EntryMedium;
use App\Entity\EntryOrigin;
use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Entity\QuotedPostReference;
use App\Entity\SavedEntryOrigin;
use App\Enum\FeedLanguage;
use App\Enum\ShareKind;
use App\Service\Content\LinkCard\Support\StorableLinkCard;
use App\Service\Content\LinkCard\Support\StorableQuotedPost;
use App\Service\Foundation\Url\Support\AbsoluteHttpUrl;
use App\Service\Foundation\Url\Support\TrackingFreeUrl;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Support\BackupLineFormat;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Service\Operations\Backup\Support\LineField;
use App\Service\Operations\Backup\Support\LineFieldWithDefault;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final readonly class EntryLineNormalizer implements NormalizerInterface, DenormalizerInterface
{
    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        if (!$data instanceof EntryLine) {
            throw new \LogicException('Only an entry line is normalized here.');
        }

        return [
            'kind' => BackupSchema::KIND_ENTRY,
            'feedUrl' => $data->feedUrl,
            'guid' => $data->guid,
            'guidHash' => $data->guidHash,
            'url' => $data->url,
            'discussionUrl' => $data->discussionUrl,
            'commentsFeedUrl' => $data->commentsFeedUrl,
            'commentsLoad' => $data->commentsLoad,
            'title' => $data->title,
            'titleDerived' => $data->titleDerived,
            'shareKind' => $data->shareKind,
            'quote' => self::quoteFields($data->quote),
            'author' => $data->author,
            'authorUrl' => $data->authorUrl,
            'authorAvatarUrl' => $data->authorAvatarUrl,
            'summary' => $data->summary,
            'contentHtml' => $data->contentHtml,
            'language' => $data->language?->value,
            'imageUrl' => $data->imageUrl,
            'imageWidth' => $data->imageWidth,
            'imageHeight' => $data->imageHeight,
            'imageRenditions' => $data->imageRenditions,
            'media' => $data->media,
            'attachments' => $data->attachments,
            'chapters' => $data->chapters,
            'chaptersUrl' => $data->chaptersUrl,
            'linkCards' => array_map(static fn (LinkCardContent $card): array => $card->toStored(), $data->linkCards),
            'categories' => array_map(
                static fn (ParsedCategoryModel $category): array => [
                    'label' => $category->label,
                    'scheme' => $category->scheme,
                ],
                $data->categories,
            ),
            'origin' => $data->origin === null
                ? null
                : ['title' => $data->origin->title, 'faviconUrl' => $data->origin->faviconUrl],
            'publishedAt' => BackupLineFormat::dateOrNull($data->publishedAt),
            'createdAt' => BackupLineFormat::date($data->createdAt),
            'effectiveDate' => BackupLineFormat::date($data->effectiveDate),
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof EntryLine;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws InvalidBackupException
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): EntryLine
    {
        if (!\is_array($data)) {
            throw new \LogicException('Only an array is denormalized here.');
        }
        /** @var array<string, mixed> $data */

        $shareKind = LineField::stringOrNull($data, 'shareKind');
        $quote = $shareKind === ShareKind::Quote->value ? self::parseQuote($data) : null;
        $chapters = LineField::objectListOrEmpty($data, 'chapters');

        return new EntryLine(
            feedUrl: LineField::string($data, 'feedUrl'),
            guid: LineField::string($data, 'guid'),
            guidHash: LineField::string($data, 'guidHash'),
            url: TrackingFreeUrl::stripTrackingIfSet(LineField::stringOrNull($data, 'url')),
            title: LineField::string($data, 'title'),
            author: LineField::stringOrNull($data, 'author'),
            summary: LineField::stringOrNull($data, 'summary'),
            contentHtml: LineField::stringOrNull($data, 'contentHtml'),
            imageUrl: LineField::stringOrNull($data, 'imageUrl'),
            imageWidth: LineField::intOrNull($data, 'imageWidth'),
            imageHeight: LineField::intOrNull($data, 'imageHeight'),
            publishedAt: LineField::dateOrNull($data, 'publishedAt'),
            createdAt: LineField::date($data, 'createdAt'),
            effectiveDate: LineField::date($data, 'effectiveDate'),
            media: LineField::objectListOrEmpty($data, 'media'),
            attachments: LineField::objectListOrEmpty($data, 'attachments'),
            discussionUrl: LineField::stringOrNull($data, 'discussionUrl'),
            commentsFeedUrl: LineField::stringOrNull($data, 'commentsFeedUrl'),
            commentsLoad: LineField::stringOrNull($data, 'commentsLoad'),
            imageRenditions: LineField::objectListOrEmpty($data, 'imageRenditions'),
            titleDerived: LineFieldWithDefault::bool($data, 'titleDerived', false),
            shareKind: self::normalizeShareKind($shareKind, $quote),
            linkCards: self::parseLinkCards($data),
            authorUrl: self::parseHttpUrl($data, 'authorUrl'),
            authorAvatarUrl: self::parseHttpUrl($data, 'authorAvatarUrl'),
            quote: $quote,
            origin: self::parseOrigin($data),
            chapters: $chapters,
            chaptersUrl: $chapters === [] ? self::parseChaptersUrl($data) : null,
            language: FeedLanguage::tryFrom((string) LineField::stringOrNull($data, 'language')),
            categories: self::parseCategories($data),
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsDenormalization(
        mixed $data,
        string $type,
        ?string $format = null,
        array $context = [],
    ): bool {
        return EntryLine::class === $type;
    }

    /**
     * @return array<class-string, bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return [EntryLine::class => true];
    }

    /** @return array<string, mixed>|null */
    private static function quoteFields(?QuotedPostContent $quote): ?array
    {
        if ($quote === null) {
            return null;
        }
        $nested = $quote->nestedQuote;

        return [
            'url' => $quote->url,
            'authorName' => $quote->authorName,
            'authorHandle' => $quote->authorHandle,
            'authorAvatarUrl' => $quote->authorAvatarUrl,
            'postedAt' => BackupLineFormat::dateOrNull($quote->postedAt),
            'text' => $quote->text,
            'media' => EntryMedia::toJsonList($quote->media),
            'nestedQuote' => $nested === null ? null : ['url' => $nested->url, 'handle' => $nested->handle],
            'linkCard' => $quote->linkCard?->toStored(),
        ];
    }

    private static function normalizeShareKind(?string $shareKind, ?QuotedPostContent $quote): ?string
    {
        return $quote === null && $shareKind === ShareKind::Quote->value ? ShareKind::Link->value : $shareKind;
    }

    /**
     * The file is user-supplied, so a quote passes the gate every made quote passes.
     *
     * @param array<string, mixed> $line
     */
    private static function parseQuote(array $line): ?QuotedPostContent
    {
        $fields = LineField::objectOrNull($line, 'quote');
        if ($fields === null) {
            return null;
        }
        $nested = LineField::objectOrNull($fields, 'nestedQuote');
        $card = LineField::objectOrNull($fields, 'linkCard');

        return StorableQuotedPost::fromQuote(new QuotedPostContent(
            LineField::string($fields, 'url'),
            LineField::string($fields, 'authorName'),
            LineField::string($fields, 'authorHandle'),
            LineField::stringOrNull($fields, 'authorAvatarUrl'),
            LineField::dateOrNull($fields, 'postedAt'),
            LineField::string($fields, 'text'),
            self::parseMedia($fields),
            $nested === null ? null : new QuotedPostReference(
                LineField::string($nested, 'url'),
                LineField::stringOrNull($nested, 'handle'),
            ),
            $card === null ? null : self::linkCardFrom($card),
        ));
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<EntryMedium>
     */
    private static function parseMedia(array $fields): array
    {
        $stored = array_filter(LineField::objectListOrEmpty($fields, 'media'), EntryMedium::isComplete(...));

        return array_values(array_map(EntryMedium::fromStored(...), $stored));
    }

    /** @param array<string, mixed> $line */
    private static function parseHttpUrl(array $line, string $key): ?string
    {
        return AbsoluteHttpUrl::keepIfAbsoluteWithin(LineField::stringOrNull($line, $key), EntryAuthor::URL_MAX_LENGTH);
    }

    /** @param array<string, mixed> $line */
    private static function parseChaptersUrl(array $line): ?string
    {
        $url = LineField::stringOrNull($line, 'chaptersUrl');

        return AbsoluteHttpUrl::keepIfAbsoluteWithin($url, EntryChapters::URL_MAX_LENGTH);
    }

    /** @param array<string, mixed> $line */
    private static function parseOrigin(array $line): ?EntryOrigin
    {
        $fields = LineField::objectOrNull($line, 'origin');
        if (null === $fields) {
            return null;
        }
        $title = LineField::stringOrNull($fields, 'title');

        return new EntryOrigin(
            null === $title ? null : mb_substr($title, 0, SavedEntryOrigin::TITLE_MAX),
            self::parseHttpUrl($fields, 'faviconUrl'),
        );
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return list<LinkCardContent>
     */
    private static function parseLinkCards(array $line): array
    {
        $cards = array_map(self::parseLinkCard(...), LineField::objectListOrEmpty($line, 'linkCards'));

        return array_values(array_filter($cards));
    }

    /**
     * The file is user-supplied, so an item that is not a labelled object is skipped rather than failing the restore.
     *
     * @param array<string, mixed> $line
     *
     * @return list<ParsedCategoryModel>
     */
    private static function parseCategories(array $line): array
    {
        $items = $line['categories'] ?? [];
        if (!\is_array($items)) {
            return [];
        }

        $categories = [];
        foreach ($items as $item) {
            $label = \is_array($item) ? ($item['label'] ?? null) : null;
            if (!\is_string($label) || trim($label) === '') {
                continue;
            }
            $scheme = $item['scheme'] ?? null;
            $categories[] = new ParsedCategoryModel($label, \is_string($scheme) ? $scheme : null);
        }

        return $categories;
    }

    /**
     * The file is user-supplied, so each card passes the gate every made card passes.
     *
     * @param array<string, mixed> $card
     */
    private static function parseLinkCard(array $card): ?LinkCardContent
    {
        return StorableLinkCard::fromCard(self::linkCardFrom($card));
    }

    /** @param array<string, mixed> $card */
    private static function linkCardFrom(array $card): LinkCardContent
    {
        return new LinkCardContent(
            LineField::string($card, 'url'),
            LineField::string($card, 'title'),
            LineField::stringOrNull($card, 'description'),
            LineField::stringOrNull($card, 'imageUrl'),
            LineField::string($card, 'siteName'),
        );
    }
}
