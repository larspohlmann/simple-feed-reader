<?php

declare(strict_types=1);

namespace App\Tests\Service\Curation\Recommendation\Profile;

use App\Service\Curation\Recommendation\Profile\ProfileSettingsProvider;
use App\Tests\DbTestCase;
use App\Tests\Support\RecommendationRunFixtures;
use App\Tests\Support\SeedsUsers;

final class ProfileSettingsProviderTest extends DbTestCase
{
    use SeedsUsers;

    public function testTheSectionShowsTheStoredProfileAndTheDebugSwitch(): void
    {
        $fixtures = RecommendationRunFixtures::fromContainer(self::getContainer());
        $owner = $this->user('profile-settings-provider@example.test');
        $fixtures->debugEnabledSettings($owner);
        $fixtures->storeProfile($owner, 'Likes **maps**.');

        $settings = $this->provider()->forUser($owner);

        self::assertSame('Likes **maps**.', $settings->storedProfile->getText());
        self::assertSame('<p>Likes <strong>maps</strong>.</p>', $settings->profileHtml);
        self::assertTrue($settings->debugEnabled);
    }

    public function testAnAccountWithoutSettingsHasNoProfileAndNoDebugLog(): void
    {
        $settings = $this->provider()->forUser($this->user('profile-settings-provider-empty@example.test'));

        self::assertNull($settings->storedProfile->getText());
        self::assertNull($settings->profileHtml);
        self::assertFalse($settings->debugEnabled);
    }

    private function provider(): ProfileSettingsProvider
    {
        /** @var ProfileSettingsProvider $provider */
        $provider = self::getContainer()->get(ProfileSettingsProvider::class);

        return $provider;
    }
}
