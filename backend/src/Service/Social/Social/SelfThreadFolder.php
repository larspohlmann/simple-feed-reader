<?php

declare(strict_types=1);

namespace App\Service\Social\Social;

use App\Entity\Entry;
use App\Entity\EntryGuid;
use App\Enum\ShareKind;
use App\Repository\ThreadChainRepository;
use App\Service\Content\Comments\Model\EntryCommentModel;
use App\Service\Content\LinkCard\EntryLinks;
use App\Service\Foundation\Url\EntryUrlHash;
use App\Service\Social\Social\Factory\ContinuationEntryFactory;
use App\Service\Social\Social\Model\SelfReplyChainModel;
use App\Service\Social\Thread\ThreadParents;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SelfThreadFolder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ContinuationEntryFactory $continuationFactory,
        private EntryLinks $entryLinks,
        private ThreadParents $threadParents,
        private ThreadChainRepository $threadChains,
        private EntryUrlHash $entryUrlHash,
    ) {
    }

    /** @return list<int> the stored entries it linked: the caller forgets them in the index once it flushed */
    public function fold(Entry $root, SelfReplyChainModel $chain): array
    {
        $linkedIds = [];
        $parent = $root;
        foreach ($chain->replies as $reply) {
            if ($reply->url === null) {
                break;
            }
            $stored = $this->findStored($root, $reply->url);
            if ($stored === null) {
                $parent = $this->createContinuation($root, $parent, $reply);
                continue;
            }
            $wasUnder = $stored->getParent() === $parent;
            if (!$wasUnder && !$this->threadParents->linkUnder($stored, $parent)) {
                break;
            }
            if (!$wasUnder) {
                $linkedIds[] = $stored->requireId();
            }
            $parent = $stored;
        }
        $root->selectDiscussionCounts()->recordSelfReplyCount($chain->replyCount);

        return $linkedIds;
    }

    /** A reply whose parent is stored is that thread's continuation: the parent's own fold stores the rest. */
    public function linkToStoredParent(Entry $entry, ?string $parentUrl): bool
    {
        return $parentUrl !== null && $this->threadParents->linkToParent($entry, $parentUrl);
    }

    private function findStored(Entry $root, string $url): ?Entry
    {
        $feed = $root->getFeed();
        $stored = $this->threadChains->findInFeedByGuidHash($feed, EntryGuid::hashGuid($url));
        if ($stored !== null) {
            return $stored;
        }
        $urlHash = $this->entryUrlHash->hashEntryUrl($url, $url);

        return $urlHash === null ? null : $this->threadChains->findInFeedByUrlHash($feed, $urlHash);
    }

    private function createContinuation(Entry $root, Entry $parent, EntryCommentModel $reply): Entry
    {
        $continuation = $this->continuationFactory->build($parent, $reply);
        $this->entityManager->persist($continuation);
        $card = $reply->embeds->linkCard;
        if ($card === null) {
            return $continuation;
        }
        $this->entryLinks->attach($continuation, [$card]);
        if ($root->getShareKind() === null) {
            $root->setShareKind(ShareKind::Link);
        }

        return $continuation;
    }
}
