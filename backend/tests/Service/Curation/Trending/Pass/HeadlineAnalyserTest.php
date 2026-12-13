<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Pass;

use App\Enum\FeedLanguage;
use App\Service\Curation\Trending\Model\EntryAnalysisModel;
use App\Service\Curation\Trending\Model\EntryLinksModel;
use App\Service\Curation\Trending\Model\WindowEntryModel;
use App\Service\Curation\Trending\Model\WindowLinkCardModel;
use App\Service\Curation\Trending\Pass\HeadlineAnalyser;
use App\Service\Curation\Trending\Pass\SharedArticles;
use App\Tests\Support\StemmingWiring;
use App\Tests\Support\TrendingWiring;
use PHPUnit\Framework\TestCase;

final class HeadlineAnalyserTest extends TestCase
{
    private const array GOLDEN = [
        '{"texts":[[["der",["der"]],["polizeieinsatz",["polizeieinsatz","polizei","einsatz"]],["legt",["legt"]],'
            . '["hamburg",["hamburg"]],["lahm",["lahm"]]],[],[],[]],"articleLanguage":null}',
        '{"texts":[[["dockworkers",["dockwork"]],["strike",["strike"]],["hamburg",["hamburg"]]],[],'
            . '[["ferries",["ferri"]],["stop",["stop"]],["running",["run"]]],[]],"articleLanguage":null}',
        '{"texts":[[["lesenswert",["lesenswert"]]],[["harbour",["harbour"]],["strike",["strike"]],["stops",["stop"]],'
            . '["the",["the"]],["ferries",["ferri"]]],[],[["the",["the"]],["dockworkers",["dockwork"]],'
            . '["walked",["walk"]],["out",["out"]],["monday",["monday"]],["morning",["morn"]],["after",["after"]],'
            . '["talks",["talk"]],["with",["with"]],["port",["port"]],["authority",["author"]],["broke",["broke"]],'
            . '["down",["down"]],["and",["and"]],["ferries",["ferri"]],["across",["across"]],["river",["river"]],'
            . '["stopped",["stop"]],["running",["run"]],["until",["until"]],["union",["union"]],["city",["citi"]],'
            . '["agree",["agre"]]]],"articleLanguage":"en"}',
    ];

    private HeadlineAnalyser $analyser;
    private SharedArticles $sharedArticles;

    protected function setUp(): void
    {
        $this->analyser = new HeadlineAnalyser(StemmingWiring::equivalents(), self::analysedAt());
        $this->sharedArticles = new SharedArticles(TrendingWiring::cardLanguage());
    }

    public function testTheAnalysisOfTheFixtureEntriesIsUnchanged(): void
    {
        foreach (self::GOLDEN as $index => $expectedPayload) {
            self::assertSame(
                $expectedPayload,
                $this->analyse($index)->toStoredPayload(),
                'The entry analysis changed its output: bump EntryAnalysisInput::VERSION, then update this golden.',
            );
        }
    }

    public function testACompoundKeepsItsPartsAndASeedKeepsItsStem(): void
    {
        [$title] = $this->analyse(0)->texts;

        self::assertContains(['polizeieinsatz', ['polizeieinsatz', 'polizei', 'einsatz']], $title);
        self::assertContains('der', array_column($title, 0), 'the seed is dropped by the window, not here');
    }

    public function testABodyThatRepeatsItsTitleIsReadFromAfterTheTitle(): void
    {
        [$title, , $body] = $this->analyse(1)->texts;

        self::assertSame([], array_intersect(array_column($title, 0), array_column($body, 0)));
    }

    public function testAPostReadsItsCardInTheGuessedArticleLanguage(): void
    {
        $analysis = $this->analyse(2);

        self::assertSame(FeedLanguage::English, $analysis->articleLanguage);
        self::assertNotSame([], $analysis->texts[1]);
        self::assertNotSame([], $analysis->texts[3]);
    }

    public function testAnEntryWithoutACardHasNoArticleTexts(): void
    {
        $analysis = $this->analyse(0);

        self::assertNull($analysis->articleLanguage);
        self::assertSame([[], []], [$analysis->texts[1], $analysis->texts[3]]);
    }

    public function testEachWordIsListedOnceInFirstSeenOrder(): void
    {
        $entry = self::entry(1, FeedLanguage::English, 'Storm, storm and more storm', false, 'Storm warning');

        [$title, , $body] = $this->analyser->analyse($entry, null)->texts;

        self::assertSame(['storm', 'and', 'more'], array_column($title, 0));
        self::assertSame(['storm', 'warning'], array_column($body, 0));
    }

    public function testTheAnalysisCarriesTheAnalysersTime(): void
    {
        self::assertEquals(self::analysedAt(), $this->analyse(0)->analysedAt);
    }

    private function analyse(int $index): EntryAnalysisModel
    {
        $entry = self::fixtures()[$index];

        return $this->analyser->analyse($entry, $this->sharedArticles->buildArticle($entry));
    }

    /** @return list<WindowEntryModel> */
    private static function fixtures(): array
    {
        return [
            self::entry(1, FeedLanguage::German, 'Der Polizeieinsatz legt Hamburg lahm', false, null),
            self::entry(
                2,
                FeedLanguage::English,
                'Dockworkers strike in Hamburg',
                true,
                '<p>Dockworkers strike in Hamburg as ferries stop running</p>',
            ),
            new WindowEntryModel(
                3,
                30,
                FeedLanguage::German,
                'Lesenswert',
                false,
                null,
                new \DateTimeImmutable('2031-05-14 09:00:00', new \DateTimeZone('UTC')),
                new EntryLinksModel(null, null, new WindowLinkCardModel(
                    7,
                    hash('sha256', 'https://outlet.example/harbour-strike'),
                    'https://outlet.example/harbour-strike',
                    'Harbour strike stops the ferries',
                    'The dockworkers walked out on Monday morning after talks with the port authority broke down,'
                        . ' and the ferries across the river stopped running until the union and the city agree.',
                    'Outlet',
                    null,
                )),
            ),
        ];
    }

    private static function entry(
        int $id,
        FeedLanguage $language,
        string $title,
        bool $titleDerived,
        ?string $summary,
    ): WindowEntryModel {
        return new WindowEntryModel(
            $id,
            $id * 10,
            $language,
            $title,
            $titleDerived,
            $summary,
            new \DateTimeImmutable('2031-05-14 09:00:00', new \DateTimeZone('UTC')),
            new EntryLinksModel(null, null, null),
        );
    }

    private static function analysedAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2031-05-14 12:00:00', new \DateTimeZone('UTC'));
    }
}
