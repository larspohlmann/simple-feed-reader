<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\InclusionChange;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchEntry;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\SocialNetwork;
use App\Enum\TrendingWindow;
use App\Repository\EntryCopyRepository;
use App\Repository\EntryListRepository;
use App\Repository\RuleDigestRepository;
use App\Repository\TrendingStoryFollowRepository;
use App\Service\Outbound\Mail\Digest\DigestComposer;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\DigestSource\DigestSourceInterface;
use App\Service\Outbound\Mail\Digest\Model\DigestEntryModel;
use App\Service\Outbound\Mail\Digest\Model\DigestGroupModel;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\Digest\Model\DigestPartModel;
use App\Service\Outbound\Mail\Digest\Model\DigestSectionModel;
use App\Tests\DbTestCase;
use App\Tests\Support\BuildsDigestComposer;
use App\Tests\Support\FixedDigestSource;
use App\Tests\Support\FixedPublicBaseUrl;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\PersistsEntryCopies;
use App\Tests\Support\QueryRecorder;
use App\Tests\Support\TrendingFixtures;

/** A search with no matches contributes no group, and a user with nothing to report gets no digest at all. */
final class DigestComposerTest extends DbTestCase
{
    use BuildsDigestComposer;
    use MutesEntries;
    use NamesLabels;
    use PersistsEntryCopies;

    private const int GONE = 999999;

    private DigestComposer $composer;
    private User $user;
    private \DateTimeImmutable $since;

    protected function setUp(): void
    {
        parent::setUp();
        $this->composer = $this->digestComposer();

        $this->user = new User('digest@example.com', new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager->persist($this->user);
        $this->entityManager->flush();

        $this->since = new \DateTimeImmutable('2026-08-01T00:00:00Z');
    }

    public function testSectionsFollowTheOrderOfTheSources(): void
    {
        $first = $this->post('First');
        $second = $this->post('Second');
        $third = $this->post('Third');

        $model = $this->composeFrom(
            new FixedDigestSource([self::section('Alpha', $third), self::section('Beta', $first)]),
            new FixedDigestSource([self::section('Gamma', $second)]),
        );

        self::assertNotNull($model);
        self::assertSame(
            ['Alpha' => ['Third'], 'Beta' => ['First'], 'Gamma' => ['Second']],
            self::titlesByGroup($model),
        );
        self::assertSame(3, $model->totalCount);
        self::assertSame('https://reader.example/more/Alpha', self::collectGroups($model)[0]->moreUrl);
    }

    public function testASectionShowsTwentyPostsAndCountsAll(): void
    {
        $posts = $this->posts(22);

        $model = $this->composeFrom(new FixedDigestSource([self::section('Alpha', ...$posts)]));

        self::assertNotNull($model);
        self::assertSame(22, $model->totalCount);
        self::assertSame(22, self::collectGroups($model)[0]->totalCount);
        self::assertSame(2, self::collectGroups($model)[0]->countRemaining());
        self::assertSame(
            ['Alpha' => self::buildPostTitles(20)],
            self::titlesByGroup($model),
        );
    }

    public function testASectionOfTwentyPostsHasNoMore(): void
    {
        $model = $this->composeFrom(new FixedDigestSource([self::section('Alpha', ...$this->posts(20))]));

        self::assertNotNull($model);
        self::assertCount(20, self::collectGroups($model)[0]->entries);
        self::assertSame(0, self::collectGroups($model)[0]->countRemaining());
    }

    public function testACopyFromAnotherFeedIsShownOnce(): void
    {
        [$entry, $copy] = $this->persistAddressCopies($this->user);

        $this->assertShownOnce($entry, $copy);
    }

    public function testACrossPostIsShownOnce(): void
    {
        [$post, $crossPost] = $this->persistCrossPosts($this->user);

        $this->assertShownOnce($post, $crossPost);
    }

    public function testAStoryKeepsAnArticleThatIsFarDownInASavedSearch(): void
    {
        $posts = $this->posts(9);

        $model = $this->composeFrom(
            new FixedDigestSource([self::section('Alpha', ...$posts)]),
            new FixedDigestSource([self::section('Beta', $posts[8])]),
        );

        self::assertNotNull($model);
        self::assertSame(
            [
                'Alpha' => self::buildPostTitles(8),
                'Beta' => ['Post 9'],
            ],
            self::titlesByGroup($model),
        );
        self::assertSame(8, self::collectGroups($model)[0]->totalCount);
        self::assertSame(9, $model->totalCount);
    }

    public function testASectionThatGotNoPlaceStaysWithItsCount(): void
    {
        $sections = array_map(
            static fn (Entry $post): DigestSectionModel => self::section('Section ' . $post->requireId(), $post),
            $this->posts(61),
        );

        $model = $this->composeFrom(new FixedDigestSource($sections));

        self::assertNotNull($model);
        self::assertCount(61, self::collectGroups($model));
        self::assertSame([], self::collectGroups($model)[60]->entries);
        self::assertSame(1, self::collectGroups($model)[60]->totalCount);
        self::assertSame(61, $model->totalCount);
    }

    public function testASectionWhosePostsGoWhileTheMailIsBuiltIsLeftOut(): void
    {
        $going = $this->post('Going');
        $goingId = $going->requireId();
        $staying = $this->post('Staying');
        $recorder = $this->queryRecorder();
        $recorder->interruptBefore('entry_state', function () use ($goingId): void {
            $this->entityManager->getConnection()->executeStatement('DELETE FROM entry WHERE id = ?', [$goingId]);
        });

        $model = $this->composeFrom(new FixedDigestSource([
            self::sectionNaming('?view=gone', $goingId),
            self::section('Beta', $staying),
        ]));

        self::assertNotNull($model);
        self::assertSame(['Beta' => ['Staying']], self::titlesByGroup($model));
        self::assertSame('https://reader.example/', $model->openReaderUrl);
    }

    public function testOneQueryLoadsOnlyThePostsTheSectionsShow(): void
    {
        $posts = $this->posts(22);
        $others = [$this->post('Other 1'), $this->post('Other 2')];
        $recorder = $this->queryRecorder();
        $recorder->reset();

        $this->composeFrom(
            new FixedDigestSource([self::section('Alpha', ...$posts), self::section('Beta', ...$others)]),
            new FixedDigestSource([self::section('Gamma', $posts[0])]),
        );

        $entryQueries = $recorder->queriesSelectingFrom('entry');
        self::assertCount(2, $entryQueries);
        self::assertStringContainsString(
            '.id IN (' . implode(', ', array_fill(0, 24, '?')) . ')',
            $entryQueries[0],
            'The copy keys of every post a section found.',
        );
        self::assertStringContainsString(
            '.id IN (' . implode(', ', array_fill(0, 22, '?')) . ')',
            $entryQueries[1],
            'Twenty of Alpha and two of Beta; Gamma repeats one.',
        );
    }

    public function testAPostThatIsGoneIsLeftOut(): void
    {
        $first = $this->post('First')->requireId();
        $second = $this->post('Second')->requireId();

        $model = $this->composeFrom(new FixedDigestSource([
            new DigestSectionModel('digest.part_rules', 'Alpha', 'more', [$second, self::GONE, $first]),
        ]));

        self::assertNotNull($model);
        self::assertSame(['Alpha' => ['Second', 'First']], self::titlesByGroup($model));
    }

    public function testASectionWhosePostsAreAllGoneIsLeftOut(): void
    {
        $model = $this->composeFrom(new FixedDigestSource([
            new DigestSectionModel('digest.part_rules', 'Alpha', 'more', [self::GONE]),
            self::section('Beta', $this->post('Here')),
        ]));

        self::assertNotNull($model);
        self::assertSame(['Beta' => ['Here']], self::titlesByGroup($model));
        self::assertSame(1, $model->totalCount);
    }

    public function testTheMailOpensThePageOfTheFirstSectionThatNamesOne(): void
    {
        $model = $this->composeFrom(
            new FixedDigestSource([self::section('Alpha', $this->post('First'))]),
            new FixedDigestSource([
                self::sectionNaming('?view=beta', $this->post('Second')->requireId()),
                self::sectionNaming('?view=gamma', $this->post('Third')->requireId()),
            ]),
        );

        self::assertSame('https://reader.example/?view=beta', $model?->openReaderUrl);
    }

    public function testTheMailOpensTheStartPageWhenNoSectionNamesOne(): void
    {
        $model = $this->composeFrom(new FixedDigestSource([self::section('Alpha', $this->post('Post'))]));

        self::assertSame('https://reader.example/', $model?->openReaderUrl);
    }

    public function testASectionWhosePostsAreAllGoneDoesNotNameThePage(): void
    {
        $gone = self::sectionNaming('?view=gone', self::GONE);
        $post = $this->post('Post');
        $other = $this->post('Other');

        self::assertSame(
            'https://reader.example/',
            $this->composeFrom(new FixedDigestSource([$gone, self::section('Beta', $post)]))?->openReaderUrl,
        );
        self::assertSame(
            'https://reader.example/?view=beta',
            $this->composeFrom(new FixedDigestSource([
                $gone,
                self::sectionNaming('?view=beta', $other->requireId()),
            ]))?->openReaderUrl,
        );
    }

    public function testNoSectionMeansNoMail(): void
    {
        self::assertNull($this->composeFrom(new FixedDigestSource([])));
        self::assertNull($this->composeFrom(new FixedDigestSource([
            new DigestSectionModel('digest.part_rules', 'Alpha', 'more', [self::GONE]),
        ])));
    }

    public function testOneMatchingSearchAndOneEmptySearchYieldsOneCappedGroup(): void
    {
        $rust = $this->search('rust');
        $this->search('golang');

        $newestId = null;
        for ($index = 1; $index <= 22; ++$index) {
            $effectiveDate = new \DateTimeImmutable('2026-08-15T12:00:00Z');
            $entry = $this->member(
                $rust,
                'Entry ' . $index,
                'Feed ' . $index,
                $effectiveDate->modify('-' . $index . ' minutes'),
            );
            $newestId ??= $entry->getId();
        }

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertSame(22, $model->totalCount);
        self::assertCount(1, self::collectGroups($model), 'The empty "golang" search must not contribute a group.');

        $group = self::collectGroups($model)[0];
        self::assertSame('rust', $group->title);
        self::assertSame(22, $group->totalCount);
        self::assertSame(2, $group->countRemaining());
        self::assertCount(20, $group->entries);
        self::assertStringEndsWith('?q=rust', $group->moreUrl);

        self::assertSame('Entry 1', $group->entries[0]->title);
        self::assertSame('Feed 1', $group->entries[0]->feedName);
        self::assertStringEndsWith('?entry=' . $newestId, $group->entries[0]->url);
    }

    public function testShortDescriptionStripsTagsAndCapsLength(): void
    {
        $rust = $this->search('rust');
        $entry = $this->member($rust, 'Title', 'Feed A', new \DateTimeImmutable('2026-08-15T00:00:00Z'));
        $entry->recordText($entry->getText()->withSummary('<p>' . str_repeat('word ', 60) . '</p>'));
        $this->entityManager->flush();

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        $description = self::collectGroups($model)[0]->entries[0]->shortDescription;
        self::assertStringNotContainsString('<p>', $description);
        self::assertLessThanOrEqual(201, mb_strlen($description), 'Capped text plus the ellipsis character.');
        self::assertStringEndsWith('…', $description);
    }

    public function testEntryCarriesImagePublishedDateAndFavicon(): void
    {
        $rust = $this->search('rust');
        $entry = $this->member($rust, 'Title', 'Feed A', new \DateTimeImmutable('2026-08-15T00:00:00Z'));
        $entry->setPublishedAt(new \DateTimeImmutable('2026-08-15T09:48:00Z'));
        $entry->getImage()->storePending('https://cdn.example.com/1.jpg', 1200, 900);
        $entry->getFeed()->setFaviconUrl('https://example.com/favicon.ico');
        $this->entityManager->flush();

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        $entryModel = self::collectGroups($model)[0]->entries[0];
        self::assertSame('https://cdn.example.com/1.jpg', $entryModel->imageUrl);
        self::assertSame('https://example.com/favicon.ico', $entryModel->faviconUrl);
        self::assertEquals(new \DateTimeImmutable('2026-08-15T09:48:00Z'), $entryModel->publishedAt);
    }

    public function testAnExcludedFeedLeavesTheDigestAndTheCount(): void
    {
        $rust = $this->search('rust');
        $this->member($rust, 'Kept', 'Feed A', new \DateTimeImmutable('2026-08-15T00:00:00Z'));
        $dropped = $this->member($rust, 'Dropped', 'Feed B', new \DateTimeImmutable('2026-08-15T01:00:00Z'));
        $this->subscriptionOf($dropped)->changeInclusions(new InclusionChange(savedSearches: false));
        $this->entityManager->flush();

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertSame(1, $model->totalCount);
        self::assertSame(
            ['Kept'],
            array_map(static fn ($entry): string => $entry->title, self::collectGroups($model)[0]->entries),
        );
    }

    public function testADigestWhoseOnlyMatchesAreExcludedIsNotComposed(): void
    {
        $rust = $this->search('rust');
        $dropped = $this->member($rust, 'Dropped', 'Feed B', new \DateTimeImmutable('2026-08-15T01:00:00Z'));
        $this->subscriptionOf($dropped)->changeInclusions(new InclusionChange(savedSearches: false));
        $this->entityManager->flush();

        self::assertNull($this->composer->compose($this->user, $this->since));
    }

    public function testASocialPostStaysOutOfTheDigestUntilItsNetworkIsIncluded(): void
    {
        $rust = $this->search('rust');
        $post = $this->member(
            $rust,
            'Post',
            'Bluesky',
            new \DateTimeImmutable('2026-08-15T01:00:00Z'),
            'https://bsky.app/profile/someone.bsky.social/rss',
        );
        self::assertSame(
            SocialNetwork::Bluesky,
            $post->getFeed()->getNetwork(),
            'the URL classifies the feed on flush',
        );

        self::assertNull($this->composer->compose($this->user, $this->since));

        $this->entityManager->persist(new SavedSearchNetworkInclusion($this->user, SocialNetwork::Bluesky));
        $this->entityManager->flush();

        self::assertNotNull($this->composer->compose($this->user, $this->since));
    }

    public function testTheContainerOrdersTheSources(): void
    {
        $rust = $this->search('rust');
        $this->member($rust, 'Match', 'Feed A', new \DateTimeImmutable('2026-08-15T00:00:00Z'));
        $this->followedStory('Alpha leads', '2026-08-15 00:00:00');
        $this->persistLabelledPost();

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertSame(
            [
                'digest.part_saved_searches' => ['rust'],
                'digest.part_followed_stories' => ['Alpha leads'],
                'digest.part_rules' => ['Work'],
            ],
            self::groupTitlesByPart($model),
        );
        self::assertSame(3, $model->totalCount);
        self::assertSame('Alpha leads', self::collectGroups($model)[1]->entries[0]->title);
        self::assertSame(0, self::collectGroups($model)[1]->countRemaining());
    }

    public function testSectionsOfOneKindShareAPart(): void
    {
        $rust = $this->search('rust');
        $golang = $this->search('golang');
        $this->member($rust, 'Match', 'Feed A', new \DateTimeImmutable('2026-08-15T00:00:00Z'));
        $this->member($golang, 'Match', 'Feed B', new \DateTimeImmutable('2026-08-15T00:00:00Z'));

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertSame(['digest.part_saved_searches' => ['rust', 'golang']], self::groupTitlesByPart($model));
        self::assertCount(1, $model->parts);
    }

    public function testAMailOfOneKindHasOnePart(): void
    {
        $this->persistLabelledPost();

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertSame(['digest.part_rules'], array_column($model->parts, 'titleKey'));
    }

    public function testEverySearchAndStoryWithNewsGetsItsSectionPastAReadStory(): void
    {
        $rust = $this->search('rust');
        $golang = $this->search('golang');
        $this->member($rust, 'Match', 'Feed A', new \DateTimeImmutable('2026-08-15T00:00:00Z'));
        $this->member($golang, 'Match', 'Feed B', new \DateTimeImmutable('2026-08-15T00:00:00Z'));
        $this->followedStory('Older news', '2026-08-15 00:00:00');
        $this->followedStory('Newer news', '2026-08-16 00:00:00');
        $this->followedStory('Read already', '2026-08-17 00:00:00');
        $this->markRead('Read already');

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertSame(
            ['rust', 'golang', 'Newer news', 'Older news'],
            array_column(self::collectGroups($model), 'title'),
        );
    }

    public function testAMailOfStoriesAloneOpensTheReadersStartPage(): void
    {
        $this->followedStory('Alpha leads', '2026-08-15 00:00:00');

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertSame('https://reader.example/', $model->openReaderUrl);
    }

    public function testAMailOfLabelsAloneOpensTheReadersStartPage(): void
    {
        $this->persistLabelledPost();

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertSame('https://reader.example/', $model->openReaderUrl);
    }

    public function testAMailWithASavedSearchOpensTheSavedSearches(): void
    {
        $rust = $this->search('rust');
        $this->member($rust, 'Match', 'Feed A', new \DateTimeImmutable('2026-08-15T00:00:00Z'));

        $model = $this->composer->compose($this->user, $this->since);

        self::assertNotNull($model);
        self::assertStringEndsWith('?view=saved-searches', $model->openReaderUrl);
    }

    private function composeFrom(DigestSourceInterface ...$sources): ?DigestModel
    {
        $composer = new DigestComposer(
            $sources,
            self::getContainer()->get(EntryListRepository::class),
            self::getContainer()->get(EntryCopyRepository::class),
            new DigestLinkBuilder(new FixedPublicBaseUrl('https://reader.example')),
        );

        return $composer->compose($this->user, $this->since);
    }

    private function assertShownOnce(Entry $entry, Entry $copy): void
    {
        $model = $this->composeFrom(
            new FixedDigestSource([self::section('Alpha', $entry)]),
            new FixedDigestSource([self::section('Beta', $copy)]),
        );

        self::assertNotNull($model);
        self::assertSame(['Alpha' => ['Copy']], self::titlesByGroup($model));
        self::assertSame(1, $model->totalCount);
    }

    private function queryRecorder(): QueryRecorder
    {
        $recorder = self::getContainer()->get(QueryRecorder::SERVICE_ID);
        self::assertInstanceOf(QueryRecorder::class, $recorder);

        return $recorder;
    }

    /** @return non-empty-list<string> "Post 1" upwards */
    private static function buildPostTitles(int $count): array
    {
        return array_map(static fn (int $index): string => 'Post ' . $index, range(1, $count));
    }

    /** @return non-empty-list<Entry> */
    private function posts(int $count): array
    {
        return array_map($this->post(...), self::buildPostTitles($count));
    }

    private static function section(string $title, Entry $first, Entry ...$others): DigestSectionModel
    {
        return new DigestSectionModel('digest.part_rules', $title, 'more/' . $title, array_map(
            static fn (Entry $entry): int => $entry->requireId(),
            [$first, ...array_values($others)],
        ));
    }

    private static function sectionNaming(string $overviewPath, int $entryId): DigestSectionModel
    {
        return new DigestSectionModel(
            'digest.part_rules',
            'Naming ' . $overviewPath,
            'more',
            [$entryId],
            $overviewPath,
        );
    }

    /** @return list<DigestGroupModel> of every part, in the order of the mail */
    private static function collectGroups(DigestModel $model): array
    {
        return array_merge(...array_map(
            static fn (DigestPartModel $part): array => $part->groups,
            $model->parts,
        ));
    }

    /** @return array<string, list<string>> */
    private static function groupTitlesByPart(DigestModel $model): array
    {
        $titles = [];
        foreach ($model->parts as $part) {
            $titles[$part->titleKey] = array_column($part->groups, 'title');
        }

        return $titles;
    }

    /** @return array<string, list<string>> */
    private static function titlesByGroup(DigestModel $model): array
    {
        $titles = [];
        foreach (self::collectGroups($model) as $group) {
            $titles[$group->title] = array_map(
                static fn (DigestEntryModel $entry): string => $entry->title,
                $group->entries,
            );
        }

        return $titles;
    }

    private function post(string $title): Entry
    {
        $fixtures = (new TrendingFixtures($this->entityManager))->ownedBy($this->user);
        $entry = $fixtures->entry(
            $fixtures->feed('post-' . bin2hex(random_bytes(4))),
            $title,
            '2026-08-15 00:00:00',
        );
        $this->entityManager->flush();

        return $entry;
    }

    private function followedStory(string $headline, string $joinedAt): void
    {
        $fixtures = (new TrendingFixtures($this->entityManager))->ownedBy($this->user);
        $feed = $fixtures->feed('story-' . bin2hex(random_bytes(4)));
        $story = $fixtures->story(TrendingWindow::Day, $joinedAt, $fixtures->entry($feed, $headline, $joinedAt));
        $fixtures->follow($this->user, $story, $joinedAt);
        self::getContainer()->get(TrendingStoryFollowRepository::class)
            ->changeDigestInclusion($this->user->requireId(), $story->requireId(), true);
    }

    private function persistLabelledPost(): void
    {
        $label = $this->labelNamed($this->user, 'Work');
        $rule = $this->persistLabelingRule($label);
        self::getContainer()->get(RuleDigestRepository::class)
            ->changeDigestInclusion($this->user->requireId(), $rule->requireId(), true);
        $this->attachLabelByRule($label, $this->post('Labelled'), $rule);
    }

    private function markRead(string $title): void
    {
        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['headline.title' => $title]);
        self::assertInstanceOf(Entry::class, $entry);
        $state = new EntryState($this->user, $entry);
        $state->hide(new \DateTimeImmutable('2026-08-18T00:00:00Z'));
        $this->entityManager->persist($state);
        $this->entityManager->flush();
    }

    private function subscriptionOf(Entry $entry): Subscription
    {
        $subscription = $this->entityManager->getRepository(Subscription::class)
            ->findOneBy(['feed' => $entry->getFeed(), 'user' => $this->user]);
        self::assertInstanceOf(Subscription::class, $subscription);

        return $subscription;
    }

    private function search(string $term): SavedSearch
    {
        $search = new SavedSearch($this->user, $term, false);
        $search->setIncludeInDigest(true);
        $this->entityManager->persist($search);
        $this->entityManager->flush();

        return $search;
    }

    private function member(
        SavedSearch $search,
        string $title,
        string $feedTitle,
        \DateTimeImmutable $effectiveDate,
        ?string $feedUrl = null,
    ): Entry {
        $feed = new Feed($feedUrl ?? 'https://example.com/feed-' . uniqid('', true) . '.xml');
        $feed->setTitle($feedTitle);
        $this->entityManager->persist($feed);
        $this->entityManager->persist(
            new Subscription($this->user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z')),
        );

        $entry = new Entry(
            $feed,
            'guid-' . uniqid('', true),
            'https://example.com/' . uniqid('', true),
            $title,
            new \DateTimeImmutable('2026-07-01T00:00:00Z'),
            $effectiveDate,
        );
        $this->entityManager->persist($entry);
        $this->entityManager->persist(
            new SavedSearchEntry($search, $entry, new \DateTimeImmutable('2026-09-22T10:00:00Z')),
        );
        $this->entityManager->flush();

        return $entry;
    }
}
