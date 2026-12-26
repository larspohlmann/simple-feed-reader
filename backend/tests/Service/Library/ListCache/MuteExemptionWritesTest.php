<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\ListCache;

use App\Entity\Entry;
use App\Entity\Label;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\RuleConditionKind;
use App\Enum\UserChangeKind;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\HidesShorts;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\SeedsUsers;

final class MuteExemptionWritesTest extends DbTestCase
{
    use HidesShorts;
    use MutesEntries;
    use NamesLabels;
    use ReadsListCacheServices;
    use SeedsUsers;

    public function testAnExemptionChangeOnAnUnmutedEntryRecordsNothing(): void
    {
        $user = $this->user('exemption-unmuted@example.com');
        $entry = $this->persistEntry($this->persistFeed(), 'unmuted');

        $this->exemptionWrites()->recordExemptionChange($user->requireId(), $entry);

        self::assertTrue($this->userChanges()->findSince($user->requireId(), 0)->isEmpty());
    }

    public function testAnExemptionChangeOnAMutedCopyRecordsReaderWide(): void
    {
        $user = $this->user('exemption-copy@example.com');
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, 'mastodon:exemption-copy');
        $this->entityManager->persist($item);
        $entry = $this->persistEntry($this->persistFeed('https://exemption.example/a.xml'), 'liked');
        $copy = $this->persistEntry($this->persistFeed('https://exemption.example/b.xml'), 'copy');
        $entry->linkTo($item);
        $copy->linkTo($item);
        $this->entityManager->flush();
        $this->muteEntry($user, $copy, $this->persistRule($user, RuleConditionKind::Words, 'copy'));

        $this->exemptionWrites()->recordExemptionChange($user->requireId(), $entry);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testALabelOnAMutedEntryExemptsIt(): void
    {
        $user = $this->user('exemption-label@example.com');
        $entry = $this->persistEntry($this->persistFeed(), 'labelled');
        $label = $this->persistLabel($user, $entry);
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Words, 'labelled'));

        self::assertTrue($this->exemptionWrites()->hasExemptingLabel($user->requireId(), $label->requireId()));
    }

    public function testALabelOnUnmutedEntriesExemptsNothing(): void
    {
        $user = $this->user('exemption-label-unmuted@example.com');
        $label = $this->persistLabel($user, $this->persistEntry($this->persistFeed(), 'plain'));

        self::assertFalse($this->exemptionWrites()->hasExemptingLabel($user->requireId(), $label->requireId()));
    }

    public function testARemovedExemptingLabelRecordsReaderWide(): void
    {
        $user = $this->user('exemption-label-removed@example.com');

        $this->exemptionWrites()->recordLabelRemoved($user->requireId());

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAnExemptionChangeOnAHiddenShortRecordsReaderWide(): void
    {
        $user = $this->user('exemption-short@example.com');
        $this->hideShorts($user);
        $short = $this->persistShort($this->persistFeed(), 'short');

        $this->exemptionWrites()->recordExemptionChange($user->requireId(), $short);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAnExemptionChangeOnACopyOfAHiddenShortRecordsReaderWide(): void
    {
        $user = $this->user('exemption-short-copy@example.com');
        $this->hideShorts($user);
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, 'mastodon:exemption-short-copy');
        $this->entityManager->persist($item);
        $entry = $this->persistEntry($this->persistFeed('https://exemption.example/a.xml'), 'liked');
        $short = $this->persistShort($this->persistFeed('https://exemption.example/b.xml'), 'short');
        $entry->linkTo($item);
        $short->linkTo($item);
        $this->entityManager->flush();

        $this->exemptionWrites()->recordExemptionChange($user->requireId(), $entry);

        self::assertSame([UserChangeKind::ReaderWide], $this->collectRecordedKinds($user->requireId()));
    }

    public function testAnExemptionChangeOnAShortRecordsNothingWhileShortsShow(): void
    {
        $user = $this->user('exemption-short-shown@example.com');
        $short = $this->persistShort($this->persistFeed(), 'short');

        $this->exemptionWrites()->recordExemptionChange($user->requireId(), $short);

        self::assertTrue($this->userChanges()->findSince($user->requireId(), 0)->isEmpty());
    }

    public function testAHandLabelOnAHiddenShortExemptsIt(): void
    {
        $user = $this->user('exemption-short-label@example.com');
        $this->hideShorts($user);
        $label = $this->persistLabel($user, $this->persistShort($this->persistFeed(), 'short'));

        self::assertTrue($this->exemptionWrites()->hasExemptingLabel($user->requireId(), $label->requireId()));
    }

    public function testAHandLabelOnAShortExemptsNothingWhileShortsShow(): void
    {
        $user = $this->user('exemption-short-label-shown@example.com');
        $label = $this->persistLabel($user, $this->persistShort($this->persistFeed(), 'short'));

        self::assertFalse($this->exemptionWrites()->hasExemptingLabel($user->requireId(), $label->requireId()));
    }

    public function testARuleLabelOnAHiddenShortExemptsNothing(): void
    {
        $user = $this->user('exemption-short-rule-label@example.com');
        $this->hideShorts($user);
        $label = $this->labelNamed($user, 'set by a rule');
        $short = $this->persistShort($this->persistFeed(), 'short');
        $this->attachLabelByRule($label, $short, $this->persistRule($user, RuleConditionKind::Words, 'short'));

        self::assertFalse($this->exemptionWrites()->hasExemptingLabel($user->requireId(), $label->requireId()));
    }

    private function persistLabel(User $user, Entry $entry): Label
    {
        $label = $this->labelNamed($user, 'later');
        $this->attachLabel($label, $entry);

        return $label;
    }
}
