<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Discussion;
use App\Entity\Feed;
use App\Enum\CommentsLoad;
use App\Enum\SourceFormat;
use App\Service\Ingestion\Ingest\Support\BodySiteLink;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Outbound\Fetch\Support\FeedSiteHost;
use App\Service\Outbound\Fetch\Support\HostKey;

/** An aggregator's entry links back to its own page for the item; that page is the discussion, not body text. */
final readonly class BodySiteDiscussion
{
    public function apply(ParsedEntryModel $entry, Feed $feed): ParsedEntryModel
    {
        if ($entry->discussion->url !== null || SourceFormat::isSocial($feed->getSourceFormat())) {
            return $entry;
        }

        $siteHost = FeedSiteHost::findHost($feed);
        if ($siteHost === null || ($entry->url !== null && HostKey::tryForUrl($entry->url) === $siteHost)) {
            return $entry;
        }

        $link = BodySiteLink::findLink($entry->contentHtml, $siteHost, $entry->url);
        if ($link === null) {
            return $entry;
        }

        return $entry
            ->withDiscussion(Discussion::fromPageAndFeed($link, null, CommentsLoad::Manual))
            ->withPostText(
                $entry->headline,
                BodySiteLink::withoutLinkOnlyBlock($entry->summary, $link),
                BodySiteLink::withoutLinkOnlyBlock($entry->contentHtml, $link),
            );
    }
}
