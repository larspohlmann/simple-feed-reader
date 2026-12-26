<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\MutedEntry;
use App\Entity\Rule;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\RuleConditionKind;
use App\Repository\MutedEntryRepository;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\Model\RuleMatchModel;
use App\Service\Library\Rule\Model\RuleModel;
use App\Tests\DbTestCase;
use App\Tests\Support\CanonicalItems;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\QueryRecorder;

final class MutedEntryRepositoryTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;

    private const string AT = '2026-11-29 13:00:00';

    private User $user;

    private User $other;

    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new User('mute-entries@example.com', new \DateTimeImmutable(self::AT));
        $this->other = new User('mute-entries-other@example.com', new \DateTimeImmutable(self::AT));
        $this->feed = new Feed('https://mute-entries.example/feed.xml');
        $this->entityManager->persist($this->user);
        $this->entityManager->persist($this->other);
        $this->entityManager->persist($this->feed);
        $this->entityManager->flush();
    }

    public function testInsertMissingSkipsARowAlreadyStored(): void
    {
        $entry = $this->entryNamed('a');
        $first = $this->persistRule($this->user, RuleConditionKind::Words, 'first');
        $second = $this->persistRule($this->user, RuleConditionKind::Words, 'second');
        $at = new \DateTimeImmutable(self::AT);

        $written = $this->mutedEntries()->insertMissing([self::row($entry, $first)], $at);
        $writtenAgain = $this->mutedEntries()->insertMissing([self::row($entry, $second)], $at);

        self::assertSame(1, $written);
        self::assertSame(0, $writtenAgain);
        self::assertSame(
            [$entry->requireId() => 'first'],
            array_map(
                static fn (RuleConditionModel $reason): string => $reason->term,
                $this->mutedEntries()->findReasonsForUser($this->user->requireId(), [$entry->requireId()]),
            ),
        );
    }

    public function testInsertMissingWritesAnEmptyListAsNothing(): void
    {
        self::assertSame(0, $this->mutedEntries()->insertMissing([], new \DateTimeImmutable(self::AT)));
    }

    public function testRowsDieWithTheirEntryAndTheirRule(): void
    {
        $keptEntry = $this->entryNamed('kept');
        $goneEntry = $this->entryNamed('gone');
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'x');
        $otherRule = $this->persistRule($this->user, RuleConditionKind::Words, 'y');
        $this->muteEntry($this->user, $keptEntry, $rule);
        $this->muteEntry($this->user, $goneEntry, $otherRule);
        $this->muteEntry($this->user, $this->entryNamed('third'), $rule);

        $this->entityManager->remove($goneEntry);
        $this->entityManager->flush();
        $this->entityManager->clear();
        self::assertSame(2, $this->countRows());

        $rule = $this->entityManager->find(Rule::class, $rule->requireId());
        self::assertInstanceOf(Rule::class, $rule);
        $this->entityManager->remove($rule);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countRows());
    }

    public function testRowsDieWithTheirUser(): void
    {
        $rule = $this->persistRule($this->other, RuleConditionKind::Words, 'x');
        $this->muteEntry($this->other, $this->entryNamed('a'), $rule);
        $otherId = $this->other->requireId();
        $this->entityManager->clear();

        $other = $this->entityManager->find(User::class, $otherId);
        self::assertInstanceOf(User::class, $other);
        $this->entityManager->remove($other);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(0, $this->countRows());
        self::assertSame([], $this->entityManager->getRepository(Rule::class)->findBy(['user' => $otherId]));
    }

    public function testDeleteForEntriesRemovesEveryUsersRowOfThoseEntries(): void
    {
        $gone = $this->entryNamed('gone');
        $kept = $this->entryNamed('kept');
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'x');
        $otherRule = $this->persistRule($this->other, RuleConditionKind::Words, 'x');
        $this->muteEntry($this->user, $gone, $rule);
        $this->muteEntry($this->other, $gone, $otherRule);
        $this->muteEntry($this->user, $kept, $rule);

        $this->mutedEntries()->deleteForEntries([$gone->requireId()]);
        $this->mutedEntries()->deleteForEntries([]);

        self::assertSame(1, $this->countRows());
        self::assertSame([$kept->requireId()], $this->findEntryIdsForRule($rule));
    }

    public function testDeleteForUserInFeedsKeepsOtherReadersAndOtherFeeds(): void
    {
        $elsewhere = new Feed('https://mute-entries.example/elsewhere.xml');
        $this->entityManager->persist($elsewhere);
        $inFeed = $this->entryNamed('in the feed');
        $outside = new Entry(
            $elsewhere,
            'outside',
            null,
            'outside',
            new \DateTimeImmutable(self::AT),
            new \DateTimeImmutable(self::AT),
        );
        $this->entityManager->persist($outside);
        $this->entityManager->flush();
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'x');
        $otherRule = $this->persistRule($this->other, RuleConditionKind::Words, 'x');
        $this->muteEntry($this->user, $inFeed, $rule);
        $this->muteEntry($this->user, $outside, $rule);
        $this->muteEntry($this->other, $inFeed, $otherRule);

        $this->mutedEntries()->deleteForUserInFeeds($this->user->requireId(), [$this->feed->requireId()]);
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->reset();
        $this->mutedEntries()->deleteForUserInFeeds($this->user->requireId(), []);
        self::assertSame([], $recorder->queries());

        self::assertSame([$outside->requireId()], $this->findEntryIdsForRule($rule));
        self::assertSame([$inFeed->requireId()], $this->findEntryIdsForRule($otherRule));
    }

    public function testDeleteForRuleOutsideFeedsKeepsTheFeedsAndTheOtherRules(): void
    {
        $elsewhere = $this->persistFeed('https://mute-entries.example/elsewhere.xml');
        $inFeed = $this->entryNamed('in the feed');
        $outside = $this->persistEntry($elsewhere, 'outside');
        $outsideOfOtherRule = $this->persistEntry($elsewhere, 'outside too');
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'x');
        $otherRule = $this->persistRule($this->user, RuleConditionKind::Words, 'y');
        $this->muteEntry($this->user, $inFeed, $rule);
        $this->muteEntry($this->user, $outside, $rule);
        $this->muteEntry($this->user, $outsideOfOtherRule, $otherRule);
        $othersRule = $this->persistRule($this->other, RuleConditionKind::Words, 'x');
        $this->muteEntry($this->other, $outside, $othersRule);

        $broughtBack = $this->mutedEntries()->deleteForRuleOutsideFeeds(
            $rule->requireId(),
            [$this->feed->requireId()],
        );

        self::assertSame([$outside->requireId()], $broughtBack);
        self::assertSame([$inFeed->requireId()], $this->findEntryIdsForRule($rule));
        self::assertSame(
            [$outsideOfOtherRule->requireId()],
            $this->findEntryIdsForRule($otherRule),
        );
        self::assertSame([$outside->requireId()], $this->findEntryIdsForRule($othersRule));
    }

    public function testDeleteForRuleOutsideFeedsLeavesARowThatArrivesAfterItsRead(): void
    {
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'x');
        $read = $this->entryNamed('read');
        $this->muteEntry($this->user, $read, $rule);
        $arriving = $this->entryNamed('arriving');
        $kept = $this->persistFeed('https://mute-entries.example/kept.xml');
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);
        $recorder->interruptBefore('DELETE FROM muted_entry', function () use ($arriving, $rule): void {
            $this->mutedEntries()->insertMissing([self::row($arriving, $rule)], new \DateTimeImmutable(self::AT));
        });

        $broughtBack = $this->mutedEntries()->deleteForRuleOutsideFeeds($rule->requireId(), [$kept->requireId()]);

        self::assertSame([$read->requireId()], $broughtBack);
        self::assertSame([$arriving->requireId()], $this->findEntryIdsForRule($rule));
    }

    public function testDeleteForRuleDeletesEveryRowOfTheRuleAndNoOther(): void
    {
        $entry = $this->entryNamed('in the feed');
        $entryOfOtherRule = $this->entryNamed('in the feed too');
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'x');
        $otherRule = $this->persistRule($this->user, RuleConditionKind::Words, 'y');
        $this->muteEntry($this->user, $entry, $rule);
        $this->muteEntry($this->user, $entryOfOtherRule, $otherRule);

        $broughtBack = $this->mutedEntries()->deleteForRule($rule->requireId());

        self::assertSame([$entry->requireId()], $broughtBack);
        self::assertSame([], $this->findEntryIdsForRule($rule));
        self::assertSame([$entryOfOtherRule->requireId()], $this->findEntryIdsForRule($otherRule));
    }

    public function testFindReasonsForUserIgnoresAnotherUsersRows(): void
    {
        $entry = $this->entryNamed('a');
        $this->muteEntry($this->other, $entry, $this->persistRule($this->other, RuleConditionKind::Words, 'theirs'));
        $this->muteEntry($this->user, $entry, $this->persistRule($this->user, RuleConditionKind::Account, '@mine'));

        $reasons = $this->mutedEntries()->findReasonsForUser($this->user->requireId(), [$entry->requireId()]);

        self::assertEquals(
            [$entry->requireId() => new RuleConditionModel(RuleConditionKind::Account, '@mine')],
            $reasons,
        );
        self::assertSame([], $this->mutedEntries()->findReasonsForUser($this->user->requireId(), []));
    }

    public function testAMutedEntryIsFound(): void
    {
        $entry = $this->entryNamed('muted');
        $this->muteEntry($this->user, $entry, $this->persistRule($this->user, RuleConditionKind::Words, 'x'));
        $unmuted = $this->entryNamed('unmuted');

        self::assertTrue(
            $this->mutedEntries()->hasUnwantedEntryOrItemCopy($this->user->requireId(), $entry->requireId(), null),
        );
        self::assertFalse(
            $this->mutedEntries()->hasUnwantedEntryOrItemCopy($this->user->requireId(), $unmuted->requireId(), null),
        );
    }

    public function testAMutedCopyOfTheItemIsFound(): void
    {
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, 'mastodon:muted-copy');
        $this->entityManager->persist($item);
        $entry = $this->entryNamed('liked');
        $copy = $this->entryNamed('copy');
        $entry->linkTo($item);
        $copy->linkTo($item);
        $this->entityManager->flush();
        $this->muteEntry($this->user, $copy, $this->persistRule($this->user, RuleConditionKind::Words, 'x'));

        self::assertTrue($this->mutedEntries()->hasUnwantedEntryOrItemCopy(
            $this->user->requireId(),
            $entry->requireId(),
            $item->requireId(),
        ));
        self::assertFalse($this->mutedEntries()->hasUnwantedEntryOrItemCopy(
            $this->user->requireId(),
            $this->entryNamed('elsewhere')->requireId(),
            null,
        ));
    }

    public function testAnotherReadersMuteIsNotFound(): void
    {
        $item = CanonicalItems::buildItem(CanonicalItemKind::Mastodon, 'mastodon:their-mute');
        $this->entityManager->persist($item);
        $entry = $this->entryNamed('theirs');
        $entry->linkTo($item);
        $this->entityManager->flush();
        $this->muteEntry($this->other, $entry, $this->persistRule($this->other, RuleConditionKind::Words, 'x'));

        self::assertFalse($this->mutedEntries()->hasUnwantedEntryOrItemCopy(
            $this->user->requireId(),
            $entry->requireId(),
            $item->requireId(),
        ));
        self::assertFalse(
            $this->mutedEntries()->hasUnwantedEntryOrItemCopy($this->user->requireId(), $entry->requireId(), null),
        );
    }

    public function testAMutedEntryCarryingTheLabelIsFound(): void
    {
        $label = $this->labelNamed($this->user, 'reading');
        $muted = $this->entryNamed('muted');
        $this->attachLabel($label, $this->entryNamed('plain'));
        $this->attachLabel($label, $muted);
        $this->muteEntry($this->user, $muted, $this->persistRule($this->user, RuleConditionKind::Words, 'x'));

        self::assertTrue(
            $this->mutedEntries()->hasUnwantedLabeledByHand($this->user->requireId(), $label->requireId()),
        );
        self::assertFalse(
            $this->mutedEntries()->hasUnwantedLabeledByHand($this->other->requireId(), $label->requireId()),
        );
    }

    public function testAMutedEntryThatOnlyARuleLabelledIsNotFound(): void
    {
        $label = $this->labelNamed($this->user, 'reading');
        $muted = $this->entryNamed('muted');
        $rule = $this->persistRule($this->user, RuleConditionKind::Words, 'x');
        $this->attachLabelByRule($label, $muted, $rule);
        $this->muteEntry($this->user, $muted, $rule);

        self::assertFalse(
            $this->mutedEntries()->hasUnwantedLabeledByHand($this->user->requireId(), $label->requireId()),
        );
    }

    public function testALabelOnUnmutedEntriesFindsNothing(): void
    {
        $label = $this->labelNamed($this->user, 'reading');
        $this->attachLabel($label, $this->entryNamed('plain'));
        $this->muteEntry(
            $this->user,
            $this->entryNamed('muted elsewhere'),
            $this->persistRule($this->user, RuleConditionKind::Words, 'x'),
        );

        self::assertFalse(
            $this->mutedEntries()->hasUnwantedLabeledByHand($this->user->requireId(), $label->requireId()),
        );
    }

    private static function row(Entry $entry, Rule $rule): RuleMatchModel
    {
        return new RuleMatchModel(RuleModel::fromRule($rule, null), $entry->requireId());
    }

    /** @return list<int> */
    private function findEntryIdsForRule(Rule $rule): array
    {
        return array_map(
            static fn (MutedEntry $row): int => $row->getEntry()->requireId(),
            $this->mutedEntries()->findBy(['rule' => $rule], ['entry' => 'ASC']),
        );
    }

    private function entryNamed(string $guid): Entry
    {
        $entry = new Entry(
            $this->feed,
            $guid,
            null,
            $guid,
            new \DateTimeImmutable(self::AT),
            new \DateTimeImmutable(self::AT),
        );
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function countRows(): int
    {
        return \count($this->entityManager->getRepository(MutedEntry::class)->findAll());
    }

    private function mutedEntries(): MutedEntryRepository
    {
        $repository = $this->entityManager->getRepository(MutedEntry::class);
        self::assertInstanceOf(MutedEntryRepository::class, $repository);

        return $repository;
    }
}
