<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending;

use App\Entity\Entry;
use App\Entity\LinkCard;
use App\Entity\LinkCardContent;
use App\Enum\FeedLanguage;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Service\Curation\Trending\Model\StoryBuildModel;
use App\Service\Curation\Trending\Pass\TrendingRun;
use App\Service\Curation\Trending\TrendingGrouping;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Tests\DbTestCase;
use App\Tests\Support\SharedLinks;
use App\Tests\Support\TrendingFixtures;
use App\Tests\Support\TrendingWiring;
use Symfony\Component\ErrorHandler\BufferingLogger;

final class TrendingGroupingTest extends DbTestCase
{
    private const string HEADLINE = 'Lighthouse keepers strike along the northern coast';
    private const string BUILT_AT = '2031-05-14 12:00:00';
    private const string LATER = '2031-05-14 12:02:00';

    private TrendingFixtures $fixtures;

    private TrendingGrouping $grouping;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new TrendingFixtures($this->entityManager);
        $this->grouping = TrendingWiring::grouping($this->entityManager);
    }

    public function testAWindowBuiltFromStoredAnalysesLinksAndGroupsLikeOneBuiltFromText(): void
    {
        $this->portStrike();

        $fresh = $this->grouping->collect($this->build());
        $stored = $this->grouping->collect($this->build());

        self::assertNotSame([], $this->grouping->groups($fresh));
        self::assertEquals(self::sortedLinks($fresh), self::sortedLinks($stored));
        self::assertEquals($this->grouping->groups($fresh), $this->grouping->groups($stored));
    }

    public function testAWindowMixingStoredAndFreshAnalysesGroupsLikeOneBuiltFromText(): void
    {
        $this->portStrike();

        $fresh = $this->grouping->collect($this->build());
        $this->deleteAnalysesOfEveryOtherEntry();

        self::assertEquals(
            $this->grouping->groups($fresh),
            $this->grouping->groups($this->grouping->collect($this->build())),
        );
    }

    public function testEveryWindowEntryIsStoredAfterACollect(): void
    {
        $this->portStrike();

        $run = $this->grouping->collect($this->build());

        self::assertSame(
            array_fill(0, $run->entryCount(), self::BUILT_AT),
            $this->entityManager->getConnection()->fetchFirstColumn('SELECT analysed_at FROM trending_entry_analysis'),
        );
    }

    public function testAMatchingAnalysisIsNotRewritten(): void
    {
        $article = $this->article();
        $this->grouping->collect($this->build());

        $this->grouping->collect($this->build(self::LATER));

        self::assertSame(self::BUILT_AT, $this->storedColumn('analysed_at', $article));
    }

    public function testAChangedTitleIsAnalysedAgain(): void
    {
        $article = $this->article();
        $this->grouping->collect($this->build());
        $firstHash = $this->storedColumn('input_hash', $article);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE entry SET title = ? WHERE id = ?',
            ['Lighthouse keepers end their strike', $article->requireId()],
        );

        $run = $this->grouping->collect($this->build(self::LATER));

        self::assertNotSame($firstHash, $this->storedColumn('input_hash', $article));
        self::assertSame(self::LATER, $this->storedColumn('analysed_at', $article));
        self::assertSame([$article->requireId()], $run->timeline->collectArrivedAfter(self::instant(self::BUILT_AT)));
    }

    public function testAStoredPayloadThatDoesNotDecodeIsAnalysedAgainAndOverwritten(): void
    {
        $article = $this->article();
        $this->grouping->collect($this->build());
        $this->entityManager->getConnection()->executeStatement("UPDATE trending_entry_analysis SET payload = 'x'");

        $this->grouping->collect($this->build(self::LATER));

        self::assertTrue(json_validate($this->storedColumn('payload', $article)));
        self::assertSame(self::LATER, $this->storedColumn('analysed_at', $article));
    }

    public function testAnAnalysisSaveTheDatabaseRefusesLeavesTheCollectWhole(): void
    {
        // A MySQL trigger is DDL: its implicit commit would end the test's isolating transaction.
        $this->skipUnlessSqlite();
        $this->portStrike();
        $logger = new BufferingLogger();
        $this->refuseAnalysisSaves();

        try {
            $run = TrendingWiring::grouping($this->entityManager, $logger)->collect($this->build());
        } finally {
            $this->entityManager->getConnection()->executeStatement('DROP TRIGGER trending_entry_analysis_refused');
        }

        self::assertSame(6, $run->entryCount());
        $connection = $this->entityManager->getConnection();
        self::assertFalse($connection->fetchOne('SELECT entry_id FROM trending_entry_analysis'));
        self::assertSame(['warning'], array_column($logger->cleanLogs(), 0));
    }

    public function testOnlyEntriesCreatedOrAnalysedAfterTheLastBuildArrive(): void
    {
        $this->portStrike();
        $this->grouping->collect($this->build());
        $arrived = $this->fixtures->entry($this->fixtures->feed('late'), 'Hafenstreik endet', '2031-05-14 12:01:00');
        $this->fixtures->flush();

        $run = $this->grouping->collect($this->build(self::LATER));

        self::assertSame([$arrived->requireId()], $run->timeline->collectArrivedAfter(self::instant(self::BUILT_AT)));
    }

    public function testTheRunCarriesTheWindowStartItReadFrom(): void
    {
        self::assertSame('2031-05-13 12:00:00', $this->collect()->since->format('Y-m-d H:i:s'));
    }

    public function testTheRunCarriesTheReadersLanguage(): void
    {
        $this->fixtures->owner()->setLocale('fr');
        $this->fixtures->flush();

        self::assertSame(FeedLanguage::French, $this->collect()->readerLanguage);
    }

    public function testAnUnknownLocaleCarriesNoReaderLanguage(): void
    {
        $this->fixtures->owner()->setLocale('pt');
        $this->fixtures->flush();

        self::assertNull($this->collect()->readerLanguage);
    }

    public function testAPostSharingAStoryCardTakesTheCardsHeadlineAndSite(): void
    {
        $article = $this->article();
        $post = $this->postCarding('https://www.shared.example/2031/lighthouse', self::HEADLINE);

        $run = $this->collect();

        self::assertArrayHasKey($article->requireId(), $run->headlines->sharedWeightsWithEarlier($post->requireId()));
        self::assertSame('shared.example', $run->readMember($post->requireId())->articleSite);
    }

    public function testAPostWhoseCardNamesNoStoryTakesNeitherItsTextNorItsSite(): void
    {
        $this->article();
        $post = $this->postCarding('https://shared.example/', self::HEADLINE);

        $run = $this->collect();

        self::assertSame([], $run->headlines->sharedWeightsWithEarlier($post->requireId()));
        self::assertNull($run->readMember($post->requireId())->articleSite);
    }

    public function testAnArticleEntryTakesItsOwnSite(): void
    {
        $article = $this->article();

        self::assertSame('outlet.example', $this->collect()->readMember($article->requireId())->articleSite);
    }

    public function testAPostAndItsCardKeepLinkingByTheCardsUrl(): void
    {
        $article = $this->article();
        $post = $this->postCarding('https://outlet.example/lighthouse', 'Unrelated words entirely');

        self::assertSame(
            [[$article->requireId(), $post->requireId()]],
            $this->collect()->collectEntriesSharingAKey(),
        );
    }

    public function testCardsLinkByTheStoredHash(): void
    {
        $article = $this->article();
        $post = $this->postCarding('https://elsewhere.example/copy', 'Unrelated words entirely');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE shared_link SET url_hash = ? WHERE url = ?',
            [(new UrlNormalizer())->hash('https://outlet.example/lighthouse'), 'https://elsewhere.example/copy'],
        );

        self::assertSame(
            [[$article->requireId(), $post->requireId()]],
            $this->collect()->collectEntriesSharingAKey(),
        );
    }

    public function testAResolvedShortLinkSharesTheOutletsUrl(): void
    {
        $article = $this->article();
        $post = $this->postCarding('https://n.pr/x', 'Unrelated words entirely');
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE shared_link_resolution SET status = 'resolved', resolved_url = ?, resolved_url_hash = ?",
            ['https://outlet.example/lighthouse', (new UrlNormalizer())->hash('https://outlet.example/lighthouse')],
        );

        $run = $this->collect();

        self::assertSame([[$article->requireId(), $post->requireId()]], $run->collectEntriesSharingAKey());
        self::assertSame('outlet.example', $run->readMember($post->requireId())->articleSite);
    }

    public function testAMemberCarriesItsCardsLink(): void
    {
        $this->article();
        $post = $this->postCarding('https://outlet.example/lighthouse', self::HEADLINE);

        $run = $this->collect();

        self::assertSame(
            $this->entityManager->getConnection()->fetchOne('SELECT shared_link_id FROM link_card'),
            $run->readMember($post->requireId())->sharedLinkId,
        );
    }

    private function article(): Entry
    {
        $entry = $this->fixtures->article(
            $this->fixtures->feed('outlet'),
            self::HEADLINE,
            '2031-05-14 08:00:00',
            'https://outlet.example/lighthouse',
        );
        $this->fixtures->flush();

        return $entry;
    }

    private function postCarding(string $cardUrl, string $cardTitle): Entry
    {
        $post = $this->fixtures->entry(
            $this->fixtures->feed('poster', SocialNetwork::Mastodon),
            'Worth a read',
            '2031-05-14 09:00:00',
        );
        $this->fixtures->flush();
        $this->entityManager->persist(
            new LinkCard(
                $post,
                0,
                SharedLinks::of($this->entityManager, new LinkCardContent($cardUrl, $cardTitle, null, null, 'Shared')),
            ),
        );
        $this->entityManager->flush();

        return $post;
    }

    private function portStrike(): void
    {
        $this->fixtures->outlets(FeedLanguage::German, [
            '2031-05-14 07:00:00' => 'Hafenstreik legt Hamburg lahm',
            '2031-05-14 08:00:00' => 'Hafenstreik in Hamburg: Terminals lahm',
            '2031-05-14 09:00:00' => 'Hamburg: Hafenstreik macht Terminals lahm',
            '2031-05-14 09:30:00' => 'Hafenarbeiterstreik: Hamburger Terminals stehen still',
            '2031-05-14 10:30:00' => 'Neue Brücke über die Elbe eröffnet',
        ]);
        $this->postCarding('https://www.shared.example/2031/hafenstreik', 'Hafenstreik legt Hamburg lahm');
    }

    private function refuseAnalysisSaves(): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'CREATE TRIGGER trending_entry_analysis_refused BEFORE INSERT ON trending_entry_analysis'
            . " BEGIN SELECT RAISE(ABORT, 'refused'); END",
        );
    }

    private function deleteAnalysesOfEveryOtherEntry(): void
    {
        $connection = $this->entityManager->getConnection();
        $entryIds = $connection->fetchFirstColumn('SELECT entry_id FROM trending_entry_analysis ORDER BY entry_id');
        foreach ($entryIds as $index => $entryId) {
            if ($index % 2 === 0) {
                $connection->executeStatement('DELETE FROM trending_entry_analysis WHERE entry_id = ?', [$entryId]);
            }
        }
    }

    private function storedColumn(string $column, Entry $entry): string
    {
        $value = $this->entityManager->getConnection()->fetchOne(
            \sprintf('SELECT %s FROM trending_entry_analysis WHERE entry_id = ?', $column),
            [$entry->requireId()],
        );
        self::assertIsString($value);

        return $value;
    }

    /** @return array<string, float> link strength by entry pair */
    private static function sortedLinks(TrendingRun $run): array
    {
        $strengths = [];
        foreach (TrendingWiring::storyLinks()->between($run) as $link) {
            $strengths[$link->pairKey()] = $link->strength;
        }
        ksort($strengths);

        return $strengths;
    }

    private function build(string $builtAt = self::BUILT_AT): StoryBuildModel
    {
        return StoryBuildModel::fromBuiltAt(
            $this->fixtures->owner()->requireId(),
            TrendingWindow::Day,
            self::instant($builtAt),
        );
    }

    private static function instant(string $naiveUtc): \DateTimeImmutable
    {
        return new \DateTimeImmutable($naiveUtc, new \DateTimeZone('UTC'));
    }

    private function collect(): TrendingRun
    {
        return $this->grouping->collect($this->build());
    }
}
