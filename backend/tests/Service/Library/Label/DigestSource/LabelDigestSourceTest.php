<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label\DigestSource;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\LabelPositions;
use App\Entity\Rule;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Repository\RuleDigestRepository;
use App\Service\Library\Label\DigestSource\LabelDigestSource;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\PersistsEntryCopies;
use App\Tests\Support\SeedsUsers;
use PHPUnit\Framework\Attributes\DataProvider;

final class LabelDigestSourceTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use PersistsEntryCopies;
    use SeedsUsers;

    private const string LAST_MAIL = '2026-12-20 00:00:00';
    private const string SINCE_THEN = '2026-12-21 00:00:00';

    private User $user;
    private Feed $feed;
    private Label $work;
    private Rule $rule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->user('label-digest@example.com');
        $this->feed = $this->persistFeed('https://example.com/feed.xml');
        $this->subscribe($this->user, $this->feed);
        $this->work = $this->labelNamed($this->user, 'Work');
        $this->rule = $this->persistIncludedRule($this->work, 'tablet');
    }

    public function testListsUnreadPostsAnIncludedRuleLabelled(): void
    {
        $older = $this->persistPost('2026-12-21 00:00:00');
        $newest = $this->persistPost('2026-12-23 00:00:00');
        $newer = $this->persistPost('2026-12-22 00:00:00');
        $this->labelByRule($this->rule, $older, $newest, $newer);

        self::assertSame(
            [$newest->requireId(), $newer->requireId(), $older->requireId()],
            $this->findOnlySection()->entryIds,
        );
    }

    public function testLeavesOutPostsOfARuleThatIsNotIncluded(): void
    {
        $included = $this->persistPost();
        $this->labelByRule($this->rule, $included);
        $this->labelByRule($this->persistLabelingRule($this->work, 'phone'), $this->persistPost());

        self::assertSame([$included->requireId()], $this->findOnlySection()->entryIds);
    }

    public function testCountsAPostTheOtherRuleLabelledFirst(): void
    {
        $post = $this->persistPost();
        $this->labelByRule($this->persistLabelingRule($this->work, 'phone'), $post);
        $this->storeMatchRow($this->rule, $post);

        self::assertSame([$post->requireId()], $this->findOnlySection()->entryIds);
    }

    public function testListsAPostOfTwoIncludedRulesOnce(): void
    {
        $post = $this->persistPost();
        $this->labelByRule($this->rule, $post);
        $this->storeMatchRow($this->persistIncludedRule($this->work, 'phone'), $post);

        self::assertSame([$post->requireId()], $this->findOnlySection()->entryIds);
    }

    public function testListsAPostWithTwoLabelsOnceInEachSection(): void
    {
        $post = $this->persistPost();
        $later = $this->persistIncludedRule($this->labelNamed($this->user, 'Later'), 'phone');
        $this->labelByRule($this->rule, $post);
        $this->labelByRule($later, $post);

        self::assertSame(
            ['Work' => [$post->requireId()], 'Later' => [$post->requireId()]],
            array_column($this->findSections(), 'entryIds', 'title'),
        );
    }

    public function testJoinsTheRulesOfOneLabelInOneSection(): void
    {
        $older = $this->persistPost('2026-12-21 00:00:00');
        $newer = $this->persistPost('2026-12-22 00:00:00');
        $this->labelByRule($this->rule, $older);
        $this->labelByRule($this->persistIncludedRule($this->work, 'phone'), $newer);

        self::assertSame([$newer->requireId(), $older->requireId()], $this->findOnlySection()->entryIds);
    }

    public function testLeavesOutPostsLabelledByHandOnly(): void
    {
        $matchedToo = $this->persistPost();
        $this->attachLabel($this->work, $matchedToo);
        $this->storeMatchRow($this->rule, $matchedToo);
        $this->attachLabel($this->work, $this->persistPost());

        self::assertSame([$matchedToo->requireId()], $this->findOnlySection()->entryIds);
    }

    public function testLeavesOutPostsPublishedBeforeTheLastMail(): void
    {
        $this->labelByRule($this->rule, $this->persistPost('2026-12-19 23:59:59'), $this->persistPost(self::LAST_MAIL));

        self::assertSame([], $this->findSections());
    }

    public function testLeavesOutReadMutedAndFollowUpPosts(): void
    {
        [$shown, $read, $muted, $followUp] = array_map(fn (): Entry => $this->persistPost(), range(1, 4));
        $this->labelByRule($this->rule, $shown, $read, $muted, $followUp);
        $this->markRead($read);
        $this->muteEntry($this->user, $muted, $this->persistRule($this->user, RuleConditionKind::Words, 'muted'));
        $followUp->setParent($shown);
        $this->entityManager->flush();

        self::assertSame([$shown->requireId()], $this->findOnlySection()->entryIds);
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testCountsCopiesOfAnArticleOnce(\Closure $persistCopies): void
    {
        [$first, $copy] = $persistCopies($this);
        $this->labelByRule($this->rule, $first);
        $this->labelByRule($this->persistIncludedRule($this->work, 'phone'), $copy);

        self::assertSame([$first->requireId()], $this->findOnlySection()->entryIds);
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testACopyNoIncludedRuleLabelledHidesNoPost(\Closure $persistCopies): void
    {
        [$first, $copy] = $persistCopies($this);
        $this->labelByRule($this->persistLabelingRule($this->work, 'phone'), $first);
        $this->labelByRule($this->rule, $copy);

        self::assertSame([$copy->requireId()], $this->findOnlySection()->entryIds);
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testACopyWithAnotherLabelHidesNoPost(\Closure $persistCopies): void
    {
        [$first, $copy] = $persistCopies($this);
        $this->labelByRule($this->persistIncludedRule($this->labelNamed($this->user, 'Later'), 'phone'), $first);
        $this->labelByRule($this->rule, $copy);

        self::assertSame(
            ['Work' => [$copy->requireId()], 'Later' => [$first->requireId()]],
            array_column($this->findSections(), 'entryIds', 'title'),
        );
    }

    public function testAReadCopyAtTheSameAddressDoesNotHideTheUnreadOne(): void
    {
        [$read, $unread] = $this->persistAddressCopies($this->user);
        $this->labelByRule($this->rule, $read, $unread);
        $this->markRead($read);

        self::assertSame([$unread->requireId()], $this->findOnlySection()->entryIds);
    }

    public function testAReadCrossPostHidesALaterUnreadOne(): void
    {
        [$read, $later] = $this->persistCrossPosts($this->user);
        $later->setPublishedAt(new \DateTimeImmutable(self::SINCE_THEN));
        $this->labelByRule($this->rule, $read, $later);
        $this->markRead($read);

        self::assertSame([], $this->findSections());
    }

    public function testAnUnreadCopyFromBeforeTheLastMailHidesTheNewerOne(): void
    {
        $address = 'https://article.example/1';
        $older = $this->persistInNewFeed(
            $this->user,
            'https://copies.example/older.xml',
            $address,
            new \DateTimeImmutable('2026-12-19 10:00:00'),
        );
        $newer = $this->persistInNewFeed(
            $this->user,
            'https://copies.example/newer.xml',
            $address,
            new \DateTimeImmutable(self::SINCE_THEN),
        );
        $this->labelByRule($this->rule, $older, $newer);

        self::assertSame([], $this->findSections());
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testAMutedCopyHidesNoPost(\Closure $persistCopies): void
    {
        [$muted, $copy] = $persistCopies($this);
        $this->labelByRule($this->rule, $muted, $copy);
        $this->muteEntry($this->user, $muted, $this->persistRule($this->user, RuleConditionKind::Words, 'muted'));

        self::assertSame([$copy->requireId()], $this->findOnlySection()->entryIds);
    }

    /** @param \Closure(self): array{Entry, Entry} $persistCopies */
    #[DataProvider('waysToBeACopy')]
    public function testACopyInAFeedTheReaderDoesNotFollowHidesNoPost(\Closure $persistCopies): void
    {
        [$unfollowed, $copy] = $persistCopies($this);
        $this->labelByRule($this->rule, $unfollowed, $copy);
        $this->unsubscribe($this->user, $unfollowed->getFeed());

        self::assertSame([$copy->requireId()], $this->findOnlySection()->entryIds);
    }

    /** @return iterable<string, array{\Closure(self): array{Entry, Entry}}> */
    public static function waysToBeACopy(): iterable
    {
        yield 'one item' => [static fn (self $test): array => $test->persistItemCopies($test->user)];
        yield 'one address' => [static fn (self $test): array => $test->persistAddressCopies($test->user)];
        yield 'one cross-post' => [static fn (self $test): array => $test->persistCrossPosts($test->user)];
    }

    public function testLeavesOutAPostTheLabelWasTakenOff(): void
    {
        $post = $this->persistPost();
        $this->labelByRule($this->rule, $post);

        self::getContainer()->get(EntryLabeling::class)
            ->detach($this->work, $post);

        self::assertSame([], $this->findSections());
    }

    /** The match row stays on purpose: the query must not depend on its clean-up. */
    public function testARuleTurnedIntoAMuteGivesNoSection(): void
    {
        $this->labelByRule($this->rule, $this->persistPost());
        $this->persistIncludedRule($this->work, 'phone');

        $this->rule->redefine(new Rule(
            $this->user,
            RuleAction::Mute,
            RuleConditionKind::Words,
            'tablet',
            'tablet',
            new \DateTimeImmutable(self::SINCE_THEN),
        ));
        $this->entityManager->flush();

        self::assertSame([], $this->findSections());
    }

    public function testSectionsFollowTheLabelOrder(): void
    {
        $post = $this->persistPost();
        foreach (['Third' => 7, 'First' => 5, 'Second' => 5] as $name => $position) {
            $label = $this->labelNamed($this->user, $name);
            $label->moveTo(new LabelPositions($position, 0, 0));
            $this->labelByRule($this->persistIncludedRule($label, 'phone'), $post);
        }

        self::assertSame(['First', 'Second', 'Third'], array_column($this->findSections(), 'title'));
    }

    public function testASectionLinksToTheLabelsFolder(): void
    {
        $post = $this->persistPost();
        $this->labelByRule($this->rule, $post);

        self::assertEquals(
            new DigestSectionModel('Work', '?view=labeled&label=' . $this->work->requireId(), [$post->requireId()]),
            $this->findOnlySection(),
        );
    }

    public function testEachReaderGetsOnlyTheirOwnSection(): void
    {
        $post = $this->persistPost();
        $other = $this->user('other@example.com');
        $this->subscribe($other, $this->feed);
        $theirs = $this->labelNamed($other, 'Theirs');
        $this->labelByRule($this->rule, $post);
        $this->labelByRule($this->persistIncludedRule($theirs, 'tablet'), $post);

        self::assertSame(
            ['Work' => [$post->requireId()]],
            array_column($this->findSections(), 'entryIds', 'title'),
        );
        self::assertSame(
            ['Theirs' => [$post->requireId()]],
            array_column($this->findSections($other), 'entryIds', 'title'),
        );
    }

    private function findOnlySection(): DigestSectionModel
    {
        $sections = $this->findSections();
        self::assertCount(1, $sections);

        return $sections[0];
    }

    /** @return list<DigestSectionModel> */
    private function findSections(?User $reader = null): array
    {
        return self::getContainer()->get(LabelDigestSource::class)
            ->findSections(($reader ?? $this->user)->requireId(), new \DateTimeImmutable(self::LAST_MAIL));
    }

    private function persistIncludedRule(Label $label, string $term): Rule
    {
        $rule = $this->persistLabelingRule($label, $term);
        self::getContainer()->get(RuleDigestRepository::class)
            ->changeDigestInclusion($label->getUser()->requireId(), $rule->requireId(), true);

        return $rule;
    }

    private function labelByRule(Rule $rule, Entry ...$posts): void
    {
        $label = $rule->getLabel();
        self::assertNotNull($label);
        foreach ($posts as $post) {
            $this->attachLabelByRule($label, $post, $rule);
        }
    }

    private function markRead(Entry $post): void
    {
        $this->persistState($this->user, $post, static function (EntryState $state): EntryState {
            $state->hide(new \DateTimeImmutable(self::SINCE_THEN));

            return $state;
        });
    }

    private function unsubscribe(User $reader, Feed $feed): void
    {
        $subscription = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['user' => $reader, 'feed' => $feed]);
        self::assertNotNull($subscription);
        $this->entityManager->remove($subscription);
        $this->entityManager->flush();
    }

    private function persistPost(string $published = self::SINCE_THEN): Entry
    {
        $publishedAt = new \DateTimeImmutable($published);
        $post = new Entry($this->feed, uniqid('guid-', true), null, 'Post', $publishedAt, $publishedAt);
        $this->entityManager->persist($post);
        $this->entityManager->flush();

        return $post;
    }
}
