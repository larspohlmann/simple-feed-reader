<?php

declare(strict_types=1);

namespace App\Service\Curation\Summary;

use App\Entity\ArticleSummary;
use App\Entity\Entry;
use App\Entity\SharedLink;
use App\Entity\User;
use App\Repository\ArticleSummaryRepository;
use App\Repository\SharedLinkRepository;
use App\Service\Curation\Summary\Exception\SummaryLinkNotFoundException;
use App\Service\Curation\Summary\Model\SummaryRequestModel;
use App\Service\Curation\Summary\Model\SummaryTargetModel;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Url\UrlNormalizer;
use Doctrine\ORM\EntityManagerInterface;

/** Saved summaries are read whether or not summaries are enabled: switching them off only hides the button. */
final readonly class SavedSummaries
{
    public function __construct(
        private ArticleSummaryRepository $summaries,
        private SharedLinkRepository $sharedLinks,
        private UrlNormalizer $urlNormalizer,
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
        $link = $this->findLink($url);

        return $link === null ? null : $this->summaries->findForLink($user, $link);
    }

    /** @throws SummaryLinkNotFoundException when no link card was ever stored for the URL */
    public function requireLink(string $url): SharedLink
    {
        return $this->findLink($url) ?? throw new SummaryLinkNotFoundException('No link card is stored for this URL.');
    }

    /** Saves a freshly written summary, replacing the one the reader had for that article. */
    public function save(SummaryRequestModel $request, string $text, ?string $model): ArticleSummary
    {
        $now = $this->clock->now();
        $summary = $this->findForTarget($request->user, $request->target);
        if (null === $summary) {
            $summary = self::buildSummary($request, $text, $model, $now);
            $this->entityManager->persist($summary);
        } else {
            $summary->rewrite($text, $request->target->source, $model, $now);
        }
        $this->entityManager->flush();

        return $summary;
    }

    private function findLink(string $url): ?SharedLink
    {
        $urlHash = $this->urlNormalizer->hash($url);

        return $urlHash === null ? null : ($this->sharedLinks->byUrlHashes([$urlHash])[$urlHash] ?? null);
    }

    private function findForTarget(User $user, SummaryTargetModel $target): ?ArticleSummary
    {
        if (null !== $target->entry) {
            return $this->summaries->findForEntry($user, $target->entry);
        }

        return null === $target->sharedLink ? null : $this->summaries->findForLink($user, $target->sharedLink);
    }

    private static function buildSummary(
        SummaryRequestModel $request,
        string $text,
        ?string $model,
        \DateTimeImmutable $now,
    ): ArticleSummary {
        $target = $request->target;
        if (null !== $target->entry && null !== $target->source) {
            return ArticleSummary::forEntry($request->user, $target->entry, $text, $target->source, $model, $now);
        }
        if (null !== $target->sharedLink) {
            return ArticleSummary::forLink($request->user, $target->sharedLink, $text, $model, $now);
        }

        throw new \LogicException('A summary target names an entry with its source, or a link.');
    }
}
