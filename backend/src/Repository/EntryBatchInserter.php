<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\BulkInsert;
use App\Entity\EntryImage;
use App\Entity\EntryMedia;
use App\Entity\QuotedPostContent;
use App\Enum\CommentsLoad;
use App\Enum\ShareKind;
use App\Service\Foundation\EntryTrait\Support\AddressTraits;
use App\Service\Foundation\Url\EntryUrlHash;
use App\Service\Library\SavedPosts\Support\SavedFeedUrl;
use App\Service\Operations\Backup\Dto\BackupLine\EntryLine;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Multi-row INSERTs into `entry`, 500 rows a statement: 14× faster than the ORM at restore scale (spec appendix).
 * url_hash, traits and image_url_hash are recomputed, never read from the file (#556); dates bind as the
 * naive-UTC strings Doctrine stores.
 */
final readonly class EntryBatchInserter
{
    private const int ROWS_PER_STATEMENT = 500;
    private const int CARDS_PER_STATEMENT = 100;

    private const array QUOTE_COLUMNS = [
        'quoted_url', 'quoted_author_name', 'quoted_author_handle', 'quoted_author_avatar_url', 'quoted_posted_at',
        'quoted_text', 'quoted_media', 'quoted_nested_url', 'quoted_nested_handle',
        'quoted_shared_link_id',
    ];

    private const array COLUMNS = [
        'feed_id', 'guid', 'guid_hash', 'url', 'url_hash', 'traits', 'title', 'author',
        'summary', 'content_html', 'language',
        'image_url', 'image_url_hash', 'image_width', 'image_height', 'image_renditions',
        'media', 'attachments', 'chapters', 'chapters_url',
        'published_at', 'created_at', 'effective_date',
        'discussion_url', 'comments_feed_url', 'comments_load',
        'title_derived', 'share_kind', 'author_url', 'author_avatar_url',
        ...self::QUOTE_COLUMNS,
    ];

    public function __construct(
        private Connection $connection,
        private EntryUrlHash $urlHash,
    ) {
    }

    /**
     * @param list<EntryLine>    $lines
     * @param array<string, int> $linkIdsByUrl the shared link of every quoted card URL of the lines
     */
    public function insert(int $feedId, array $lines, array $linkIdsByUrl): void
    {
        BulkInsert::into(\sprintf('INSERT INTO entry (%s)', implode(', ', self::COLUMNS)), self::ROWS_PER_STATEMENT)
            ->rows($this->connection, array_map(
                fn (EntryLine $line): array => [
                    ...$this->row($feedId, $line),
                    ...self::quoteColumns($line->quote, $linkIdsByUrl),
                ],
                $lines,
            ));
    }

    /**
     * The cards of entries just inserted, which hold none yet.
     *
     * @param array<string, int> $entryIdsByGuidHash
     * @param list<EntryLine>    $lines
     * @param array<string, int> $linkIdsByUrl       the shared link of every card URL of the lines
     */
    public function insertLinkCards(array $entryIdsByGuidHash, array $lines, array $linkIdsByUrl): void
    {
        $rows = [];
        foreach ($lines as $line) {
            foreach ($line->linkCards as $position => $card) {
                $rows[] = [$entryIdsByGuidHash[$line->guidHash], $position, $linkIdsByUrl[$card->url]];
            }
        }
        $this->insertRows('link_card (entry_id, position, shared_link_id)', $rows);
    }

    /**
     * The origins of saved copies just inserted; any other feed keeps none.
     *
     * @param array<string, int> $entryIdsByGuidHash
     * @param list<EntryLine>    $lines
     */
    public function insertOrigins(array $entryIdsByGuidHash, array $lines, string $feedUrl): void
    {
        if (!SavedFeedUrl::isSaved($feedUrl)) {
            return;
        }

        $rows = [];
        foreach ($lines as $line) {
            if (null !== $line->origin) {
                $rows[] = [$entryIdsByGuidHash[$line->guidHash], $line->origin->title, $line->origin->faviconUrl];
            }
        }
        $this->insertRows('saved_entry_origin (entry_id, title, favicon_url)', $rows);
    }

    /**
     * Keys an outlet entry by its own address and a post by where its first card lands, as ingest does.
     *
     * @param list<int> $entryIds
     */
    public function keyArticles(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE entry SET article_hash = url_hash'
            . ' WHERE id IN (?) AND feed_id IN (SELECT id FROM feed WHERE network IS NULL)',
            [$entryIds],
            [ArrayParameterType::INTEGER],
        );
        $this->connection->executeStatement(
            'UPDATE entry SET article_hash = (SELECT ' . LinkLandingSql::URL_HASH . ' FROM link_card card'
            . ' JOIN shared_link link ON link.id = card.shared_link_id' . LinkLandingSql::JOIN
            . ' WHERE card.entry_id = entry.id AND' . LinkLandingSql::FIRST_CARD . ')'
            . ' WHERE id IN (?) AND feed_id IN (SELECT id FROM feed WHERE network IS NOT NULL)',
            [$entryIds],
            [ArrayParameterType::INTEGER],
        );
    }

    /** @param list<list<int|string|null>> $rows one value per column */
    private function insertRows(string $tableAndColumns, array $rows): void
    {
        BulkInsert::into('INSERT INTO ' . $tableAndColumns, self::CARDS_PER_STATEMENT)->rows($this->connection, $rows);
    }

    /** @return list<int|string|null> */
    private function row(int $feedId, EntryLine $line): array
    {
        return [
            $feedId, $line->guid, $line->guidHash, $line->url,
            $this->urlHash->hashEntryUrl($line->guid, $line->url), AddressTraits::detectTraits($line->url)->toBits(),
            $line->title, $line->author, $line->summary, $line->contentHtml, $line->language?->value, $line->imageUrl,
            $line->imageUrl === null ? null : EntryImage::hashUrl($line->imageUrl),
            $line->imageWidth, $line->imageHeight, self::encodeList($line->imageRenditions),
            self::encodeList($line->media), self::encodeList($line->attachments),
            self::encodeList($line->chapters), $line->chaptersUrl,
            self::storageDate($line->publishedAt),
            self::storageDate($line->createdAt),
            self::storageDate($line->effectiveDate),
            $line->discussionUrl, $line->commentsFeedUrl,
            CommentsLoad::tryFrom((string) $line->commentsLoad)?->value,
            (int) $line->titleDerived,
            ShareKind::tryFrom((string) $line->shareKind)?->value,
            $line->authorUrl, $line->authorAvatarUrl,
        ];
    }

    /**
     * @param array<string, int> $linkIdsByUrl
     *
     * @return list<int|string|null>
     */
    private static function quoteColumns(?QuotedPostContent $quote, array $linkIdsByUrl): array
    {
        if ($quote === null) {
            return array_pad([], \count(self::QUOTE_COLUMNS), null);
        }

        return [
            $quote->url, $quote->authorName, $quote->authorHandle, $quote->authorAvatarUrl,
            self::storageDate($quote->postedAt), $quote->text,
            self::encodeList(EntryMedia::toJsonList($quote->media)),
            $quote->nestedQuote?->url, $quote->nestedQuote?->handle,
            $quote->linkCard === null ? null : $linkIdsByUrl[$quote->linkCard->url],
        ];
    }

    /**
     * Re-encodes a list to the JSON the ORM's json type reads back — null for an
     * empty list, matching the "none" case a fresh ingest persists.
     *
     * @param list<array<string, mixed>> $list
     */
    private static function encodeList(array $list): ?string
    {
        return $list === [] ? null : json_encode($list, \JSON_THROW_ON_ERROR);
    }

    private static function storageDate(?\DateTimeImmutable $date): ?string
    {
        return $date?->format('Y-m-d H:i:s');
    }
}
