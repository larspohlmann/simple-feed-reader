<?php

declare(strict_types=1);

namespace App\Service\Social\Social;

use App\Entity\Entry;
use App\Enum\ShareKind;
use App\Repository\ThreadChainRepository;
use App\Service\Foundation\Url\UrlNormalizer;
use App\Service\Library\Search\EntryIndexer;

/** A parent link keeps chains acyclic: ThreadChainRepository walks them without a guard. */
final readonly class ThreadParents
{
    public function __construct(
        private ThreadChainRepository $threadChains,
        private UrlNormalizer $urlNormalizer,
        private EntryIndexer $entryIndexer,
    ) {
    }

    public function linkToParent(Entry $entry, string $parentUrl): bool
    {
        $parent = $this->findParent($entry, $parentUrl);
        if ($parent === null || $entry->getParent() !== null) {
            return false;
        }

        $ancestors = self::collectAncestors($parent);
        if (\in_array($entry, $ancestors, true) || !$entry->getAuthor()->isSameAs($parent->getAuthor())) {
            return false;
        }

        $entry->setParent($parent);
        $depth = \count($ancestors) + $entry->selectDiscussionCounts()->getSelfReplyCount();
        self::recordOnRoot($entry, $ancestors[array_key_last($ancestors)], $depth);
        $this->entryIndexer->forget([$entry->requireId()]);

        return true;
    }

    private function findParent(Entry $entry, string $parentUrl): ?Entry
    {
        $urlHash = $this->urlNormalizer->hash($parentUrl);

        return $urlHash === null ? null : $this->threadChains->findParentInFeedByUrlHash($entry->getFeed(), $urlHash);
    }

    /** @return non-empty-list<Entry> the parent first, the root last */
    private static function collectAncestors(Entry $parent): array
    {
        $ancestors = [$parent];
        for ($ancestor = $parent->getParent(); $ancestor !== null; $ancestor = $ancestor->getParent()) {
            $ancestors[] = $ancestor;
        }

        return $ancestors;
    }

    private static function recordOnRoot(Entry $entry, Entry $root, int $depth): void
    {
        $root->selectDiscussionCounts()->recordSelfReplyCount($depth);
        if ($entry->getShareKind() === ShareKind::Link && $root->getShareKind() === null) {
            $root->setShareKind(ShareKind::Link);
        }
    }
}
