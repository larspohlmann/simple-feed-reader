<?php

declare(strict_types=1);

namespace App\Service\Social\Share\Model;

use App\Entity\SharedLink;

/**
 * The pages one share still needs read: its uncarded links, and the posted form of each link to check. A link whose
 * shared link is known is attached as it is stored, with no read and no check.
 */
final readonly class ShareFetchPlanModel
{
    /**
     * @param list<string>              $urls        tracking-free, in post order
     * @param array<string, string>     $postedForms the href to compare against, by URL
     * @param array<string, SharedLink> $known       the stored link of a URL that needs no read, by URL
     * @param list<string>              $selfLinks   the post's own addresses; each costs an object read, and a page
     *                                               read unless it has a fallback
     * @param array<string, SharedLink> $fallbacks   the network's stored card of a self-link, by self-link URL
     */
    public function __construct(
        public array $urls,
        public array $postedForms = [],
        public array $known = [],
        public array $selfLinks = [],
        public array $fallbacks = [],
    ) {
    }

    public function fetches(): int
    {
        return \count($this->urls) - \count($this->known) + \count($this->postedForms)
            + \count($this->selfLinks) - \count($this->fallbacks);
    }

    #[\NoDiscard]
    public function withoutChecks(): self
    {
        return clone($this, ['postedForms' => []]);
    }

    /** @param array<string, SharedLink> $linksByUrl */
    #[\NoDiscard]
    public function withKnown(array $linksByUrl): self
    {
        $known = array_intersect_key($linksByUrl, array_flip(array_diff($this->urls, $this->selfLinks)));

        return clone($this, ['known' => $known, 'postedForms' => array_diff_key($this->postedForms, $known)]);
    }

    /** @param array<string, SharedLink> $linksByUrl */
    #[\NoDiscard]
    public function withFallbacks(array $linksByUrl): self
    {
        return clone($this, ['fallbacks' => array_intersect_key($linksByUrl, array_flip($this->selfLinks))]);
    }
}
