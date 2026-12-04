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

/** A parent link keeps chains acyclic: ThreadChainRepository walks them without a guard. */
final readonly class ThreadParents
{
    public function __construct(
        private ThreadChainRepository $threadChains,
        private EntryUrlHash $entryUrlHash,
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
        $parentUrlHashes = $this->collectParentUrlHashes($page);
        $parents = $this->threadChains->findInFeedByUrlHashes($feed, array_values(array_unique($parentUrlHashes)));
        $linked = [];
        $storedByGuidHash = $this->entries->findByFeedIndexedByGuidHash($feed, array_keys($parentUrlHashes));
        foreach ($storedByGuidHash as $guidHash => $entry) {
            $parent = $parents[$parentUrlHashes[$guidHash]] ?? null;
            if ($parent !== null && $this->linkUnder($entry, $parent)) {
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
                self::raiseShareKind($entry, array_last(self::collectAncestors($parent)));
            }
        }
    }

    public function linkToParent(Entry $entry, string $parentUrl): bool
    {
        $parent = $this->findInFeedByUrl($entry->getFeed(), $parentUrl);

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
        $root = array_last($ancestors);
        $root->selectDiscussionCounts()->recordSelfReplyCount(
            \count($ancestors) + $entry->selectDiscussionCounts()->getSelfReplyCount(),
        );
        self::raiseShareKind($entry, $root);

        return true;
    }

    public function findInFeedByUrl(Feed $feed, string $url): ?Entry
    {
        $urlHash = $this->entryUrlHash->hashEntryUrl($url, $url);

        if ($urlHash === null) {
            return null;
        }

        return $this->threadChains->findInFeedByUrlHashes($feed, [$urlHash])[$urlHash] ?? null;
    }

    /**
     * @param list<ParsedEntryModel> $page
     *
     * @return array<string, string> each parent's url hash, by the guid hash of the entry naming it
     */
    private function collectParentUrlHashes(array $page): array
    {
        $parentUrlHashes = [];
        foreach ($page as $parsed) {
            $parentUrl = $parsed->parentUrl;
            $urlHash = $parentUrl === null ? null : $this->entryUrlHash->hashEntryUrl($parentUrl, $parentUrl);
            if ($urlHash !== null) {
                $parentUrlHashes[EntryGuid::hashGuid($parsed->guid)] = $urlHash;
            }
        }

        return $parentUrlHashes;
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

    private static function raiseShareKind(Entry $entry, Entry $root): void
    {
        if ($entry->getShareKind() === ShareKind::Link && $root->getShareKind() === null) {
            $root->setShareKind(ShareKind::Link);
        }
    }
}
