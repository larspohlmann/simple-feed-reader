<?php

declare(strict_types=1);

namespace App\Service\Library\SavedPage;

use App\Entity\Entry;
use App\Entity\User;
use App\Repository\EntryListRepository;
use App\Service\Content\LinkCard\LinkArticleReader\LinkArticleReaderInterface;
use App\Service\Curation\Summary\SavedSummaries;
use App\Service\Library\EntryList\SubscribedEntryByUrl;
use App\Service\Library\ListCache\ReaderWrites;
use App\Service\Library\Reading\EntryStateUpdater;
use App\Service\Library\Reading\Model\EntryStateChangeModel;
use App\Service\Library\SavedPage\Exception\PageNotReadableException;
use App\Service\Library\SavedPage\Factory\SavedPageFactory;
use App\Service\Library\SavedPosts\SavedFeeds;
use App\Service\Library\Search\EntryIndexer;
use Doctrine\ORM\EntityManagerInterface;

/** Marks a page read by its address: on the user's article of that address, else on one created in their saved feed. */
final readonly class SavedPages
{
    public function __construct(
        private SubscribedEntryByUrl $subscribedEntries,
        private LinkArticleReaderInterface $linkArticles,
        private SavedFeeds $savedFeeds,
        private SavedPageFactory $savedPageFactory,
        private SavedSummaries $savedSummaries,
        private EntryListRepository $entryList,
        private EntryStateUpdater $entryStates,
        private EntryIndexer $indexer,
        private ReaderWrites $readerWrites,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return int the marked article's id
     *
     * @throws PageNotReadableException when the page has no readable article, so there is nothing to save
     */
    public function save(User $user, string $url, EntryStateChangeModel $change): int
    {
        $entryId = $this->subscribedEntries->findEntryId($user, $url) ?? $this->createEntry($user, $url)->requireId();
        $this->entryStates->apply($user, $this->entryList->getRowForUser($user->requireId(), $entryId), $change);

        return $entryId;
    }

    private function createEntry(User $user, string $url): Entry
    {
        $page = $this->linkArticles->extractRecent($user, $url);
        if (!$page->ok) {
            throw new PageNotReadableException('The page has no readable article.');
        }
        $entry = $this->savedPageFactory->createEntry(
            $this->savedFeeds->ensureSubscription($user, null)->getFeed(),
            $url,
            $page,
        );
        $this->entityManager->persist($entry);
        $this->entityManager->persist($this->savedPageFactory->createOrigin($entry, $url, $page));
        $this->savedSummaries->moveToEntry($user, $url, $entry);
        $this->entityManager->flush();
        $this->readerWrites->recordReaderWide($user->requireId());
        $this->indexer->index([$entry]);

        return $entry;
    }
}
