<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use App\Service\Content\Reader\ArticleExtractor\ArticleExtractorInterface;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\Reader\Model\PagePreviewModel;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

trait ReaderEndpointFixtures
{
    // The reader limiter counts in a FILESYSTEM pool that outlives the run, so a prior case's spend would trip a 429.
    protected function clearReaderRateLimiter(): void
    {
        self::bootKernel();
        $rateLimiterCache = self::getContainer()->get('test.cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterCache);
        $rateLimiterCache->clear();
        self::ensureKernelShutdown();
    }

    private function spendReaderBudget(User $user): void
    {
        $readerLimiter = self::getContainer()->get('limiter.reader');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $readerLimiter);
        $readerLimiter->create('user-' . $user->requireId())->consume(60);
    }

    private function spendOfflineReaderBudget(User $user): void
    {
        $offlineReaderLimiter = self::getContainer()->get('limiter.offline_reader');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $offlineReaderLimiter);
        $offlineReaderLimiter->create('user-' . $user->requireId())->consume(300);
    }

    /**
     * @param array<string, string>                            $headers
     * @param array{url: string, token?: string, for?: string} $body
     */
    private function postToReader(KernelBrowser $client, array $headers, array $body): void
    {
        $this->postJsonBody($client, '/api/reader', $body, $headers);
    }

    private static function okResult(string $url, ?PagePreviewModel $preview = null): ExtractionResultModel
    {
        return ExtractionResultModel::ok(
            url: $url,
            title: 'Extracted',
            byline: null,
            siteName: 'Example',
            contentHtml: '<p>Body</p>',
            excerpt: null,
            preview: $preview,
        );
    }

    private function installFake(): FakeArticleExtractor
    {
        $fake = new FakeArticleExtractor();
        self::getContainer()->set(ArticleExtractorInterface::class, $fake);

        return $fake;
    }
}
