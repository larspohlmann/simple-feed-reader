<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * Drafts every feed's entries for one seeding pass, and the canonical items the networked ones share. Copies across
 * feeds come from pools of earlier drafts: a post seen in two timelines, a link two sites both carry.
 */
final class EntryDrafts
{
    private const int DAY = 86_400;

    private const int ENTRY_RETENTION_DAYS = 90;

    private const int SOCIAL_RETENTION_DAYS = 7;

    /** A feed keeps its newest 20 however old, so a small feed reaches back further than the window. */
    private const int KEPT_BEYOND_WINDOW = 20;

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
            $rootDrafts[] = $this->buildDraft($feed, $ordinal, $this->pickRootAge($feed, $roots), null);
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

    private function pickRootAge(SeededFeed $feed, int $roots): int
    {
        $random = $this->context->random;
        $windowDays = match (true) {
            $feed->isOnNetwork() => self::SOCIAL_RETENTION_DAYS,
            $roots <= self::KEPT_BEYOND_WINDOW => 365,
            default => self::ENTRY_RETENTION_DAYS,
        };
        if ($random->isChance(0.025)) {
            return $random->pickInt($windowDays * self::DAY, (int) ($windowDays * 1.15 * self::DAY));
        }

        return $random->pickInt(0, $windowDays * self::DAY);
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
            $random->isChance(0.015) ? null : $random->pickInt(0, 6 * 3_600),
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
