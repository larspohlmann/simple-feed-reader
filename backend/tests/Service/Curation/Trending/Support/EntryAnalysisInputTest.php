<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Trending\Support;

use App\Enum\FeedLanguage;
use App\Service\Curation\Trending\Model\EntryLinksModel;
use App\Service\Curation\Trending\Model\WindowEntryModel;
use App\Service\Curation\Trending\Model\WindowLinkCardModel;
use App\Service\Curation\Trending\Support\EntryAnalysisInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryAnalysisInputTest extends TestCase
{
    private const string CARD_URL = 'https://outlet.example/harbour-strike';
    private const string CARD_TITLE = 'Harbour strike';
    private const string CARD_DESCRIPTION = 'Dockworkers walk out';
    private const string SITE_NAME = 'Outlet';

    public function testTheHashIsStableForTheSameInputs(): void
    {
        self::assertSame(EntryAnalysisInput::buildHash(self::base()), EntryAnalysisInput::buildHash(self::base()));
    }

    #[DataProvider('changedInputs')]
    public function testEachInputChangesTheHash(WindowEntryModel $changed): void
    {
        self::assertNotSame(EntryAnalysisInput::buildHash(self::base()), EntryAnalysisInput::buildHash($changed));
    }

    /** @return iterable<string, array{WindowEntryModel}> */
    public static function changedInputs(): iterable
    {
        $card = self::card(self::CARD_URL, self::CARD_TITLE, self::CARD_DESCRIPTION, null, self::SITE_NAME);

        yield 'title' => [self::entry('Hafenstreik in Bremen', false, 'Die Häfen stehen still', null, $card)];
        yield 'title derived' => [self::entry('Hafenstreik', true, 'Die Häfen stehen still', null, $card)];
        yield 'summary' => [self::entry('Hafenstreik', false, 'Die Häfen stehen wieder', null, $card)];
        yield 'no summary' => [self::entry('Hafenstreik', false, null, null, $card)];
        yield 'language' => [
            self::entry('Hafenstreik', false, 'Die Häfen stehen still', FeedLanguage::German, $card),
        ];
        yield 'card title' => [self::withCard(
            self::card(self::CARD_URL, 'Harbour strike spreads', self::CARD_DESCRIPTION, null, self::SITE_NAME),
        )];
        yield 'card description' => [self::withCard(
            self::card(self::CARD_URL, self::CARD_TITLE, 'Dockworkers stay out', null, self::SITE_NAME),
        )];
        yield 'card without description' => [self::withCard(
            self::card(self::CARD_URL, self::CARD_TITLE, null, null, self::SITE_NAME),
        )];
        yield 'card language' => [self::withCard(
            self::card(self::CARD_URL, self::CARD_TITLE, self::CARD_DESCRIPTION, FeedLanguage::French, self::SITE_NAME),
        )];
        yield 'card site name' => [self::withCard(
            self::card(self::CARD_URL, self::CARD_TITLE, self::CARD_DESCRIPTION, null, 'Other outlet'),
        )];
        $otherUrl = 'https://outlet.example/strike';
        yield 'card url' => [self::withCard(
            self::card($otherUrl, self::CARD_TITLE, self::CARD_DESCRIPTION, null, self::SITE_NAME),
        )];
        yield 'card absent' => [self::withCard(null)];
    }

    public function testTheHashIsThirtyTwoHexCharacters(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', EntryAnalysisInput::buildHash(self::base()));
    }

    public function testAnInvalidByteInTheSummaryStillHashes(): void
    {
        $entry = self::entry('Hafenstreik', false, "Die H\xE4fen", null, null);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', EntryAnalysisInput::buildHash($entry));
    }

    private static function base(): WindowEntryModel
    {
        return self::withCard(
            self::card(self::CARD_URL, self::CARD_TITLE, self::CARD_DESCRIPTION, null, self::SITE_NAME),
        );
    }

    private static function withCard(?WindowLinkCardModel $card): WindowEntryModel
    {
        return self::entry('Hafenstreik', false, 'Die Häfen stehen still', null, $card);
    }

    private static function entry(
        string $title,
        bool $titleDerived,
        ?string $summary,
        ?FeedLanguage $language,
        ?WindowLinkCardModel $card,
    ): WindowEntryModel {
        return new WindowEntryModel(
            1,
            10,
            $language,
            $title,
            $titleDerived,
            $summary,
            new \DateTimeImmutable('2031-05-14 09:00:00', new \DateTimeZone('UTC')),
            new EntryLinksModel(null, null, $card),
        );
    }

    private static function card(
        string $url,
        string $title,
        ?string $description,
        ?FeedLanguage $language,
        string $siteName,
    ): WindowLinkCardModel {
        return new WindowLinkCardModel(7, hash('sha256', $url), $url, $title, $description, $siteName, $language);
    }
}
