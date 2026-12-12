<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Content\LinkCard\EntryCardWriter;
use App\Service\Content\LinkCard\FederatedLinkSource\FederatedLinkSourceInterface;
use App\Service\Content\LinkCard\PageCardReader\PageCardReader;
use App\Service\Content\LinkCard\PageCardReader\PageCardReaderInterface;
use App\Service\Content\LinkCard\PostedUrlCheck;
use App\Service\Content\LinkCard\QuotedPostSource\QuotedPostSourceInterface;
use App\Service\Content\LinkCard\ShareLinkCards;
use App\Service\Content\LinkCard\ShareTargetReader;
use App\Service\Content\Reader\PageHeadFetcher;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Sanitize\EntrySanitizer;
use App\Service\Foundation\Sanitize\TrailingBlankRemover;
use App\Service\Library\Search\Index\SearchIndexWriter\SearchIndexWriterInterface;
use App\Service\Outbound\Fetch\DnsResolver\DnsResolverInterface;
use App\Service\Outbound\Fetch\EgressProxySource\EgressProxySourceInterface;
use App\Service\Outbound\Fetch\IpValidator;
use App\Service\Outbound\Fetch\Model\ProxyConfigModel;
use App\Service\Outbound\Fetch\UrlGuard;
use App\Tests\Service\Library\Search\RecordingSearchIndexWriter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** ShareLinkCards over a test HTTP client or a stubbed page-card reader, wired as the container wires it. */
final class ShareLinkCardsWiring
{
    private function __construct()
    {
    }

    public static function build(
        EntityManagerInterface $entityManager,
        HttpClientInterface $client,
        ClockInterface $clock,
        SearchIndexWriterInterface $indexWriter = new RecordingSearchIndexWriter(),
    ): ShareLinkCards {
        return self::reading(
            new PageCardReader(self::headFetcher($client)),
            $entityManager,
            $clock,
            indexWriter: $indexWriter,
        );
    }

    public static function reading(
        PageCardReaderInterface $reader,
        EntityManagerInterface $entityManager,
        ClockInterface $clock,
        LoggerInterface $logger = new NullLogger(),
        SearchIndexWriterInterface $indexWriter = new RecordingSearchIndexWriter(),
        QuotedPostSourceInterface $quotedPosts = new StubQuotedPostSource(),
        FederatedLinkSourceInterface $federatedLinks = new StubFederatedLinkSource(),
    ): ShareLinkCards {
        return new ShareLinkCards(
            new ShareTargetReader(
                $reader,
                $quotedPosts,
                new PostedUrlCheck($reader, $logger),
                $federatedLinks,
                $logger,
            ),
            self::cardWriter($entityManager),
            PostEnrichers::enrichments($entityManager),
            PostEnrichers::linkCards($entityManager),
            PostEnrichers::sharedLinkWriter($entityManager),
            $entityManager,
            ArrivedEntriesWiring::buildRewritten($entityManager, $clock, $indexWriter),
            new NaiveUtcClock($clock),
        );
    }

    public static function cardWriter(EntityManagerInterface $entityManager): EntryCardWriter
    {
        return new EntryCardWriter(
            PostEnrichers::entryLinks($entityManager),
            new EntrySanitizer(new TrailingBlankRemover()),
        );
    }

    /** Answers every URL with an HTML page titled "Card for <url>". */
    public static function titledPages(): MockHttpClient
    {
        return new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse(
            '<html lang="en"><head><title>Card for ' . $url . '</title></head></html>',
            ['response_headers' => ['content-type' => 'text/html']],
        ));
    }

    public static function headFetcher(HttpClientInterface $client): PageHeadFetcher
    {
        $everyHostIsPublic = new class implements DnsResolverInterface {
            public function resolve(string $hostname): array
            {
                return ['93.184.216.34'];
            }
        };
        $noEgressProxy = new class implements EgressProxySourceInterface {
            public function egressProxy(): ?ProxyConfigModel
            {
                return null;
            }
        };

        return new PageHeadFetcher(FetchWiring::pageLanding(FetchWiring::redirectFollower(
            $client,
            $noEgressProxy,
            new UrlGuard($everyHostIsPublic, new IpValidator()),
        )));
    }
}
