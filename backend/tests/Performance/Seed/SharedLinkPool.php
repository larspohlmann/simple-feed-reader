<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * The shared links of one seeding pass. A card links somewhere new or to a link an earlier card already carries,
 * picked by how many cards carry it, so a few links spread far and most stay on one entry, as on dev.
 */
final class SharedLinkPool
{
    private const float NEW_LINK_SHARE = 0.705;

    /** Outlets by popularity: [weight, first, last] */
    private const array OUTLETS = [[50, 1, 10], [30, 11, 60], [20, 61, 300]];

    /** @var list<list<mixed>> */
    public private(set) array $rows = [];

    /** @var array<int, string> shared link id => its site */
    public private(set) array $siteBySharedLink = [];

    /** @var list<int> one shared link id per card so far */
    private array $carriedLinkIds = [];

    public function __construct(private readonly SeedContext $context)
    {
    }

    public function pickForCard(int $secondsAgo): int
    {
        $linkId = $this->carriedLinkIds !== [] && !$this->context->random->isChance(self::NEW_LINK_SHARE)
            ? $this->context->random->pickFrom($this->carriedLinkIds)
            : $this->addLink($secondsAgo, null);
        $this->carriedLinkIds[] = $linkId;

        return $linkId;
    }

    /** A link no card carries any more, flagged for the sweep since the given age, or not yet flagged. */
    public function addUnreferenced(int $secondsAgo, ?int $unreferencedSecondsAgo): void
    {
        $this->addLink($secondsAgo, $unreferencedSecondsAgo);
    }

    private function addLink(int $secondsAgo, ?int $unreferencedSecondsAgo): int
    {
        $random = $this->context->random;
        $linkId = \count($this->rows) + 1;
        $site = \sprintf('outlet%d.example', $random->pickInRanges(self::OUTLETS));
        $url = \sprintf('https://%s/story/%d', $site, $linkId);
        $language = $random->isChance(0.18) ? null : $random->pickFrom(['en', 'en', 'de', 'fr']);
        $this->rows[] = [
            $linkId,
            $url,
            hash('sha256', $url),
            \sprintf('Shared story %d', $linkId),
            $random->isChance(0.1) ? null : 'What the linked story is about, in a sentence or two.',
            $random->isChance(0.16) ? null : \sprintf('https://%s/images/%d.jpg', $site, $linkId),
            ucfirst($site),
            $language,
            $language === null ? null : $random->pickFrom(['stated', 'guessed']),
            $this->context->formatSecondsAgo($secondsAgo),
            $unreferencedSecondsAgo === null ? null : $this->context->formatSecondsAgo($unreferencedSecondsAgo),
        ];
        $this->siteBySharedLink[$linkId] = $site;

        return $linkId;
    }
}
