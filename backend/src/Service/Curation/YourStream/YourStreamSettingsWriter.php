<?php

declare(strict_types=1);

namespace App\Service\Curation\YourStream;

use App\Entity\User;
use App\Entity\YourStreamSettings;
use App\Entity\YourStreamTuning;
use App\Repository\YourStreamSettingsRepository;
use App\Repository\YourStreamStateRepository;
use App\Service\Library\Search\Membership\SettledCeiling;
use Doctrine\ORM\EntityManagerInterface;

final readonly class YourStreamSettingsWriter
{
    public function __construct(
        private YourStreamSettingsRepository $streamSettings,
        private YourStreamStateRepository $states,
        private SettledCeiling $ceiling,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(User $user, YourStreamTuning $tuning): void
    {
        $settings = $this->streamSettings->findForUser($user);
        if (null === $settings) {
            $this->entityManager->persist(new YourStreamSettings($user, $tuning));
        } else {
            $this->skipThePauseWhenSwitchedOn($user, $settings->getTuning(), $tuning);
            $settings->changeTuning($tuning);
        }
        $this->entityManager->flush();
    }

    /** The sweep skips a disabled account, so its mark jumps past the pause: switching on is no backfill (#2594). */
    private function skipThePauseWhenSwitchedOn(User $user, YourStreamTuning $before, YourStreamTuning $after): void
    {
        if ($before->isEnabled() || !$after->isEnabled()) {
            return;
        }
        $this->states->findForUser($user)?->skipMatchingTo($this->ceiling->readSettledCeiling());
    }
}
