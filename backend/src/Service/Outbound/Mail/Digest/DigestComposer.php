<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Entity\User;
use App\Repository\EntryCopyRepository;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Service\Foundation\Text\Support\ClippedText;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;
use App\Service\Outbound\Mail\Digest\Model\DealtSectionModel;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use App\Service\Outbound\Mail\Digest\Pass\DigestDealing;
use App\Service\Outbound\Mail\Digest\Support\ArticleNumbers;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** A user with nothing to report gets null, so the mailer never sends a blank email. */
final readonly class DigestComposer
{
    private const int SUMMARY_MAX = 200;

    /** @param iterable<DigestSourceInterface> $sources */
    public function __construct(
        #[AutowireIterator('app.digest_source')]
        private iterable $sources,
        private EntryListRepository $entries,
        private EntryCopyRepository $copies,
        private DigestLinkBuilder $links,
    ) {
    }

    public function compose(User $user, \DateTimeImmutable $since): ?DigestModel
    {
        $userId = $user->requireId();
        $sections = $this->collectSections($userId, $since);
        $articleByEntry = $this->numberArticles($sections);
        $dealtSections = new DigestDealing($sections, $articleByEntry)->deal();
        $entriesById = $this->findShownEntries($userId, $dealtSections);
        $listedSections = self::pickListedSections($dealtSections, $entriesById);
        if ($listedSections === []) {
            return null;
        }

        return new DigestModel(
            $this->buildParts($listedSections, $entriesById),
            \count(array_unique($articleByEntry)),
            $this->links->pageUrl(self::findOverviewPath($listedSections) ?? ''),
        );
    }

    /** @return list<DigestSectionModel> */
    private function collectSections(int $userId, \DateTimeImmutable $since): array
    {
        $sections = [];
        foreach ($this->sources as $source) {
            array_push($sections, ...$source->findSections($userId, $since));
        }

        return $sections;
    }

    /**
     * @param list<DigestSectionModel> $sections
     *
     * @return array<int, int> by entry id, the number of its article; an entry that is gone is absent
     */
    private function numberArticles(array $sections): array
    {
        $entryIds = array_merge(...array_map(
            static fn (DigestSectionModel $section): array => $section->entryIds,
            $sections,
        ));

        return ArticleNumbers::assign($this->copies->findCopyKeysByEntry(array_values(array_unique($entryIds))));
    }

    /**
     * @param list<DealtSectionModel> $dealtSections
     *
     * @return array<int, DigestEntryModel> by entry id
     */
    private function findShownEntries(int $userId, array $dealtSections): array
    {
        $shownIds = array_merge(...array_map(
            static fn (DealtSectionModel $dealt): array => $dealt->shownIds,
            $dealtSections,
        ));
        $entriesById = [];
        foreach ($this->entries->findCompletionRowsForUser($userId, $shownIds) as $row) {
            $entriesById[$row->entry->requireId()] = $this->buildEntry($row);
        }

        return $entriesById;
    }

    /**
     * @param list<DealtSectionModel>      $dealtSections
     * @param array<int, DigestEntryModel> $entriesById
     *
     * @return list<DealtSectionModel> without those whose shown posts are all gone
     */
    private static function pickListedSections(array $dealtSections, array $entriesById): array
    {
        return array_values(array_filter(
            $dealtSections,
            static fn (DealtSectionModel $dealt): bool => $dealt->shownIds === []
                || self::pickInOrder($dealt->shownIds, $entriesById) !== [],
        ));
    }

    /** @param list<DealtSectionModel> $listedSections */
    private static function findOverviewPath(array $listedSections): ?string
    {
        $naming = array_find(
            $listedSections,
            static fn (DealtSectionModel $dealt): bool => $dealt->section->overviewPath !== null,
        );

        return $naming?->section->overviewPath;
    }

    /**
     * @param list<DealtSectionModel>      $listedSections
     * @param array<int, DigestEntryModel> $entriesById
     *
     * @return list<DigestPartModel> in the order in which their first sections stand
     */
    private function buildParts(array $listedSections, array $entriesById): array
    {
        $groupsByKey = [];
        foreach ($listedSections as $dealt) {
            $groupsByKey[$dealt->section->partTitleKey][] = $this->buildGroup(
                $dealt,
                self::pickInOrder($dealt->shownIds, $entriesById),
            );
        }
        $parts = [];
        foreach ($groupsByKey as $titleKey => $groups) {
            $parts[] = new DigestPartModel($titleKey, $groups);
        }

        return $parts;
    }

    /**
     * @param list<int>                    $entryIds
     * @param array<int, DigestEntryModel> $entriesById
     *
     * @return list<DigestEntryModel> in the order of $entryIds; an id without an entry is left out
     */
    private static function pickInOrder(array $entryIds, array $entriesById): array
    {
        $picked = [];
        foreach ($entryIds as $entryId) {
            if (isset($entriesById[$entryId])) {
                $picked[] = $entriesById[$entryId];
            }
        }

        return $picked;
    }

    /** @param list<DigestEntryModel> $entries */
    private function buildGroup(DealtSectionModel $dealt, array $entries): DigestGroupModel
    {
        return new DigestGroupModel(
            $dealt->section->title,
            $dealt->totalCount,
            $entries,
            $this->links->pageUrl($dealt->section->morePath),
        );
    }

    private function buildEntry(EntryListRow $row): DigestEntryModel
    {
        $entry = $row->entry;

        return new DigestEntryModel(
            $entry->getTitle(),
            $row->subscription->title,
            $this->shortDescription($row),
            $this->links->entryUrl($entry->requireId()),
            $entry->getPublishedAt(),
            $entry->getImageUrl(),
            $entry->getFeed()->getFaviconUrl(),
        );
    }

    private function shortDescription(EntryListRow $row): string
    {
        // PlainText strips markup AND decodes the entity-escaped HTML feed
        // summaries routinely carry ("&amp;#8220;"), which a bare strip_tags
        // would leak into the mail; then cap for one email line.
        $text = PlainText::from($row->entry->getText()->getSummary()) ?? '';

        return ClippedText::cutTrimmedText($text, self::SUMMARY_MAX);
    }
}
