<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Entry;
use App\Entity\User;
use App\Enum\CanonicalItemKind;

/** Two copies of one post, one for each way the lists fold copies. For a test case that also uses MutesEntries. */
trait PersistsEntryCopies
{
    /** @return array{Entry, Entry} two items with one cross-post hash, each in a feed of the user */
    private function persistCrossPosts(User $user): array
    {
        $posts = $this->persistInTwoFeeds($user, null);
        foreach ($posts as $position => $post) {
            LikedPostFixtures::linkNewItem(
                $this->entityManager,
                $post,
                CanonicalItemKind::Lemmy,
                'lemmy:labelled-cross-post-' . $position,
            )->recordCrossPostHash(hash('sha256', 'labelled-cross-post'));
        }
        $this->entityManager->flush();

        return $posts;
    }

    /** @return array{Entry, Entry} one post in two feeds of the user, linked to one item */
    private function persistItemCopies(User $user): array
    {
        $copies = $this->persistInTwoFeeds($user, null);
        $item = LikedPostFixtures::linkNewItem(
            $this->entityManager,
            $copies[0],
            CanonicalItemKind::Mastodon,
            'mastodon:labelled-copies',
        );
        $copies[1]->linkTo($item);
        $this->entityManager->flush();

        return $copies;
    }

    /** @return array{Entry, Entry} one address in two feeds of the user, without an item */
    private function persistAddressCopies(User $user): array
    {
        return $this->persistInTwoFeeds($user, 'https://article.example/1');
    }

    /** @return array{Entry, Entry} */
    private function persistInTwoFeeds(User $user, ?string $url): array
    {
        return [
            $this->persistInNewFeed($user, 'https://copies.example/a.xml', $url),
            $this->persistInNewFeed($user, 'https://copies.example/b.xml', $url),
        ];
    }

    private function persistInNewFeed(User $user, string $feedUrl, ?string $url): Entry
    {
        $feed = $this->persistFeed($feedUrl);
        $this->subscribe($user, $feed);
        $published = new \DateTimeImmutable('2026-12-20 10:00:00');
        $urlHash = null === $url ? null : hash('sha256', $url);
        $entry = new Entry($feed, 'guid', $url, 'Copy', $published, $published, $urlHash);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry;
    }
}
