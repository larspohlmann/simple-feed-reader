<?php

declare(strict_types=1);

namespace App\Service\Curation\Trending\Pass;

use App\Enum\FeedLanguage;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\EntryAnalysisModel;
use App\Service\Curation\Trending\Model\StoryMemberModel;
use App\Service\Curation\Trending\Model\TrendingStoryModel;
use App\Service\Curation\Trending\Model\WindowEntryModel;
use App\Service\Curation\Trending\Model\WindowRowModel;

/** One rebuild of one window: who published each entry, which URLs it carries, its times and the headline index. */
final class TrendingRun
{
    /** @var array<int, int> */
    private array $feedOfEntry = [];

    /** @var array<int, StoryMemberModel> */
    private array $members = [];

    /** @var array<string, array<array-key, list<int>>> per key kind, the entries carrying each key */
    private array $entriesByKey = ['url' => [], 'item' => [], 'crossPost' => []];

    /** @var array<string, string> one string per site, however many entries share it */
    private array $sites = [];

    public readonly EntryTimeline $timeline;

    public function __construct(
        public readonly TrendingWindow $window,
        public readonly \DateTimeImmutable $since,
        public readonly HeadlineWindow $headlines,
        public readonly ?FeedLanguage $readerLanguage = null,
    ) {
        $this->timeline = new EntryTimeline($window->maxLinkGapSeconds());
    }

    /** A window row arrives when it was created or analysed, whichever is later. */
    public function addRow(WindowRowModel $row, EntryAnalysisModel $analysis): void
    {
        $this->index($row->entry, $row->entry->links->urlHashes(), $analysis);
        $this->timeline->add(
            $row->entry->id,
            $row->entry->effectiveDate,
            max($row->createdAt, $analysis->analysedAt),
        );
    }

    /** @param list<string> $urlHashes the entry's own and its shared article's, distinct */
    public function add(WindowEntryModel $entry, array $urlHashes, EntryAnalysisModel $analysis): void
    {
        $this->index($entry, $urlHashes, $analysis);
        $this->timeline->add($entry->id, $entry->effectiveDate, $analysis->analysedAt);
    }

    /** @return list<int> */
    public function entryIds(): array
    {
        return array_keys($this->feedOfEntry);
    }

    public function entryCount(): int
    {
        return \count($this->feedOfEntry);
    }

    /** @param non-empty-list<int> $entryIds */
    public function buildStory(array $entryIds): TrendingStoryModel
    {
        $members = array_map($this->readMember(...), $entryIds);
        $times = array_map($this->timeline->readEffectiveTime(...), $entryIds);

        return new TrendingStoryModel($members, self::toInstant(min($times)), self::toInstant(max($times)));
    }

    public function readMember(int $entryId): StoryMemberModel
    {
        return $this->members[$entryId];
    }

    public function sameFeed(int $oneEntryId, int $otherEntryId): bool
    {
        return $this->feedOfEntry[$oneEntryId] === $this->feedOfEntry[$otherEntryId];
    }

    public function mayLink(int $oneEntryId, int $otherEntryId): bool
    {
        return !$this->sameFeed($oneEntryId, $otherEntryId) && $this->timeline->withinGap($oneEntryId, $otherEntryId);
    }

    /** @return list<list<int>> the entries of every URL, item and cross-post group that more than one entry carries */
    public function collectEntriesSharingAKey(): array
    {
        return array_values(array_filter(
            array_merge(...array_map(array_values(...), array_values($this->entriesByKey))),
            static fn (array $entryIds): bool => \count($entryIds) > 1,
        ));
    }

    /** @param list<string> $urlHashes */
    private function index(WindowEntryModel $entry, array $urlHashes, EntryAnalysisModel $analysis): void
    {
        $this->feedOfEntry[$entry->id] = $entry->feedId;
        foreach ($urlHashes as $urlHash) {
            $this->indexEntry('url', $urlHash, $entry->id);
        }
        $this->indexEntry('item', $entry->canonicalItemId, $entry->id);
        $this->indexEntry('crossPost', $entry->crossPostHash, $entry->id);
        $articleSite = $entry->links->articleSite();
        $this->members[$entry->id] = new StoryMemberModel(
            $entry->id,
            $entry->feedId,
            $articleSite === null ? null : ($this->sites[$articleSite] ??= $articleSite),
            $entry->links->card?->sharedLinkId,
            $entry->language,
            $entry->links->articleUrl !== null,
            $entry->links->urlHash,
        );
        $this->headlines->add($entry, $analysis);
    }

    private static function toInstant(int $unixSeconds): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $unixSeconds);
    }

    private function indexEntry(string $kind, int|string|null $key, int $entryId): void
    {
        if ($key !== null) {
            $this->entriesByKey[$kind][$key][] = $entryId;
        }
    }
}
