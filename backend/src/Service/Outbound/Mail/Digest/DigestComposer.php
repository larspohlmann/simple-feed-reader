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
        $sections = [];
        foreach ($this->sources as $source) {
            array_push($sections, ...$source->findSections($user->requireId(), $since));
        }
        $articleByEntry = $this->numberArticles($sections);
        $dealtSections = new DigestDealing($sections, $articleByEntry)->deal();
        $groups = $this->buildGroups($user->requireId(), $dealtSections);
        if ($groups === []) {
            return null;
        }
        $overview = array_find(
            array_intersect_key($dealtSections, $groups),
            static fn (DealtSectionModel $dealt): bool => $dealt->section->overviewPath !== null,
        );

        return new DigestModel(
            self::buildParts($dealtSections, $groups),
            \count(array_unique($articleByEntry)),
            $this->links->pageUrl($overview->section->overviewPath ?? ''),
        );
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
     * @return array<int, DigestGroupModel> by the section's position; one whose shown posts are all gone has no key
     */
    private function buildGroups(int $userId, array $dealtSections): array
    {
        $shownIds = array_merge(...array_map(
            static fn (DealtSectionModel $dealt): array => $dealt->shownIds,
            $dealtSections,
        ));
        $entriesById = $this->findEntriesById($userId, $shownIds);
        $groups = [];
        foreach ($dealtSections as $position => $dealt) {
            $entries = self::pickInOrder($dealt->shownIds, $entriesById);
            if ($entries !== [] || $dealt->shownIds === []) {
                $groups[$position] = $this->buildGroup($dealt, $entries);
            }
        }

        return $groups;
    }

    /**
     * @param list<DealtSectionModel>      $dealtSections
     * @param array<int, DigestGroupModel> $groups        by the section's position
     *
     * @return list<DigestPartModel> in the order in which their first sections stand
     */
    private static function buildParts(array $dealtSections, array $groups): array
    {
        $groupsByKey = [];
        foreach ($groups as $position => $group) {
            $groupsByKey[$dealtSections[$position]->section->partTitleKey][] = $group;
        }
        $parts = [];
        foreach ($groupsByKey as $titleKey => $partGroups) {
            $parts[] = new DigestPartModel($titleKey, $partGroups);
        }

        return $parts;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, DigestEntryModel>
     */
    private function findEntriesById(int $userId, array $entryIds): array
    {
        $entriesById = [];
        foreach ($this->entries->findCompletionRowsForUser($userId, $entryIds) as $row) {
            $entriesById[$row->entry->requireId()] = $this->buildEntry($row);
        }

        return $entriesById;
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
