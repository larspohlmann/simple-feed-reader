<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\DigestSettings;
use App\Entity\User;
use App\Enum\DigestCadence;

trait SeedsDigestReaders
{
    private function verifiedUser(): User
    {
        $user = $this->unverifiedUser();
        $user->markEmailVerified(new \DateTimeImmutable('2026-07-02T00:00:00Z'));
        $user->approve(new \DateTimeImmutable('2026-07-02T00:00:00Z'));

        return $user;
    }

    private function unverifiedUser(): User
    {
        $email = \sprintf('digest-%s@example.com', uniqid('', true));
        $user = new User($email, new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /** Daily at 8, so at 09:30 on 2026-08-28 the occurrence is 08:00 that day. */
    private function dueSettings(User $user, ?\DateTimeImmutable $lastSentAt): DigestSettings
    {
        $settings = StoredUserSettings::digest($this->entityManager, $user);
        $settings->setEnabled(true);
        $settings->setCadence(DigestCadence::Daily);
        $settings->setSendHour(8);
        $settings->setLastSentAt($lastSentAt);

        return $settings;
    }

    private function givenOneMatch(
        User $user,
        \DateTimeImmutable $effectiveDate = new \DateTimeImmutable('2026-08-28T08:30:00Z'),
    ): void {
        (new SavedSearchMatchFixture($this->entityManager))->oneMatch($user, 'rust', $effectiveDate);
    }
}
