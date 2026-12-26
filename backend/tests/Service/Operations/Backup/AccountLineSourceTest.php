<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\EntryTraits;
use App\Entity\Feed;
use App\Entity\NetworkExclusion;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\User;
use App\Enum\EntryTrait;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\ReadingWidth;
use App\Enum\RuleConditionKind;
use App\Enum\SidebarStyle;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Enum\Theme;
use App\Service\Operations\Backup\AccountLineSource;
use App\Tests\DbTestCase;
use App\Tests\Support\BlueskyProfiles;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\StoredUserSettings;

final class AccountLineSourceTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use SeedsUsers;

    private const string AUTHOR_FEED = 'social:bluesky:4:author:' . BlueskyProfiles::RUSTY;
    private const string AUTHOR_FEED_EXPORTED = 'https://bsky.app/profile/' . BlueskyProfiles::RUSTY . '/rss';

    public function testItWritesTheAccountsSettingsNetworkSwitchesAndRules(): void
    {
        $user = $this->user('account-line@example.com');
        $user->setLocale('de');
        $reading = StoredUserSettings::reading($this->entityManager, $user);
        $reading->setScrapeFallbackEnabled(true);
        $reading->setMagazineStyle(MagazineStyle::Airy);
        $reading->setSidebarStyle(SidebarStyle::Airy);
        $reading->setTheme(Theme::Classic);
        $reading->setHandedness(Handedness::Left);
        $reading->setReadingWidth(ReadingWidth::Wide);
        $reading->setTrendingEnabled(false);
        $reading->setConfirmingMarkRead(false);
        $reading->setArticleLinkMenuEnabled(true);
        $reading->setHiddenTraits(EntryTraits::fromTraits(EntryTrait::YouTubeShort));
        $sharing = StoredUserSettings::sharing($this->entityManager, $user);
        $sharing->setHiddenTargets(['mastodon', 'email']);
        $sharing->setRememberingShares(false);
        StoredUserSettings::feedDirectoryScope($this->entityManager, $user)->change(['DE'], ['de']);
        $this->entityManager->persist(new SavedSearchNetworkInclusion($user, SocialNetwork::Bluesky));
        $this->entityManager->persist(new NetworkExclusion($user, SocialNetwork::Bluesky, InclusionSurface::AllItems));
        $this->entityManager->persist(new NetworkExclusion($user, SocialNetwork::Mastodon, InclusionSurface::ForYou));
        $this->entityManager->persist(new NetworkExclusion($user, SocialNetwork::Mastodon, InclusionSurface::Trending));
        $this->entityManager->flush();
        $this->persistRule($user, RuleConditionKind::Words, '(g+)');
        $this->persistRule($user, RuleConditionKind::Account, '@Name@Host');
        $this->persistLabelingRule($this->labelNamed($user, 'Work'), 'review');

        self::assertSame(
            '{"kind":"account","locale":"de","scrapeFallbackEnabled":true,"magazineStyle":"airy",'
            . '"sidebarStyle":"airy","theme":"classic","handedness":"left","readingWidth":"wide","sharingEnabled":true,'
            . '"hiddenShareTargets":["mastodon","email"],'
            . '"rememberShares":false,'
            . '"trendingEnabled":false,"confirmMarkRead":false,"articleLinkMenu":true,"hiddenTraits":["youtube_short"],'
            . '"feedDirectoryScope":{"countries":["DE"],"languages":["de"]},'
            . '"savedSearchIncludedNetworks":["bluesky"],'
            . '"forYouExcludedNetworks":["mastodon"],'
            . '"allItemsExcludedNetworks":["bluesky"],'
            . '"trendingExcludedNetworks":["mastodon"],'
            . '"yourStreamExcludedNetworks":[],'
            . '"rules":[{"kind":"words","term":"(g+)","action":"mute"},'
            . '{"kind":"account","term":"@Name@Host","action":"mute"},'
            . '{"kind":"words","term":"review","action":"label","label":"Work"}]}',
            $this->source()->buildAccountLine($user),
        );
    }

    public function testAnAccountWithoutRulesWritesAnEmptyList(): void
    {
        $user = $this->user('no-rules@example.com');

        self::assertStringEndsWith(',"rules":[]}', $this->source()->buildAccountLine($user));
    }

    public function testARestrictedRuleNamesItsFeeds(): void
    {
        $user = $this->user('restricted-term@example.com');
        $first = $this->follow($user, 'https://one.example/feed.xml');
        $second = $this->follow($user, 'https://two.example/feed.xml');
        $this->follow($user, 'https://three.example/feed.xml');
        $this->persistRestrictedRule($user, RuleConditionKind::Words, '(g+)', $first, $second);
        $this->persistRule($user, RuleConditionKind::Words, 'everywhere');

        self::assertStringEndsWith(
            ',"rules":[{"kind":"words","term":"(g+)",'
            . '"feeds":["https://one.example/feed.xml","https://two.example/feed.xml"],"action":"mute"},'
            . '{"kind":"words","term":"everywhere","action":"mute"}]}',
            $this->source()->buildAccountLine($user),
        );
    }

    public function testARuleWithNoFeedLeftHasAnEmptyList(): void
    {
        $user = $this->user('no-feed-left@example.com');
        $this->persistRestrictedRule($user, RuleConditionKind::Words, '(g+)');

        self::assertStringEndsWith(
            ',"rules":[{"kind":"words","term":"(g+)","feeds":[],"action":"mute"}]}',
            $this->source()->buildAccountLine($user),
        );
    }

    public function testAnAuthorFeedIsNamedByItsPublicAddress(): void
    {
        $user = $this->user('author-term@example.com');
        $author = $this->follow($user, self::AUTHOR_FEED, SourceFormat::BLUESKY_API);
        $this->persistRestrictedRule($user, RuleConditionKind::Words, '(g+)', $author);

        self::assertStringEndsWith(
            ',"rules":[{"kind":"words","term":"(g+)","feeds":["' . self::AUTHOR_FEED_EXPORTED . '"],"action":"mute"}]}',
            $this->source()->buildAccountLine($user),
        );
    }

    public function testAnAuthorFeedAndTheRssFeedItReplacesAreNamedOnce(): void
    {
        $user = $this->user('author-and-rss-term@example.com');
        $rss = $this->follow($user, self::AUTHOR_FEED_EXPORTED);
        $author = $this->follow($user, self::AUTHOR_FEED, SourceFormat::BLUESKY_API);
        $plain = $this->follow($user, 'https://one.example/feed.xml');
        $this->persistRestrictedRule($user, RuleConditionKind::Words, '(g+)', $rss, $author, $plain);

        self::assertStringEndsWith(
            ',"feeds":["' . self::AUTHOR_FEED_EXPORTED . '","https://one.example/feed.xml"],"action":"mute"}]}',
            $this->source()->buildAccountLine($user),
        );
    }

    public function testARuleOnlyOnPrivateFeedsHasAnEmptyList(): void
    {
        $user = $this->user('private-term@example.com');
        $home = $this->follow($user, NetworkFeedSubscriptions::blueskyHome(4), SourceFormat::BLUESKY_API);
        $plain = $this->follow($user, 'https://one.example/feed.xml');
        $this->persistRestrictedRule($user, RuleConditionKind::Words, 'private only', $home);
        $this->persistRestrictedRule($user, RuleConditionKind::Words, 'private and public', $home, $plain);

        self::assertStringEndsWith(
            ',"rules":[{"kind":"words","term":"private only","feeds":[],"action":"mute"},'
            . '{"kind":"words","term":"private and public","feeds":["https://one.example/feed.xml"],'
            . '"action":"mute"}]}',
            $this->source()->buildAccountLine($user),
        );
    }

    private function follow(User $user, string $feedUrl, string $sourceFormat = SourceFormat::XML): Feed
    {
        return new NetworkFeedSubscriptions($this->entityManager)->subscribe($user, $feedUrl, $sourceFormat)->getFeed();
    }

    private function source(): AccountLineSource
    {
        $source = self::getContainer()->get(AccountLineSource::class);
        self::assertInstanceOf(AccountLineSource::class, $source);

        return $source;
    }
}
