<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary;

use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\SummaryTarget;
use App\Entity\User;
use App\Repository\ArticleSummaryRepository;
use App\Repository\OpenedPageRepository;
use App\Service\Content\LinkCard\SharedLinkWriter;
use App\Service\Curation\Summary\Exception\SummaryLinkNotFoundException;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use Doctrine\ORM\EntityManagerInterface;

/** Saved summaries are read whether or not summaries are enabled: switching them off only hides the button. */
final readonly class SavedSummaries
{
    public function __construct(
        private ArticleSummaryRepository $summaries,
        private OpenedPageRepository $openedPages,
        private SharedLinkWriter $linkWriter,
        private EntityManagerInterface $entityManager,
        private NaiveUtcClock $clock,
    ) {
    }

    public function findForEntry(User $user, Entry $entry): ?ArticleSummary
    {
        return $this->summaries->findForEntry($user, $entry);
    }

    public function findForLinkUrl(User $user, string $url): ?ArticleSummary
    {
        $target = $this->findLinkTarget($user, $url);

        return $target === null ? null : $this->summaries->findForTarget($user, $target);
    }

    /** For an article just created from the link's page, so it has no summary of its own yet. */
    public function moveToEntry(User $user, string $url, Entry $entry): void
    {
        $summary = $this->findForLinkUrl($user, $url);
        if ($summary === null) {
            return;
        }
        $summary->moveToEntry($entry);
        $this->entityManager->flush();
    }

    /** @throws SummaryLinkNotFoundException when the user never opened the URL and no link card has it */
    public function requireLinkTarget(User $user, string $url): SummaryTarget
    {
        return $this->findLinkTarget($user, $url)
            ?? throw new SummaryLinkNotFoundException('No opened page or link card is stored for this URL.');
    }

    /** Saves a freshly written summary, replacing the one the reader had for that article. */
    public function save(SummaryRequestModel $request, string $text, ?string $model): ArticleSummary
    {
        $now = $this->clock->now();
        $summary = $this->summaries->findForTarget($request->user, $request->target);
        if (null === $summary) {
            $summary = ArticleSummary::forTarget($request->user, $request->target, $text, $model, $now);
            $this->entityManager->persist($summary);
        } else {
            $summary->rewrite($text, $request->target->source, $model, $now);
        }
        $this->entityManager->flush();

        return $summary;
    }

    /** The user's own page comes first, so a card that appears later never hides the summary they have. */
    private function findLinkTarget(User $user, string $url): ?SummaryTarget
    {
        $page = $this->openedPages->findForUser($user, $url);
        if ($page !== null) {
            return SummaryTarget::forOpenedPage($page);
        }
        $link = $this->linkWriter->findByExactUrl($url);

        return $link === null ? null : SummaryTarget::forLink($link);
    }
}
