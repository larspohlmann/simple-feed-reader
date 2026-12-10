<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Entry;
use App\Entity\Feed;
use App\Entity\Subscription;
use App\Service\Content\Reader\ArticleExtractor\ArticleExtractorInterface;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use App\Service\Content\ReaderAudit\Exception\UnwritableFindingsFileException;
use App\Service\Content\ReaderAudit\Support\DatabaseValue;
use App\Tests\DbTestCase;
use App\Tests\Support\FakeArticleExtractor;
use App\Tests\Support\SeedsUsers;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

final class ReaderAuditCommandTest extends DbTestCase
{
    use SeedsUsers;

    /** @var list<string> */
    private array $filesToDelete = [];

    protected function tearDown(): void
    {
        foreach ($this->filesToDelete as $path) {
            @unlink($path);
        }
    }

    public function testAMalformedLimitExitsBeforeAnyFetch(): void
    {
        $this->user('audit-malformed@example.com');

        $extractor = new FakeArticleExtractor();
        self::getContainer()->set(ArticleExtractorInterface::class, $extractor);

        $tester = $this->tester();

        try {
            $tester->execute(['--user' => 'audit-malformed@example.com', '--limit' => 'abc']);
            self::fail('A malformed --limit must be refused, not passed through to the sampler.');
        } catch (InvalidOptionException) {
            self::assertSame([], $extractor->calls);
        }
    }

    public function testAnAbsentUserFallsBackToTheWidestSubscriber(): void
    {
        $entry = $this->subscribedEntries('audit-widest@example.com', 1)[0];

        $extractor = $this->extractorReturningOk((string) $entry->getUrl());
        self::getContainer()->set(ArticleExtractorInterface::class, $extractor);

        $outPath = $this->outputPath('widest');

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--entries' => (string) $entry->requireId(),
            '--out' => $outPath,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertContains($entry->getUrl(), $extractor->calls);
    }

    public function testABlankUserMeansTheWidestSubscriber(): void
    {
        $entry = $this->subscribedEntries('audit-blank-user@example.com', 1)[0];

        $extractor = $this->extractorReturningOk((string) $entry->getUrl());
        self::getContainer()->set(ArticleExtractorInterface::class, $extractor);

        $exitCode = $this->tester()->execute([
            '--user' => ' ',
            '--entries' => (string) $entry->requireId(),
            '--out' => $this->outputPath('blank-user'),
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertContains($entry->getUrl(), $extractor->calls);
    }

    public function testItDeclaresTheTenOptionsWithTheirDefaults(): void
    {
        $definition = (new Application(self::$kernel ?? self::bootKernel()))->find('app:reader:audit')->getDefinition();

        self::assertSame(1000, $definition->getOption('limit')->getDefault());
        self::assertSame(8, $definition->getOption('per-feed')->getDefault());
        self::assertSame(20260831, $definition->getOption('seed')->getDefault());
        self::assertSame(1, $definition->getOption('shards')->getDefault());
        self::assertSame(0, $definition->getOption('shard')->getDefault());
        self::assertSame('http://localhost:4200', $definition->getOption('base-url')->getDefault());
        self::assertSame('var/reader-audit/findings.jsonl', $definition->getOption('out')->getDefault());
        self::assertNull($definition->getOption('user')->getDefault());
        self::assertNull($definition->getOption('before')->getDefault());
        self::assertNull($definition->getOption('entries')->getDefault());
    }

    public function testTheDefaultShardWithTwoShardsSelectsHalfNotNone(): void
    {
        $entries = $this->subscribedEntries('audit-shard@example.com', 2);

        $extractor = $this->extractorReturningOk('https://cli.example.com/article-0');
        self::getContainer()->set(ArticleExtractorInterface::class, $extractor);

        $outPath = $this->outputPath('shard');
        $entryIds = array_map(static fn (Entry $entry): string => (string) $entry->requireId(), $entries);

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--entries' => implode(',', $entryIds),
            '--shards' => '2',
            '--out' => $outPath,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertCount(1, $extractor->calls, 'The default shard 0 keeps one of every two, not none.');
    }

    public function testTheSummaryCountsTheSampleItsDistinctFeedsAndTheShard(): void
    {
        $entries = $this->subscribedEntries('audit-summary@example.com', 2);
        self::getContainer()->set(
            ArticleExtractorInterface::class,
            $this->extractorReturningOk('https://cli.example.com/article-0'),
        );
        $entryIds = array_map(static fn (Entry $entry): string => (string) $entry->requireId(), $entries);

        $tester = $this->tester();
        $tester->execute([
            '--entries' => implode(',', $entryIds),
            '--shards' => '2',
            '--shard' => '0',
            '--out' => $this->outputPath('summary'),
        ]);

        self::assertMatchesRegularExpression(
            '/user \d+ — 2 articles sampled over 1 feeds, 1 in this shard/',
            $tester->getDisplay(),
        );
    }

    public function testTheClosingLineReportsHowManyOfTheShardCarryAMarker(): void
    {
        $entries = $this->subscribedEntries('audit-closing@example.com', 2);
        self::getContainer()->set(
            ArticleExtractorInterface::class,
            $this->extractorReturningOk('https://cli.example.com/article-0'),
        );
        $entryIds = array_map(static fn (Entry $entry): string => (string) $entry->requireId(), $entries);

        $tester = $this->tester();
        $tester->execute([
            '--entries' => implode(',', $entryIds),
            '--shards' => '2',
            '--shard' => '0',
            '--out' => $this->outputPath('closing'),
        ]);

        self::assertMatchesRegularExpression(
            '/\d+ of 1 audited articles carry at least one marker\./',
            $tester->getDisplay(),
        );
    }

    public function testAnExplicitBeforeCutoffExcludesLaterEntries(): void
    {
        $this->subscribedEntries('audit-before@example.com', 1);

        $extractor = new FakeArticleExtractor();
        self::getContainer()->set(ArticleExtractorInterface::class, $extractor);

        $outPath = $this->outputPath('before');

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--user' => 'audit-before@example.com',
            '--before' => '2020-01-01',
            '--out' => $outPath,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(
            [],
            $extractor->calls,
            'The entry was created after 2020-01-01, so an honoured cutoff excludes it.',
        );
    }

    public function testABlankPerFeedIsRefusedBeforeAnyFetch(): void
    {
        $this->subscribedEntries('audit-per-feed@example.com', 1);

        $extractor = new FakeArticleExtractor();
        self::getContainer()->set(ArticleExtractorInterface::class, $extractor);

        try {
            $this->tester()->execute([
                '--user' => 'audit-per-feed@example.com',
                '--per-feed' => ' ',
                '--out' => $this->outputPath('per-feed'),
            ]);
            self::fail('A blank --per-feed is not a number and must be refused.');
        } catch (InvalidOptionException) {
            self::assertSame([], $extractor->calls);
        }
    }

    public function testABlankOutOptionIsReportedAsUnwritableInsteadOfATypeError(): void
    {
        $entry = $this->subscribedEntries('audit-blank-out@example.com', 1)[0];

        $extractor = new FakeArticleExtractor();
        self::getContainer()->set(ArticleExtractorInterface::class, $extractor);

        $tester = $this->tester();

        try {
            $tester->execute([
                '--user' => 'audit-blank-out@example.com',
                '--entries' => (string) $entry->requireId(),
                '--out' => ' ',
            ]);
            self::fail('A blank --out must be reported as unwritable, not passed as null.');
        } catch (UnwritableFindingsFileException $refusal) {
            self::assertStringContainsString('Cannot write', $refusal->getMessage());
        }
    }

    public function testABlankBaseUrlFallsBackToAnEmptyOrigin(): void
    {
        $entry = $this->subscribedEntries('audit-blank-base@example.com', 1)[0];

        $extractor = $this->extractorReturningOk((string) $entry->getUrl());
        self::getContainer()->set(ArticleExtractorInterface::class, $extractor);

        $outPath = $this->outputPath('blank-base');

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--user' => 'audit-blank-base@example.com',
            '--entries' => (string) $entry->requireId(),
            '--out' => $outPath,
            '--base-url' => ' ',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $line = trim(file_get_contents($outPath) ?: '');
        self::assertNotSame('', $line);
        /** @var array<string, mixed> $row */
        $row = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('/?subscription=', DatabaseValue::string($row['readerLink']));
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());

        return new CommandTester($application->find('app:reader:audit'));
    }

    /** @return list<Entry> */
    private function subscribedEntries(string $email, int $count): array
    {
        $feed = new Feed('https://cli.example.com/feed-' . uniqid('', true));
        $this->entityManager->persist($feed);
        $user = $this->user($email);
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable()));

        $entries = [];
        for ($index = 0; $index < $count; ++$index) {
            $entry = new Entry(
                $feed,
                'guid-' . uniqid('', true),
                'https://cli.example.com/article-' . $index,
                'An article',
                new \DateTimeImmutable('-1 hour'),
                new \DateTimeImmutable('-1 hour'),
            );
            $this->entityManager->persist($entry);
            $entries[] = $entry;
        }
        $this->entityManager->flush();

        return $entries;
    }

    private function extractorReturningOk(string $url): FakeArticleExtractor
    {
        $extractor = new FakeArticleExtractor();
        $extractor->willReturn(ExtractionResultModel::ok($url, 'An article', null, null, '<p>Body.</p>', null));

        return $extractor;
    }

    private function outputPath(string $label): string
    {
        $path = sys_get_temp_dir() . '/reader-audit-' . $label . '-' . uniqid('', true) . '.jsonl';
        $this->filesToDelete[] = $path;

        return $path;
    }
}
