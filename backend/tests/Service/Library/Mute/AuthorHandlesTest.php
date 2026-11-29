<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Enum\SocialNetwork;
use App\Service\Library\Mute\AuthorHandles;
use App\Service\Library\Mute\Model\MatchableEntryModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AuthorHandlesTest extends KernelTestCase
{
    /** @param array{string, string}|null $expected */
    #[DataProvider('authors')]
    public function testFindHandleDerivesTheHandleOfTheNetwork(
        ?SocialNetwork $network,
        ?string $authorUrl,
        ?array $expected,
    ): void {
        $authorHandles = self::getContainer()->get(AuthorHandles::class);
        self::assertInstanceOf(AuthorHandles::class, $authorHandles);

        $handle = $authorHandles->findHandle(new MatchableEntryModel(1, 1, 'Title', null, $network, $authorUrl));

        self::assertSame($expected, null === $handle ? null : [$handle->full, $handle->name]);
    }

    /** @return iterable<string, array{?SocialNetwork, ?string, array{string, string}|null}> */
    public static function authors(): iterable
    {
        yield 'mastodon profile' => [
            SocialNetwork::Mastodon,
            'https://mastodon.social/@Alice',
            ['alice@mastodon.social', 'alice'],
        ];
        yield 'mastodon mixed case' => [
            SocialNetwork::Mastodon,
            'https://mastodon.social/@Jane',
            ['jane@mastodon.social', 'jane'],
        ];
        yield 'mastodon users form' => [
            SocialNetwork::Mastodon,
            'https://mastodon.social/users/alice',
            ['alice@mastodon.social', 'alice'],
        ];
        yield 'mastodon not a profile' => [SocialNetwork::Mastodon, 'https://mastodon.social/about', null];
        yield 'mastodon status page' => [SocialNetwork::Mastodon, 'https://mastodon.social/@alice/1234', null];
        yield 'mastodon over http' => [SocialNetwork::Mastodon, 'http://mastodon.social/@alice', null];
        yield 'mastodon remote account form' => [
            SocialNetwork::Mastodon,
            'https://mastodon.social/@alice@b.social',
            null,
        ];
        yield 'mastodon empty name' => [SocialNetwork::Mastodon, 'https://mastodon.social/@', null];
        yield 'bluesky handle' => [
            SocialNetwork::Bluesky,
            'https://bsky.app/profile/alice.bsky.social',
            ['alice.bsky.social', 'alice'],
        ];
        yield 'bluesky mixed case' => [
            SocialNetwork::Bluesky,
            'https://bsky.app/profile/Alice.bsky.social',
            ['alice.bsky.social', 'alice'],
        ];
        yield 'bluesky did' => [SocialNetwork::Bluesky, 'https://bsky.app/profile/did:plc:abc123', null];
        yield 'bluesky handle without a dot' => [
            SocialNetwork::Bluesky,
            'https://bsky.app/profile/alice',
            ['alice', 'alice'],
        ];
        yield 'bluesky other host' => [SocialNetwork::Bluesky, 'https://example.org/profile/alice.bsky.social', null];
        yield 'lemmy user' => [SocialNetwork::Lemmy, 'https://lemmy.world/u/bob', ['bob@lemmy.world', 'bob']];
        yield 'lemmy mixed case' => [SocialNetwork::Lemmy, 'https://lemmy.world/u/Bob', ['bob@lemmy.world', 'bob']];
        yield 'lemmy community' => [SocialNetwork::Lemmy, 'https://lemmy.world/c/somecommunity', null];
        yield 'network without author url' => [SocialNetwork::Mastodon, null, null];
        yield 'no network' => [null, 'https://mastodon.social/@alice', null];
    }
}
