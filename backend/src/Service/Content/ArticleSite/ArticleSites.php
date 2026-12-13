<?php

declare(strict_types=1);

namespace App\Service\Content\ArticleSite;

use App\Entity\Entry;
use App\Enum\SourceFormat;
use App\Service\Content\ArticleSite\Model\ArticleSiteModel;
use App\Service\Content\ArticleSite\SiteIcon\SiteIconInterface;
use App\Service\Foundation\Url\Support\FeedWebsite;
use App\Service\Outbound\Fetch\Support\HostKey;

final readonly class ArticleSites
{
    public function __construct(private SiteIconInterface $siteIcons)
    {
    }

    public function findSite(Entry $entry): ?ArticleSiteModel
    {
        $feed = $entry->getFeed();
        $entryUrl = $entry->getUrl();
        if ($entryUrl === null || SourceFormat::isSocial($feed->getSourceFormat())) {
            return null;
        }

        $entryHost = HostKey::tryForUrl($entryUrl);
        $feedHost = $this->findFeedHost($entry);
        if ($entryHost === null || $feedHost === null || $entryHost === $feedHost) {
            return null;
        }

        return new ArticleSiteModel(
            $this->nameSite($entry, $entryHost),
            $entryUrl,
            $this->siteIcons->findKnownIcon($entryUrl),
        );
    }

    private function findFeedHost(Entry $entry): ?string
    {
        $feed = $entry->getFeed();
        $website = FeedWebsite::resolveWebsite($feed->getUrl(), $feed->getSiteUrl());

        return $website === null ? null : HostKey::tryForUrl($website);
    }

    private function nameSite(Entry $entry, string $entryHost): string
    {
        $author = $entry->getAuthor();
        $authorUrl = $author->getProfileUrl();
        $name = $author->getName();
        if ($name === null || '' === $name || $authorUrl === null) {
            return $entryHost;
        }

        return HostKey::tryForUrl($authorUrl) === $entryHost ? $name : $entryHost;
    }
}
