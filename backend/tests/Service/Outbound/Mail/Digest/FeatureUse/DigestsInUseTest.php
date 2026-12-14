<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest\FeatureUse;

use App\Enum\PlannedTask;
use App\Repository\DigestSettingsRepository;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Outbound\Mail\Digest\FeatureUse\DigestsInUse;
use App\Service\Outbound\Mail\MailCapability;
use App\Service\Outbound\Mail\MailSendingSettings\MailSendingSettingsInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;

final class DigestsInUseTest extends DbTestCase
{
    use SeedsUsers;

    public function testNamesTheDigestsTask(): void
    {
        self::assertSame([PlannedTask::Digests], $this->check(true)->plannedTasks());
    }

    public function testDigestsAreNotInUseWhileMailIsOffEvenWithADigestOn(): void
    {
        $this->accountWithDigestOn();

        self::assertFalse($this->check(false)->isInUse());
    }

    public function testDigestsAreInUseWithMailOnAndOneDigestOn(): void
    {
        $this->accountWithDigestOn();

        self::assertTrue($this->check(true)->isInUse());
    }

    public function testDigestsAreNotInUseWithMailOnAndNoDigestOn(): void
    {
        $this->user('digest-off@example.com');

        self::assertFalse($this->check(true)->isInUse());
    }

    private function accountWithDigestOn(): void
    {
        $user = $this->user('digest-on@example.com');
        $user->markEmailVerified(new \DateTimeImmutable('2026-07-01 10:00:00'));
        $this->repository()->forUser($user)->setEnabled(true);
        $this->entityManager->flush();
    }

    private function repository(): DigestSettingsRepository
    {
        $repository = self::getContainer()->get(DigestSettingsRepository::class);
        self::assertInstanceOf(DigestSettingsRepository::class, $repository);

        return $repository;
    }

    private function check(bool $mailEnabled): DigestsInUse
    {
        $settings = $this->createStub(MailSendingSettingsInterface::class);
        $settings->method('isSendingEnabled')->willReturn($mailEnabled);
        $clock = self::getContainer()->get(NaiveUtcClock::class);
        self::assertInstanceOf(NaiveUtcClock::class, $clock);

        return new DigestsInUse(new MailCapability($settings), $this->repository(), $clock);
    }
}
