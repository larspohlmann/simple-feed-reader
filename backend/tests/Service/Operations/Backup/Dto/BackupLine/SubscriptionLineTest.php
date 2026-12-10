<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\Tag;
use App\Enum\InclusionSurface;
use App\Enum\SourceFormat;
use App\Service\Operations\Backup\Dto\BackupLine\SubscriptionLine;
use App\Service\Social\Social\Model\ExportedSubscriptionModel;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SubscriptionLineTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testItWritesItsSettingsAndItsTagsInPositionOrder(): void
    {
        $user = BackupLineRecords::user();
        $subscription = BackupLineRecords::subscription(new Feed('https://one.example/feed.xml'));
        $subscription->setCustomTitle('Mine');
        $subscription->setPosition(3);
        $subscription->setMarkedReadUntil(new \DateTimeImmutable('2026-08-01T02:00:00+02:00'));
        $subscription->changeInclusions(new InclusionChange(forYou: false));
        $subscription->changeInclusions(new InclusionChange(trending: false));
        $subscription->addTag(new Tag($user, 'Reading'), 1);
        $subscription->addTag(new Tag($user, 'Science'), 0);
        $exported = new ExportedSubscriptionModel($subscription, 'https://one.example/rss', SourceFormat::XML);

        self::assertSame(
            '{"kind":"subscription","feedUrl":"https://one.example/rss","customTitle":"Mine","position":3,'
            . '"markedReadUntil":"2026-08-01T00:00:00+00:00","createdAt":"2026-07-01T00:00:00+00:00",'
            . '"tags":[{"name":"Science","position":0},{"name":"Reading","position":1}],'
            . '"includeInAllItems":true,"includeInForYou":false,"includeInSavedSearches":true,'
            . '"includeInTrending":false,"includeInYourStream":true}',
            self::lines()->formatLine(SubscriptionLine::fromSubscription($exported)),
        );
    }

    public function testAnOlderLineTakesYourStreamFromForYou(): void
    {
        $line = self::parseSubscription([
            'kind' => 'subscription', 'feedUrl' => 'https://one.example/rss', 'customTitle' => null, 'position' => 0,
            'markedReadUntil' => null, 'createdAt' => '2026-07-01T00:00:00+00:00', 'tags' => [],
            'includeInForYou' => false,
        ]);

        self::assertFalse($line->inclusions->isIncludedIn(InclusionSurface::YourStream));
    }

    public function testALineRoundTripsYourStreamApartFromForYou(): void
    {
        $subscription = BackupLineRecords::subscription(new Feed('https://one.example/feed.xml'));
        $subscription->changeInclusions(new InclusionChange(forYou: true, yourStream: false));
        $exported = new ExportedSubscriptionModel($subscription, 'https://one.example/rss', SourceFormat::XML);

        $encoded = self::lines()->formatLine(SubscriptionLine::fromSubscription($exported));
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($encoded, true, flags: \JSON_THROW_ON_ERROR);
        $line = self::parseSubscription($decoded);

        self::assertTrue($line->inclusions->isIncludedIn(InclusionSurface::ForYou));
        self::assertFalse($line->inclusions->isIncludedIn(InclusionSurface::YourStream));
    }

    /** @param array<string, mixed> $decoded */
    private static function parseSubscription(array $decoded): SubscriptionLine
    {
        $line = self::lines()->parseLine($decoded);
        self::assertInstanceOf(SubscriptionLine::class, $line);

        return $line;
    }
}
