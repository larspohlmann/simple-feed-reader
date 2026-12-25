<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryMarks;
use App\Entity\EntryState;
use App\Entity\Label;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Enum\UserChangeKind;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Service\Library\Label\RuleActionHandler\LabelActionHandler;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleDefinitionModel;
use App\Service\Library\Rule\Model\RuleFeedsModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\Rule\RuleMatcher;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\PersistsEntryCopies;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\RequiresServices;
use App\Tests\Support\SeedsUsers;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class EntryLabelingTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use PersistsEntryCopies;
    use ReadsListCacheServices;
    use RequiresServices;
    use SeedsUsers;

    public function testAttachingALabelToAMutedEntryRecordsReaderWide(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-attach-muted@example.com');
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Words, 'entry'));

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAttachingALabelToAnUnmutedEntryRecordsNothing(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-attach-unmuted@example.com');

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
    }

    public function testDetachingALabelFromAMutedEntryRecordsReaderWide(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-detach-muted@example.com');
        $this->labeling()->attach($label, $this->findRow($user, $entry));
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Words, 'entry'));

        $this->labeling()->detach($label, $entry);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAnotherReadersMuteRecordsNothingForTheLabelOwner(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-other-mute@example.com');
        $other = $this->user('labeling-other-muter@example.com');
        $this->muteEntry($other, $entry, $this->persistRule($other, RuleConditionKind::Words, 'entry'));

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
        self::assertSame([], $this->collectRecordedKinds($other->requireId()));
    }

    public function testAttachStampsTheClocksNow(): void
    {
        $this->stopClockAt('2026-12-24T10:30:00+01:00');
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-stamp@example.com');

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame('2026-12-24 09:30:00', $this->readLabeledAt($label, $entry));
    }

    public function testAttachingAgainKeepsTheFirstDate(): void
    {
        $clock = $this->stopClockAt('2026-12-24T10:30:00+01:00');
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-again@example.com');
        $this->labeling()->attach($label, $this->findRow($user, $entry));

        $clock->modify('+1 day');
        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame('2026-12-24 09:30:00', $this->readLabeledAt($label, $entry));
    }

    public function testLabellingAnArticleWithoutStateCreatesItsState(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-state@example.com');

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        $states = $this->entityManager->getRepository(EntryState::class)->findBy(['entry' => $entry]);
        self::assertCount(1, $states);
        self::assertSame($user, $states[0]->getUser());
        self::assertFalse($states[0]->isHidden());
        self::assertEquals(EntryMarks::none(), $states[0]->marks());
    }

    public function testLabelsAttachedByNameKeepTheirOwnDatesAndTheFirstOfARepeatedName(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-by-name@example.com');

        $this->labeling()->attachByName($user, [$entry->requireId() => [
            new NamedLabelModel('Later', new \DateTimeImmutable('2026-12-01T09:00:00+01:00')),
            new NamedLabelModel('later', new \DateTimeImmutable('2026-12-02T09:00:00Z')),
            new NamedLabelModel('2024', new \DateTimeImmutable('2026-12-03T09:00:00Z')),
        ]]);

        self::assertSame('2026-12-01 08:00:00', $this->readLabeledAt($label, $entry));
        self::assertSame('2026-12-03 09:00:00', $this->readLabeledAt($this->labelNamed($user, '2024'), $entry));
    }

    public function testALabelKnowsWhetherItWasSetByHand(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-by-hand@example.com');
        $matched = $this->persistEntry($entry->getFeed(), 'matched');
        $rule = $this->persistLabelingRule($label);

        $this->labeling()->attach($label, $this->findRow($user, $entry));
        $this->requireFromContainer(LabelActionHandler::class)->apply([
            new RuleMatchModel(RuleModel::fromRule($rule, null), $matched->requireId()),
        ]);

        self::assertTrue($this->isLabelledByHand($label, $entry));
        self::assertFalse($this->isLabelledByHand($label, $matched));

        $this->labeling()->attach($label, $this->findRow($user, $matched));

        self::assertTrue($this->isLabelledByHand($label, $matched));
    }

    public function testAttachingByHandTurnsARuleLabelIntoAHandLabel(): void
    {
        $this->stopClockAt('2026-12-25T08:00:00Z');
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-take-over@example.com');
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($label));
        $this->markTakenOff($label, $entry);

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([[$entry->requireId(), null]], $this->findLabelRows($label));
        self::assertSame('2026-12-25 08:00:00', $this->readLabeledAt($label, $entry));
        self::assertSame([], $this->findTakenOffEntryIds($label));
    }

    public function testAttachingByNameTurnsARuleLabelIntoAHandLabel(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-name-take-over@example.com');
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($label));

        $this->labeling()->attachByName($user, [$entry->requireId() => [
            new NamedLabelModel('Later', new \DateTimeImmutable('2026-12-01T09:00:00Z')),
        ]]);

        self::assertSame([[$entry->requireId(), null]], $this->findLabelRows($label));
        self::assertSame('2026-12-01 09:00:00', $this->readLabeledAt($label, $entry));
    }

    public function testAttachingByNameLeavesAHandLabelItsDate(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-name-again@example.com');
        $this->attachLabel($label, $entry);

        $this->labeling()->attachByName($user, [$entry->requireId() => [
            new NamedLabelModel('Later', new \DateTimeImmutable('2026-12-01T09:00:00Z')),
        ]]);

        self::assertSame('2026-12-24 10:00:00', $this->readLabeledAt($label, $entry));
    }

    public function testAttachingLiftsTheRemovalFromEveryCopyAndLeavesTheirRuleLabels(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-lift@example.com');
        [$entry, $copy] = $this->persistItemCopies($user);
        $rule = $this->persistLabelingRule($label);
        $this->attachLabelByRule($label, $copy, $rule);
        $this->markTakenOff($label, $entry, $copy);

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame(
            [[$entry->requireId(), null], [$copy->requireId(), $rule->requireId()]],
            $this->findLabelRows($label),
        );
        self::assertSame([], $this->findTakenOffEntryIds($label));
    }

    public function testAttachingOneLabelLeavesTheRemovalOfAnother(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-other-removal@example.com');
        $other = $this->labelNamed($user, 'Other');
        $this->markTakenOff($other, $entry);

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([$entry->requireId()], $this->findTakenOffEntryIds($other));
    }

    #[TestWith([true], 'one item')]
    #[TestWith([false], 'one URL without an item')]
    public function testDetachTakesTheRuleLabelOffEveryCopy(bool $shareAnItem): void
    {
        [$user, $label, $unrelated] = $this->seedLabelAndEntry('labeling-copies@example.com');
        [$entry, $copy] = $shareAnItem ? $this->persistItemCopies($user) : $this->persistAddressCopies($user);
        $rule = $this->persistLabelingRule($label);
        $other = $this->labelNamed($user, 'Other');
        $this->attachLabelByRule($label, $entry, $rule);
        $this->attachLabelByRule($label, $copy, $rule);
        $this->attachLabelByRule($label, $unrelated, $rule);
        $otherRule = $this->persistLabelingRule($other);
        $this->attachLabelByRule($other, $entry, $otherRule);

        self::assertSame(
            [$entry->requireId(), $copy->requireId()],
            $this->labeling()->detach($label, $entry),
        );

        self::assertSame([[$unrelated->requireId(), $rule->requireId()]], $this->findLabelRows($label));
        self::assertSame([[$entry->requireId(), $otherRule->requireId()]], $this->findLabelRows($other));
    }

    public function testDetachLeavesAHandLabelOnAnotherCopy(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-hand-copy@example.com');
        [$entry, $copy] = $this->persistItemCopies($user);
        $this->attachLabel($label, $entry);
        $this->attachLabel($label, $copy);

        self::assertSame([$entry->requireId()], $this->labeling()->detach($label, $entry));

        self::assertSame([[$copy->requireId(), null]], $this->findLabelRows($label));
    }

    public function testDetachFromACopyWithoutTheLabelNamesTheOneItCameOff(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-other-copy@example.com');
        [$entry, $copy] = $this->persistItemCopies($user);
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($label));

        self::assertSame([$entry->requireId()], $this->labeling()->detach($label, $copy));
    }

    public function testDetachMarksEveryCopyAsTakenOff(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-mark@example.com');
        [$entry, $copy] = $this->persistItemCopies($user);
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($label));

        $this->labeling()->detach($label, $entry);
        self::assertSame([], $this->labeling()->detach($label, $entry));

        self::assertSame([$entry->requireId(), $copy->requireId()], $this->findTakenOffEntryIds($label));
    }

    public function testACopyThatArrivesDuringADetachDoesNotKeepTheLabel(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-arriving-copy@example.com');
        $entry = $this->persistInNewFeed($user, 'https://copies.example/a.xml', 'https://article.example/1');
        $this->persistLabelingRule($label, 'copy');
        $matcher = $this->requireFromContainer(RuleMatcher::class);
        $matcher->matchArrived([$entry]);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->interruptBefore('INTO entry_label_removal', function () use ($user, $matcher): void {
            $copy = $this->persistInNewFeed($user, 'https://copies.example/b.xml', 'https://article.example/1');
            self::assertCount(1, $matcher->matchArrived([$copy]));
        });

        $this->labeling()->detach($label, $entry);

        self::assertSame([], $this->findLabelRows($label));
        self::assertCount(2, $this->findTakenOffEntryIds($label));
    }

    public function testDetachTakesTheRuleLabelOffACrossPostAndMarksIt(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-cross-post@example.com');
        [$entry, $crossPost] = $this->persistCrossPosts($user);
        $rule = $this->persistLabelingRule($label);
        $this->attachLabelByRule($label, $entry, $rule);
        $this->attachLabelByRule($label, $crossPost, $rule);

        $this->labeling()->detach($label, $entry);

        self::assertSame([], $this->findLabelRows($label));
        self::assertSame([$entry->requireId(), $crossPost->requireId()], $this->findTakenOffEntryIds($label));
    }

    public function testDetachLeavesAHandLabelOnACrossPost(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-hand-cross-post@example.com');
        [$entry, $crossPost] = $this->persistCrossPosts($user);
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($label));
        $this->attachLabel($label, $crossPost);

        $this->labeling()->detach($label, $entry);

        self::assertSame([[$crossPost->requireId(), null]], $this->findLabelRows($label));
    }

    public function testALabelTakenOffStaysOffWhateverHappensToTheRule(): void
    {
        $user = $this->user('labeling-stays-off@example.com');
        $label = $this->labelNamed($user, 'Later');
        [$entry, $copy] = $this->persistAddressCopies($user);
        $rule = $this->persistLabelingRule($label, 'copy');
        $matcher = $this->requireFromContainer(RuleMatcher::class);
        $matcher->matchArrived([$entry, $copy]);
        self::assertCount(2, $this->findLabelRows($label));

        $this->labeling()->detach($label, $entry);
        $this->requireFromContainer(RuleEditor::class)->change(
            $this->findManaged($rule),
            new RuleDefinitionModel(
                new RuleConditionModel(RuleConditionKind::Title, 'Copy'),
                RuleAction::Label,
                $label->requireId(),
            ),
            new RuleFeedsModel(true, []),
        );
        $this->requireFromContainer(RuleBackfill::class)->sweep(new \DateTimeImmutable('+1 minute'));
        self::assertFalse($this->findManaged($rule)->isBackfilling());
        $matcher->rematch([$this->findManaged($entry), $this->findManaged($copy)]);
        $late = $this->persistInNewFeed(
            $this->findManaged($user),
            'https://copies.example/late.xml',
            'https://article.example/1',
        );
        self::assertCount(1, $matcher->matchArrived([$late]));

        self::assertSame([], $this->findLabelRows($label));
    }

    /** @return array{User, Label, Entry} */
    private function seedLabelAndEntry(string $email): array
    {
        $user = $this->user($email);
        $label = new Label($user, 'Later');
        $this->entityManager->persist($label);
        $this->entityManager->flush();

        $feed = $this->persistFeed();
        $this->subscribe($user, $feed);

        return [$user, $label, $this->persistEntry($feed, 'entry')];
    }

    private function isLabelledByHand(Label $label, Entry $entry): bool
    {
        $this->entityManager->clear();
        $entryLabel = $this->entityManager->find(EntryLabel::class, [
            'label' => $label->requireId(),
            'entry' => $entry->requireId(),
        ]);
        self::assertInstanceOf(EntryLabel::class, $entryLabel);

        return $entryLabel->isByHand();
    }

    private function findRow(User $user, Entry $entry): EntryListRow
    {
        return $this->requireFromContainer(EntryListRepository::class)
            ->getRowForUser($user->requireId(), $entry->requireId());
    }

    private function stopClockAt(string $time): MockClock
    {
        $clock = new MockClock($time);
        self::getContainer()->set(ClockInterface::class, $clock);

        return $clock;
    }

    private function labeling(): EntryLabeling
    {
        return $this->requireFromContainer(EntryLabeling::class);
    }

    /**
     * @template TEntity of User|Entry|Rule
     *
     * @param TEntity $entity
     *
     * @return TEntity
     */
    private function findManaged(User|Entry|Rule $entity): User|Entry|Rule
    {
        $managed = $this->entityManager->find($entity::class, $entity->requireId());
        self::assertInstanceOf($entity::class, $managed);

        return $managed;
    }
}
