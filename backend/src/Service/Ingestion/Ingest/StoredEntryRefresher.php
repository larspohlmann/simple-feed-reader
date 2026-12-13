<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Ingest;

use App\Entity\Entry;
use App\Entity\EntryGuid;
use App\Entity\Feed;
use App\Repository\EntryRepository;
use App\Service\Ingestion\Ingest\Factory\IngestedEntryFactory;
use App\Service\Ingestion\Parser\Model\ParsedEntryModel;
use App\Service\Ingestion\Parser\Model\ParsedFeedModel;

/** Brings the stored entries a fresh parse still serves up to date, matched by GUID hash. The caller flushes. */
final readonly class StoredEntryRefresher
{
    public function __construct(
        private EntryRepository $entries,
        private IncomingEntryRules $incomingRules,
        private IngestedEntryFactory $entryFactory,
        private EntryImageWriter $imageWriter,
        private LemmyPostWriter $lemmyPostWriter,
        private CanonicalItemWriter $canonicalItemWriter,
    ) {
    }

    public function refreshStoredEntries(Feed $feed, ParsedFeedModel $parsed): void
    {
        if ($parsed->entries === []) {
            return;
        }

        $stored = $this->entries->findByFeedIndexedByGuidHash($feed, $this->hashGuids($parsed->entries));
        $refreshed = [];
        foreach ($parsed->entries as $parsedEntry) {
            $entry = $stored[EntryGuid::hashGuid($parsedEntry->guid)] ?? null;
            if ($entry === null) {
                continue;
            }
            $this->fillMissingImage($entry, $parsedEntry);
            $applied = $this->incomingRules->apply($parsedEntry, $feed);
            $entry->selectDiscussionCounts()->recordCounts($applied->discussionCounts);
            $this->catchUpDiscussion($entry, $applied);
            $refreshed[] = [$entry, $applied];
        }
        $this->canonicalItemWriter->attach($refreshed);
        $this->lemmyPostWriter->attach($refreshed);
    }

    private function catchUpDiscussion(Entry $entry, ParsedEntryModel $applied): void
    {
        $stored = $entry->getDiscussion();
        if ($stored->url !== null || $applied->discussion->url === null) {
            $entry->setDiscussion($stored->withHomeUrl($applied->discussion->homeUrl));

            return;
        }
        $entry->setDiscussion($applied->discussion->withHomeUrl($stored->homeUrl ?? $applied->discussion->homeUrl));
        $entry->recordText($this->entryFactory->buildText($entry, $applied));
    }

    private function fillMissingImage(Entry $entry, ParsedEntryModel $parsedEntry): void
    {
        $image = $parsedEntry->media->image;
        if ($image === null || !$entry->getImage()->isMissing()) {
            return;
        }
        $this->imageWriter->write($entry, $image);
    }

    /**
     * @param list<ParsedEntryModel> $entries
     *
     * @return list<string>
     */
    private function hashGuids(array $entries): array
    {
        return array_map(static fn (ParsedEntryModel $entry): string => EntryGuid::hashGuid($entry->guid), $entries);
    }
}
