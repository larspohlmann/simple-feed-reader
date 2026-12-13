<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Model;

use App\Enum\FeedLanguage;
use App\Service\Curation\Trending\Model\EntryAnalysisModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryAnalysisModelTest extends TestCase
{
    public function testThePayloadRoundTripsEveryWordStemAndTheArticleLanguage(): void
    {
        $analysis = new EntryAnalysisModel(
            [[['hafenstreik', ['hafenstreik', 'hafen', 'streik']], ['2024', ['2024']]], [], [['lahm', ['lahm']]], []],
            FeedLanguage::German,
            self::at('2031-05-14 12:00:00'),
        );

        $restored = EntryAnalysisModel::fromStoredPayload($analysis->toStoredPayload(), $analysis->analysedAt);

        self::assertEquals($analysis, $restored);
    }

    public function testAnAnalysisWithoutAnArticleLanguageRoundTrips(): void
    {
        $analysis = new EntryAnalysisModel([[['storm', ['storm']]], [], [], []], null, self::at('2031-05-14 12:00:00'));

        $restored = EntryAnalysisModel::fromStoredPayload($analysis->toStoredPayload(), $analysis->analysedAt);

        self::assertEquals($analysis, $restored);
    }

    public function testThePayloadHoldsTheTextsAndTheArticleLanguage(): void
    {
        $analysis = new EntryAnalysisModel(
            [[['2024', ['2024']]], [], [], [['grève', ['grev']]]],
            FeedLanguage::French,
            self::at('2031-05-14 12:00:00'),
        );

        self::assertSame(
            '{"texts":[[["2024",["2024"]]],[],[],[["grève",["grev"]]]],"articleLanguage":"fr"}',
            $analysis->toStoredPayload(),
        );
    }

    public function testAPayloadThatIsNotAnAnalysisIsRefused(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        EntryAnalysisModel::fromStoredPayload('{"texts":[[]]}', self::at('2031-05-14 12:00:00'));
    }

    #[DataProvider('payloadsThatAreNotAnalyses')]
    public function testEveryMalformedPayloadIsRefused(string $payload): void
    {
        $this->expectException(\UnexpectedValueException::class);

        EntryAnalysisModel::fromStoredPayload($payload, self::at('2031-05-14 12:00:00'));
    }

    /** @return iterable<string, array{string}> */
    public static function payloadsThatAreNotAnalyses(): iterable
    {
        yield 'not JSON' => ['{"texts":'];
        yield 'not an object' => ['[]'];
        yield 'no article language' => ['{"texts":[[],[],[],[]]}'];
        yield 'an unknown article language' => ['{"texts":[[],[],[],[]],"articleLanguage":"xx"}'];
        yield 'an article language that is not a string' => ['{"texts":[[],[],[],[]],"articleLanguage":7}'];
        yield 'texts keyed by word' => ['{"texts":{"a":[],"b":[],"c":[],"d":[]},"articleLanguage":null}'];
        yield 'five texts' => ['{"texts":[[],[],[],[],[]],"articleLanguage":null}'];
        yield 'a text that is not a list' => ['{"texts":["storm",[],[],[]],"articleLanguage":null}'];
        yield 'a word without stems' => ['{"texts":[[["storm"]],[],[],[]],"articleLanguage":null}'];
        yield 'a word with no stem' => ['{"texts":[[["storm",[]]],[],[],[]],"articleLanguage":null}'];
        yield 'a word that is a number' => ['{"texts":[[[2024,["2024"]]],[],[],[]],"articleLanguage":null}'];
        yield 'a stem that is a number' => ['{"texts":[[["2024",[2024]]],[],[],[]],"articleLanguage":null}'];
        yield 'stems keyed by word' => ['{"texts":[[["storm",{"a":"storm"}]],[],[],[]],"articleLanguage":null}'];
        yield 'a word pair keyed by name' => [
            '{"texts":[[{"w":"storm","s":["storm"]}],[],[],[]],"articleLanguage":null}',
        ];
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }
}
