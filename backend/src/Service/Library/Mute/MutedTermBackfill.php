<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Entity\MutedTerm;
use App\Repository\MutedEntryRepository;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\Model\MutedTermBackfillReportModel;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Service\Library\Mute\Model\MutedTermSliceModel;
use App\Service\Library\Mute\Model\MutedTermSliceResultModel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Matches a term that is new or gained a feed against the entries stored by then, in slices the worker resumes. */
final readonly class MutedTermBackfill
{
    public const int ID_SPAN = 2000;

    public const int BATCH_SIZE = 500;

    /** Above this many feeds a term walks id spans: MySQL would sort all their posts again for each batch. */
    public const int WHOLE_RANGE_MAX_FEEDS = 20;

    public const int SAVE_SECONDS = 10;

    public function __construct(
        private MutedTermRepository $mutedTerms,
        private MutedEntryRepository $mutedEntries,
        private MutedTermCandidateRepository $candidates,
        private MutedEntryMatcher $matcher,
        private MutedTermLock $termLock,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Walks each backfilling term, oldest first. The deadline is checked after a slice, so a deadline already past
     * still runs one slice.
     */
    public function sweep(\DateTimeImmutable $deadline): MutedTermBackfillReportModel
    {
        $termIds = $this->mutedTerms->findBackfillingTermIds();
        if ([] === $termIds) {
            return new MutedTermBackfillReportModel(0, 0, 0, true);
        }
        $this->entityManager->clear();
        $termsSwept = 0;
        $total = MutedTermSliceResultModel::none();
        foreach ($termIds as $termId) {
            $walked = $this->walkTerm($termId, $deadline);
            $total = $total->plus($walked);
            $termsSwept += min(1, $walked->slices);
            if ($this->clock->now() >= $deadline) {
                break;
            }
        }

        return new MutedTermBackfillReportModel(
            $termsSwept,
            $total->candidatesScanned,
            $total->entriesMuted,
            !$this->mutedTerms->hasBackfilling(),
        );
    }

    /**
     * For the request that saved a term on chosen feeds: it walks until the time limit, and the sweep finishes the
     * rest. A term on all feeds waits for the sweep.
     */
    public function matchChosenFeedsNow(MutedTerm $term): void
    {
        if ($term->isForAllFeeds()) {
            return;
        }
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', self::SAVE_SECONDS));
        $this->walkTerm($term->requireId(), $deadline);
    }

    /**
     * Matches every term of the user against the entries of the given feeds, which the user has just subscribed to,
     * walking each feed's own entries in batches. It reads no entity, so the caller's unit of work stays as it was.
     * Rows left from an earlier subscription go first: a term may no longer cover these feeds.
     *
     * @param list<int> $feedIds
     *
     * @return int the rows written
     */
    public function matchFeedsForUser(int $userId, array $feedIds): int
    {
        $terms = $this->mutedTerms->findModelsForUsers([$userId]);
        if ([] === $terms) {
            return 0;
        }
        $this->mutedEntries->deleteForUserInFeeds($userId, $feedIds);

        return array_sum(array_map(fn (int $feedId): int => $this->matchFeed($terms, $feedId), $feedIds));
    }

    /** @param list<MutedTermModel> $terms one user's, lowest id first */
    private function matchFeed(array $terms, int $feedId): int
    {
        $covering = array_values(array_filter(
            $terms,
            static fn (MutedTermModel $term): bool => $term->isForFeed($feedId),
        ));
        if ([] === $covering) {
            return 0;
        }
        $muted = 0;
        $afterEntryId = 0;
        do {
            $entries = $this->candidates->findFeedEntriesAfter($feedId, $afterEntryId, self::BATCH_SIZE);
            if ([] === $entries) {
                break;
            }
            $muted += $this->matcher->matchTerms($covering, $entries);
            $afterEntryId = $entries[array_key_last($entries)]->entryId;
        } while (self::BATCH_SIZE === \count($entries));

        return $muted;
    }

    /** Matches the lowest candidates of the next id range; fewer than a batch means none is left in it. */
    private function walkNextBatch(MutedTerm $term, MutedTermModel $model): MutedTermSliceResultModel
    {
        $upTo = self::resolveRangeEnd($term, $model);
        $entries = $this->candidates->findCandidates(
            MutedTermSliceModel::forTerm($model, $term->getMatchedUpToEntryId(), $upTo),
            self::BATCH_SIZE,
        );
        $muted = $this->matcher->matchTerms([$model], $entries);
        $term->advanceMatchedUpTo(
            \count($entries) < self::BATCH_SIZE ? $upTo : $entries[array_key_last($entries)]->entryId,
        );

        return new MutedTermSliceResultModel(1, \count($entries), $muted);
    }

    private static function resolveRangeEnd(MutedTerm $term, MutedTermModel $model): int
    {
        $ceiling = $term->getBackfillCeilingEntryId();
        $isOnFewFeeds = null !== $model->feedIds && \count($model->feedIds) <= self::WHOLE_RANGE_MAX_FEEDS;

        return $isOnFewFeeds ? $ceiling : min($term->getMatchedUpToEntryId() + self::ID_SPAN, $ceiling);
    }

    private function walkTerm(int $termId, \DateTimeImmutable $deadline): MutedTermSliceResultModel
    {
        $walked = MutedTermSliceResultModel::none();
        do {
            $slice = $this->walkNextSlice($termId);
            if (null === $slice) {
                break;
            }
            $walked = $walked->plus($slice);
        } while ($this->clock->now() < $deadline);

        return $walked;
    }

    /** @return MutedTermSliceResultModel|null null when the term is gone, has caught up or is left to somebody else */
    private function walkNextSlice(int $termId): ?MutedTermSliceResultModel
    {
        return $this->termLock->runSlice(
            $termId,
            fn (): ?MutedTermSliceResultModel => $this->walkLockedSlice($termId),
        );
    }

    private function walkLockedSlice(int $termId): ?MutedTermSliceResultModel
    {
        $term = $this->mutedTerms->findStored($termId);
        if (!$term instanceof MutedTerm || !$term->isBackfilling()) {
            return null;
        }
        $model = MutedTermModel::fromTerm($term, $this->findFeedIds($term));
        $result = $this->walkNextBatch($term, $model);
        $this->entityManager->flush();

        return $result;
    }

    /** @return list<int>|null */
    private function findFeedIds(MutedTerm $term): ?array
    {
        if ($term->isForAllFeeds()) {
            return null;
        }
        $termId = $term->requireId();

        return $this->mutedTerms->findChosenFeedIds([$termId])[$termId];
    }
}
