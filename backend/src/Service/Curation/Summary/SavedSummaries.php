<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary;

use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\User;
use App\Repository\ArticleSummaryRepository;
use App\Repository\SharedLinkRepository;
use App\Service\Foundation\Url\UrlNormalizer;

/** Saved summaries are read whether or not summaries are enabled: switching them off only hides the button. */
final readonly class SavedSummaries
{
    public function __construct(
        private ArticleSummaryRepository $summaries,
        private SharedLinkRepository $sharedLinks,
        private UrlNormalizer $urlNormalizer,
    ) {
    }

    public function findForEntry(User $user, Entry $entry): ?ArticleSummary
    {
        return $this->summaries->findForEntry($user, $entry);
    }

    public function findForLinkUrl(User $user, string $url): ?ArticleSummary
    {
        $urlHash = $this->urlNormalizer->hash($url);
        $link = $urlHash === null ? null : ($this->sharedLinks->byUrlHashes([$urlHash])[$urlHash] ?? null);

        return $link === null ? null : $this->summaries->findForLink($user, $link);
    }
}
