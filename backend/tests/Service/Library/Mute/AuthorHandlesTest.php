<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Mute;

use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\Feed;
use App\Enum\SocialNetwork;
use App\Service\Library\Mute\AuthorHandles;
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

        $handle = $authorHandles->findHandle(self::buildEntry($network, $authorUrl));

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
        yield 'bluesky other host' => [SocialNetwork::Bluesky, 'https://example.org/profile/alice.bsky.social', null];
        yield 'lemmy user' => [SocialNetwork::Lemmy, 'https://lemmy.world/u/bob', ['bob@lemmy.world', 'bob']];
        yield 'lemmy mixed case' => [SocialNetwork::Lemmy, 'https://lemmy.world/u/Bob', ['bob@lemmy.world', 'bob']];
        yield 'lemmy community' => [SocialNetwork::Lemmy, 'https://lemmy.world/c/somecommunity', null];
        yield 'network without author url' => [SocialNetwork::Mastodon, null, null];
        yield 'no network' => [null, 'https://mastodon.social/@alice', null];
    }

    private static function buildEntry(?SocialNetwork $network, ?string $authorUrl): Entry
    {
        $feed = new Feed('https://example.org/feed');
        $feed->classifyAs($network);
        $now = new \DateTimeImmutable('2026-11-29 10:00:00');
        $entry = new Entry($feed, 'guid', null, 'Title', $now, $now);
        $entry->setAuthor(new EntryAuthor(null, $authorUrl));

        return $entry;
    }
}
