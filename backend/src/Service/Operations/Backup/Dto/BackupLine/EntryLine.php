<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\Entry;
use App\Entity\EntryMedia;
use App\Entity\EntryOrigin;
use App\Entity\ImageRendition;
use App\Entity\LinkCardContent;
use App\Entity\QuotedPostContent;
use App\Enum\FeedLanguage;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;
use App\Service\Operations\Backup\Model\EntryCompanionsModel;

/**
 * One entry belonging to a feed the account subscribes to.
 *
 * @SuppressWarnings("PHPMD.ExcessiveParameterList") pure data carrier that
 * mirrors the row 1:1, not a behavioural method.
 */
final readonly class EntryLine implements BackupLineInterface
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
}
