<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label;

use App\Entity\EntryLabel;
use App\Entity\LabelStyle;
use App\Enum\MutedTermKind;
use App\Enum\UserChangeKind;
use App\Repository\LabelRepository;
use App\Service\Library\Label\Exception\LabelNameTakenException;
use App\Service\Library\Label\LabelEditor;
use App\Service\Library\Label\Model\LabelChangeModel;
use App\Tests\DbTestCase;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\SeedsUsers;
use Doctrine\ORM\EntityManagerInterface;

final class LabelEditorTest extends DbTestCase
{
    use MutesEntries;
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
        $this->editor()->create($user, 'Fifth')->setPosition(5);
        $this->flush();

        self::assertSame(6, $this->editor()->create($user, 'Zeta')->getPosition());
    }

    public function testEnsureNamedAppendsNewAndKeepsExistingPosition(): void
    {
        $user = $this->user('label-position-ensure@example.com');
        $existing = $this->editor()->create($user, 'Work');
        $existing->setPosition(4);
        $this->flush();

        self::assertSame(4, $this->editor()->ensureNamed($user, 'WORK')->getPosition());
        self::assertSame(5, $this->editor()->ensureNamed($user, 'Fresh')->getPosition());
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
        $this->entityManager->persist(new EntryLabel($label, $entry, new \DateTimeImmutable('2026-12-24T10:00:00Z')));
        $this->entityManager->flush();
        $this->muteEntry($user, $entry, $this->persistMutedTerm($user, MutedTermKind::Words, 'muted'));

        $this->editor()->delete($label);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testDeletingALabelRecordsTheChangeAfterTheDelete(): void
    {
        $user = $this->user('label-delete-order@example.com');
        $label = $this->editor()->create($user, 'Later');
        $entry = $this->persistEntry($this->persistFeed(), 'ordered');
        $this->entityManager->persist(new EntryLabel($label, $entry, new \DateTimeImmutable('2026-12-24T10:00:00Z')));
        $this->entityManager->flush();
        $this->muteEntry($user, $entry, $this->persistMutedTerm($user, MutedTermKind::Words, 'ordered'));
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
        $this->entityManager->persist(new EntryLabel($label, $entry, new \DateTimeImmutable('2026-12-24T10:00:00Z')));
        $this->entityManager->flush();

        $this->editor()->delete($label);

        self::assertSame([], $this->collectRecordedKinds($user->requireId()));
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
