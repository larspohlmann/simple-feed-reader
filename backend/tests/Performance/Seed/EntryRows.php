<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use App\Enum\EntryTrait;

/** Turns drafts, oldest first, into entry rows, numbering them as it goes so a reply finds its root's id. */
final class EntryRows
{
    public const array COLUMNS = [
        'id', 'guid', 'guid_hash', 'url', 'url_hash', 'title', 'title_derived', 'author', 'summary', 'content_html',
        'published_at', 'created_at', 'effective_date', 'feed_id', 'image_url', 'image_url_hash', 'canonical_item_id',
        'article_hash', 'parent_id', 'language', 'comment_count', 'traits',
    ];

    /** Every nth entry of a feed on no network is a YouTube Short: about 2 % of the dataset. */
    private const int SHORT_EVERY = 50;

    private const array TOPICS = [
        'Climate', 'Elections', 'Open source', 'Space', 'Football', 'Cooking', 'Jazz', 'Databases', 'Cycling',
        'Housing', 'Privacy', 'Rail', 'Photography', 'Science', 'Books', 'Energy',
    ];

    private const array AUTHORS = ['Ada Brook', 'Malik Chen', 'Sofia Varga', 'Jon Ekberg', 'Priya Nair', 'Lena Ott'];

    private const array PARAGRAPHS = [
        'The council met on Tuesday to weigh the proposal, and the vote went later than anyone had planned for.',
        'Engineers had warned about the load for months; the numbers in the report show how close it came.',
        'Readers wrote in with their own experience, and several of the letters are quoted below in full.',
        'A second study, published in the spring, found the same effect with a larger and more varied sample.',
        'Prices rose again this quarter, though more slowly than the forecasts had suggested at the start.',
        'The team released the update quietly, with a changelog that runs to several dozen careful entries.',
        'Critics argue that the measure goes too far, while supporters say it does not go nearly far enough.',
        'What follows is an edited transcript of the conversation, shortened in places for length and clarity.',
    ];

    /** @var array<int, list<int>> feed id => its roots' ids, oldest first */
    public private(set) array $rootIdsByFeed = [];

    /** @var array<int, int> entry id => feed id */
    public private(set) array $feedIdByEntry = [];

    /** @var array<int, int> entry id => seconds before the seed date it was fetched */
    public private(set) array $secondsAgoByEntry = [];

    /** @var array<int, array<int, int>> feed id => ordinal => entry id */
    private array $idsByFeedOrdinal = [];

    private int $lastId = 0;

    public function __construct(private readonly SeedContext $context)
    {
    }

    /**
     * @param list<EntryDraft> $drafts oldest first
     * @return iterable<list<mixed>>
     */
    public function buildRows(array $drafts): iterable
    {
        foreach ($drafts as $draft) {
            yield $this->buildRow($draft, $this->assignId($draft));
        }
    }

    private function assignId(EntryDraft $draft): int
    {
        $entryId = ++$this->lastId;
        $this->idsByFeedOrdinal[$draft->feedId][$draft->ordinal] = $entryId;
        $this->feedIdByEntry[$entryId] = $draft->feedId;
        $this->secondsAgoByEntry[$entryId] = $draft->secondsAgo;
        if (!$draft->isReply()) {
            $this->rootIdsByFeed[$draft->feedId][] = $entryId;
        }

        return $entryId;
    }

    /** @return list<mixed> */
    private function buildRow(EntryDraft $draft, int $entryId): array
    {
        $random = $this->context->random;
        $feed = $this->context->feedsById[$draft->feedId];
        $guid = (new EntryLink($feed, $draft->ordinal))->url() . '#guid';
        $isShort = !$feed->isOnNetwork() && $entryId % self::SHORT_EVERY === 0;
        $url = $isShort ? \sprintf('https://www.youtube.com/shorts/%011d', $entryId) : $draft->link?->url();
        $imageUrl = !$draft->isReply() && $random->isChance(0.55)
            ? \sprintf('https://img.example/%d/%d.jpg', $feed->id, $draft->ordinal)
            : null;
        $createdAt = $this->context->formatSecondsAgo($draft->secondsAgo);
        $publishedAt = $draft->publishedLagSeconds === null
            ? null
            : $this->context->formatSecondsAgo($draft->secondsAgo + $draft->publishedLagSeconds);

        return [
            $entryId,
            $guid,
            hash('sha256', $guid),
            $url,
            self::buildHash($url),
            $draft->isReply() ? 'Re: a reply in the thread' : $random->pickFrom(self::TOPICS) . ' ' . $draft->ordinal,
            $draft->isReply() || $feed->isTimeline() ? 1 : 0,
            $random->isChance(0.7) ? $random->pickFrom(self::AUTHORS) : null,
            $random->pickFrom(self::PARAGRAPHS),
            $this->buildContent($draft),
            $publishedAt,
            $createdAt,
            $publishedAt ?? $createdAt,
            $feed->id,
            $imageUrl,
            self::buildHash($imageUrl),
            $draft->canonicalItemId,
            self::buildArticleHash($draft->articleKey),
            $draft->parentOrdinal === null ? null : $this->idsByFeedOrdinal[$feed->id][$draft->parentOrdinal],
            $random->isChance(0.08) ? $random->pickFrom(['en', 'de']) : null,
            $feed->isOnNetwork() ? $random->pickInt(0, 30) : null,
            $isShort ? EntryTrait::YouTubeShort->bit() : 0,
        ];
    }

    private function buildContent(EntryDraft $draft): string
    {
        $random = $this->context->random;
        $paragraphs = [];
        for ($index = $draft->isReply() ? 1 : $random->pickInt(8, 28); $index > 0; --$index) {
            $paragraphs[] = $random->pickFrom(self::PARAGRAPHS);
        }

        return '<p>' . implode('</p><p>', $paragraphs) . '</p>';
    }

    private static function buildHash(?string $url): ?string
    {
        return $url === null ? null : hash('sha256', $url);
    }

    private static function buildArticleHash(?int $articleKey): ?string
    {
        return $articleKey === null
            ? null
            : hash('sha256', \sprintf('https://outlet%d.example/article/%d', $articleKey % 60, $articleKey));
    }
}
