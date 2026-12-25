<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label;

use App\Entity\LabelPositions;
use App\Entity\LabelStyle;
use App\Entity\Rule;
use App\Enum\RuleConditionKind;
use App\Enum\UserChangeKind;
use App\Repository\LabelRepository;
use App\Service\Library\Label\Exception\LabelNameTakenException;
use App\Service\Library\Label\LabelEditor;
use App\Service\Library\Label\Model\LabelChangeModel;
use App\Service\Library\Rule\RuleLock;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Lock\LockFactory;

final class LabelEditorTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use ReadsListCacheServices;
    use SeedsUsers;

    public function testEnsureNamedReturnsTheExistingLabelForACaseVariant(): void
    {
        $user = $this->user('label-ensure-existing@example.com');
        $existing = $this->editor()->create($user, 'Work');

        $ensured = $this->editor()->ensureNamed($user, 'WORK');

        self::assertSame($existing->requireId(), $ensured->requireId());
        self::assertCount(2, $this->labels()->countTalliesForUser($user->requireId())->labels);
    }

    public function testEnsureNamedCreatesWhenAbsent(): void
    {
        $user = $this->user('label-ensure-new@example.com');

        $ensured = $this->editor()->ensureNamed($user, 'Fresh');

        self::assertSame('Fresh', $ensured->getName());
        $found = $this->labels()->findForUserByName($user->requireId(), 'fresh');
        self::assertSame($ensured->requireId(), $found?->requireId());
    }

    public function testCreateAppendsAfterTheLastLabel(): void
    {
        $user = $this->user('label-position-create@example.com');
        $this->editor()->create($user, 'Fifth')->moveTo(LabelPositions::fromSharedPosition(5));
        $this->flush();

        self::assertEquals(
            LabelPositions::fromSharedPosition(6),
            $this->editor()->create($user, 'Zeta')->getPositions(),
        );
    }

    #[DataProvider('positionsWithTheHighestInOneCollection')]
    public function testCreateAppendsAfterTheHighestPositionOfAnyCollection(LabelPositions $positions): void
    {
        $user = $this->user('label-position-highest@example.com');
        $this->editor()->create($user, 'Spread')->moveTo($positions);
        $this->flush();

        self::assertEquals(
            LabelPositions::fromSharedPosition(8),
            $this->editor()->create($user, 'Zeta')->getPositions(),
        );
    }

    /** @return iterable<string, array{LabelPositions}> */
    public static function positionsWithTheHighestInOneCollection(): iterable
    {
        yield 'labeled' => [new LabelPositions(7, 1, 3)];
        yield 'favorites' => [new LabelPositions(1, 7, 3)];
        yield 'kept' => [new LabelPositions(1, 3, 7)];
    }

    public function testCreateGivesTheFirstLabelPositionZeroInEveryCollection(): void
    {
        $user = $this->user('label-position-first@example.com');
        foreach ($this->labels()->findForUser($user->requireId()) as $seeded) {
            $this->editor()->delete($seeded);
        }

        self::assertEquals(new LabelPositions(0, 0, 0), $this->editor()->create($user, 'First')->getPositions());
    }

    public function testEnsureNamedAppendsNewAndKeepsExistingPosition(): void
    {
        $user = $this->user('label-position-ensure@example.com');
        $existing = $this->editor()->create($user, 'Work');
        $existing->moveTo(new LabelPositions(4, 2, 3));
        $this->flush();

        self::assertEquals(new LabelPositions(4, 2, 3), $this->editor()->ensureNamed($user, 'WORK')->getPositions());
        self::assertEquals(
            LabelPositions::fromSharedPosition(5),
            $this->editor()->ensureNamed($user, 'Fresh')->getPositions(),
        );
    }

    public function testCreateAndEditWorkThroughTheNameLock(): void
    {
        $user = $this->user('label-lock-flow@example.com');
        $created = $this->editor()->create($user, 'Work');

        $this->editor()->edit($created, new LabelChangeModel('Office', new LabelStyle()));

        self::assertSame('Office', $created->getName());
        $this->expectException(LabelNameTakenException::class);
        $this->editor()->create($user, 'office');
    }

    public function testDeletingALabelOnAMutedEntryRecordsReaderWide(): void
    {
        $user = $this->user('label-delete-muted@example.com');
        $label = $this->editor()->create($user, 'Later');
        $entry = $this->persistEntry($this->persistFeed(), 'muted');
        $this->attachLabel($label, $entry);
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Words, 'muted'));

        $this->editor()->delete($label);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testDeletingALabelRecordsTheChangeAfterTheDelete(): void
    {
        $user = $this->user('label-delete-order@example.com');
        $label = $this->editor()->create($user, 'Later');
        $entry = $this->persistEntry($this->persistFeed(), 'ordered');
        $this->attachLabel($label, $entry);
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Words, 'ordered'));
        $recorder = $this->recorder();

        $this->editor()->delete($label);

        $statements = $recorder->queries();
        $labelDelete = array_key_first(preg_grep('/^DELETE FROM label\b/i', $statements) ?: []);
        $changeInsert = array_key_first(preg_grep('/^INSERT INTO user_change\b/i', $statements) ?: []);
        self::assertNotNull($labelDelete);
        self::assertNotNull($changeInsert);
        self::assertLessThan($changeInsert, $labelDelete);
    }

    public function testDeletingALabelOnUnmutedEntriesRecordsNothing(): void
    {
        $user = $this->user('label-delete-unmuted@example.com');
        $label = $this->editor()->create($user, 'Later');
        $entry = $this->persistEntry($this->persistFeed(), 'plain');
        $this->attachLabel($label, $entry);

        $this->editor()->delete($label);

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
    }

    public function testDeletingALabelRemovesItsRules(): void
    {
        $user = $this->user('label-delete-rules@example.com');
        $label = $this->editor()->create($user, 'Later');
        $kept = $this->editor()->create($user, 'Kept');
        $entry = $this->persistEntry($this->persistFeed(), 'ruled');
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($label, 'ruled'));
        $this->persistLabelingRule($label, 'entry');
        $ofKeptLabel = $this->persistLabelingRule($kept, 'ruled');
        $mute = $this->persistRule($user, RuleConditionKind::Words, 'ruled');
        $this->attachLabelByRule($kept, $entry, $ofKeptLabel);
        $this->entityManager->clear();

        $this->editor()->delete($this->labels()->requireOneForUser($user->requireId(), $label->requireId()));

        self::assertSame([[$entry->requireId(), $ofKeptLabel->requireId()]], $this->findLabelRows($kept));
        self::assertSame([$ofKeptLabel->requireId(), $mute->requireId()], array_map(
            static fn (Rule $rule): int => $rule->requireId(),
            $this->entityManager->getRepository(Rule::class)->findBy([], ['id' => 'ASC']),
        ));
        self::assertNull($this->labels()->findForUserByName($user->requireId(), 'Later'));
    }

    public function testASliceGivesWayToTheDeletionOfItsLabel(): void
    {
        $user = $this->user('label-delete-slice@example.com');
        $label = $this->editor()->create($user, 'Later');
        $ruleId = $this->persistLabelingRule($label)->requireId();
        $locks = self::getContainer()->get(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $locks);
        $hasSliceRun = null;
        $this->recorder()->interruptBefore('DELETE FROM rule ', function () use ($locks, $ruleId, &$hasSliceRun): void {
            $hasSliceRun = new RuleLock($locks)->runSlice($ruleId, static fn (): bool => true) ?? false;
        });

        $this->editor()->delete($label);

        self::assertFalse($hasSliceRun);
    }

    private function editor(): LabelEditor
    {
        $editor = self::getContainer()->get(LabelEditor::class);
        self::assertInstanceOf(LabelEditor::class, $editor);

        return $editor;
    }

    private function flush(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->flush();
    }

    private function recorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();

        return $recorder;
    }

    private function labels(): LabelRepository
    {
        $labels = self::getContainer()->get(LabelRepository::class);
        self::assertInstanceOf(LabelRepository::class, $labels);

        return $labels;
    }
}
