<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Entity\User;
use App\Repository\EntryListRepository;
use App\Repository\EntryListRow;
use App\Service\Foundation\Text\Support\ClippedText;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** A user with nothing to report gets null, so the mailer never sends a blank email. */
final readonly class DigestComposer
{
    /** The most entries one section shows, and so loads: a wide window matches hundreds. */
    public const int PER_SECTION = 10;

    private const int SUMMARY_MAX = 200;

    /** @param iterable<DigestSourceInterface> $sources */
    public function __construct(
        #[AutowireIterator('app.digest_source')]
        private iterable $sources,
        private EntryListRepository $entries,
        private DigestLinkBuilder $links,
    ) {
    }

    public function compose(User $user, \DateTimeImmutable $since): ?DigestModel
    {
        $sections = [];
        $overviewPaths = [];
        foreach ($this->sources as $source) {
            foreach ($source->findSections($user->requireId(), $since) as $section) {
                $sections[] = $section;
                $overviewPaths[] = $source->overviewPath();
            }
        }
        $groups = $this->buildGroups($user->requireId(), $sections);
        if ($groups === []) {
            return null;
        }

        return new DigestModel(
            array_values($groups),
            array_sum(array_map(static fn (DigestGroupModel $group): int => $group->totalCount, $groups)),
            $this->links->pageUrl(self::pickOverviewPath(array_intersect_key($overviewPaths, $groups))),
        );
    }

    /** @param array<int, ?string> $overviewPaths */
    private static function pickOverviewPath(array $overviewPaths): string
    {
        return array_find($overviewPaths, static fn (?string $path): bool => $path !== null) ?? '';
    }

    /**
     * @param list<DigestSectionModel> $sections
     *
     * @return array<int, DigestGroupModel> by the section's position; a section whose posts are all gone has no key
     */
    private function buildGroups(int $userId, array $sections): array
    {
        $shownIds = array_map(
            static fn (DigestSectionModel $section): array
                => \array_slice($section->entryIds, 0, self::PER_SECTION),
            $sections,
        );
        $entriesById = $this->buildEntriesById($userId, array_values(array_unique(array_merge(...$shownIds))));
        $groups = [];
        foreach ($sections as $position => $section) {
            $entries = self::pickInOrder($shownIds[$position], $entriesById);
            if ($entries !== []) {
                $groups[$position] = $this->buildGroup($section, $entries);
            }
        }

        return $groups;
    }

    /**
     * @param list<int> $entryIds
     *
     * @return array<int, DigestEntryModel>
     */
    private function buildEntriesById(int $userId, array $entryIds): array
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

    /** @param non-empty-list<DigestEntryModel> $entries */
    private function buildGroup(DigestSectionModel $section, array $entries): DigestGroupModel
    {
        $totalCount = \count($section->entryIds);

        return new DigestGroupModel(
            $section->title,
            $totalCount,
            $entries,
            $totalCount > \count($entries),
            $this->links->pageUrl($section->morePath),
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
