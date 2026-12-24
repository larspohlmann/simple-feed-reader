<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\User;
use App\Enum\RuleConditionKind;
use App\Repository\LabelRepository;
use App\Service\Library\Label\Model\LabelTalliesModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\PersistsEntryCopies;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use PHPUnit\Framework\Attributes\DataProvider;

final class LabelRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use PersistsEntryCopies;
    use SeedsUsers;

    private User $user;
    private Feed $feed;
    private Label $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->user('label-repository@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->subscribe($this->user, $this->feed);
        $this->work = $this->labelNamed($this->user, 'Work');
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testAnArticleInTwoFeedsCountsOnce(\Closure $persistCopies): void
    {
        foreach ($persistCopies($this) as $copy) {
            $this->attachLabel($this->work, $copy);
        }

        $this->assertCounts(['Work' => 1], 1);
    }

    /** @return iterable<string, array{\Closure(self): array{Entry, Entry}}> */
    public static function waysToBeACopy(): iterable
    {
        yield 'one item' => [static fn (self $test): array => $test->persistItemCopies($test->user)];
        yield 'one address' => [static fn (self $test): array => $test->persistAddressCopies($test->user)];
        yield 'one cross-post' => [static fn (self $test): array => $test->persistCrossPosts($test->user)];
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testCopiesWithDifferentLabelsCountOnceForEachAndOnceInTheTotal(\Closure $persistCopies): void
    {
        [$entry, $copy] = $persistCopies($this);
        $this->attachLabel($this->work, $entry);
        $this->attachLabel($this->labelNamed($this->user, 'Later'), $copy);

        $this->assertCounts(['Work' => 1, 'Later' => 1], 1);
    }

    public function testAMutedPostCountsOnlyWhenLabelledByHand(): void
    {
        $muteRule = $this->persistRule($this->user, RuleConditionKind::Words, 'tablet');
        $byRule = $this->persistEntry($this->feed, 'A tablet');
        $byHand = $this->persistEntry($this->feed, 'Another tablet');
        $this->muteEntry($this->user, $byRule, $muteRule);
        $this->muteEntry($this->user, $byHand, $muteRule);
        $this->attachLabelByRule($this->work, $byRule, $this->persistLabelingRule($this->work));

        $this->assertCounts(['Work' => 0], 0);

        $this->attachLabel($this->work, $byHand);

        $this->assertCounts(['Work' => 1], 1);
    }

    public function testAMutedCopyDoesNotHideTheOtherOne(): void
    {
        [$muted, $shown] = $this->persistItemCopies($this->user);
        $this->muteEntry($this->user, $muted, $this->persistRule($this->user, RuleConditionKind::Words, 'copy'));
        $rule = $this->persistLabelingRule($this->work);
        $this->attachLabelByRule($this->work, $muted, $rule);
        $this->attachLabelByRule($this->work, $shown, $rule);

        $this->assertCounts(['Work' => 1], 1);
    }

    public function testAThreadsFollowUpDoesNotCount(): void
    {
        $followUp = $this->persistEntry($this->feed, 'Follow-up');
        $followUp->setParent($this->persistEntry($this->feed, 'Root'));
        $this->attachLabel($this->work, $followUp);

        $this->assertCounts(['Work' => 0], 0);
    }

    public function testEachLabelSaysHowManyRulesSetIt(): void
    {
        $this->labelNamed($this->user, 'Later');
        $this->persistLabelingRule($this->work, 'tablet');
        $this->persistLabelingRule($this->work, 'phone');
        $this->persistRule($this->user, RuleConditionKind::Words, 'muted');

        self::assertSame(
            ['Read later' => 0, 'Work' => 2, 'Later' => 0],
            array_column($this->countTallies()->labels, 'ruleCount', 'name'),
        );
    }

    /** Unhinted, MySQL reads one page of the wide table for every labelled post. */
    public function testBothCountsPointMySqlToTheFoldKeysIndex(): void
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        $this->countTallies();
        $this->labels()->countByRuleForUser($this->user->requireId());

        self::assertCount(2, $recorder->queriesMatching(' idx_entry_fold_keys) */ '));
    }

    /** @param array<string, int> $articleCounts by label name, in the labels' order */
    private function assertCounts(array $articleCounts, int $labeledCount): void
    {
        $tallies = $this->countTallies();

        self::assertSame(
            ['Read later' => 0, ...$articleCounts],
            array_column($tallies->labels, 'articleCount', 'name'),
        );
        self::assertSame($labeledCount, $tallies->labeledCount);
    }

    private function countTallies(): LabelTalliesModel
    {
        return $this->labels()->countTalliesForUser($this->user->requireId());
    }

    private function labels(): LabelRepository
    {
        $labels = self::getContainer()->get(LabelRepository::class);
        self::assertInstanceOf(LabelRepository::class, $labels);

        return $labels;
    }
}
