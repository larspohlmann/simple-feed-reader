<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Discussion;
use App\Entity\Feed;
use App\Enum\CommentsLoad;
use App\Enum\SourceFormat;
use App\Service\Foundation\Url\Support\FeedWebsite;
use App\Service\Ingestion\Ingest\Support\BodySiteLink;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Outbound\Fetch\Support\HostKey;

/** An aggregator's entry links back to its own page for the item; that page is the discussion, not body text. */
final readonly class BodySiteDiscussion
{
    public function apply(ParsedEntryModel $entry, Feed $feed): ParsedEntryModel
    {
        if ($entry->discussion->url !== null || SourceFormat::isSocial($feed->getSourceFormat())) {
            return $entry;
        }

        $siteHost = $this->findSiteHost($feed);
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
                $this->withoutLinkBlock($entry->summary, $link),
                $this->withoutLinkBlock($entry->contentHtml, $link),
            );
    }

    private function findSiteHost(Feed $feed): ?string
    {
        $site = FeedWebsite::resolveWebsite($feed->getUrl(), $feed->getSiteUrl());

        return $site === null ? null : HostKey::tryForUrl($site);
    }

    private function withoutLinkBlock(?string $html, string $link): ?string
    {
        return $html === null ? null : BodySiteLink::withoutLinkOnlyBlock($html, $link);
    }
}
