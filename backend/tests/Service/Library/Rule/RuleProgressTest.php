<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Rule;

use App\Entity\Entry;
use App\Entity\Rule;
use App\Enum\RuleConditionKind;
use App\Repository\RuleCandidateRepository;
use App\Service\Library\Rule\RuleProgress;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;

final class RuleProgressTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    private const string COUNT_QUERY = 'SUM(CASE';

    private RuleProgress $progress;

    protected function setUp(): void
    {
        parent::setUp();

        $this->progress = new RuleProgress(new RuleCandidateRepository($this->entityManager));
    }

    public function testARuleThatIsNotMatchingHasNoShare(): void
    {
        self::assertNull($this->progress->findShare($this->persistMuteRule('fresh')));
    }

    public function testAnOpenCeilingIsNoProgressYet(): void
    {
        $this->persistEntries(1);
        $rule = $this->persistMuteRule('open');
        $rule->startBackfill();
        $recorder = $this->queryRecorder();

        self::assertSame(0.0, $this->progress->findShare($rule));
        self::assertSame([], $recorder->queriesMatching(self::COUNT_QUERY));
    }

    public function testTheShareIsTheEntriesPassedOutOfThoseUpToTheCeiling(): void
    {
        [$first, , , $fourth] = $this->persistEntries(5);
        $rule = $this->persistMatchingRule('quarter', $first->requireId(), $fourth->requireId());

        self::assertSame(0.25, $this->progress->findShare($rule));
    }

    public function testACeilingWithNoEntryLeftBelowItIsNoProgress(): void
    {
        self::assertSame(0.0, $this->progress->findShare($this->persistMatchingRule('emptied', 0, 10)));
    }

    public function testSharesAreKeyedByRuleIdAndLeaveOutMatchedRules(): void
    {
        [$first, $second] = $this->persistEntries(2);
        $matching = $this->persistMatchingRule('matching', $first->requireId(), $second->requireId());
        $matched = $this->persistMatchingRule('matched', $second->requireId(), $second->requireId());

        self::assertSame([$matching->requireId() => 0.5], $this->progress->findShares([$matching, $matched]));
    }

    public function testSharesAskNothingWhileNoRuleIsMatching(): void
    {
        $matched = $this->persistMatchingRule('matched', 5, 5);
        $recorder = $this->queryRecorder();

        self::assertSame([], $this->progress->findShares([$matched]));
        self::assertSame([], $recorder->queriesMatching(''));
    }

    public function testSharesCountOnceForEachMatchingRule(): void
    {
        [$first, $second] = $this->persistEntries(2);
        $rules = [$this->persistMatchingRule('matched', $second->requireId(), $second->requireId())];
        foreach (['one', 'two', 'three'] as $term) {
            $rules[] = $this->persistMatchingRule($term, $first->requireId(), $second->requireId());
        }
        $recorder = $this->queryRecorder();

        self::assertCount(3, $this->progress->findShares($rules));
        self::assertCount(3, $recorder->queriesMatching(''));
    }

    /** @return list<Entry> */
    private function persistEntries(int $count): array
    {
        $feed = $this->persistFeed('https://example.com/progress.xml');

        return array_map(
            fn (int $position): Entry => $this->persistEntry($feed, 'post ' . $position),
            range(1, $count),
        );
    }

    private function persistMuteRule(string $term): Rule
    {
        return $this->persistRule($this->user($term . '@example.com'), RuleConditionKind::Words, $term);
    }

    private function persistMatchingRule(string $term, int $matchedUpTo, int $ceiling): Rule
    {
        $rule = $this->persistMuteRule($term);
        $rule->startBackfill();
        $rule->fixBackfillCeiling($ceiling);
        $rule->advanceMatchedUpTo($matchedUpTo);
        $this->entityManager->flush();

        return $rule;
    }

    private function queryRecorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }
}
