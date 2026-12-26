<?php

declare(strict_types=1);

namespace App\Service\Library\Search\DigestSource;

use App\Entity\SavedSearch;
use App\Repository\SavedSearchEntryRepository;
use App\Repository\SavedSearchRepository;
use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** The unread matches published since the last mail. The membership sweep keeps the table this reads current. */
#[AsTaggedItem(priority: 30)]
final readonly class SavedSearchDigestSource implements DigestSourceInterface
{
    private const string OVERVIEW_PATH = '?view=saved-searches';

    public function __construct(
        private SavedSearchRepository $savedSearches,
        private SavedSearchEntryRepository $members,
    ) {
    }

    public function findSections(int $userId, \DateTimeImmutable $since): array
    {
        $sections = [];
        foreach ($this->savedSearches->findIncludedInDigestForUser($userId) as $search) {
            $entryIds = $this->members->unreadMemberIdsForUserSince($userId, $search->requireId(), $since);
            if ($entryIds !== []) {
                $sections[] = new DigestSectionModel(
                    'digest.part_saved_searches',
                    $search->getTerm(),
                    self::buildSearchPath($search),
                    $entryIds,
                    self::OVERVIEW_PATH,
                );
            }
        }

        return $sections;
    }

    private static function buildSearchPath(SavedSearch $search): string
    {
        $query = $search->isWholeWord() ? $search->getTerm() . ' ' : $search->getTerm();

        return '?q=' . rawurlencode($query);
    }
}
