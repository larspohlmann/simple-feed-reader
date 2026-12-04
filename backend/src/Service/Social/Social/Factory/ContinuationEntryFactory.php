<?php

declare(strict_types=1);

namespace App\Service\Social\Social\Factory;

use App\Entity\Entry;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Url\EntryUrlHash;

final readonly class ContinuationEntryFactory
{
    public function __construct(
        private NaiveUtcClock $clock,
        private EntryUrlHash $entryUrlHash,
    ) {
    }

    /** @throws \InvalidArgumentException when the reply has no address to store it under */
    public function build(Entry $parent, EntryCommentModel $reply): Entry
    {
        $url = $reply->url ?? throw new \InvalidArgumentException('A continuation needs its reply\'s address.');
        $feed = $parent->getFeed();
        $now = $this->clock->now();
        $publishedAt = $reply->publishedAt?->setTimezone(new \DateTimeZone('UTC'));
        $continuation = new Entry(
            $feed,
            $url,
            $url,
            '',
            $now,
            $publishedAt ?? $now,
            $this->entryUrlHash->hashEntryUrlInFeed($url, $url, $feed->getSiteUrl()),
        );
        $continuation->setAuthor($parent->getAuthor());
        $continuation->recordText($continuation->getText()->withContentHtml($reply->html));
        $continuation->setPublishedAt($publishedAt);
        $continuation->setMedia($reply->embeds->media, []);
        $continuation->setParent($parent);

        return $continuation;
    }
}
