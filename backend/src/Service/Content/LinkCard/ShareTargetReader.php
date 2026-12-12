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
        return array_values(array_filter(array_map(
            fn (string $uncardedUrl): ?PageCardModel => $this->findPageCard($uncardedUrl, $plan),
            $uncardedUrls,
        )));
    }

    private function findPageCard(string $url, ShareFetchPlanModel $plan): ?PageCardModel
    {
        if (isset($plan->known[$url])) {
            return PageCardModel::known($plan->known[$url]);
        }
        if (\in_array($url, $plan->selfLinks, true)) {
            return $this->findSelfLinkCard($url, $plan);
        }
        if (isset($plan->postedForms[$url])) {
            $postedForm = $plan->postedForms[$url];

            return $this->tryRead($url, fn (): PageCardModel => $this->postedUrls->resolveCard($url, $postedForm));
        }

        return $this->readPage($url);
    }

    /** The page the post's object links to, else the network's card of the post, else the post's own page. */
    private function findSelfLinkCard(string $selfLink, ShareFetchPlanModel $plan): ?PageCardModel
    {
        $linkedUrl = $this->federatedLinks->findLinkedUrl($selfLink);
        if ($linkedUrl !== null) {
            return $this->readPage($linkedUrl);
        }
        if (isset($plan->fallbacks[$selfLink])) {
            return PageCardModel::known($plan->fallbacks[$selfLink]);
        }

        return $this->readPage($selfLink);
    }

    private function readPage(string $url): ?PageCardModel
    {
        return $this->tryRead($url, fn (): PageCardModel => $this->pageCards->read($url));
    }

    /** @param \Closure(): PageCardModel $read throws PageFetchException when the page at $url cannot be read */
    private function tryRead(string $url, \Closure $read): ?PageCardModel
    {
        try {
            return $read();
        } catch (PageFetchException $exception) {
            $this->logger->warning('No link card for {url}', ['url' => $url, 'exception' => $exception::class]);

            return null;
        }
    }
}
