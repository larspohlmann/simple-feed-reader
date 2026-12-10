<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Tests\Support\FindsConsoleCommands;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CheckCatalogUrlsCommandTest extends KernelTestCase
{
    use FindsConsoleCommands;

    private function tester(MockHttpClient $client): CommandTester
    {
        self::bootKernel();
        self::getContainer()->set('catalog.rot_check.http_client', $client);
        return new CommandTester($this->findCommand('app:catalog:check-urls'));
    }

    public function testExitsNonZeroWhenAUrlDoesNotServeAFeed(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '<html lang="en"><body>not a feed</body></html>',
            ['response_headers' => ['content-type' => ['text/html']]],
        ));

        $tester = $this->tester($client);
        $tester->execute(['--limit' => '1']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('not a feed', $tester->getDisplay());
        self::assertStringContainsString('1 of 1 catalog URLs need attention', $tester->getDisplay());
    }

    public function testExitsZeroWhenEveryCheckedUrlServesAFeed(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '<?xml version="1.0"?><rss version="2.0"><channel><title>x</title></channel></rss>',
            ['response_headers' => ['content-type' => ['application/rss+xml']]],
        ));

        $tester = $this->tester($client);
        $tester->execute(['--limit' => '2']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('All 2 catalog URLs still serve a feed.', $tester->getDisplay());
    }

    /**
     * The feed tag sits at byte 0 of the body, with nothing ahead of it to
     * absorb an off-by-one: reading from offset 1 instead of 0 would drop
     * the leading `<` and turn a healthy feed into a reported failure.
     */
    public function testATagAtTheVeryStartOfTheBodyStillCountsAsAFeed(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '<rss version="2.0"><channel><title>x</title></channel></rss>',
        ));

        $tester = $this->tester($client);
        $tester->execute(['--limit' => '1']);

        self::assertSame(0, $tester->getStatusCode());
    }

    public function testAFeedTagPastTheByteLimitButWithinTheCharacterLimitIsStillFound(): void
    {
        $multiByteFiller = str_repeat('é', 2000);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            $multiByteFiller . '<rss version="2.0"><channel><title>x</title></channel></rss>',
        ));

        $tester = $this->tester($client);
        $tester->execute(['--limit' => '1']);

        self::assertSame(0, $tester->getStatusCode());
    }

    public function testALimitOfZeroStillChecksOneUrl(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '<rss version="2.0"><channel><title>x</title></channel></rss>',
        ));

        $tester = $this->tester($client);
        $tester->execute(['--limit' => '0']);

        self::assertStringContainsString('All 1 catalog URLs still serve a feed.', $tester->getDisplay());
    }

    public function testReportsATransportFailureAsBroken(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '',
            ['error' => 'Could not resolve host: rotten.example'],
        ));

        $tester = $this->tester($client);
        $tester->execute(['--limit' => '1']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Could not resolve host', $tester->getDisplay());
    }
}
