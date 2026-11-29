<?php

declare(strict_types=1);

namespace App\Service\Library\Mute;

use App\Entity\MutedTerm;
use App\Repository\MutedTermCandidateRepository;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\Model\MutedTermBackfillReportModel;
use App\Service\Library\Mute\Model\MutedTermModel;
use App\Service\Library\Mute\Model\MutedTermSliceModel;
use App\Service\Library\Mute\Model\MutedTermSliceResultModel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Matches a new term against the entries that existed when it was added, in id slices the worker resumes. */
final readonly class MutedTermBackfill
{
    public const int ID_SPAN = 2000;

    public const int FEED_BATCH_SIZE = 500;

    public function __construct(
        private MutedTermRepository $mutedTerms,
        private MutedTermCandidateRepository $candidates,
        private MutedEntryMatcher $matcher,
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
        $termsSwept = 0;
        $total = MutedTermSliceResultModel::none();
        foreach ($this->findBackfillingTermIds() as $termId) {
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
            [] === $this->mutedTerms->findBackfilling(),
        );
    }

    /**
     * Matches every term of the user against the entries of the given feeds, which the user has just subscribed to,
     * walking each feed's own entries in batches. It reads no entity, so the caller's unit of work stays as it was.
     *
     * @param list<int> $feedIds
     *
     * @return int the rows written
     */
    public function matchFeedsForUser(int $userId, array $feedIds): int
    {
        $terms = array_map(MutedTermModel::fromTerm(...), $this->mutedTerms->findForUser($userId));
        if ([] === $terms) {
            return 0;
        }

        return array_sum(array_map(fn (int $feedId): int => $this->matchFeed($terms, $feedId), $feedIds));
    }

    /** @param list<MutedTermModel> $terms one user's, lowest id first */
    private function matchFeed(array $terms, int $feedId): int
    {
        $muted = 0;
        $afterEntryId = 0;
        do {
            $entries = $this->candidates->findFeedEntriesAfter($feedId, $afterEntryId, self::FEED_BATCH_SIZE);
            if ([] === $entries) {
                break;
            }
            $muted += $this->matcher->matchTerms($terms, $entries);
            $afterEntryId = $entries[array_key_last($entries)]->entryId;
        } while (self::FEED_BATCH_SIZE === \count($entries));

        return $muted;
    }

    private function matchSlice(MutedTermModel $term, int $afterEntryId, int $upToEntryId): MutedTermSliceResultModel
    {
        $entries = $this->candidates->findCandidates(
            MutedTermSliceModel::forTerm($term, $afterEntryId, $upToEntryId),
        );

        return new MutedTermSliceResultModel(1, \count($entries), $this->matcher->matchTerm($term, $entries));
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

    /** @return MutedTermSliceResultModel|null null when the term is gone or has caught up */
    private function walkNextSlice(int $termId): ?MutedTermSliceResultModel
    {
        $term = $this->mutedTerms->find($termId);
        if (!$term instanceof MutedTerm || !$term->isBackfilling()) {
            return null;
        }
        $upTo = min($term->getMatchedUpToEntryId() + self::ID_SPAN, $term->getBackfillCeilingEntryId());
        $result = $this->matchSlice(MutedTermModel::fromTerm($term), $term->getMatchedUpToEntryId(), $upTo);
        $term->advanceMatchedUpTo($upTo);
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $result;
    }

    /** @return list<int> */
    private function findBackfillingTermIds(): array
    {
        return array_map(static fn (MutedTerm $term): int => $term->requireId(), $this->mutedTerms->findBackfilling());
    }
}
