<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\Feed;
use App\Enum\FeedLanguage;
use App\Enum\SourceFormat;
use App\Service\Operations\Backup\Dto\BackupLine\FeedLine;
use App\Service\Social\Social\Model\ExportedSubscriptionModel;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FeedLineTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testItWritesTheExportedAddressAndFormatOverTheFeedsOwn(): void
    {
        $feed = new Feed('https://one.example/feed.xml');
        $feed->setSiteUrl('https://one.example');
        $feed->setTitle('One');
        $feed->setFaviconUrl('https://one.example/favicon.ico');
        $feed->recordTraits($feed->getTraits()->withLanguage(FeedLanguage::German));
        $exported = new ExportedSubscriptionModel(
            BackupLineRecords::subscription($feed),
            'https://one.example/rss',
            SourceFormat::XML,
        );

        self::assertSame(
            '{"kind":"feed","url":"https://one.example/rss","siteUrl":"https://one.example","title":"One",'
            . '"description":null,"faviconUrl":"https://one.example/favicon.ico","imageUrl":null,'
            . '"sourceFormat":"xml","language":"de"}',
            self::lines()->formatLine(FeedLine::fromSubscription($exported)),
        );
    }
}
