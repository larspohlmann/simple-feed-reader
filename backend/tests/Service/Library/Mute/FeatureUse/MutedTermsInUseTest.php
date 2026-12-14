<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute\FeatureUse;

use App\Entity\MutedTerm;
use App\Enum\MutedTermKind;
use App\Enum\PlannedTask;
use App\Repository\MutedTermRepository;
use App\Service\Library\Mute\FeatureUse\MutedTermsInUse;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;

final class MutedTermsInUseTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    public function testNamesTheMutedTermsTask(): void
    {
        self::assertSame([PlannedTask::MutedTerms], $this->check()->plannedTasks());
    }

    public function testMutedTermsAreNotInUseWithoutATerm(): void
    {
        self::assertFalse($this->check()->isInUse());
    }

    public function testMutedTermsAreInUseForATermStillBackfilling(): void
    {
        $term = $this->persistMutedTerm($this->user('muted@example.test'), MutedTermKind::Words, 'Bayern');
        $term->startBackfillUpTo(10);
        $this->entityManager->flush();

        self::assertTrue($this->check()->isInUse());
    }

    public function testMutedTermsAreNotInUseOnceEveryTermCaughtUp(): void
    {
        $term = $this->persistMutedTerm($this->user('muted-done@example.test'), MutedTermKind::Words, 'Bayern');
        $term->startBackfillUpTo(10);
        $term->advanceMatchedUpTo(10);
        $this->entityManager->flush();

        self::assertFalse($this->check()->isInUse());
    }

    private function check(): MutedTermsInUse
    {
        $terms = $this->entityManager->getRepository(MutedTerm::class);
        self::assertInstanceOf(MutedTermRepository::class, $terms);

        return new MutedTermsInUse($terms);
    }
}
