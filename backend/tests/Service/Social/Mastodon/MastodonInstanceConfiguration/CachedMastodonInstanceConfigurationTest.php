<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Mastodon\MastodonInstanceConfiguration;

use App\Entity\SocialAccount;
use App\Service\Social\Mastodon\MastodonInstanceConfiguration\CachedMastodonInstanceConfiguration;
use App\Service\Social\Mastodon\MastodonInstanceConfiguration\MastodonInstanceConfigurationInterface;
use App\Service\Social\Mastodon\Model\MastodonInstanceLimitsModel;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use App\Tests\Support\SocialAccounts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CachedMastodonInstanceConfigurationTest extends TestCase
{
    public function testASecondReadOnTheSameInstanceAsksOnce(): void
    {
        $inner = $this->createMock(MastodonInstanceConfigurationInterface::class);
        $inner->expects($this->once())->method('readLimits')->willReturn(self::limits());
        $cached = new CachedMastodonInstanceConfiguration($inner, new ArrayAdapter());

        $first = $cached->readLimits(SocialAccounts::mastodon());
        $second = $cached->readLimits(SocialAccounts::mastodon());

        self::assertEquals($first, $second);
    }

    public function testAnotherInstanceIsAskedSeparately(): void
    {
        $asked = [];
        $inner = $this->createStub(MastodonInstanceConfigurationInterface::class);
        $inner->method('readLimits')->willReturnCallback(
            static function (SocialAccount $account) use (&$asked): MastodonInstanceLimitsModel {
                $asked[] = $account->getServiceUrl();

                return self::limits();
            },
        );
        $cached = new CachedMastodonInstanceConfiguration($inner, new ArrayAdapter());

        $cached->readLimits(SocialAccounts::mastodon());
        $cached->readLimits(SocialAccounts::mastodon());
        $cached->readLimits(SocialAccounts::mastodonOn('https://other.example'));

        self::assertSame(['https://mastodon.example', 'https://other.example'], $asked);
    }

    public function testAnInstanceThatAnsweredWithoutMaxCharactersIsCached(): void
    {
        $inner = $this->createMock(MastodonInstanceConfigurationInterface::class);
        $inner->expects($this->once())->method('readLimits')->willReturn(self::limits(declared: null));
        $cached = new CachedMastodonInstanceConfiguration($inner, new ArrayAdapter());

        $cached->readLimits(SocialAccounts::mastodon());
        $cached->readLimits(SocialAccounts::mastodon());
    }

    public function testAFailedFetchIsAskedAgain(): void
    {
        $inner = $this->createMock(MastodonInstanceConfigurationInterface::class);
        $inner->expects($this->exactly(2))->method('readLimits')->willReturn(self::unansweredLimits());
        $cached = new CachedMastodonInstanceConfiguration($inner, new ArrayAdapter());

        $cached->readLimits(SocialAccounts::mastodon());
        $cached->readLimits(SocialAccounts::mastodon());
    }

    public function testLimitsCachedByAnEarlierReleaseAreReadAgain(): void
    {
        $pool = new ArrayAdapter();
        $item = $pool->getItem(hash('xxh128', SocialAccounts::mastodon()->getServiceUrl()));
        $pool->save($item->set(self::unansweredLimits()));
        $inner = $this->createMock(MastodonInstanceConfigurationInterface::class);
        $inner->expects($this->once())->method('readLimits')->willReturn(self::limits());

        $limits = (new CachedMastodonInstanceConfiguration($inner, $pool))->readLimits(SocialAccounts::mastodon());

        self::assertTrue($limits->answered);
    }

    private static function limits(?int $declared = 1000): MastodonInstanceLimitsModel
    {
        return new MastodonInstanceLimitsModel(1000, self::mediaLimits(), $declared, true);
    }

    private static function unansweredLimits(): MastodonInstanceLimitsModel
    {
        return new MastodonInstanceLimitsModel(500, self::mediaLimits(), null, false);
    }

    private static function mediaLimits(): MediaLimitsModel
    {
        return new MediaLimitsModel(6, ['image/jpeg'], 1, 2, 3, true, 1);
    }
}
