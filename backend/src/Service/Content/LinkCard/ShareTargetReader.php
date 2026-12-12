<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard;

use App\Entity\Entry;
use App\Entity\LinkCardContent;
use App\Service\Content\LinkCard\Exception\QuotedPostUnavailableException;
use App\Service\Content\LinkCard\FederatedLinkSource\FederatedLinkSourceInterface;
use App\Service\Content\LinkCard\Model\EntryCardsModel;
use App\Service\Content\LinkCard\Model\PageCardModel;
use App\Service\Content\LinkCard\Model\QuotedTargetModel;
use App\Service\Content\LinkCard\PageCardReader\PageCardReaderInterface;
use App\Service\Content\LinkCard\QuotedPostSource\QuotedPostSourceInterface;
use App\Service\Content\LinkCard\Support\QuoteLine;
use App\Service\Content\Reader\Exception\PageFetchException;
use App\Service\Social\Share\Model\ShareFetchPlanModel;
use Psr\Log\LoggerInterface;

/** Reads what a share's uncarded targets show: the post its "RE:" line quotes, and a page card for every other link. */
final readonly class ShareTargetReader
{
    public function __construct(
        private PageCardReaderInterface $pageCards,
        private QuotedPostSourceInterface $quotedPosts,
        private PostedUrlCheck $postedUrls,
        private FederatedLinkSourceInterface $federatedLinks,
        private LoggerInterface $logger,
    ) {
    }

    /** @param list<LinkCardContent> $stored */
    public function findEntryCards(Entry $entry, array $stored, ShareFetchPlanModel $plan): EntryCardsModel
    {
        $quoted = $this->findQuotedTarget((string) $entry->getText()->getContentHtml(), $plan->urls);
        $pageUrls = $quoted === null
            ? $plan->urls
            : array_values(array_filter($plan->urls, static fn (string $url): bool => $url !== $quoted->address));

        return new EntryCardsModel($stored, $this->findPageCards($pageUrls, $plan), $quoted);
    }

    /** @param list<string> $uncardedUrls */
    private function findQuotedTarget(string $html, array $uncardedUrls): ?QuotedTargetModel
    {
        $target = QuoteLine::parseTrackingFreeTarget($html);
        if ($target === null || !\in_array($target, $uncardedUrls, true)) {
            return null;
        }
        try {
            return new QuotedTargetModel($target, $this->quotedPosts->fetchQuotedPost($target));
        } catch (QuotedPostUnavailableException $exception) {
            $this->logger->info('No quoted post at {url}', ['url' => $target, 'exception' => $exception::class]);

            return null;
        }
    }

    /**
     * @param list<string> $uncardedUrls
     *
     * @return list<PageCardModel>
     */
    private function findPageCards(array $uncardedUrls, ShareFetchPlanModel $plan): array
    {
        $pageCards = [];
        foreach ($uncardedUrls as $uncardedUrl) {
            try {
                $pageCards[] = $this->resolvePageCard($uncardedUrl, $plan);
            } catch (PageFetchException $exception) {
                $this->logger->warning(
                    'No link card for {url}',
                    ['url' => $uncardedUrl, 'exception' => $exception::class],
                );
            }
        }

        return $pageCards;
    }

    /** @throws PageFetchException */
    private function resolvePageCard(string $url, ShareFetchPlanModel $plan): PageCardModel
    {
        if (isset($plan->known[$url])) {
            return PageCardModel::known($plan->known[$url]);
        }

        if (isset($plan->postedForms[$url])) {
            return $this->postedUrls->resolveCard($url, $plan->postedForms[$url]);
        }

        return $this->pageCards->read($this->pickPageUrl($url, $plan));
    }

    private function pickPageUrl(string $url, ShareFetchPlanModel $plan): string
    {
        if (!\in_array($url, $plan->selfLinks, true)) {
            return $url;
        }

        return $this->federatedLinks->findLinkedUrl($url) ?? $url;
    }
}
