<?php

declare(strict_types=1);

namespace App\Service\Social\Thread;

use App\Entity\Entry;
use App\Entity\EntryGuid;
use App\Entity\Feed;
use App\Enum\ShareKind;
use App\Repository\EntryRepository;
use App\Repository\ThreadChainRepository;
use App\Service\Foundation\Url\EntryUrlHash;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Library\Search\EntryIndexer;

/** A parent link keeps chains acyclic: ThreadChainRepository walks them without a guard. */
final readonly class ThreadParents
{
    public function __construct(
        private ThreadChainRepository $threadChains,
        private EntryUrlHash $entryUrlHash,
        private EntryIndexer $entryIndexer,
        private EntryRepository $entries,
    ) {
    }

    /**
     * Links each stored entry of the page that names a parent, whether this page or an earlier one stored it.
     *
     * @param list<ParsedEntryModel> $page
     *
     * @return list<Entry> the entries linked
     */
    public function linkPage(Feed $feed, array $page): array
    {
        $parentUrls = [];
        foreach ($page as $parsed) {
            if ($parsed->parentUrl !== null) {
                $parentUrls[EntryGuid::hashGuid($parsed->guid)] = $parsed->parentUrl;
            }
        }
        $linked = [];
        foreach ($this->entries->findByFeedIndexedByGuidHash($feed, array_keys($parentUrls)) as $guidHash => $entry) {
            if ($this->linkToParent($entry, $parentUrls[$guidHash])) {
                $linked[] = $entry;
            }
        }

        return $linked;
    }

    /**
     * A linked entry's card raises its root, once the shares were settled that may have reset the root's kind.
     *
     * @param list<Entry> $linked
     */
    public function raiseRootShareKinds(array $linked): void
    {
        foreach ($linked as $entry) {
            $parent = $entry->getParent();
            if ($parent !== null) {
                self::raiseShareKind($entry, self::findRoot($parent));
            }
        }
    }

    public function linkToParent(Entry $entry, string $parentUrl): bool
    {
        $parent = $this->findParent($entry, $parentUrl);

        return $parent !== null && $this->linkUnder($entry, $parent);
    }

    public function linkUnder(Entry $entry, Entry $parent): bool
    {
        if ($entry->getParent() !== null || $entry->getFeed() !== $parent->getFeed()) {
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
        $urlHash = $this->entryUrlHash->hashEntryUrl($parentUrl, $parentUrl);

        return $urlHash === null ? null : $this->threadChains->findInFeedByUrlHash($entry->getFeed(), $urlHash);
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

    private static function findRoot(Entry $parent): Entry
    {
        $ancestors = self::collectAncestors($parent);

        return $ancestors[array_key_last($ancestors)];
    }

    private static function recordOnRoot(Entry $entry, Entry $root, int $depth): void
    {
        $root->selectDiscussionCounts()->recordSelfReplyCount($depth);
        self::raiseShareKind($entry, $root);
    }

    private static function raiseShareKind(Entry $entry, Entry $root): void
    {
        if ($entry->getShareKind() === ShareKind::Link && $root->getShareKind() === null) {
            $root->setShareKind(ShareKind::Link);
        }
    }
}
