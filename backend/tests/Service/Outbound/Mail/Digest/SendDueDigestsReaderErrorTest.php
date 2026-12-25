<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Entity\DigestSettings;
use App\Entity\User;
use App\Enum\DigestCadence;
use App\Repository\EntryListRepository;
use App\Service\Library\Search\DigestSource\SavedSearchDigestSource;
use App\Service\Operations\Settings\PublicBaseUrl\PublicBaseUrlInterface;
use App\Service\Outbound\Mail\Digest\DigestComposer;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\DigestMailer\DigestMailerInterface;
use App\Service\Outbound\Mail\Digest\DigestRecipients\DigestRecipientsInterface;
use App\Service\Outbound\Mail\Digest\DigestSchedule;
use App\Service\Outbound\Mail\Digest\Model\DigestSweepReportModel;
use App\Service\Outbound\Mail\Digest\SendDueDigests;
use App\Service\Outbound\Mail\MailCapability;
use App\Service\Outbound\Mail\MailSendingSettings\MailSendingSettingsInterface;
use App\Tests\DbTestCase;
use App\Tests\Support\ClosedEntityManager;
use App\Tests\Support\FixedPublicBaseUrl;
use App\Tests\Support\InMemoryMailFailureRecorder;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\SavedSearchMatchFixture;
use App\Tests\Support\ScriptedDigestSource;
use App\Tests\Support\SeedsDigestReaders;
use App\Tests\Support\StoredUserSettings;
use Symfony\Component\Clock\MockClock;

/** An error for one reader, in anything but the transport, leaves the others their mail. */
final class SendDueDigestsReaderErrorTest extends DbTestCase
{
    use SeedsDigestReaders;

    private const string NOW = '2026-08-28T09:30:00Z';
    private const string OCCURRENCE = '2026-08-28T08:00:00Z';

    private DigestSettings $failing;
    private DigestSettings $healthy;
    private RecordingLogger $logger;
    private InMemoryMailFailureRecorder $health;
    private ClosedEntityManager $sweepEntityManager;
    private \RuntimeException $failure;
    private bool $sourceWorks = false;

    /** @var list<DigestSettings> */
    private array $mailed = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::getContainer()->set(PublicBaseUrlInterface::class, new FixedPublicBaseUrl('https://reader.example'));
        $this->failing = $this->dueSettingsWithOneMatch($this->verifiedUser());
        $this->healthy = $this->dueSettingsWithOneMatch($this->verifiedUser());
        $this->logger = new RecordingLogger();
        $this->health = new InMemoryMailFailureRecorder();
        $this->sweepEntityManager = new ClosedEntityManager($this->entityManager);
        $this->failure = new \RuntimeException('the source broke');
    }

    public function testTheReaderAfterTheFailingOneGetsTheMail(): void
    {
        $report = $this->sweep()->run();

        self::assertSame([$this->healthy], $this->mailed);
        self::assertEquals(new DigestSweepReportModel(2, 1, 0), $report);
    }

    public function testTheFailingReaderKeepsTheLastSendAndIsLogged(): void
    {
        $this->sweep()->run();

        $this->entityManager->refresh($this->failing);
        self::assertNull($this->failing->getLastSentAt());
        self::assertSame(
            [[
                'level' => 'error',
                'message' => 'Digest failed for user {userId}; the next run tries again.',
                'context' => ['userId' => $this->failing->getUser()->requireId(), 'exception' => $this->failure],
            ]],
            $this->logger->records,
        );
    }

    public function testTheNextRunMailsTheFailingReaderOnceTheSourceWorks(): void
    {
        $this->sweep()->run();
        $this->mailed = [];
        $this->sourceWorks = true;

        $report = $this->sweep()->run();

        self::assertSame([$this->failing], $this->mailed);
        self::assertSame(1, $report->sent);
        $this->entityManager->refresh($this->failing);
        self::assertEquals(new \DateTimeImmutable(self::OCCURRENCE), $this->failing->getLastSentAt());
    }

    public function testAClosedEntityManagerStopsTheSweep(): void
    {
        $report = $this->sweep($this->sweepEntityManager->close(...))->run();

        self::assertSame([], $this->mailed);
        self::assertEquals(new DigestSweepReportModel(1, 0, 0), $report);
        self::assertCount(1, $this->logger->records);
        // No later send cleared it: a failed reader is not a failing mail server.
        self::assertSame([], $this->health->recordedFailures());
    }

    /** @param (\Closure(): void)|null $beforeTheError */
    private function sweep(?\Closure $beforeTheError = null): SendDueDigests
    {
        $recipients = $this->createStub(DigestRecipientsInterface::class);
        $recipients->method('findWithDigestEnabled')->willReturn([$this->failing, $this->healthy]);
        $mailer = $this->createStub(DigestMailerInterface::class);
        $mailer->method('send')->willReturnCallback(function (DigestSettings $settings): void {
            $this->mailed[] = $settings;
        });
        $mailSettings = $this->createStub(MailSendingSettingsInterface::class);
        $mailSettings->method('isSendingEnabled')->willReturn(true);

        return new SendDueDigests(
            $recipients,
            new DigestSchedule('UTC'),
            $this->composerThatFailsForTheFailingReader($beforeTheError),
            $mailer,
            new MailCapability($mailSettings),
            new MockClock(self::NOW),
            $this->sweepEntityManager,
            $this->logger,
            $this->health,
        );
    }

    /** @param (\Closure(): void)|null $beforeTheError */
    private function composerThatFailsForTheFailingReader(?\Closure $beforeTheError): DigestComposer
    {
        $source = new ScriptedDigestSource(function (int $userId) use ($beforeTheError): void {
            if ($this->sourceWorks || $userId !== $this->failing->getUser()->requireId()) {
                return;
            }
            if (null !== $beforeTheError) {
                $beforeTheError();
            }

            throw $this->failure;
        });

        return new DigestComposer(
            [$source, self::getContainer()->get(SavedSearchDigestSource::class)],
            self::getContainer()->get(EntryListRepository::class),
            self::getContainer()->get(DigestLinkBuilder::class),
        );
    }

    /** Daily cadence, send hour 8, never sent, so it is due at NOW. */
    private function dueSettingsWithOneMatch(User $user): DigestSettings
    {
        (new SavedSearchMatchFixture($this->entityManager))
            ->oneMatch($user, 'rust', new \DateTimeImmutable('2026-08-28T08:30:00Z'));

        $settings = StoredUserSettings::digest($this->entityManager, $user);
        $settings->setEnabled(true);
        $settings->setCadence(DigestCadence::Daily);
        $settings->setSendHour(8);
        $this->entityManager->flush();

        return $settings;
    }
}
