<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\EntryTraits;
use App\Entity\Label;
use App\Entity\Rule;
use App\Enum\EntryTrait;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\RuleAction;
use App\Enum\RuleConditionKind;
use App\Enum\SidebarStyle;
use App\Enum\SocialNetwork;
use App\Enum\Theme;
use App\Service\Library\Rule\Model\RuleConditionModel;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Operations\Backup\AccountLineNormalizer;
use App\Service\Operations\Backup\Dto\BackupLine\AccountLine;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Service\Operations\Backup\Model\RuleLineModel;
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

    public function testAnOlderBackupLeavesShortsShown(): void
    {
        $line = self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true]);

        self::assertEquals(new EntryTraits(), $line->reading->hiddenTraits);
    }

    public function testItRestoresTheHiddenTraitsItKnows(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'hiddenTraits' => ['podcast', 'youtube_short'],
        ]);

        self::assertEquals(EntryTraits::fromTraits(EntryTrait::YouTubeShort), $line->reading->hiddenTraits);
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

    public function testRulesDropWhatCouldNotBeSaved(): void
    {
        $line = self::parseRules([
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'mute'],
            ['kind' => 'phrase', 'term' => 'unknown kind', 'action' => 'mute'],
            ['kind' => 'words', 'term' => '   ', 'action' => 'mute'],
            ['kind' => 'words', 'term' => str_repeat('x', Rule::TERM_MAX_LENGTH + 1), 'action' => 'mute'],
            ['kind' => 'words', 'term' => "tab\tinside", 'action' => 'mute'],
            ['kind' => 'words', 'term' => '(G+)', 'action' => 'mute'],
            ['kind' => 'words', 'term' => '*', 'action' => 'mute'],
            ['kind' => 'title', 'term' => 'a?', 'action' => 'mute'],
            ['kind' => 'account', 'term' => '(g+)', 'action' => 'mute'],
            ['kind' => 'words', 'action' => 'mute'],
            ['kind' => 5, 'term' => 'not a kind', 'action' => 'mute'],
            'not an object',
            ['kind' => 'words', 'term' => ' ' . str_repeat('y', Rule::TERM_MAX_LENGTH) . ' ', 'action' => 'mute'],
        ]);

        self::assertEquals([
            self::muteForAllFeeds(RuleConditionKind::Words, '(g+)'),
            self::muteForAllFeeds(RuleConditionKind::Words, str_repeat('y', Rule::TERM_MAX_LENGTH)),
        ], $line->rules);
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('unusableResults')]
    public function testARuleWithAnUnusableResultIsDropped(array $result): void
    {
        $line = self::parseRules([
            ['kind' => 'words', 'term' => 'unusable', ...$result],
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'mute'],
        ]);

        self::assertEquals([self::muteForAllFeeds(RuleConditionKind::Words, '(g+)')], $line->rules);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableResults(): iterable
    {
        yield 'no action' => [[]];
        yield 'an unknown action' => [['action' => 'archive']];
        yield 'an action that is no string' => [['action' => 5]];
        yield 'a mute with a label' => [['action' => 'mute', 'label' => 'Work']];
        yield 'a label rule without a label' => [['action' => 'label']];
        yield 'a label rule with a blank label' => [['action' => 'label', 'label' => '  ']];
        yield 'a label that is no string' => [['action' => 'label', 'label' => 5]];
        yield 'a label that is too long' => [
            ['action' => 'label', 'label' => str_repeat('é', Label::NAME_MAX_LENGTH + 1)],
        ];
    }

    public function testALabelRuleNamesItsLabelTrimmed(): void
    {
        $longest = str_repeat('é', Label::NAME_MAX_LENGTH);

        $line = self::parseRules([
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'label', 'label' => ' Work '],
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'label', 'label' => $longest],
        ]);

        $condition = new RuleConditionModel(RuleConditionKind::Words, '(g+)');
        self::assertEquals([
            new RuleLineModel($condition, null, RuleAction::Label, 'Work'),
            new RuleLineModel($condition, null, RuleAction::Label, $longest),
        ], $line->rules);
    }

    public function testOneConditionIsKeptOncePerResult(): void
    {
        $line = self::parseRules([
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'mute'],
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'label', 'label' => 'Work'],
            ['kind' => 'words', 'term' => '(G+)', 'action' => 'label', 'label' => 'Work'],
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'label', 'label' => 'Private'],
            ['kind' => 'words', 'term' => '(G+)', 'action' => 'mute'],
        ]);

        self::assertSame(
            [null, 'Work', 'Private'],
            array_map(static fn (RuleLineModel $rule): ?string => $rule->labelName, $line->rules),
        );
    }

    public function testATermOfExactlyTheMaximumLengthInMultibyteCharactersIsKept(): void
    {
        $term = str_repeat('é', Rule::TERM_MAX_LENGTH);

        $line = self::parseRules([['kind' => 'words', 'term' => $term, 'action' => 'mute']]);

        self::assertEquals([self::muteForAllFeeds(RuleConditionKind::Words, $term)], $line->rules);
    }

    public function testAnAccountRuleWithALeadingAtIsADuplicateOfTheBareOne(): void
    {
        $line = self::parseRules([
            ['kind' => 'account', 'term' => '@Alice@mastodon.social', 'action' => 'mute'],
            ['kind' => 'account', 'term' => 'alice@mastodon.social', 'action' => 'mute'],
        ]);

        self::assertEquals(
            [self::muteForAllFeeds(RuleConditionKind::Account, '@Alice@mastodon.social')],
            $line->rules,
        );
    }

    public function testOnlyTheFirstHundredUsableRulesAreKept(): void
    {
        $rules = array_map(
            static fn (int $index): array => 0 === $index % 2
                ? ['kind' => 'words', 'term' => 'term ' . $index, 'action' => 'mute']
                : ['kind' => 'words', 'term' => 'term ' . $index, 'action' => 'label', 'label' => 'Work'],
            range(1, RuleEditor::RULES_PER_USER + 1),
        );

        $line = self::parseRules([['kind' => 'account', 'term' => 'no handle!', 'action' => 'mute'], ...$rules]);

        self::assertCount(RuleEditor::RULES_PER_USER, $line->rules);
        self::assertSame('term ' . RuleEditor::RULES_PER_USER, array_last($line->rules)?->condition->term);
    }

    public function testAFileWithoutRulesRestoresNone(): void
    {
        self::assertSame([], self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true])->rules);
        self::assertSame([], self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'rules' => 'not a list',
        ])->rules);
        self::assertSame([], self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => 'not a list',
        ])->rules);
    }

    public function testAnOlderFilesMutedTermsRestoreAsMuteRules(): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [
                ['kind' => 'words', 'term' => '(g+)'],
                ['kind' => 'words', 'term' => 'one feed', 'feeds' => ['https://one.example/feed.xml']],
                'not an object',
            ],
        ]);

        self::assertEquals([
            self::muteForAllFeeds(RuleConditionKind::Words, '(g+)'),
            new RuleLineModel(
                new RuleConditionModel(RuleConditionKind::Words, 'one feed'),
                ['https://one.example/feed.xml'],
                RuleAction::Mute,
            ),
        ], $line->rules);
    }

    /** @param list<array<string, string>> $rules */
    #[DataProvider('rulesBesideMutedTerms')]
    public function testAFileWithBothUsesItsRules(array $rules): void
    {
        $line = self::parseAccount([
            'locale' => 'de',
            'scrapeFallbackEnabled' => true,
            'mutedTerms' => [['kind' => 'words', 'term' => 'older']],
            'rules' => $rules,
        ]);

        self::assertSame(
            array_column($rules, 'term'),
            array_map(static fn (RuleLineModel $rule): string => $rule->condition->term, $line->rules),
        );
    }

    /** @return iterable<string, array{list<array<string, string>>}> */
    public static function rulesBesideMutedTerms(): iterable
    {
        yield 'one rule' => [[['kind' => 'words', 'term' => 'newer', 'action' => 'mute']]];
        yield 'no rule' => [[]];
    }

    public function testRulesRoundTrip(): void
    {
        $encoded = self::lines()->formatLine(self::parseRules([
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'mute'],
            ['kind' => 'account', 'term' => '@name@host', 'action' => 'label', 'label' => 'Work'],
            ['kind' => 'title', 'term' => '(g+)', 'feeds' => [], 'action' => 'label', 'label' => 'Work'],
        ]));

        self::assertStringEndsWith(
            ',"rules":[{"kind":"words","term":"(g+)","action":"mute"},'
            . '{"kind":"account","term":"@name@host","action":"label","label":"Work"},'
            . '{"kind":"title","term":"(g+)","feeds":[],"action":"label","label":"Work"}]}',
            $encoded,
        );
    }

    public function testTheFeedsOfARuleAreRead(): void
    {
        $line = self::parseRules([
            ['kind' => 'words', 'term' => 'one feed', 'feeds' => ['https://one.example/feed.xml'], 'action' => 'mute'],
            ['kind' => 'words', 'term' => 'none left', 'feeds' => [], 'action' => 'mute'],
            ['kind' => 'words', 'term' => 'all feeds', 'action' => 'mute'],
        ]);

        self::assertSame(
            [['https://one.example/feed.xml'], [], null],
            array_map(static fn (RuleLineModel $rule): ?array => $rule->feedUrls, $line->rules),
        );
    }

    #[DataProvider('feedsThatAreNoListOfAddresses')]
    public function testARuleWhoseFeedsAreNoListOfAddressesIsDropped(mixed $feeds): void
    {
        $line = self::parseRules([
            ['kind' => 'words', 'term' => 'unreadable feeds', 'feeds' => $feeds, 'action' => 'mute'],
            ['kind' => 'words', 'term' => '(g+)', 'action' => 'mute'],
        ]);

        self::assertEquals([self::muteForAllFeeds(RuleConditionKind::Words, '(g+)')], $line->rules);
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
        $line = self::parseRules([
            ['kind' => 'words', 'term' => 'spoiler', 'action' => 'mute'],
            ['kind' => 'words', 'term' => 'spoiler', 'action' => 'mute'],
        ]);

        self::assertEquals([self::muteForAllFeeds(RuleConditionKind::Words, 'spoiler')], $line->rules);
    }

    private static function muteForAllFeeds(RuleConditionKind $kind, string $term): RuleLineModel
    {
        return new RuleLineModel(new RuleConditionModel($kind, $term), null, RuleAction::Mute);
    }

    /** @param list<mixed> $rules */
    private static function parseRules(array $rules): AccountLine
    {
        return self::parseAccount(['locale' => 'de', 'scrapeFallbackEnabled' => true, 'rules' => $rules]);
    }

    /** @param array<string, mixed> $fields */
    private static function parseAccount(array $fields): AccountLine
    {
        return self::lines()->requireLine(AccountLine::class, ['kind' => 'account'] + $fields);
    }
}
