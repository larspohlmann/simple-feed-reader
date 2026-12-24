<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\EntryLabelRemoval;
use App\Entity\Feed;
use App\Repository\EntryLabelRemovalRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\SavedPostFixtures;
use App\Tests\Support\SeedsUsers;

final class EntryLabelRemovalRepositoryTest extends DbTestCase
{
    use NamesLabels;
    use SeedsUsers;

    public function testOnlyALabelSetByHandLiftsAMark(): void
    {
        $user = $this->user('removal-marks@example.test');
        $feed = new Feed('https://marks.example/feed.xml');
        $this->entityManager->persist($feed);
        $byHand = SavedPostFixtures::entry($this->entityManager, $feed, 'by-hand', null);
        $byRule = SavedPostFixtures::entry($this->entityManager, $feed, 'by-rule', null);
        $work = $this->labelNamed($user, 'Work');
        $this->attachLabel($work, $byHand);
        $this->attachLabelByRule($work, $byRule, $this->persistLabelingRule($work));
        $this->markTakenOff($work, $byHand, $byRule);
        $removals = $this->entityManager->getRepository(EntryLabelRemoval::class);
        self::assertInstanceOf(EntryLabelRemovalRepository::class, $removals);

        $removals->forgetWhereLabelledByHand($user->requireId(), [$byHand->requireId(), $byRule->requireId()]);

        self::assertSame([$byRule->requireId()], $this->findTakenOffEntryIds($work));
    }
}
