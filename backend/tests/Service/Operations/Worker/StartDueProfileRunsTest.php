<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Worker;

use App\Entity\ProfileRun;
use App\Entity\ProfileSettingsValues;
use App\Enum\ProfileRunTrigger;
use App\Enum\RunStatus;
use App\Repository\ProfileRunRepository;
use App\Service\Curation\Recommendation\Settings\RecommendationSettingsWriter;
use App\Service\Foundation\RunVerdict\Model\RunVerdict;
use App\Service\Operations\Worker\StartDueProfileRuns;
use App\Tests\DbTestCase;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;

final class StartDueProfileRunsTest extends DbTestCase
{
    use SeedsUsers;

    public function testAFiringStartsTheDueAccountsRunWithoutAdvancingIt(): void
    {
        $owner = $this->user('start-due-profile-runs@example.test');
        RecommendationRunFixtures::fromContainer(self::getContainer())->seedReadyAiSettingsFor($owner, 'qwen3-14b');
        /** @var RecommendationSettingsWriter $writer */
        $writer = self::getContainer()->get(RecommendationSettingsWriter::class);
        $writer->saveProfileSettings($owner, new ProfileSettingsValues(12, null, 40, 80));

        /** @var StartDueProfileRuns $task */
        $task = self::getContainer()->get(StartDueProfileRuns::class);
        self::assertSame(RunVerdict::Worked, $task());

        /** @var ProfileRunRepository $profileRuns */
        $profileRuns = $this->entityManager->getRepository(ProfileRun::class);
        $started = $profileRuns->findActiveForUser($owner);
        self::assertNotNull($started);
        self::assertSame(ProfileRunTrigger::Scheduled, $started->getTrigger());
        self::assertSame(RunStatus::Pending, $started->getStatus());
    }

    public function testAFiringWithNoDueAccountHasNothingDue(): void
    {
        /** @var StartDueProfileRuns $task */
        $task = self::getContainer()->get(StartDueProfileRuns::class);

        self::assertSame(RunVerdict::NothingDue, $task());
    }
}
