<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryChapters;
use App\Entity\EntryMedia;
use App\Entity\EntryMedium;
use App\Entity\EntryOrigin;
use App\Entity\ImageRendition;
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
use App\Service\Operations\Backup\Model\EntryCompanionsModel;
use App\Service\Operations\Backup\Support\BackupLineFormat;
use App\Service\Operations\Backup\Support\BackupSchema;
use App\Service\Operations\Backup\Support\LineField;
use App\Service\Operations\Backup\Support\LineFieldWithDefault;

/**
 * One entry belonging to a feed the account subscribes to.
 *
 * @SuppressWarnings("PHPMD.ExcessiveParameterList") pure data carrier that
 * mirrors the row 1:1, not a behavioural method.
 */
final readonly class EntryLine
{
    public function __construct(
        public string $feedUrl,
        public string $guid,
        public string $guidHash,
        public ?string $url,
        public string $title,
        public ?string $author,
        public ?string $summary,
        public ?string $contentHtml,
        public ?string $imageUrl,
        public ?int $imageWidth,
        public ?int $imageHeight,
        public ?\DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $effectiveDate,
        /** @var list<array<string, mixed>> */
        public array $media = [],
        /** @var list<array<string, mixed>> */
        public array $attachments = [],
        public ?string $discussionUrl = null,
        public ?string $commentsFeedUrl = null,
        public ?string $commentsLoad = null,
        /** @var list<array<string, mixed>> */
        public array $imageRenditions = [],
        public bool $titleDerived = false,
        public ?string $shareKind = null,
        /** @var list<LinkCardContent> */
        public array $linkCards = [],
        public ?string $authorUrl = null,
        public ?string $authorAvatarUrl = null,
        public ?QuotedPostContent $quote = null,
        public ?EntryOrigin $origin = null,
        /** @var list<array<string, mixed>> */
        public array $chapters = [],
        public ?string $chaptersUrl = null,
        public ?FeedLanguage $language = null,
        /** @var list<ParsedCategoryModel> */
        public array $categories = [],
    ) {
    }

    /**
     * @param array<string, mixed> $line
     */
    public static function fromLine(array $line): self
    {
        $shareKind = LineField::stringOrNull($line, 'shareKind');
        $quote = $shareKind === ShareKind::Quote->value ? self::parseQuote($line) : null;
        $chapters = LineField::objectListOrEmpty($line, 'chapters');

        return new self(
            feedUrl: LineField::string($line, 'feedUrl'),
            guid: LineField::string($line, 'guid'),
            guidHash: LineField::string($line, 'guidHash'),
            url: TrackingFreeUrl::stripTrackingIfSet(LineField::stringOrNull($line, 'url')),
            title: LineField::string($line, 'title'),
            author: LineField::stringOrNull($line, 'author'),
            summary: LineField::stringOrNull($line, 'summary'),
            contentHtml: LineField::stringOrNull($line, 'contentHtml'),
            imageUrl: LineField::stringOrNull($line, 'imageUrl'),
            imageWidth: LineField::intOrNull($line, 'imageWidth'),
            imageHeight: LineField::intOrNull($line, 'imageHeight'),
            publishedAt: LineField::dateOrNull($line, 'publishedAt'),
            createdAt: LineField::date($line, 'createdAt'),
            effectiveDate: LineField::date($line, 'effectiveDate'),
            media: LineField::objectListOrEmpty($line, 'media'),
            attachments: LineField::objectListOrEmpty($line, 'attachments'),
            discussionUrl: LineField::stringOrNull($line, 'discussionUrl'),
            commentsFeedUrl: LineField::stringOrNull($line, 'commentsFeedUrl'),
            commentsLoad: LineField::stringOrNull($line, 'commentsLoad'),
            imageRenditions: LineField::objectListOrEmpty($line, 'imageRenditions'),
            titleDerived: LineFieldWithDefault::bool($line, 'titleDerived', false),
            shareKind: self::normalizeShareKind($shareKind, $quote),
            linkCards: self::parseLinkCards($line),
            authorUrl: self::parseHttpUrl($line, 'authorUrl'),
            authorAvatarUrl: self::parseHttpUrl($line, 'authorAvatarUrl'),
            quote: $quote,
            origin: self::parseOrigin($line),
            chapters: $chapters,
            chaptersUrl: $chapters === [] ? self::parseChaptersUrl($line) : null,
            language: FeedLanguage::tryFrom((string) LineField::stringOrNull($line, 'language')),
            categories: self::parseCategories($line),
        );
    }

    public static function fromEntry(Entry $entry, string $feedUrl, EntryCompanionsModel $companions): self
    {
        $discussion = $entry->getDiscussion();

        return new self(
            feedUrl: $feedUrl,
            guid: $entry->getGuid(),
            guidHash: $entry->getGuidHash(),
            url: $entry->getUrl(),
            title: $entry->getTitle(),
            author: $entry->getAuthor()->getName(),
            summary: $entry->getText()->getSummary(),
            contentHtml: $entry->getText()->getContentHtml(),
            imageUrl: $entry->getImageUrl(),
            imageWidth: $entry->getImageWidth(),
            imageHeight: $entry->getImageHeight(),
            publishedAt: $entry->getPublishedAt(),
            createdAt: $entry->getCreatedAt(),
            effectiveDate: $entry->getEffectiveDate(),
            media: EntryMedia::toJsonList($entry->getMedia()),
            attachments: EntryMedia::toJsonList($entry->getAttachments()),
            discussionUrl: $discussion->url,
            commentsFeedUrl: $discussion->commentsFeedUrl,
            commentsLoad: $discussion->commentsLoad?->value,
            imageRenditions: ImageRendition::toJsonList($entry->getImage()->getRenditions()),
            titleDerived: $entry->isTitleDerived(),
            shareKind: $entry->getShareKind()?->value,
            linkCards: $companions->linkCards,
            authorUrl: $entry->getAuthor()->getProfileUrl(),
            authorAvatarUrl: $entry->getAuthor()->getAvatarUrl(),
            quote: $entry->getQuotedPost(),
            origin: $companions->origin,
            chapters: EntryMedia::toJsonList($entry->getChapters()),
            chaptersUrl: $entry->getChaptersUrl(),
            language: $entry->getText()->getLanguage(),
            categories: $companions->categories,
        );
    }

    #[\NoDiscard]
    public function withContentHtml(?string $contentHtml): self
    {
        return clone($this, ['contentHtml' => $contentHtml]);
    }

    public function toBackupLine(): string
    {
        return BackupLineFormat::encode([
            'kind' => BackupSchema::KIND_ENTRY,
            'feedUrl' => $this->feedUrl,
            'guid' => $this->guid,
            'guidHash' => $this->guidHash,
            'url' => $this->url,
            'discussionUrl' => $this->discussionUrl,
            'commentsFeedUrl' => $this->commentsFeedUrl,
            'commentsLoad' => $this->commentsLoad,
            'title' => $this->title,
            'titleDerived' => $this->titleDerived,
            'shareKind' => $this->shareKind,
            'quote' => self::quoteFields($this->quote),
            'author' => $this->author,
            'authorUrl' => $this->authorUrl,
            'authorAvatarUrl' => $this->authorAvatarUrl,
            'summary' => $this->summary,
            'contentHtml' => $this->contentHtml,
            'language' => $this->language?->value,
            'imageUrl' => $this->imageUrl,
            'imageWidth' => $this->imageWidth,
            'imageHeight' => $this->imageHeight,
            'imageRenditions' => $this->imageRenditions,
            'media' => $this->media,
            'attachments' => $this->attachments,
            'chapters' => $this->chapters,
            'chaptersUrl' => $this->chaptersUrl,
            'linkCards' => array_map(static fn (LinkCardContent $card): array => $card->toStored(), $this->linkCards),
            'categories' => array_map(
                static fn (ParsedCategoryModel $category): array => [
                    'label' => $category->label,
                    'scheme' => $category->scheme,
                ],
                $this->categories,
            ),
            'origin' => $this->origin === null
                ? null
                : ['title' => $this->origin->title, 'faviconUrl' => $this->origin->faviconUrl],
            'publishedAt' => BackupLineFormat::dateOrNull($this->publishedAt),
            'createdAt' => BackupLineFormat::date($this->createdAt),
            'effectiveDate' => BackupLineFormat::date($this->effectiveDate),
        ]);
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
