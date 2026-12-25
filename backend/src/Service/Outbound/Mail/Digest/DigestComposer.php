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
    /** The most entries one section shows. */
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
        $userId = $user->requireId();
        $sections = [];
        $overviewPath = null;
        foreach ($this->sources as $source) {
            $found = $source->findSections($userId, $since);
            if ($found !== []) {
                $sections = [...$sections, ...$found];
                $overviewPath ??= $source->overviewPath();
            }
        }
        $groups = $this->buildGroups($userId, $sections);
        if ($groups === []) {
            return null;
        }

        return new DigestModel(
            $groups,
            array_sum(array_map(static fn (DigestGroupModel $group): int => $group->totalCount, $groups)),
            $this->links->pageUrl($overviewPath ?? ''),
        );
    }

    /**
     * @param list<DigestSectionModel> $sections
     *
     * @return list<DigestGroupModel>
     */
    private function buildGroups(int $userId, array $sections): array
    {
        $entriesById = $this->buildShownEntries($userId, $sections);
        $groups = [];
        foreach ($sections as $section) {
            $entries = self::pickInOrder(self::cutToShownIds($section), $entriesById);
            if ($entries !== []) {
                $groups[] = $this->buildGroup($section, $entries);
            }
        }

        return $groups;
    }

    /**
     * Loads only what the mail shows: a wide window matches hundreds of posts, and reading them all would time out.
     *
     * @param list<DigestSectionModel> $sections
     *
     * @return array<int, DigestEntryModel> by entry id
     */
    private function buildShownEntries(int $userId, array $sections): array
    {
        $shownIds = array_merge(...array_map(self::cutToShownIds(...), $sections));
        $entriesById = [];
        foreach ($this->entries->findCompletionRowsForUser($userId, array_values(array_unique($shownIds))) as $row) {
            $entriesById[$row->entry->requireId()] = $this->buildEntry($row);
        }

        return $entriesById;
    }

    /** @return list<int> */
    private static function cutToShownIds(DigestSectionModel $section): array
    {
        return \array_slice($section->entryIds, 0, self::PER_SECTION);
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
