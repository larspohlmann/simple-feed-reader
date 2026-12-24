<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Label;

use App\Entity\Entry;
use App\Entity\EntryLabel;
use App\Entity\EntryLabelRemoval;
use App\Entity\EntryMarks;
use App\Entity\EntryState;
use App\Entity\Label;
use App\Entity\User;
use App\Enum\CanonicalItemKind;
use App\Enum\RuleConditionKind;
use App\Enum\UserChangeKind;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Service\Library\Label\EntryLabeling;
use App\Service\Library\Label\Model\NamedLabelModel;
use App\Tests\DbTestCase;
use App\Tests\Support\LikedPostFixtures;
use App\Tests\Support\ListCache\ReadsListCacheServices;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\SeedsUsers;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

final class EntryLabelingTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use ReadsListCacheServices;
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

    public function testAttachingByHandTurnsARuleLabelIntoAHandLabel(): void
    {
        [$user, $label, $entry] = $this->seedLabelAndEntry('labeling-take-over@example.com');
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($user));
        $this->markTakenOff($label, $entry);

        $this->labeling()->attach($label, $this->findRow($user, $entry));

        self::assertSame([[$entry->requireId(), null]], $this->findLabelRows($label));
        self::assertSame('2026-12-24 10:00:00', $this->readLabeledAt($label, $entry));
        self::assertSame([], $this->findTakenOffEntryIds($label));
    }

    public function testAttachingLiftsTheRemovalFromEveryCopyAndLeavesTheirRuleLabels(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-lift@example.com');
        [$entry, $copy] = $this->persistItemCopies($user);
        $rule = $this->persistLabelingRule($user);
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
        $rule = $this->persistLabelingRule($user);
        $other = $this->labelNamed($user, 'Other');
        $this->attachLabelByRule($label, $entry, $rule);
        $this->attachLabelByRule($label, $copy, $rule);
        $this->attachLabelByRule($label, $unrelated, $rule);
        $this->attachLabelByRule($other, $entry, $rule);

        $this->labeling()->detach($label, $entry);

        self::assertSame([[$unrelated->requireId(), $rule->requireId()]], $this->findLabelRows($label));
        self::assertSame([[$entry->requireId(), $rule->requireId()]], $this->findLabelRows($other));
    }

    public function testDetachLeavesAHandLabelOnAnotherCopy(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-hand-copy@example.com');
        [$entry, $copy] = $this->persistItemCopies($user);
        $this->attachLabel($label, $entry);
        $this->attachLabel($label, $copy);

        $this->labeling()->detach($label, $entry);

        self::assertSame([[$copy->requireId(), null]], $this->findLabelRows($label));
    }

    public function testDetachMarksEveryCopyAsTakenOff(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-mark@example.com');
        [$entry, $copy] = $this->persistItemCopies($user);
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($user));

        $this->labeling()->detach($label, $entry);
        $this->labeling()->detach($label, $entry);

        self::assertSame([$entry->requireId(), $copy->requireId()], $this->findTakenOffEntryIds($label));
    }

    public function testDetachTakesTheRuleLabelOffACrossPostAndMarksIt(): void
    {
        [$user, $label] = $this->seedLabelAndEntry('labeling-cross-post@example.com');
        [$entry, $crossPost] = $this->persistCrossPosts($user);
        $rule = $this->persistLabelingRule($user);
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
        $this->attachLabelByRule($label, $entry, $this->persistLabelingRule($user));
        $this->attachLabel($label, $crossPost);

        $this->labeling()->detach($label, $entry);

        self::assertSame([[$crossPost->requireId(), null]], $this->findLabelRows($label));
    }

    /** @return array{Entry, Entry} two items with one cross-post hash, each in a feed of the user */
    private function persistCrossPosts(User $user): array
    {
        $posts = $this->persistInTwoFeeds($user, null);
        foreach ($posts as $position => $post) {
            LikedPostFixtures::linkNewItem(
                $this->entityManager,
                $post,
                CanonicalItemKind::Lemmy,
                'lemmy:labelled-cross-post-' . $position,
            )->recordCrossPostHash(hash('sha256', 'labelled-cross-post'));
        }
        $this->entityManager->flush();

        return $posts;
    }

    /** @return array{Entry, Entry} one post in two feeds of the user, linked to one item */
    private function persistItemCopies(User $user): array
    {
        $copies = $this->persistInTwoFeeds($user, null);
        $item = LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $copies[0],
            CanonicalItemKind::Mastodon,
            'mastodon:labelled-copies',
        );
        $copies[1]->linkTo($item);
        $this->entityManager->flush();

        return $copies;
    }

    /** @return array{Entry, Entry} one address in two feeds of the user, without an item */
    private function persistAddressCopies(User $user): array
    {
        return $this->persistInTwoFeeds($user, 'https://article.example/1');
    }

    /** @return array{Entry, Entry} */
    private function persistInTwoFeeds(User $user, ?string $url): array
    {
        return [
            $this->persistInNewFeed($user, 'https://copies.example/a.xml', $url),
            $this->persistInNewFeed($user, 'https://copies.example/b.xml', $url),
        ];
    }

    private function persistInNewFeed(User $user, string $feedUrl, ?string $url): Entry
    {
        $feed = $this->persistFeed($feedUrl);
        $this->subscribe($user, $feed);
        $published = new \DateTimeImmutable('2026-12-20 10:00:00');
        $urlHash = null === $url ? null : hash('sha256', $url);
        $entry = new Entry($feed, 'guid', $url, 'Copy', $published, $published, $urlHash);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }

    private function markTakenOff(Label $label, Entry ...$entries): void
    {
        foreach ($entries as $entry) {
            $this->entityManager->persist(new EntryLabelRemoval($label, $entry));
        }
        $this->entityManager->flush();
    }

    /** @return list<array{int, ?int}> entry id and rule id of each row that carries the label */
    private function findLabelRows(Label $label): array
    {
        $this->entityManager->clear();

        return array_map(
            static fn (EntryLabel $row): array => [$row->getEntry()->requireId(), $row->getRule()?->requireId()],
            $this->entityManager->getRepository(EntryLabel::class)
                ->findBy(['label' => $label->requireId()], ['entry' => 'ASC']),
        );
    }

    /** @return list<int> */
    private function findTakenOffEntryIds(Label $label): array
    {
        return array_map(
            static fn (EntryLabelRemoval $removal): int => $removal->getEntry()->requireId(),
            $this->entityManager->getRepository(EntryLabelRemoval::class)
                ->findBy(['label' => $label->requireId()], ['entry' => 'ASC']),
        );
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

    private function findRow(User $user, Entry $entry): EntryListRow
    {
        $entryList = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $entryList);

        return $entryList->getRowForUser($user->requireId(), $entry->requireId());
    }

    private function stopClockAt(string $time): MockClock
    {
        $clock = new MockClock($time);
        self::getContainer()->set(ClockInterface::class, $clock);

        return $clock;
    }

    private function labeling(): EntryLabeling
    {
        $labeling = self::getContainer()->get(EntryLabeling::class);
        self::assertInstanceOf(EntryLabeling::class, $labeling);

        return $labeling;
    }
}
