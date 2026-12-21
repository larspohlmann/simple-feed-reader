<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\NetworkExclusion;
use App\Entity\SavedSearchNetworkInclusion;
use App\Enum\Handedness;
use App\Enum\InclusionSurface;
use App\Enum\MagazineStyle;
use App\Enum\MutedTermKind;
use App\Enum\ReadingWidth;
use App\Enum\SidebarStyle;
use App\Enum\SocialNetwork;
use App\Enum\Theme;
use App\Service\Operations\Backup\AccountLineSource;
use App\Tests\DbTestCase;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\SeedsUsers;
use App\Tests\Support\StoredUserSettings;

final class AccountLineSourceTest extends DbTestCase
{
    use MutesEntries;
    use SeedsUsers;

    public function testItWritesTheAccountsSettingsNetworkSwitchesAndMutedTerms(): void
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
        $sharing = StoredUserSettings::sharing($this->entityManager, $user);
        $sharing->setHiddenTargets(['mastodon', 'email']);
        $sharing->setRememberingShares(false);
        StoredUserSettings::feedDirectoryScope($this->entityManager, $user)->change(['DE'], ['de']);
        $this->entityManager->persist(new SavedSearchNetworkInclusion($user, SocialNetwork::Bluesky));
        $this->entityManager->persist(new NetworkExclusion($user, SocialNetwork::Bluesky, InclusionSurface::AllItems));
        $this->entityManager->persist(new NetworkExclusion($user, SocialNetwork::Mastodon, InclusionSurface::ForYou));
        $this->entityManager->persist(new NetworkExclusion($user, SocialNetwork::Mastodon, InclusionSurface::Trending));
        $this->entityManager->flush();
        $this->persistMutedTerm($user, MutedTermKind::Words, '(g+)');
        $this->persistMutedTerm($user, MutedTermKind::Account, '@Name@Host');

        self::assertSame(
            '{"kind":"account","locale":"de","scrapeFallbackEnabled":true,"magazineStyle":"airy",'
            . '"sidebarStyle":"airy","theme":"classic","handedness":"left","readingWidth":"wide","sharingEnabled":true,'
            . '"hiddenShareTargets":["mastodon","email"],'
            . '"rememberShares":false,'
            . '"trendingEnabled":false,"confirmMarkRead":false,"articleLinkMenu":true,'
            . '"feedDirectoryScope":{"countries":["DE"],"languages":["de"]},'
            . '"savedSearchIncludedNetworks":["bluesky"],'
            . '"forYouExcludedNetworks":["mastodon"],'
            . '"allItemsExcludedNetworks":["bluesky"],'
            . '"trendingExcludedNetworks":["mastodon"],'
            . '"yourStreamExcludedNetworks":[],'
            . '"mutedTerms":[{"kind":"words","term":"(g+)"},{"kind":"account","term":"@Name@Host"}]}',
            $this->source()->buildAccountLine($user),
        );
    }

    public function testAnAccountWithoutMutedTermsWritesAnEmptyList(): void
    {
        $user = $this->user('no-muted-terms@example.com');

        self::assertStringEndsWith(',"mutedTerms":[]}', $this->source()->buildAccountLine($user));
    }

    private function source(): AccountLineSource
    {
        $source = self::getContainer()->get(AccountLineSource::class);
        self::assertInstanceOf(AccountLineSource::class, $source);

        return $source;
    }
}
