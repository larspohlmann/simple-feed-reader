<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\MutedTerm;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\MutedTermKind;
use App\Enum\ReadingWidth;
use App\Enum\SidebarStyle;
use App\Enum\SocialNetwork;
use App\Enum\Theme;
use App\Service\Library\Mute\Model\MutedTermDefinitionModel;
use App\Service\Library\Mute\MutedTermEditor;
use App\Service\Operations\Backup\AccountLineNormalizer;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\MutedTermLineModel;
use App\Service\Sourcing\FeedDirectory\Model\FeedDirectoryScopeModel;
use App\Tests\Support\SerializesBackupLines;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AccountLineNormalizerTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testAnOlderBackupSharesEverything(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertTrue($line->sharingEnabled);
        self::assertSame([], $line->hiddenShareTargets);
    }

    public function testAnOlderBackupShowsTrending(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertTrue($line->reading->trendingEnabled);
    }

    public function testItReadsTrending(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'trendingEnabled' => false]);

        self::assertFalse($line->reading->trendingEnabled);
    }

    public function testAnOlderBackupAsksBeforeMarkingRead(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertTrue($line->reading->confirmMarkRead);
    }

    public function testItReadsTheMarkReadConfirmation(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'confirmMarkRead' => false]);

        self::assertFalse($line->reading->confirmMarkRead);
    }

    public function testAnOlderBackupLeavesTheArticleLinkMenuOff(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertFalse($line->reading->articleLinkMenu);
    }

    public function testItReadsTheArticleLinkMenu(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'articleLinkMenu' => true]);

        self::assertTrue($line->reading->articleLinkMenu);
    }

    public function testAnOlderBackupHasNoFeedDirectoryScope(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertEquals(new FeedDirectoryScopeModel([], []), $line->feedDirectoryScope);
    }

    public function testItReadsTheFeedDirectoryScope(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'feedDirectoryScope' => ['countries' => ['DE', 'AT'], 'languages' => ['de']],
        ]);

        self::assertSame(['DE', 'AT'], $line->feedDirectoryScope->countries);
        self::assertSame(['de'], $line->feedDirectoryScope->languages);
    }

    public function testAHalfScopeRestoresAsNoScope(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'feedDirectoryScope' => ['countries' => ['DE'], 'languages' => []],
        ]);

        self::assertEquals(new FeedDirectoryScopeModel([], []), $line->feedDirectoryScope);
    }

    public function testItReadsSharing(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'sharingEnabled' => false,
            'hiddenShareTargets' => ['facebook', 'x'],
        ]);

        self::assertFalse($line->sharingEnabled);
        self::assertSame(['facebook', 'x'], $line->hiddenShareTargets);
    }

    public function testAnOlderBackupRemembersShares(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertTrue($line->rememberShares);
    }

    public function testItReadsTheRememberSharesSetting(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'rememberShares' => false,
        ]);

        self::assertFalse($line->rememberShares);
    }

    public function testItReadsTheMagazineStyle(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'magazineStyle' => 'airy',
        ]);

        self::assertSame(MagazineStyle::Airy, $line->reading->magazineStyle);
    }

    public function testAMissingMagazineStyleFallsBackToBoxed(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(MagazineStyle::Boxed, $line->reading->magazineStyle);
    }

    public function testAnInvalidMagazineStyleFallsBackToBoxed(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'magazineStyle' => 'sideways',
        ]);

        self::assertSame(MagazineStyle::Boxed, $line->reading->magazineStyle);
    }

    public function testItReadsTheSidebarStyle(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'sidebarStyle' => 'airy',
        ]);

        self::assertSame(SidebarStyle::Airy, $line->reading->sidebarStyle);
    }

    public function testAMissingSidebarStyleFallsBackToBoxed(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(SidebarStyle::Boxed, $line->reading->sidebarStyle);
    }

    public function testAnInvalidSidebarStyleFallsBackToBoxed(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'sidebarStyle' => 'sideways',
        ]);

        self::assertSame(SidebarStyle::Boxed, $line->reading->sidebarStyle);
    }

    public function testANonStringSidebarStyleIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Field "sidebarStyle" is missing or not a string.');

        self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'sidebarStyle' => 5]);
    }

    public function testItReadsTheTheme(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'theme' => 'classic',
        ]);

        self::assertSame(Theme::Classic, $line->reading->theme);
    }

    public function testAMissingThemeFallsBackToGraphite(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(Theme::Graphite, $line->reading->theme);
    }

    public function testAnInvalidThemeFallsBackToGraphite(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'theme' => 'sepia',
        ]);

        self::assertSame(Theme::Graphite, $line->reading->theme);
    }

    public function testANonStringThemeIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Field "theme" is missing or not a string.');

        self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'theme' => 5]);
    }

    public function testItReadsTheHandedness(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'handedness' => 'left',
        ]);

        self::assertSame(Handedness::Left, $line->reading->handedness);
    }

    public function testAMissingHandednessFallsBackToRight(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(Handedness::Right, $line->reading->handedness);
    }

    public function testAnInvalidHandednessFallsBackToRight(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'handedness' => 'both',
        ]);

        self::assertSame(Handedness::Right, $line->reading->handedness);
    }

    public function testItReadsTheReadingWidth(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'readingWidth' => 'wide',
        ]);

        self::assertSame(ReadingWidth::Wide, $line->reading->readingWidth);
    }

    public function testAMissingReadingWidthFallsBackToStandard(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame(ReadingWidth::Standard, $line->reading->readingWidth);
    }

    public function testAnUnknownReadingWidthFallsBackToStandard(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'readingWidth' => 'huge',
        ]);

        self::assertSame(ReadingWidth::Standard, $line->reading->readingWidth);
    }

    /** An older backup's `recommendationSettings` object is ignored, not rejected: the format does not carry it. */
    public function testALegacyRecommendationSettingsBlockIsIgnored(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => false,
            'magazineStyle' => 'airy',
            'recommendationSettings' => ['guidancePrompt' => 'Only long reads.', 'batchCount' => 3],
        ]);

        self::assertSame('de', $line->locale);
        self::assertFalse($line->reading->scrapeFallbackEnabled);
        self::assertSame(MagazineStyle::Airy, $line->reading->magazineStyle);
    }

    public function testANetworkListedTwiceIsIncludedOnce(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'savedSearchIncludedNetworks' => ['bluesky', 'bluesky', 'mastodon'],
        ]);

        self::assertSame(
            [SocialNetwork::Bluesky, SocialNetwork::Mastodon],
            $line->networks->savedSearchIncludedNetworks,
        );
    }

    public function testARestoreKeepsLemmy(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'savedSearchIncludedNetworks' => ['bluesky', 'lemmy', 'myspace'],
        ]);

        self::assertSame([SocialNetwork::Bluesky, SocialNetwork::Lemmy], $line->networks->savedSearchIncludedNetworks);
    }

    public function testAForYouExcludedNetworkListedTwiceIsExcludedOnce(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'forYouExcludedNetworks' => ['mastodon', 'mastodon', 'bluesky'],
        ]);

        self::assertSame(
            [SocialNetwork::Mastodon, SocialNetwork::Bluesky],
            $line->networks->excludedFrom(InclusionSurface::ForYou),
        );
    }

    public function testAnAllItemsExcludedNetworkListedTwiceIsExcludedOnce(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'allItemsExcludedNetworks' => ['bluesky', 'bluesky', 'mastodon'],
        ]);

        self::assertSame(
            [SocialNetwork::Bluesky, SocialNetwork::Mastodon],
            $line->networks->excludedFrom(InclusionSurface::AllItems),
        );
    }

    public function testALineWithoutAllItemsExclusionsExcludesNoNetwork(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame([], $line->networks->excludedFrom(InclusionSurface::AllItems));
    }

    public function testATrendingExcludedNetworkListedTwiceIsExcludedOnce(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'trendingExcludedNetworks' => ['mastodon', 'mastodon'],
        ]);

        self::assertSame([SocialNetwork::Mastodon], $line->networks->excludedFrom(InclusionSurface::Trending));
    }

    public function testALineWithoutTrendingExclusionsExcludesNoNetwork(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertSame([], $line->networks->excludedFrom(InclusionSurface::Trending));
    }

    public function testAnOlderAccountLineExcludesFromYourStreamWhatForYouExcluded(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'forYouExcludedNetworks' => ['bluesky'],
        ]);

        self::assertSame([SocialNetwork::Bluesky], $line->networks->excludedFrom(InclusionSurface::YourStream));
    }

    public function testAYourStreamExclusionRoundTripsOnItsOwn(): void
    {
        $encoded = self::lines()->formatLine(self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'forYouExcludedNetworks' => [],
            'yourStreamExcludedNetworks' => ['mastodon'],
        ]));
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($encoded, true, flags: \JSON_THROW_ON_ERROR);
        $line = self::parseAccount($decoded);

        self::assertSame(['mastodon'], $decoded['yourStreamExcludedNetworks']);
        self::assertSame([], $decoded['forYouExcludedNetworks']);
        self::assertSame([SocialNetwork::Mastodon], $line->networks->excludedFrom(InclusionSurface::YourStream));
        self::assertSame([], $line->networks->excludedFrom(InclusionSurface::ForYou));
    }

    public function testANonStringMagazineStyleIsRefused(): void
    {
        $this->expectException(InvalidBackupException::class);
        $this->expectExceptionMessage('Field "magazineStyle" is missing or not a string.');

        self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'magazineStyle' => 5]);
    }

    public function testMutedTermsDropWhatCouldNotBeSaved(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => '(g+)'],
                ['kind' => 'phrase', 'term' => 'unknown kind'],
                ['kind' => 'words', 'term' => '   '],
                ['kind' => 'words', 'term' => str_repeat('x', MutedTerm::TERM_MAX_LENGTH + 1)],
                ['kind' => 'words', 'term' => "tab\tinside"],
                ['kind' => 'words', 'term' => '(G+)'],
                ['kind' => 'words', 'term' => '*'],
                ['kind' => 'title', 'term' => 'a?'],
                ['kind' => 'account', 'term' => '(g+)'],
                ['kind' => 'words'],
                ['kind' => 5, 'term' => 'not a kind'],
                'not an object',
                ['kind' => 'words', 'term' => ' ' . str_repeat('y', MutedTerm::TERM_MAX_LENGTH) . ' '],
            ],
        ]);

        self::assertEquals([
            self::termForAllFeeds(MutedTermKind::Words, '(g+)'),
            self::termForAllFeeds(MutedTermKind::Account, '(g+)'),
            self::termForAllFeeds(MutedTermKind::Words, ' ' . str_repeat('y', MutedTerm::TERM_MAX_LENGTH) . ' '),
        ], $line->mutedTerms);
    }

    public function testAMutedTermOfExactlyTheMaximumLengthInMultibyteCharactersIsKept(): void
    {
        $term = str_repeat('é', MutedTerm::TERM_MAX_LENGTH);

        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [['kind' => 'words', 'term' => $term]],
        ]);

        self::assertEquals([self::termForAllFeeds(MutedTermKind::Words, $term)], $line->mutedTerms);
    }

    public function testAnAccountTermWithALeadingAtIsADuplicateOfTheBareOne(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'account', 'term' => '@Alice@mastodon.social'],
                ['kind' => 'account', 'term' => 'alice@mastodon.social'],
            ],
        ]);

        self::assertEquals(
            [self::termForAllFeeds(MutedTermKind::Account, '@Alice@mastodon.social')],
            $line->mutedTerms,
        );
    }

    public function testOnlyTheFirstHundredMutedTermsAreKept(): void
    {
        $terms = array_map(
            static fn (int $index): array => ['kind' => 'words', 'term' => 'term ' . $index],
            range(1, MutedTermEditor::TERMS_PER_USER + 1),
        );

        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'mutedTerms' => $terms]);

        self::assertCount(MutedTermEditor::TERMS_PER_USER, $line->mutedTerms);
        self::assertSame('term ' . MutedTermEditor::TERMS_PER_USER, array_last($line->mutedTerms)?->definition->term);
    }

    public function testAFileWithoutMutedTermsRestoresNone(): void
    {
        self::assertSame([], self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true])->mutedTerms);
        self::assertSame([], self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => 'not a list',
        ])->mutedTerms);
    }

    public function testMutedTermsRoundTripAsKindAndTerm(): void
    {
        $encoded = self::lines()->formatLine(self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => '(g+)'],
                ['kind' => 'account', 'term' => '@name@host'],
                ['kind' => 'title', 'term' => '(g+)'],
            ],
        ]));

        self::assertStringEndsWith(
            ',"mutedTerms":[{"kind":"words","term":"(g+)"},{"kind":"account","term":"@name@host"},'
            . '{"kind":"title","term":"(g+)"}]}',
            $encoded,
        );
    }

    public function testAFileWithoutFeedsRestoresTheTermForAllFeeds(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [['kind' => 'words', 'term' => '(g+)']],
        ]);

        self::assertEquals([self::termForAllFeeds(MutedTermKind::Words, '(g+)')], $line->mutedTerms);
    }

    public function testTheFeedsOfATermAreRead(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => 'one feed', 'feeds' => ['https://one.example/feed.xml']],
                ['kind' => 'words', 'term' => 'none left', 'feeds' => []],
            ],
        ]);

        self::assertSame(
            [['https://one.example/feed.xml'], []],
            array_map(static fn (MutedTermLineModel $term): ?array => $term->feedUrls, $line->mutedTerms),
        );
    }

    #[DataProvider('feedsThatAreNoListOfAddresses')]
    public function testATermWhoseFeedsAreNoListOfAddressesIsDropped(mixed $feeds): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => 'unreadable feeds', 'feeds' => $feeds],
                ['kind' => 'words', 'term' => '(g+)'],
            ],
        ]);

        self::assertEquals([self::termForAllFeeds(MutedTermKind::Words, '(g+)')], $line->mutedTerms);
    }

    /** @return iterable<string, array{mixed}> */
    public static function feedsThatAreNoListOfAddresses(): iterable
    {
        yield 'a string' => ['https://one.example/feed.xml'];
        yield 'null' => [null];
        yield 'an object' => [['first' => 'https://one.example/feed.xml']];
        yield 'a list with a number' => [['https://one.example/feed.xml', 5]];
    }

    public function testTheAccountNormalizerNormalizesNothingButAnAccountLine(): void
    {
        $this->expectException(\LogicException::class);

        new AccountLineNormalizer()->normalize(new \stdClass());
    }

    public function testTheAccountNormalizerDenormalizesNothingButAnArray(): void
    {
        $this->expectException(\LogicException::class);

        new AccountLineNormalizer()->denormalize('account', AccountLine::class);
    }

    public function testAnAccountLineReachesItsNormalizer(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => 'spoiler'],
                ['kind' => 'words', 'term' => 'spoiler'],
            ],
        ]);

        self::assertEquals([self::termForAllFeeds(MutedTermKind::Words, 'spoiler')], $line->mutedTerms);
    }

    private static function termForAllFeeds(MutedTermKind $kind, string $term): MutedTermLineModel
    {
        return new MutedTermLineModel(new MutedTermDefinitionModel($kind, $term), null);
    }

    /** @param array<string, mixed> $fields */
    private static function parseAccount(array $fields): AccountLine
    {
        return self::lines()->requireLine(AccountLine::class, ['kind' => 'account'] + $fields);
    }
}
