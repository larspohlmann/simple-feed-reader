<?php

declare(strict_types=1);

namespace App\Service\Social\Completion\Support;

use App\Entity\Entry;
use App\Entity\LinkCardContent;
use App\Service\Content\LinkCard\Support\StorableLinkCard;
use App\Service\Foundation\Url\Support\TrackingFreeUrl;
use App\Service\Social\Share\Support\ShareTargets;

/**
 * A network's card filed under the link the entry shares. Mastodon builds it from the status's first link but names
 * it by the page's canonical URL, which can differ from the posted one.
 */
final class PostedLinkCard
{
    public static function isSelfLinkCard(Entry $entry, LinkCardContent $card): bool
    {
        return \in_array(
            TrackingFreeUrl::stripTracking($card->url),
            ShareTargets::buildPlan($entry, [])->selfLinks,
            true,
        );
    }

    /** Never a self-link's card: ask isSelfLinkCard() first. */
    public static function resolveCard(Entry $entry, LinkCardContent $card): ?LinkCardContent
    {
        $plan = ShareTargets::buildPlan($entry, []);
        $targets = array_values(array_diff($plan->urls, $plan->selfLinks));
        if (\in_array($card->url, $targets, true)) {
            return $card;
        }
        if ($targets === []) {
            return null;
        }

        return StorableLinkCard::fromCard(
            new LinkCardContent($targets[0], $card->title, $card->description, $card->imageUrl, $card->siteName),
        );
    }

    private function __construct()
    {
    }
}
