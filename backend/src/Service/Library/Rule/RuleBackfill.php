<?php

declare(strict_types=1);

namespace App\Service\Library\Rule;

use App\Entity\Rule;
use App\Repository\RuleCandidateRepository;
use App\Repository\RuleRepository;
use App\Service\Library\Rule\Model\RuleBackfillReportModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Service\Library\Rule\Model\RuleSliceModel;
use App\Service\Library\Rule\Model\RuleSliceResultModel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Matches a new or changed rule against the entries stored by then, in slices the worker resumes. */
final readonly class RuleBackfill
{
    public const int ENTRY_SPAN = 2000;

    public const int BATCH_SIZE = 500;

    /** Above this many feeds a rule walks entry spans: MySQL would sort all their posts again for each batch. */
    public const int WHOLE_RANGE_MAX_FEEDS = 20;

    public const int SAVE_SECONDS = 10;

    public function __construct(
        private RuleRepository $rules,
        private RuleCandidateRepository $candidates,
        private RuleMatcher $matcher,
        private RuleActions $actions,
        private RuleLock $ruleLock,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Walks each backfilling rule, oldest first. The deadline is checked after a slice, so a deadline already past
     * still runs one slice.
     */
    public function sweep(\DateTimeImmutable $deadline): RuleBackfillReportModel
    {
        $ruleIds = $this->rules->findBackfillingRuleIds();
        if ([] === $ruleIds) {
            return new RuleBackfillReportModel(0, 0, 0, true);
        }
        $this->entityManager->clear();
        $rulesSwept = 0;
        $total = RuleSliceResultModel::none();
        foreach ($ruleIds as $ruleId) {
            $walked = $this->walkRule($ruleId, $deadline);
            $total = $total->plus($walked);
            $rulesSwept += min(1, $walked->slices);
            if ($this->clock->now() >= $deadline) {
                break;
            }
        }

        return new RuleBackfillReportModel(
            $rulesSwept,
            $total->candidatesScanned,
            $total->resultsStored,
            !$this->rules->hasBackfilling(),
        );
    }

    /**
     * For the request that saved a rule on chosen feeds: it walks until the time limit, and the sweep finishes the
     * rest. A rule on all feeds waits for the sweep.
     */
    public function matchChosenFeedsNow(Rule $rule): void
    {
        if ($rule->isForAllFeeds()) {
            return;
        }
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', self::SAVE_SECONDS));
        $this->walkRule($rule->requireId(), $deadline);
    }

    /**
     * Matches every rule of the user against the entries of the given feeds, which the user has just subscribed to,
     * walking each feed's own entries in batches. It reads no entity, so the caller's unit of work stays as it was.
     * Results left from an earlier subscription go first: a rule may no longer cover these feeds.
     *
     * @param list<int> $feedIds
     *
     * @return int the results stored
     */
    public function matchFeedsForUser(int $userId, array $feedIds): int
    {
        $rules = $this->rules->findModelsForUsers([$userId]);
        if ([] === $rules) {
            return 0;
        }
        $this->actions->forgetFeeds($userId, $feedIds);

        return array_sum(array_map(fn (int $feedId): int => $this->matchFeed($rules, $feedId), $feedIds));
    }

    /** @param list<RuleModel> $rules one user's, lowest id first */
    private function matchFeed(array $rules, int $feedId): int
    {
        $covering = array_values(array_filter(
            $rules,
            static fn (RuleModel $rule): bool => $rule->isForFeed($feedId),
        ));
        if ([] === $covering) {
            return 0;
        }
        $stored = 0;
        $afterEntryId = 0;
        do {
            $entries = $this->candidates->findFeedEntriesAfter($feedId, $afterEntryId, self::BATCH_SIZE);
            if ([] === $entries) {
                break;
            }
            $stored += $this->matcher->matchRules($covering, $entries);
            $afterEntryId = $entries[array_key_last($entries)]->entryId;
        } while (self::BATCH_SIZE === \count($entries));

        return $stored;
    }

    /** Matches the lowest candidates of the next range; fewer than a batch means none is left in it. */
    private function walkNextBatch(Rule $rule, RuleModel $model): RuleSliceResultModel
    {
        $upTo = $this->resolveRangeEnd($rule, $model);
        $entries = $this->candidates->findCandidates(
            RuleSliceModel::forRule($model, $rule->getMatchedUpToEntryId(), $upTo),
            self::BATCH_SIZE,
        );
        $stored = $this->matcher->matchRules([$model], $entries);
        $rule->advanceMatchedUpTo(
            \count($entries) < self::BATCH_SIZE ? $upTo : $entries[array_key_last($entries)]->entryId,
        );

        return new RuleSliceResultModel(1, \count($entries), $stored);
    }

    private function resolveRangeEnd(Rule $rule, RuleModel $model): int
    {
        $ceiling = $rule->getBackfillCeilingEntryId();
        if (null !== $model->feedIds && \count($model->feedIds) <= self::WHOLE_RANGE_MAX_FEEDS) {
            return $ceiling;
        }
        $spanEnd = $this->candidates->findSpanEndEntryId($rule->getMatchedUpToEntryId(), self::ENTRY_SPAN);

        return min($spanEnd ?? $ceiling, $ceiling);
    }

    private function walkRule(int $ruleId, \DateTimeImmutable $deadline): RuleSliceResultModel
    {
        $walked = RuleSliceResultModel::none();
        do {
            $slice = $this->walkNextSlice($ruleId);
            if (null === $slice) {
                break;
            }
            $walked = $walked->plus($slice);
        } while ($this->clock->now() < $deadline);

        return $walked;
    }

    /** @return RuleSliceResultModel|null null when the rule is gone, has caught up or is left to somebody else */
    private function walkNextSlice(int $ruleId): ?RuleSliceResultModel
    {
        return $this->ruleLock->runSlice(
            $ruleId,
            fn (): ?RuleSliceResultModel => $this->walkLockedSlice($ruleId),
        );
    }

    private function walkLockedSlice(int $ruleId): ?RuleSliceResultModel
    {
        $rule = $this->rules->findStored($ruleId);
        if (!$rule instanceof Rule) {
            return null;
        }
        $this->fixOpenCeiling($rule);
        if (!$rule->isBackfilling()) {
            return null;
        }
        $model = RuleModel::fromRule($rule, $this->findFeedIds($rule));
        $result = $this->walkNextBatch($rule, $model);
        $this->entityManager->flush();

        return $result;
    }

    /**
     * The rule is committed by now, so a post stored after this read is matched as it arrives. Stored on its own: a
     * slice that breaks off goes on below the same ceiling.
     */
    private function fixOpenCeiling(Rule $rule): void
    {
        if (!$rule->hasOpenBackfillCeiling()) {
            return;
        }
        $rule->fixBackfillCeiling($this->candidates->findNewestEntryId());
        $this->entityManager->flush();
    }

    /** @return list<int>|null */
    private function findFeedIds(Rule $rule): ?array
    {
        if ($rule->isForAllFeeds()) {
            return null;
        }
        $ruleId = $rule->requireId();

        return $this->rules->findChosenFeedIds([$ruleId])[$ruleId];
    }
}
