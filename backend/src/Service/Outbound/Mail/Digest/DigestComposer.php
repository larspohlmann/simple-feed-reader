<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Entity\User;
use App\Repository\EntryListRow;
use App\Service\Foundation\Text\Support\ClippedText;
use App\Service\Foundation\Text\Support\PlainText;
use App\Service\Foundation\Text\Support\Whitespace;
use App\Service\Outbound\Mail\Digest\DigestFollowedStories\DigestFollowedStoriesInterface;
use App\Service\Outbound\Mail\Digest\DigestSavedSearches\DigestSavedSearchesInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestMatchesModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestStoryModel;

/**
 * One group per included saved search with new matches, in the user's order, then one per included followed story with
 * new articles. A user with nothing to report gets null, so the mailer never sends a blank email.
 */
final readonly class DigestComposer
{
    private const int SUMMARY_MAX = 200;

    public function __construct(
        private DigestSavedSearchesInterface $savedSearches,
        private DigestEntryFinder $finder,
        private DigestFollowedStoriesInterface $followedStories,
        private DigestStoryEntryFinder $storyFinder,
        private DigestLinkBuilder $links,
    ) {
    }

    public function compose(User $user, \DateTimeImmutable $since): ?DigestModel
    {
        $userId = $user->requireId();
        $searchGroups = $this->buildSearchGroups($userId, $since);
        $groups = [...$searchGroups, ...$this->buildStoryGroups($userId, $since)];
        if ($groups === []) {
            return null;
        }

        return new DigestModel(
            $groups,
            array_sum(array_map(static fn (DigestGroupModel $group): int => $group->totalCount, $groups)),
            $searchGroups === [] ? $this->links->base() : $this->links->savedSearchesUrl(),
        );
    }

    /** @return list<DigestGroupModel> */
    private function buildSearchGroups(int $userId, \DateTimeImmutable $since): array
    {
        $groups = [];

        foreach ($this->savedSearches->findIncludedInDigestForUser($userId) as $search) {
            $matches = $this->finder->matchesSince($search, $userId, $since);
            if ($matches->totalCount === 0) {
                continue;
            }

            $moreUrl = $this->links->savedSearchUrl($search->getTerm(), $search->isWholeWord());
            $groups[] = $this->buildGroup($search->getTerm(), $moreUrl, $matches);
        }

        return $groups;
    }

    /** @return list<DigestGroupModel> */
    private function buildStoryGroups(int $userId, \DateTimeImmutable $since): array
    {
        $stories = $this->followedStories->findIncludedInDigestForUser($userId);
        $storyIds = array_map(static fn (DigestStoryModel $story): int => $story->storyId, $stories);
        $matchesByStory = $this->storyFinder->findJoinedSince($userId, $storyIds, $since);
        $groups = [];

        foreach ($stories as $story) {
            if (!isset($matchesByStory[$story->storyId])) {
                continue;
            }

            $groups[] = $this->buildGroup(
                Whitespace::collapse($story->headline),
                $this->links->storyUrl($story->storyId),
                $matchesByStory[$story->storyId],
            );
        }

        return $groups;
    }

    private function buildGroup(string $title, string $moreUrl, DigestMatchesModel $matches): DigestGroupModel
    {
        $entries = array_map(fn (EntryListRow $row): DigestEntryModel => $this->buildEntry($row), $matches->entries);

        return new DigestGroupModel(
            $title,
            $matches->totalCount,
            $entries,
            $matches->totalCount > \count($entries),
            $moreUrl,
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
