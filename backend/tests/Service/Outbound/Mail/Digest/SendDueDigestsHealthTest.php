<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Enum\MailKind;
use App\Repository\MailSendFailureRepository;
use App\Service\Outbound\Mail\Digest\DigestMailer\DigestMailerInterface;
use App\Service\Outbound\Mail\Digest\DigestRecipients\DigestRecipientsInterface;
use App\Service\Outbound\Mail\Digest\DigestSchedule;
use App\Service\Outbound\Mail\Digest\SendDueDigests;
use App\Service\Outbound\Mail\MailCapability;
use App\Service\Outbound\Mail\MailFailureRecorder\MailDeliveryHealth;
use App\Service\Outbound\Mail\MailSendingSettings\MailSendingSettingsInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\BuildsDigestComposer;
use App\Tests\Support\SeedsDigestReaders;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Drives SendDueDigests::sendAndAdvance()'s catch and success branches against the real MailDeliveryHealth and its
 * repository, so the digest path is proven to persist and clear failure rows.
 */
final class SendDueDigestsHealthTest extends DbTestCase
{
    use BuildsDigestComposer;

    use SeedsDigestReaders;

    private const string NOW = '2026-08-28T09:30:00Z';

    private DigestRecipientsInterface&Stub $recipients;
    private MailSendFailureRepository $failures;
    private MailDeliveryHealth $health;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recipients = $this->createStub(DigestRecipientsInterface::class);

        /** @var MailSendFailureRepository $failures */
        $failures = self::getContainer()->get(MailSendFailureRepository::class);
        $this->failures = $failures;
        /** @var MailDeliveryHealth $health */
        $health = self::getContainer()->get(MailDeliveryHealth::class);
        $this->health = $health;
    }

    public function testAFailedDigestSendIsRecorded(): void
    {
        $user = $this->verifiedUser();
        $settings = $this->dueSettings($user, lastSentAt: null);
        $this->givenOneMatch($user);
        $this->recipients->method('findWithDigestEnabled')->willReturn([$settings]);

        $mailer = $this->createStub(DigestMailerInterface::class);
        $mailer->method('send')->willThrowException(new TransportException('SMTP is down'));

        $this->sweep($mailer)->run();

        self::assertSame(1, $this->failures->countAll());
        self::assertSame($user->getEmail(), $this->failures->recent(1)[0]->getRecipient());
        self::assertSame('SMTP is down', $this->failures->recent(1)[0]->getErrorDetail());
    }

    public function testASuccessfulDigestSendClearsPriorFailures(): void
    {
        $this->health->recordFailure(MailKind::Digest, 'old@example.test', 'earlier outage');

        $user = $this->verifiedUser();
        $settings = $this->dueSettings($user, lastSentAt: null);
        $this->givenOneMatch($user);
        $this->recipients->method('findWithDigestEnabled')->willReturn([$settings]);

        $mailer = $this->createMock(DigestMailerInterface::class);
        $mailer->expects($this->once())->method('send');

        $this->sweep($mailer)->run();

        self::assertSame(0, $this->failures->countAll());
    }

    private function sweep(DigestMailerInterface $mailer): SendDueDigests
    {
        return new SendDueDigests(
            $this->recipients,
            new DigestSchedule('UTC'),
            $this->digestComposer(),
            $mailer,
            $this->mailCapability(),
            new MockClock(self::NOW),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            $this->health,
        );
    }

    private function mailCapability(): MailCapability
    {
        $settings = $this->createStub(MailSendingSettingsInterface::class);
        $settings->method('isSendingEnabled')->willReturn(true);

        return new MailCapability($settings);
    }
}
