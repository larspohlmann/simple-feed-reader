<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * Drafts every feed's entries for one seeding pass, and the canonical items the networked ones share. Copies across
 * feeds come from pools of earlier drafts: a post seen in two timelines, a link two sites both carry.
 */
final class EntryDrafts
{
    private const int HOUR = 3_600;

    private const int DAY = 86_400;

    /** A root's fetch age in days: [weight, from, until], after the dev database's article roots on 2026-12-06. */
    private const array ARTICLE_AGE_DAYS = [
        [1_952, 0, 1], [3_503, 1, 2], [4_476, 2, 3], [9_844, 3, 5], [14_599, 5, 7], [8_331, 7, 10],
        [16_749, 10, 14], [21_218, 14, 21], [15_287, 21, 30], [21_281, 30, 45], [14_209, 45, 60],
        [20_621, 60, 90], [362, 90, 120],
    ];

    /** The same for posts on a network, which the social retention drops after a week. */
    private const array POST_AGE_DAYS = [[1_367, 0, 1], [4_443, 1, 2], [3_504, 2, 3], [3_753, 3, 5], [2_123, 5, 7]];

    /** Seconds from publishing to fetching an article: [weight, fewest, most]; a first fetch backfills years. */
    private const array ARTICLE_PUBLISHED_LAG = [
        [116_250, 0, 6 * self::HOUR], [7_792, 6 * self::HOUR, self::DAY], [2_833, self::DAY, 7 * self::DAY],
        [2_063, 7 * self::DAY, 30 * self::DAY], [3_930, 30 * self::DAY, 180 * self::DAY],
        [2_635, 180 * self::DAY, 365 * self::DAY], [4_520, 365 * self::DAY, 1_000 * self::DAY],
        [9_143, 1_000 * self::DAY, 3_000 * self::DAY],
    ];

    /** @var list<EntryDraft> */
    private array $drafts = [];

    /** @var list<list<mixed>> */
    public private(set) array $canonicalItemRows = [];

    /** @var array<string, list<array{itemId: int, link: EntryLink}>> network => its canonical items so far */
    private array $itemPools = [];

    /** @var list<EntryLink> */
    private array $linkPool = [];

    /** @var list<int> */
    private array $articlePool = [];

    private int $lastArticleKey = 0;

    public function __construct(private readonly SeedContext $context)
    {
    }

    public function addFeed(SeededFeed $feed, int $roots, int $replies): void
    {
        $rootDrafts = [];
        for ($ordinal = 1; $ordinal <= $roots; ++$ordinal) {
            $rootDrafts[] = $this->buildDraft($feed, $ordinal, $this->pickRootAge($feed), null);
        }

        $ordinal = $roots;
        foreach ($this->context->random->pickSome($rootDrafts, $replies) as $parent) {
            $age = max(0, $parent->secondsAgo - $this->context->random->pickInt(60, 6 * 3_600));
            $this->drafts[] = $this->buildDraft($feed, ++$ordinal, $age, $parent->ordinal);
        }
        array_push($this->drafts, ...$rootDrafts);
    }

    /** @return list<EntryDraft> */
    public function sortByAge(): array
    {
        $drafts = $this->drafts;
        usort($drafts, EntryDraft::compareByAge(...));

        return $drafts;
    }

    private function pickRootAge(SeededFeed $feed): int
    {
        [$fromDay, $untilDay] = $this->context->random->pickRange(
            $feed->isOnNetwork() ? self::POST_AGE_DAYS : self::ARTICLE_AGE_DAYS,
        );

        return $this->context->random->pickInt($fromDay * self::DAY, $untilDay * self::DAY - 1);
    }

    private function pickPublishedLag(SeededFeed $feed, ?int $parentOrdinal): ?int
    {
        $random = $this->context->random;
        if ($random->isChance(0.015)) {
            return null;
        }

        return $feed->isOnNetwork() || $parentOrdinal !== null
            ? $random->pickInt(0, 6 * self::HOUR)
            : $random->pickInRanges(self::ARTICLE_PUBLISHED_LAG);
    }

    private function buildDraft(SeededFeed $feed, int $ordinal, int $secondsAgo, ?int $parentOrdinal): EntryDraft
    {
        $random = $this->context->random;
        $ownLink = new EntryLink($feed, $ordinal);
        [$canonicalItemId, $link] = $feed->isOnNetwork()
            ? $this->pickCanonicalItem($ownLink, $secondsAgo)
            : [null, $this->pickPlainLink($ownLink)];

        return new EntryDraft(
            $secondsAgo,
            $feed->id,
            $ordinal,
            $parentOrdinal,
            $canonicalItemId,
            $feed->network === 'lemmy' ? null : $link,
            $random->isChance(0.2) ? $this->pickArticleKey() : null,
            $this->pickPublishedLag($feed, $parentOrdinal),
        );
    }

    /** @return array{0: int|null, 1: EntryLink} */
    private function pickCanonicalItem(EntryLink $ownLink, int $secondsAgo): array
    {
        $random = $this->context->random;
        $network = (string) $ownLink->feed->network;
        if ($network !== 'lemmy' && $random->isChance(0.15)) {
            return [null, $ownLink];
        }

        $pool = $this->itemPools[$network] ?? [];
        if ($pool !== [] && $random->isChance(0.18)) {
            $shared = $random->pickFrom($pool);
            if ($shared['link']->feed->id !== $ownLink->feed->id) {
                return [$shared['itemId'], $shared['link']];
            }
        }

        $itemId = \count($this->canonicalItemRows) + 1;
        $this->canonicalItemRows[] = [
            $itemId,
            $network,
            $ownLink->url(),
            hash('sha256', $ownLink->url()),
            $this->context->formatSecondsAgo($secondsAgo),
            $random->pickInt(0, 40),
            $network === 'lemmy' ? $random->pickInt(-5, 300) : null,
            $network === 'lemmy' ? null : $random->pickInt(0, 500),
        ];
        $this->itemPools[$network][] = ['itemId' => $itemId, 'link' => $ownLink];

        return [$itemId, $ownLink];
    }

    private function pickPlainLink(EntryLink $ownLink): EntryLink
    {
        $random = $this->context->random;
        if ($this->linkPool !== [] && $random->isChance(0.03)) {
            $shared = $random->pickFrom($this->linkPool);
            if ($shared->feed->id !== $ownLink->feed->id) {
                return $shared;
            }
        }
        $this->linkPool[] = $ownLink;

        return $ownLink;
    }

    private function pickArticleKey(): int
    {
        if ($this->articlePool !== [] && $this->context->random->isChance(0.12)) {
            return $this->context->random->pickFrom($this->articlePool);
        }
        $this->articlePool[] = ++$this->lastArticleKey;

        return $this->lastArticleKey;
    }
}
