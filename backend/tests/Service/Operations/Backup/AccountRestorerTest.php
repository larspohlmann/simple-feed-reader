<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup;

use App\Entity\Category;
use App\Entity\Entry;
use App\Entity\EntryAuthor;
use App\Entity\EntryMarks;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\FeedDirectoryScope;
use App\Entity\Label;
use App\Entity\LinkCardContent;
use App\Entity\NetworkExclusion;
use App\Entity\ReadingSettings;
use App\Entity\Rule;
use App\Entity\SavedSearch;
use App\Entity\SavedSearchNetworkInclusion;
use App\Entity\SharingSettings;
use App\Entity\SocialFeed;
use App\Entity\Subscription;
use App\Entity\SubscriptionTag;
use App\Entity\Tag;
use App\Entity\User;
use App\Enum\InclusionSurface;
use App\Enum\RuleConditionKind;
use App\Enum\SocialFeedKind;
use App\Enum\SocialNetwork;
use App\Enum\SourceFormat;
use App\Enum\SubscriptionSet;
use App\Exception\ValidationException;
use App\Repository\EntryLabelRepository;
use App\Repository\EntryListRepository;
use App\Repository\FeedRepository;
use App\Repository\LinkCardRepository;
use App\Repository\NetworkExclusionRepository;
use App\Repository\SavedSearchNetworkInclusionRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Library\Rule\RuleBackfill;
use App\Service\Library\Rule\RuleEditor;
use App\Service\Library\Search\SavedSearchSlug;
use App\Service\Operations\Backup\AccountBackupExporter;
use App\Service\Operations\Backup\AccountRestorer;
use App\Service\Operations\Backup\EntryPartRestorer;
use App\Service\Operations\Backup\Exception\BackupDoesNotFitException;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use App\Tests\DbTestCase;
use App\Tests\Support\BackupFieldDeclarations;
use App\Tests\Support\BlueskyProfiles;
use App\Tests\Support\ExportedFoundation;
use App\Tests\Support\FullyPopulatedAccount;
use App\Tests\Support\MutesEntries;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\RecordsQueries;
use App\Tests\Support\ReloadsEntities;
use App\Tests\Support\SocialAccounts;
use App\Tests\Support\SocialFeeds;
use App\Tests\Support\StateMarks;
use App\Tests\Support\StoredUserSettings;
use App\Tests\Support\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The round trip through the real service graph, on files the real exporter produced. Every "row is gone" assertion
 * runs after clear(): AccountReset deletes with bulk DQL, so find() would serve the stale identity map.
 */
final class AccountRestorerTest extends DbTestCase
{
    use MutesEntries;
    use NamesLabels;
    use RecordsQueries;
    use ReloadsEntities;

    private const string ONE_URL = 'https://one.example/feed.xml';
    private const string TWO_URL = 'https://two.example/feed.xml';
    private const string FOUNDATION_FEED_URL = 'https://foundation.example/feed.xml';

    private UserFactory $userFactory;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $this->userFactory = new UserFactory($this->entityManager, $hasher);
    }

    private function backupOf(User $user): string
    {
        return ExportedFoundation::of(self::getContainer(), $user);
    }

    /**
     * Every entry part of a real export, in member-name order — the parts
     * `start()` never reads and `EntryPartRestorer::load()` loads one at a
     * time.
     *
     * @return list<string>
     */
    private function entryPartsOf(User $user): array
    {
        $exporter = self::getContainer()->get(AccountBackupExporter::class);
        self::assertInstanceOf(AccountBackupExporter::class, $exporter);
        $parts = [];
        foreach ($exporter->parts($user, 'https://source.example') as $part) {
            if ('000-foundation.ndjson.gz' !== $part->memberName) {
                $parts[$part->memberName] = $part->gzipBytes;
            }
        }
        ksort($parts);

        return array_values($parts);
    }

    /** @param list<string> $entryParts */
    private function restoreFrom(User $user, string $foundation, array $entryParts): void
    {
        $this->restorer()->start($this->reload($user), $foundation, 'REPLACE');
        foreach ($entryParts as $entryPart) {
            $this->entryPartRestorer()->load($this->reload($user), $entryPart);
        }
    }

    private function entryPartRestorer(): EntryPartRestorer
    {
        $restorer = self::getContainer()->get(EntryPartRestorer::class);
        self::assertInstanceOf(EntryPartRestorer::class, $restorer);

        return $restorer;
    }

    private function accountWithOneSubscription(): User
    {
        $user = $this->userFactory->create('one-subscription@example.com');
        $feed = new Feed('https://kept.example/feed.xml');
        $this->entityManager->persist($feed);
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01 00:00:00')));
        $this->entityManager->flush();

        return $user;
    }

    private function emptyAccount(): User
    {
        return $this->userFactory->create('empty-account@example.com');
    }

    private function subscriptionCount(User $user): int
    {
        return $this->scalarInt('SELECT COUNT(*) FROM subscription WHERE user_id = ?', [$user->requireId()]);
    }

    /**
     * @param array{entries?: int, entryStates?: int} $totals
     */
    private function foundationGzip(array $totals = ['entries' => 0, 'entryStates' => 0]): string
    {
        return $this->gzipOf([
            $this->headerLine(part: 0, parts: 1, totals: $totals),
            ['kind' => 'account', 'locale' => 'en', 'scrapeFallbackEnabled' => false, 'magazineStyle' => 'boxed'],
            ['kind' => 'tag', 'name' => 'Tech', 'color' => null, 'icon' => null, 'position' => 0],
            ['kind' => 'savedSearch', 'term' => 'rust', 'wholeWord' => false, 'phrase' => false, 'position' => 0],
            ['kind' => 'feed', 'url' => self::FOUNDATION_FEED_URL, 'siteUrl' => null, 'title' => null,
                'description' => null, 'faviconUrl' => null, 'imageUrl' => null, 'sourceFormat' => 'xml'],
            ['kind' => 'subscription', 'feedUrl' => self::FOUNDATION_FEED_URL, 'customTitle' => null,
                'position' => 0, 'markedReadUntil' => null, 'createdAt' => '2026-07-01T00:00:00+00:00',
                'tags' => [], 'includeInAllItems' => true, 'includeInForYou' => true],
            ['kind' => 'footer', 'counts' => [
                'tag' => 1, 'savedSearch' => 1, 'feed' => 1, 'subscription' => 1, 'entry' => 0, 'entryState' => 0,
            ]],
        ]);
    }

    private function entryPartGzip(): string
    {
        return $this->gzipOf([
            $this->headerLine(part: 1, parts: null, totals: null),
            ['kind' => 'entry', 'feedUrl' => self::FOUNDATION_FEED_URL, 'guid' => 'g', 'guidHash' => 'h',
                'url' => null, 'title' => 'One', 'author' => null, 'summary' => null, 'contentHtml' => null,
                'imageUrl' => null, 'imageWidth' => null, 'imageHeight' => null, 'publishedAt' => null,
                'createdAt' => '2026-08-01T00:00:00+00:00', 'effectiveDate' => '2026-08-01T00:00:00+00:00'],
            ['kind' => 'footer', 'counts' => ['entry' => 1, 'entryState' => 0]],
        ]);
    }

    /**
     * @param array{entries?: int, entryStates?: int}|null $totals
     *
     * @return array<string, mixed>
     */
    private function headerLine(int $part, ?int $parts, ?array $totals): array
    {
        return [
            'kind' => 'header',
            'schemaVersion' => 3,
            'createdAt' => '2026-08-17T09:00:00+00:00',
            'sourceUrl' => 'https://source.example',
            'sourceEmail' => 'source@example.com',
            'backupId' => 'backup-1',
            'part' => $part,
            'parts' => $parts,
            'totals' => null === $totals
                ? null
                : ['entries' => $totals['entries'] ?? 0, 'entryStates' => $totals['entryStates'] ?? 0],
        ];
    }

    /** @param list<array<string, mixed>> $lines */
    private function gzipOf(array $lines): string
    {
        $ndjson = implode("\n", array_map(
            static fn (array $line): string => json_encode($line, \JSON_THROW_ON_ERROR),
            $lines,
        )) . "\n";

        return (string) gzencode($ndjson);
    }

    private function fullyPopulatedAccount(): FullyPopulatedAccount
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $hasher);

        return new FullyPopulatedAccount($this->entityManager, $hasher);
    }

    private function restorer(): AccountRestorer
    {
        $restorer = self::getContainer()->get(AccountRestorer::class);
        self::assertInstanceOf(AccountRestorer::class, $restorer);

        return $restorer;
    }

    private function makeFeed(string $url, string $title, string $sourceFormat): Feed
    {
        $feed = new Feed($url);
        $feed->setTitle($title);
        $feed->setSiteUrl(str_replace('/feed.xml', '', $url));
        $feed->setDescription('About ' . $title);
        $feed->setFaviconUrl($url . '/favicon.ico');
        $feed->setSourceFormat($sourceFormat);
        // Fetch bookkeeping is deliberately NOT in the backup: a restored feed
        // must come back virgin, so seeding these proves the file drops them.
        $feed->recordCacheValidators('W/"seeded-etag"', null);
        $feed->recordSuccessfulFetch(new \DateTimeImmutable('2026-08-10 07:00:00'), 60);
        $this->entityManager->persist($feed);

        return $feed;
    }

    private function makeEntry(Feed $feed, string $guid, string $title, string $day): Entry
    {
        $entry = new Entry(
            $feed,
            $guid,
            'https://example.test/' . $guid,
            $title,
            new \DateTimeImmutable($day . ' 06:00:00'),
            new \DateTimeImmutable($day . ' 05:00:00'),
        );
        $entry->setAuthor(new EntryAuthor('An Author'));
        $entry->recordText($entry->getText()->withSummary('Summary of ' . $title));
        $entry->recordText($entry->getText()->withContentHtml('<p>Body of ' . $title . '</p>'));
        $entry->getImage()->storePending('https://example.test/' . $guid . '.png', 640, 480);
        $entry->setPublishedAt(new \DateTimeImmutable($day . ' 04:00:00'));
        $this->entityManager->persist($entry);

        return $entry;
    }

    private function seedRichAccount(User $user): void
    {
        $one = $this->makeFeed(self::ONE_URL, 'Original', 'xml');
        $two = $this->makeFeed(self::TWO_URL, 'Two', 'scraped');

        $tech = new Tag($user, 'Tech');
        $tech->setColor('#a1b2c3');
        $tech->setIcon('chip');
        $tech->setPosition(1);
        $this->entityManager->persist($tech);
        $news = new Tag($user, 'News');
        $news->setColor('#c3b2a1');
        $news->setPosition(2);
        $this->entityManager->persist($news);

        // A phrase saved search (quoted query) — its `phrase` flag must survive
        // the round trip, which `assertFieldsRoundTripped` checks below.
        $this->entityManager->persist(new SavedSearch($user, 'climate change', false, true));
        $whole = new SavedSearch($user, 'rust lang', true);
        $whole->setPosition(1);
        $this->entityManager->persist($whole);

        $first = new Subscription($user, $one, new \DateTimeImmutable('2026-07-01 08:00:00'));
        $first->setCustomTitle('My One');
        $first->setPosition(4);
        $first->setMarkedReadUntil(new \DateTimeImmutable('2026-08-01 00:00:00'));
        $first->addTag($tech, 3);
        $first->addTag($news, 1);
        $this->entityManager->persist($first);
        $second = new Subscription($user, $two, new \DateTimeImmutable('2026-07-02 09:00:00'));
        $second->setPosition(7);
        $this->entityManager->persist($second);

        $entryA = $this->makeEntry($one, 'guid-a', 'Article A', '2026-08-02');
        $entryB = $this->makeEntry($one, 'guid-b', 'Article B', '2026-08-03');
        $entryC = $this->makeEntry($two, 'guid-c', 'Article C', '2026-08-04');

        $read = new EntryState($user, $entryA);
        $read->hide(new \DateTimeImmutable('2026-08-05 10:00:00'));
        StateMarks::markFavorite($read);
        $this->entityManager->persist($read);
        $viewed = new EntryState($user, $entryC);
        StateMarks::markKept($viewed);
        $viewed->markViewed(new \DateTimeImmutable('2026-08-06 11:00:00'));
        $this->entityManager->persist($viewed);

        $user->setLocale('de');
        StoredUserSettings::reading($this->entityManager, $user)->setScrapeFallbackEnabled(true);

        $this->entityManager->flush();
        self::assertNotNull($entryB->getId());
    }

    private function seededUser(string $email): User
    {
        $user = $this->userFactory->create($email);
        $this->seedRichAccount($user);

        return $user;
    }

    private function deleteEveryFeed(): void
    {
        // feed cascades to subscription and entry, entry cascades to
        // entry_state — one statement empties the shared half of the schema.
        $this->entityManager->getConnection()->executeStatement('DELETE FROM feed');
        $this->entityManager->clear();
    }

    /**
     * @param list<int|string> $parameters
     */
    private function scalarInt(string $sql, array $parameters = []): int
    {
        return self::asInt($this->entityManager->getConnection()->fetchOne($sql, $parameters));
    }

    private static function asInt(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    /** @return list<Subscription> */
    private function subscriptionsOf(int $userId): array
    {
        $repository = self::getContainer()->get(SubscriptionRepository::class);
        self::assertInstanceOf(SubscriptionRepository::class, $repository);

        return $repository->findForUserWithTags($userId, SubscriptionSet::All);
    }

    /** @return array<string, array<string, mixed>> */
    private function subscriptionShapes(int $userId): array
    {
        $shapes = [];
        foreach ($this->subscriptionsOf($userId) as $subscription) {
            $tags = [];
            foreach ($subscription->getSubscriptionTags() as $subscriptionTag) {
                self::assertInstanceOf(SubscriptionTag::class, $subscriptionTag);
                $tags[$subscriptionTag->getTag()->getName()] = $subscriptionTag->getPosition();
            }
            ksort($tags);
            $shapes[$subscription->getFeed()->getUrl()] = [
                'customTitle' => $subscription->getCustomTitle(),
                'position' => $subscription->getPosition(),
                'markedReadUntil' => $subscription->getMarkedReadUntil()?->format('Y-m-d H:i:s'),
                'createdAt' => $subscription->getCreatedAt()->format('Y-m-d H:i:s'),
                'tags' => $tags,
            ];
        }
        ksort($shapes);

        return $shapes;
    }

    public function testRoundTripReproducesTheAccountFieldForField(): void
    {
        $user = $this->seededUser('roundtrip@example.com');
        $userId = $user->requireId();
        $gzip = $this->backupOf($user);
        $before = $this->subscriptionShapes($userId);

        $result = $this->restorer()->start($this->reload($user), $gzip, 'REPLACE');

        self::assertSame(2, $result->tags);
        self::assertSame(2, $result->savedSearches);
        // Both feeds already exist as shared rows, so a same-instance restore
        // creates neither.
        self::assertSame(0, $result->feeds);
        self::assertSame(2, $result->subscriptions);

        $restored = $this->reload($user);
        self::assertSame('de', $restored->getLocale());
        self::assertTrue(StoredUserSettings::reading($this->entityManager, $restored)->isScrapeFallbackEnabled());

        $tags = $this->entityManager->getRepository(Tag::class)->findBy(['user' => $userId], ['name' => 'ASC']);
        self::assertCount(2, $tags);
        $tagShapes = array_map(
            static fn (Tag $tag): array => [$tag->getName(), $tag->getColor(), $tag->getIcon(), $tag->getPosition()],
            $tags,
        );
        self::assertSame(
            [['News', '#c3b2a1', null, 2], ['Tech', '#a1b2c3', 'chip', 1]],
            $tagShapes,
        );

        self::assertSame($before, $this->subscriptionShapes($userId));
    }

    public function testTheIncludedNetworksSurviveARestoreOverAnAccountThatAlreadyHasThem(): void
    {
        $source = $this->fullyPopulatedAccount()->create('networks-source@example.com');
        $foundation = $this->backupOf($source);
        $this->entityManager->persist(new SavedSearchNetworkInclusion($this->reload($source), SocialNetwork::Bluesky));
        $this->entityManager->flush();

        $this->restorer()->start($this->reload($source), $foundation, 'REPLACE');

        self::assertSame([SocialNetwork::Mastodon], $this->includedNetworksOf($source));
    }

    public function testAnAccountLineWithoutIncludedNetworksRestoresWithNoneIncluded(): void
    {
        $user = $this->userFactory->create('networks-missing@example.com');
        $this->entityManager->persist(new SavedSearchNetworkInclusion($user, SocialNetwork::Bluesky));
        $this->entityManager->flush();

        $this->restorer()->start($this->reload($user), $this->foundationGzip(), 'REPLACE');

        self::assertSame([], $this->includedNetworksOf($user));
    }

    public function testAnUnknownIncludedNetworkInTheFileIsDropped(): void
    {
        $user = $this->userFactory->create('networks-unknown@example.com');
        $foundation = $this->gzipOf([
            $this->headerLine(part: 0, parts: 1, totals: ['entries' => 0, 'entryStates' => 0]),
            ['kind' => 'account', 'locale' => 'en', 'scrapeFallbackEnabled' => false, 'magazineStyle' => 'boxed',
                'savedSearchIncludedNetworks' => ['myspace', 'bluesky', 7]],
            ['kind' => 'footer', 'counts' => [
                'tag' => 0, 'savedSearch' => 0, 'feed' => 0, 'subscription' => 0, 'entry' => 0, 'entryState' => 0,
            ]],
        ]);

        $this->restorer()->start($this->reload($user), $foundation, 'REPLACE');

        self::assertSame([SocialNetwork::Bluesky], $this->includedNetworksOf($user));
    }

    public function testANetworkListedTwiceInTheFileRestoresAsOneInclusion(): void
    {
        $user = $this->userFactory->create('networks-twice@example.com');
        $foundation = $this->gzipOf([
            $this->headerLine(part: 0, parts: 1, totals: ['entries' => 0, 'entryStates' => 0]),
            ['kind' => 'account', 'locale' => 'en', 'scrapeFallbackEnabled' => false, 'magazineStyle' => 'boxed',
                'savedSearchIncludedNetworks' => ['bluesky', 'bluesky']],
            ['kind' => 'footer', 'counts' => [
                'tag' => 0, 'savedSearch' => 0, 'feed' => 0, 'subscription' => 0, 'entry' => 0, 'entryState' => 0,
            ]],
        ]);

        $this->restorer()->start($this->reload($user), $foundation, 'REPLACE');

        self::assertSame([SocialNetwork::Bluesky], $this->includedNetworksOf($user));
    }

    public function testTheExcludedForYouNetworksSurviveARestoreOverAnAccountThatAlreadyHasThem(): void
    {
        $source = $this->fullyPopulatedAccount()->create('for-you-networks-source@example.com');
        $foundation = $this->backupOf($source);
        $this->entityManager->persist(new NetworkExclusion(
            $this->reload($source),
            SocialNetwork::Mastodon,
            InclusionSurface::ForYou,
        ));
        $this->entityManager->flush();

        $this->restorer()->start($this->reload($source), $foundation, 'REPLACE');

        self::assertSame([SocialNetwork::Bluesky], $this->forYouExcludedNetworksOf($source));
    }

    public function testAnAccountLineWithoutForYouExclusionsRestoresWithEveryNetworkIncluded(): void
    {
        $user = $this->userFactory->create('for-you-networks-missing@example.com');
        $this->entityManager->persist(
            new NetworkExclusion($user, SocialNetwork::Bluesky, InclusionSurface::ForYou),
        );
        $this->entityManager->flush();

        $this->restorer()->start($this->reload($user), $this->foundationGzip(), 'REPLACE');

        self::assertSame([], $this->forYouExcludedNetworksOf($user));
    }

    public function testTheExcludedAllItemsNetworksSurviveTheRestoreRoundTrip(): void
    {
        $source = $this->fullyPopulatedAccount()->create('all-items-networks-source@example.com');
        $foundation = $this->backupOf($source);
        $target = $this->userFactory->create('all-items-networks-target@example.com');

        $this->restorer()->start($this->reload($target), $foundation, 'REPLACE');

        self::assertSame(
            [SocialNetwork::Mastodon],
            $this->excludedNetworksOf($target, InclusionSurface::AllItems),
        );
        self::assertSame([SocialNetwork::Bluesky], $this->forYouExcludedNetworksOf($target));
    }

    public function testTheExcludedTrendingNetworksSurviveTheRestoreRoundTrip(): void
    {
        $source = $this->fullyPopulatedAccount()->create('trending-networks-source@example.com');
        $foundation = $this->backupOf($source);
        $target = $this->userFactory->create('trending-networks-target@example.com');

        $this->restorer()->start($this->reload($target), $foundation, 'REPLACE');

        self::assertSame(
            [SocialNetwork::Mastodon],
            $this->excludedNetworksOf($target, InclusionSurface::Trending),
        );
    }

    public function testAnAccountLineWithoutAllItemsExclusionsRestoresWithEveryNetworkIncluded(): void
    {
        $user = $this->userFactory->create('all-items-networks-missing@example.com');
        $this->entityManager->persist(
            new NetworkExclusion($user, SocialNetwork::Bluesky, InclusionSurface::AllItems),
        );
        $this->entityManager->flush();

        $this->restorer()->start($this->reload($user), $this->foundationGzip(), 'REPLACE');

        self::assertSame([], $this->excludedNetworksOf($user, InclusionSurface::AllItems));
    }

    public function testAnUnknownExcludedForYouNetworkInTheFileIsDropped(): void
    {
        $user = $this->userFactory->create('for-you-networks-unknown@example.com');
        $foundation = $this->gzipOf([
            $this->headerLine(part: 0, parts: 1, totals: ['entries' => 0, 'entryStates' => 0]),
            ['kind' => 'account', 'locale' => 'en', 'scrapeFallbackEnabled' => false, 'magazineStyle' => 'boxed',
                'forYouExcludedNetworks' => ['myspace', 'mastodon', 7]],
            ['kind' => 'footer', 'counts' => [
                'tag' => 0, 'savedSearch' => 0, 'feed' => 0, 'subscription' => 0, 'entry' => 0, 'entryState' => 0,
            ]],
        ]);

        $this->restorer()->start($this->reload($user), $foundation, 'REPLACE');

        self::assertSame([SocialNetwork::Mastodon], $this->forYouExcludedNetworksOf($user));
    }

    /** @return list<SocialNetwork> */
    private function forYouExcludedNetworksOf(User $user): array
    {
        return $this->excludedNetworksOf($user, InclusionSurface::ForYou);
    }

    /** @return list<SocialNetwork> */
    private function excludedNetworksOf(User $user, InclusionSurface $surface): array
    {
        $this->entityManager->clear();
        $exclusions = self::getContainer()->get(NetworkExclusionRepository::class);
        self::assertInstanceOf(NetworkExclusionRepository::class, $exclusions);

        return $exclusions->excludedNetworks($user->requireId(), $surface);
    }

    /** @return list<SocialNetwork> */
    private function includedNetworksOf(User $user): array
    {
        $this->entityManager->clear();
        $inclusions = self::getContainer()->get(SavedSearchNetworkInclusionRepository::class);
        self::assertInstanceOf(SavedSearchNetworkInclusionRepository::class, $inclusions);

        return $inclusions->findIncludedNetworks($user->requireId());
    }

    /**
     * `slug` is NOT_BACKED_UP because ids change, so the restore must regenerate it; a null slug silently breaks every
     * sidebar link and reader route to the search.
     */
    public function testRestoreRegeneratesTheSavedSearchSlug(): void
    {
        $user = $this->seededUser('slug-restore@example.com');
        $userId = $user->requireId();
        $gzip = $this->backupOf($user);

        $this->restorer()->start($this->reload($user), $gzip, 'REPLACE');

        $this->entityManager->clear();
        $restored = $this->entityManager->getRepository(SavedSearch::class)
            ->findOneBy(['user' => $userId, 'term' => 'rust lang']);
        self::assertInstanceOf(SavedSearch::class, $restored);

        $slugger = self::getContainer()->get(SavedSearchSlug::class);
        self::assertInstanceOf(SavedSearchSlug::class, $slugger);
        self::assertSame(
            $slugger->build($restored->requireId(), $restored->getTerm()),
            $restored->getSlug(),
        );
    }

    /**
     * The read half of BackupSchemaCoverageTest's write proof, off the same BackupFieldDeclarations::BACKED_UP list.
     * Restores onto a fresh account: the source's own Feed row would only be referenced, never written from the file.
     */
    public function testEveryBackedUpFieldSurvivesTheRestoreRoundTrip(): void
    {
        $source = $this->fullyPopulatedAccount()->create('drift-source@example.com');
        $foundation = $this->backupOf($source);
        $entryParts = $this->entryPartsOf($source);
        $sourceRows = $this->fixtureRowsOf($source);
        $sourceCards = $this->linkCardsOf($sourceRows['entry']);
        $sourceQuote = $sourceRows['entry']->getQuotedPost();

        $target = $this->userFactory->create('drift-target@example.com');
        $this->deleteEveryFeed();

        $this->restoreFrom($target, $foundation, $entryParts);
        $targetRows = $this->fixtureRowsOf($this->reload($target));

        $this->assertFieldsRoundTripped(User::class, $sourceRows['user'], $targetRows['user']);
        $this->assertFieldsRoundTripped(
            ReadingSettings::class,
            $sourceRows['readingSettings'],
            $targetRows['readingSettings'],
            ['hiddenTraits.bits'],
        );
        self::assertNotSame(0, $sourceRows['readingSettings']->getHiddenTraits()->toBits());
        self::assertEquals(
            $sourceRows['readingSettings']->getHiddenTraits(),
            $targetRows['readingSettings']->getHiddenTraits(),
        );
        $this->assertFieldsRoundTripped(
            SharingSettings::class,
            $sourceRows['sharingSettings'],
            $targetRows['sharingSettings'],
        );
        $this->assertFieldsRoundTripped(
            FeedDirectoryScope::class,
            $sourceRows['feedDirectoryScope'],
            $targetRows['feedDirectoryScope'],
        );
        $this->assertFieldsRoundTripped(Tag::class, $sourceRows['tag'], $targetRows['tag'], ['parent']);
        self::assertSame('Reading', $targetRows['tag']->getParent()?->getName());
        $this->assertFieldsRoundTripped(SavedSearch::class, $sourceRows['savedSearch'], $targetRows['savedSearch']);
        $this->assertFieldsRoundTripped(Feed::class, $sourceRows['feed'], $targetRows['feed'], ['traits.language']);
        self::assertNotNull($sourceRows['feed']->getLanguage());
        self::assertSame($sourceRows['feed']->getLanguage(), $targetRows['feed']->getLanguage());

        $this->assertFieldsRoundTripped(
            Subscription::class,
            $sourceRows['subscription'],
            $targetRows['subscription'],
            ['feed', 'subscriptionTags'],
        );
        self::assertSame($sourceRows['feed']->getUrl(), $targetRows['subscription']->getFeed()->getUrl());
        self::assertSame(
            $this->tagAssignments($sourceRows['subscription']),
            $this->tagAssignments($targetRows['subscription']),
        );

        $this->assertFieldsRoundTripped(
            SubscriptionTag::class,
            $sourceRows['subscriptionTag'],
            $targetRows['subscriptionTag'],
            ['tag'],
        );
        self::assertSame(
            $sourceRows['subscriptionTag']->getTag()->getName(),
            $targetRows['subscriptionTag']->getTag()->getName(),
        );

        $this->assertFieldsRoundTripped(
            Entry::class,
            $sourceRows['entry'],
            $targetRows['entry'],
            [
                'feed', 'guid.value', 'mediaSet.media', 'mediaSet.attachments', 'mediaSet.chapters.chapters',
                'mediaSet.chapters.url', 'location.url', 'image.renditions',
                'discussion.url', 'discussion.commentsFeedUrl', 'discussion.commentsLoad',
                'headline.title', 'headline.derived', 'author.name', 'author.profileUrl', 'author.avatarUrl',
                'share.quotedPost.url', 'share.quotedPost.authorName', 'share.quotedPost.authorHandle',
                'share.quotedPost.authorAvatarUrl', 'share.quotedPost.postedAt', 'share.quotedPost.text',
                'share.quotedPost.media', 'share.quotedPost.nestedUrl', 'share.quotedPost.nestedHandle',
                'quotedLink', 'text.summary', 'text.contentHtml', 'text.language',
            ],
        );
        self::assertEquals($sourceRows['entry']->getText(), $targetRows['entry']->getText());
        self::assertSame($sourceRows['feed']->getUrl(), $targetRows['entry']->getFeed()->getUrl());
        self::assertEquals($sourceRows['entry']->getMedia(), $targetRows['entry']->getMedia());
        self::assertEquals($sourceRows['entry']->getAttachments(), $targetRows['entry']->getAttachments());
        self::assertNotNull($targetRows['entry']->getChaptersUrl());
        self::assertSame($sourceRows['entry']->getChaptersUrl(), $targetRows['entry']->getChaptersUrl());
        self::assertEquals(
            $sourceRows['entry']->getImage()->getRenditions(),
            $targetRows['entry']->getImage()->getRenditions(),
        );
        self::assertSame($sourceRows['entry']->getGuid(), $targetRows['entry']->getGuid());
        self::assertSame($sourceRows['entry']->getUrl(), $targetRows['entry']->getUrl());
        self::assertNotNull($sourceRows['entry']->getLocation()->getArticleHash());
        self::assertSame(
            $sourceRows['entry']->getLocation()->getArticleHash(),
            $targetRows['entry']->getLocation()->getArticleHash(),
        );
        self::assertSame($sourceRows['entry']->getTitle(), $targetRows['entry']->getTitle());
        self::assertSame($sourceRows['entry']->getAuthor()->getName(), $targetRows['entry']->getAuthor()->getName());
        self::assertNotNull($sourceRows['entry']->getAuthor()->getProfileUrl());
        self::assertSame(
            $sourceRows['entry']->getAuthor()->getProfileUrl(),
            $targetRows['entry']->getAuthor()->getProfileUrl(),
        );
        self::assertNotNull($sourceRows['entry']->getAuthor()->getAvatarUrl());
        self::assertSame(
            $sourceRows['entry']->getAuthor()->getAvatarUrl(),
            $targetRows['entry']->getAuthor()->getAvatarUrl(),
        );
        self::assertTrue($sourceRows['entry']->isTitleDerived());
        self::assertTrue($targetRows['entry']->isTitleDerived());
        self::assertEquals($sourceRows['entry']->getDiscussion(), $targetRows['entry']->getDiscussion());
        self::assertEquals($sourceRows['entry']->getShareKind(), $targetRows['entry']->getShareKind());
        self::assertNotNull($sourceQuote?->linkCard);
        self::assertEquals($sourceQuote, $targetRows['entry']->getQuotedPost());
        self::assertNotSame([], $sourceCards);
        self::assertEquals($sourceCards, $this->linkCardsOf($targetRows['entry']));

        $this->assertFieldsRoundTripped(
            EntryState::class,
            $sourceRows['entryState'],
            $targetRows['entryState'],
            ['entry'],
        );
        $restoredEntry = $targetRows['entryState']->getEntry();
        self::assertSame(
            [$sourceRows['feed']->getUrl(), $sourceRows['entry']->getGuidHash()],
            [$restoredEntry->getFeed()->getUrl(), $restoredEntry->getGuidHash()],
        );
    }

    public function testRulesRoundTripAndRematch(): void
    {
        $user = $this->userFactory->create('muted-round-trip@example.com');
        $feed = $this->persistFeed();
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 08:00:00')));
        $entry = $this->persistEntry($feed, 'Golem (g+) on the front page');
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Words, '(g+)'));
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();
        $this->persistEntry($this->persistFeed('https://elsewhere.example/feed.xml'), 'An article already here');

        $this->restoreFrom($user, $foundation, $entryParts);

        $this->entityManager->clear();
        $rules = $this->entityManager->getRepository(Rule::class)->findBy(['user' => $user->requireId()]);
        self::assertCount(1, $rules);
        self::assertSame([RuleConditionKind::Words, '(g+)'], [$rules[0]->getKind(), $rules[0]->getTerm()]);
        self::assertTrue($rules[0]->isBackfilling());
        self::assertSame(1, $this->scalarInt(
            'SELECT COUNT(*) FROM muted_entry muted JOIN entry ON entry.id = muted.entry_id '
            . 'WHERE muted.user_id = ? AND entry.title = ?',
            [$user->requireId(), 'Golem (g+) on the front page'],
        ));
    }

    public function testAPostStoredBetweenTheRestoreAndTheFirstSliceIsMuted(): void
    {
        $user = $this->userFactory->create('muted-late-post@example.com');
        $feed = $this->persistFeed();
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 08:00:00')));
        $this->persistRule($user, RuleConditionKind::Words, '(g+)');
        $this->restoreFrom($user, $this->backupOf($user), []);
        $this->persistEntry($this->reload($feed), '(g+) stored by a refresh');

        $this->sweepRules();

        self::assertSame(
            ['(g+) stored by a refresh'],
            $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT entry.title FROM muted_entry muted JOIN entry ON entry.id = muted.entry_id'
                . ' WHERE muted.user_id = ?',
                [$user->requireId()],
            ),
        );
        self::assertFalse($this->requireOnlyRule($user)->isBackfilling());
    }

    public function testARestrictedRuleRoundTripsOntoItsFeed(): void
    {
        $user = $this->userFactory->create('restricted-round-trip@example.com');
        $other = $this->persistFeed(self::ONE_URL);
        $chosen = $this->persistFeed(self::TWO_URL);
        $this->entityManager->persist(new Subscription($user, $other, new \DateTimeImmutable('2026-11-01 08:00:00')));
        $this->entityManager->persist(new Subscription($user, $chosen, new \DateTimeImmutable('2026-11-02 08:00:00')));
        $this->persistEntry($other, 'Golem (g+) in the other feed');
        $this->persistEntry($chosen, 'Golem (g+) in the chosen feed');
        $this->persistRestrictedRule($user, RuleConditionKind::Words, '(g+)', $chosen);
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();

        $this->restoreFrom($user, $foundation, $entryParts);

        $rule = $this->requireOnlyRule($user);
        self::assertFalse($rule->isForAllFeeds());
        self::assertSame([self::TWO_URL], self::chosenFeedUrls($rule));
        self::assertSame(
            ['Golem (g+) in the chosen feed'],
            $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT entry.title FROM muted_entry muted JOIN entry ON entry.id = muted.entry_id'
                . ' WHERE muted.user_id = ?',
                [$user->requireId()],
            ),
        );
    }

    public function testARuleOnAnAuthorFeedRoundTripsOntoThatFeed(): void
    {
        $user = $this->userFactory->create('author-round-trip@example.com');
        $author = new NetworkFeedSubscriptions($this->entityManager)
            ->subscribe($user, 'social:bluesky:4:author:' . BlueskyProfiles::RUSTY, SourceFormat::BLUESKY_API)
            ->getFeed();
        $account = SocialFeeds::persistedAccount($this->entityManager, SocialAccounts::blueskyOf($user));
        $this->entityManager->persist(
            new SocialFeed($account, $author, SocialFeedKind::Author, BlueskyProfiles::RUSTY),
        );
        $this->persistRestrictedRule($user, RuleConditionKind::Words, '(g+)', $author);
        $foundation = $this->backupOf($user);
        $this->deleteEveryFeed();

        $this->restoreFrom($user, $foundation, []);

        $rule = $this->requireOnlyRule($user);
        self::assertFalse($rule->isForAllFeeds());
        self::assertSame(
            ['https://bsky.app/profile/' . BlueskyProfiles::RUSTY . '/rss'],
            self::chosenFeedUrls($rule),
        );
    }

    public function testAFeedTheRestoreDoesNotBringBackIsLeftOut(): void
    {
        $user = $this->emptyAccount();

        $this->restoreFrom(
            $user,
            $this->foundationWithRuleOn(['https://gone.example/feed.xml', self::FOUNDATION_FEED_URL]),
            [],
        );

        $rule = $this->requireOnlyRule($user);
        self::assertFalse($rule->isForAllFeeds());
        self::assertSame([self::FOUNDATION_FEED_URL], self::chosenFeedUrls($rule));
    }

    public function testARuleWhoseFeedsAreAllMissingRestoresWithNoFeedLeft(): void
    {
        $user = $this->emptyAccount();

        $this->restoreFrom($user, $this->foundationWithRuleOn(['https://gone.example/feed.xml']), []);

        $rule = $this->requireOnlyRule($user);
        self::assertFalse($rule->isForAllFeeds());
        self::assertSame([], $rule->getSubscriptions());
    }

    /** @param list<string> $feedUrls */
    private function foundationWithRuleOn(array $feedUrls): string
    {
        return $this->foundationWithRules([
            ['kind' => 'words', 'term' => '(g+)', 'feeds' => $feedUrls, 'action' => 'mute'],
        ]);
    }

    private function requireOnlyRule(User $user): Rule
    {
        $this->entityManager->clear();
        $rules = $this->entityManager->getRepository(Rule::class)->findBy(['user' => $user->requireId()]);
        self::assertCount(1, $rules);

        return $rules[0];
    }

    /** @return list<string> */
    private static function chosenFeedUrls(Rule $rule): array
    {
        return array_map(
            static fn (Subscription $subscription): string => $subscription->getFeed()->getUrl(),
            $rule->getSubscriptions(),
        );
    }

    #[DataProvider('whetherThePostsAreStillThere')]
    public function testRulesRoundTripWithTheirLabels(bool $arePostsStillThere): void
    {
        $user = $this->userFactory->create('rules-round-trip@example.com');
        $this->seedLabelledPosts($user);
        $foundation = $this->withoutLabelLine($this->backupOf($user), 'Unlisted');
        $entryParts = $this->entryPartsOf($user);
        if (!$arePostsStillThere) {
            $this->deleteEveryFeed();
            $this->entityManager->getConnection()->executeStatement('DELETE FROM label WHERE name = ?', ['Unlisted']);
        }

        $this->restoreFrom($user, $foundation, $entryParts);
        $this->sweepRules();

        self::assertSame([
            ['(spoiler)', 'mute', null, null],
            ['golem', 'label', 'Unlisted', null],
            ['review', 'label', 'Work', self::ONE_URL],
        ], $this->findRuleRows($user));
        $labelledByHand = [
            ['Review with both', 'Private', '2026-12-02 08:00:00', null],
            ['Review with the same label by hand', 'Work', '2026-12-01 08:00:00', null],
        ];
        $labelledByGolem = ['Golem elsewhere', 'Unlisted', '2026-11-29 10:00:00', 'golem'];
        self::assertSame([
            $labelledByGolem,
            ['Review by rule', 'Work', '2026-11-29 10:00:00', 'review'],
            ['Review taken off', 'Work', '2026-11-29 10:00:00', 'review'],
            $labelledByHand[0],
            ['Review with both', 'Work', '2026-11-29 10:00:00', 'review'],
            $labelledByHand[1],
        ], $this->findEntryLabelRows($user));
        self::assertSame(['Ending (spoiler)'], $this->findMutedTitles($user));

        $this->removeRule($user, 'review');

        self::assertSame([$labelledByGolem, ...$labelledByHand], $this->findEntryLabelRows($user));
    }

    /** @return iterable<string, array{bool}> */
    public static function whetherThePostsAreStillThere(): iterable
    {
        yield 'the restore brings the posts back' => [false];
        yield 'the posts are still there' => [true];
    }

    #[TestWith([1], 'sent once')]
    #[TestWith([2], 'sent twice')]
    public function testAHandLabelComesBackWithItsDateWhenARuleReachesThePostFirst(int $timesSent): void
    {
        $user = $this->userFactory->create('rule-first@example.com');
        $this->seedLabelledPosts($user);
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $title = 'Review with the same label by hand';

        $this->restoreFrom($user, $foundation, []);
        $this->sweepRules();

        self::assertContains([$title, 'Work', '2026-11-29 10:00:00', 'review'], $this->findEntryLabelRows($user));

        for ($sent = 0; $sent < $timesSent; ++$sent) {
            foreach ($entryParts as $entryPart) {
                $this->entryPartRestorer()->load($this->reload($user), $entryPart);
            }
        }

        self::assertSame([
            ['Golem elsewhere', 'Unlisted', '2026-11-29 10:00:00', 'golem'],
            ['Review by rule', 'Work', '2026-11-29 10:00:00', 'review'],
            ['Review taken off', 'Work', '2026-11-29 10:00:00', 'review'],
            ['Review with both', 'Private', '2026-12-02 08:00:00', null],
            ['Review with both', 'Work', '2026-11-29 10:00:00', 'review'],
            [$title, 'Work', '2026-12-01 08:00:00', null],
        ], $this->findEntryLabelRows($user));
    }

    public function testARestoreReplacesTheRulesOfTheAccount(): void
    {
        $user = $this->emptyAccount();
        $this->persistRule($user, RuleConditionKind::Words, 'muted here');
        $this->persistLabelingRule($this->labelNamed($user, 'Work'), 'labelled here');

        $this->restoreFrom($user, $this->foundationWithRules([
            ['kind' => 'words', 'term' => 'from the file', 'action' => 'mute'],
        ]), []);

        self::assertSame([['from the file', 'mute', null, null]], $this->findRuleRows($user));
    }

    public function testAnAccountLineOfTheOldFormatRestoresItsMutedTermsAsMuteRules(): void
    {
        $user = $this->emptyAccount();
        $oldLine = '{"kind":"account","locale":"de","scrapeFallbackEnabled":true,"magazineStyle":"airy",'
            . '"sidebarStyle":"airy","theme":"classic","handedness":"left","readingWidth":"wide","sharingEnabled":true,'
            . '"hiddenShareTargets":["mastodon","email"],"rememberShares":false,"trendingEnabled":false,'
            . '"confirmMarkRead":false,"articleLinkMenu":true,"hiddenTraits":["youtube_short"],'
            . '"feedDirectoryScope":{"countries":["DE"],"languages":["de"]},'
            . '"savedSearchIncludedNetworks":["bluesky"],"forYouExcludedNetworks":["mastodon"],'
            . '"allItemsExcludedNetworks":["bluesky"],"trendingExcludedNetworks":["mastodon"],'
            . '"yourStreamExcludedNetworks":[],"mutedTerms":[{"kind":"words","term":"(g+)"},'
            . '{"kind":"account","term":"@Name@Host","feeds":["' . self::FOUNDATION_FEED_URL . '"]}]}';

        $this->restoreFrom($user, $this->foundationWithAccountLine($oldLine), []);

        self::assertSame([
            ['(g+)', 'mute', null, null],
            ['@Name@Host', 'mute', null, self::FOUNDATION_FEED_URL],
        ], $this->findRuleRows($user));
        self::assertSame('de', $this->reload($user)->getLocale());
    }

    public function testARuleRestoresTheLabelNoLabelLineLists(): void
    {
        $user = $this->emptyAccount();

        $this->restoreFrom($user, $this->foundationWithRules([
            ['kind' => 'words', 'term' => 'one', 'action' => 'label', 'label' => 'Also unlisted'],
            ['kind' => 'words', 'term' => 'two', 'action' => 'label', 'label' => 'read LATER'],
        ]), []);

        self::assertSame(
            [['one', 'label', 'Also unlisted', null], ['two', 'label', 'Read later', null]],
            $this->findRuleRows($user),
        );
        self::assertSame(['Read later', 'Also unlisted'], $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT name FROM label WHERE user_id = ? ORDER BY position',
            [$user->requireId()],
        ));
    }

    public function testRulesWhoseLabelsDifferOnlyInCaseRestoreAsOne(): void
    {
        $user = $this->emptyAccount();

        $this->restoreFrom($user, $this->foundationWithRules([
            ['kind' => 'words', 'term' => 'one', 'action' => 'label', 'label' => 'Work'],
            ['kind' => 'words', 'term' => 'One', 'action' => 'label', 'label' => 'WORK'],
            ['kind' => 'words', 'term' => 'two', 'action' => 'mute'],
        ]), []);

        self::assertSame(
            [['one', 'label', 'Work', null], ['two', 'mute', null, null]],
            $this->findRuleRows($user),
        );
    }

    #[DataProvider('markAllReadDates')]
    public function testAHandLabelOnAnArticleWithoutAMarkComesBackAndTheArticleReadsAsBefore(
        ?string $markedReadUntil,
        bool $expectedRead,
    ): void {
        $user = $this->userFactory->create('label-without-mark@example.com');
        $feed = $this->persistFeed();
        $this->subscribe($user, $feed)->setMarkedReadUntil(
            null === $markedReadUntil ? null : new \DateTimeImmutable($markedReadUntil),
        );
        $labelledAt = new \DateTimeImmutable('2026-12-01 08:00:00');
        $this->attachLabel($this->labelNamed($user, 'Work'), $this->persistEntry($feed, 'Never opened'), $labelledAt);
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM entry_state'));
        self::assertSame($expectedRead, $this->readsAsRead($user, 'Never opened'));
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();

        $this->restoreFrom($user, $foundation, $entryParts);

        self::assertSame(
            [['Never opened', 'Work', '2026-12-01 08:00:00', null]],
            $this->findEntryLabelRows($user),
        );
        self::assertSame($expectedRead, $this->readsAsRead($user, 'Never opened'));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM entry_state WHERE is_viewed = 1'));
    }

    /** @return iterable<string, array{?string, bool}> the article is of 2026-11-29 10:00 */
    public static function markAllReadDates(): iterable
    {
        yield 'unread' => [null, false];
        yield 'read with its whole feed' => ['2026-11-30 10:00:00', true];
    }

    private function readsAsRead(User $user, string $title): bool
    {
        $entries = self::getContainer()->get(EntryListRepository::class);
        self::assertInstanceOf(EntryListRepository::class, $entries);
        $entryId = $this->scalarInt('SELECT id FROM entry WHERE title = ?', [$title]);

        return $entries->getRowForUser($user->requireId(), $entryId)->marks->isHidden;
    }

    /** A mute rule and two label rules, one on a chosen feed, over posts with each mix of hand and rule labels. */
    private function seedLabelledPosts(User $user): void
    {
        $chosen = $this->persistFeed(self::ONE_URL);
        $other = $this->persistFeed(self::TWO_URL);
        $this->subscribe($user, $chosen);
        $this->subscribe($user, $other);
        $this->persistRule($user, RuleConditionKind::Words, '(spoiler)');
        $work = $this->labelNamed($user, 'Work');
        $private = $this->labelNamed($user, 'Private');
        $review = $this->persistLabelingRule($work, 'review');
        $review->restrictToSubscriptions([
            $this->entityManager->getRepository(Subscription::class)->findOneBy(['user' => $user, 'feed' => $chosen])
                ?? throw new \LogicException('The user follows the chosen feed.'),
        ]);
        $this->persistLabelingRule($this->labelNamed($user, 'Unlisted'), 'golem');

        $this->persistEntry($chosen, 'Ending (spoiler)');
        $this->attachLabelByRule($work, $this->persistEntry($chosen, 'Review by rule'), $review);
        $this->attachLabel(
            $work,
            $this->persistEntry($chosen, 'Review with the same label by hand'),
            new \DateTimeImmutable('2026-12-01 08:00:00'),
        );
        $both = $this->persistEntry($chosen, 'Review with both');
        $this->attachLabelByRule($work, $both, $review);
        $this->attachLabel($private, $both, new \DateTimeImmutable('2026-12-02 08:00:00'));
        $this->markTakenOff($work, $this->persistEntry($chosen, 'Review taken off'));
        $this->persistEntry($other, 'Review in the other feed');
        $this->persistEntry($other, 'Golem elsewhere');
    }

    private function sweepRules(): void
    {
        $this->entityManager->clear();
        $backfill = self::getContainer()->get(RuleBackfill::class);
        self::assertInstanceOf(RuleBackfill::class, $backfill);

        self::assertTrue($backfill->sweep(new \DateTimeImmutable('+1 minute'))->caughtUp);
    }

    private function removeRule(User $user, string $term): void
    {
        $editor = self::getContainer()->get(RuleEditor::class);
        self::assertInstanceOf(RuleEditor::class, $editor);
        $rule = $this->entityManager->getRepository(Rule::class)
            ->findOneBy(['user' => $user->requireId(), 'term' => $term]);
        self::assertInstanceOf(Rule::class, $rule);

        $editor->remove($rule);
    }

    /** @return list<array<mixed>> term, action, label name and chosen feed of each rule */
    private function findRuleRows(User $user): array
    {
        return $this->entityManager->getConnection()->fetchAllNumeric(
            'SELECT rule.term, rule.action, label.name, feed.url FROM rule'
            . ' LEFT JOIN label ON label.id = rule.label_id'
            . ' LEFT JOIN rule_subscription chosen ON chosen.rule_id = rule.id'
            . ' LEFT JOIN subscription ON subscription.id = chosen.subscription_id'
            . ' LEFT JOIN feed ON feed.id = subscription.feed_id'
            . ' WHERE rule.user_id = ? ORDER BY rule.term',
            [$user->requireId()],
        );
    }

    /** @return list<array<mixed>> title, label name, date and the term of the rule that set it, null by hand */
    private function findEntryLabelRows(User $user): array
    {
        return $this->entityManager->getConnection()->fetchAllNumeric(
            'SELECT entry.title, label.name, link.labeled_at, rule.term FROM entry_label link'
            . ' JOIN label ON label.id = link.label_id JOIN entry ON entry.id = link.entry_id'
            . ' LEFT JOIN entry_label_rule matched ON matched.entry_id = link.entry_id AND matched.rule_id IN'
            . ' (SELECT id FROM rule WHERE label_id = link.label_id)'
            . ' LEFT JOIN rule ON rule.id = matched.rule_id AND link.by_hand = 0'
            . ' WHERE label.user_id = ? ORDER BY entry.title, label.name, rule.term',
            [$user->requireId()],
        );
    }

    /** @return list<mixed> */
    private function findMutedTitles(User $user): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT entry.title FROM muted_entry muted JOIN entry ON entry.id = muted.entry_id WHERE muted.user_id = ?',
            [$user->requireId()],
        );
    }

    private function withoutLabelLine(string $foundation, string $name): string
    {
        return $this->withLinesEdited($foundation, static function (array $line) use ($name): ?array {
            if ('footer' === $line['kind'] && \is_array($line['counts']) && \is_int($line['counts']['label'])) {
                --$line['counts']['label'];
            }

            return 'label' === $line['kind'] && $name === $line['name'] ? null : $line;
        });
    }

    private function foundationWithAccountLine(string $accountLine): string
    {
        $decoded = json_decode($accountLine, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */

        return $this->withLinesEdited(
            $this->foundationGzip(),
            static fn (array $line): array => 'account' === $line['kind'] ? $decoded : $line,
        );
    }

    /** @param list<array<string, mixed>> $rules */
    private function foundationWithRules(array $rules): string
    {
        return $this->withLinesEdited(
            $this->foundationGzip(),
            static fn (array $line): array => 'account' === $line['kind'] ? [...$line, 'rules' => $rules] : $line,
        );
    }

    public function testATitleRuleRoundTripsAndRematchesOnlyTheWholeTitle(): void
    {
        $user = $this->userFactory->create('muted-title-round-trip@example.com');
        $feed = $this->persistFeed();
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 08:00:00')));
        $entry = $this->persistEntry($feed, 'Weekly Roundup');
        $this->persistEntry($feed, 'The Weekly Roundup is back');
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Title, 'Weekly Roundup'));
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();

        $this->restoreFrom($user, $foundation, $entryParts);

        $this->entityManager->clear();
        $rules = $this->entityManager->getRepository(Rule::class)->findBy(['user' => $user->requireId()]);
        self::assertSame(
            [[RuleConditionKind::Title, 'Weekly Roundup']],
            array_map(static fn (Rule $rule): array => [$rule->getKind(), $rule->getTerm()], $rules),
        );
        self::assertSame(['Weekly Roundup'], $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT entry.title FROM muted_entry muted JOIN entry ON entry.id = muted.entry_id WHERE muted.user_id = ?',
            [$user->requireId()],
        ));
    }

    public function testACategoryRuleRoundTripsAndRematchesARestoredEntry(): void
    {
        $user = $this->userFactory->create('muted-category-round-trip@example.com');
        $feed = $this->persistFeed();
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 08:00:00')));
        $this->persistEntry($feed, 'Untagged, ahead of the tagged one');
        $entry = $this->persistEntry($feed, 'Tagged');
        $this->persistCategories($entry, 'Sponsored', 'News');
        $this->muteEntry($user, $entry, $this->persistRule($user, RuleConditionKind::Category, 'sponsored'));
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();

        $this->restoreFrom($user, $foundation, $entryParts);

        $this->entityManager->clear();
        self::assertSame(['Sponsored', 'News'], $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT link.label FROM entry_category link JOIN entry ON entry.id = link.entry_id'
            . ' WHERE entry.title = ? ORDER BY link.position',
            ['Tagged'],
        ));
        self::assertSame(['Tagged'], $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT entry.title FROM muted_entry muted JOIN entry ON entry.id = muted.entry_id WHERE muted.user_id = ?',
            [$user->requireId()],
        ));
    }

    public function testAnExistingEntryKeepsItsOwnCategories(): void
    {
        $user = $this->userFactory->create('existing-categories@example.com');
        $feed = $this->persistFeed();
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 08:00:00')));
        $entry = $this->persistEntry($feed, 'Local entry');
        $this->persistCategories($entry, 'Sponsored');
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->entityManager->getConnection()->executeStatement('DELETE FROM entry_category');
        $managed = $this->entityManager->find(Entry::class, $entry->requireId());
        self::assertInstanceOf(Entry::class, $managed);
        $this->persistCategories($managed, 'Local');

        $this->restoreFrom($user, $foundation, $entryParts);

        $this->entityManager->clear();
        self::assertSame(['Local'], $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT label FROM entry_category WHERE entry_id = ?',
            [$entry->requireId()],
        ));
    }

    public function testALineWithoutCategoriesRestoresNone(): void
    {
        $user = $this->userFactory->create('no-categories@example.com');
        $feed = $this->persistFeed();
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 08:00:00')));
        $entry = $this->persistEntry($feed, 'Bare');
        $this->persistCategories($entry, 'Sponsored');
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();

        $this->restoreFrom($user, $foundation, array_map(
            fn (string $entryPart): string => $this->withoutEntryCategories($entryPart),
            $entryParts,
        ));

        $this->entityManager->clear();
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM entry WHERE title = ?', ['Bare']));
        self::assertSame(0, $this->scalarInt('SELECT COUNT(*) FROM entry_category'));
    }

    public function testRestoredCategoriesAreNormalisedLikeIngest(): void
    {
        $user = $this->userFactory->create('normalised-categories@example.com');
        $feed = $this->persistFeed();
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-11-01 08:00:00')));
        $this->persistEntry($feed, 'Many');
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();
        $this->entityManager->persist(new Category('sponsored', ''));
        $this->entityManager->flush();
        $labels = ['Sponsored', ' sponsored '];
        for ($index = 0; $index < 30; ++$index) {
            $labels[] = 'Topic ' . $index;
        }

        $this->restoreFrom($user, $foundation, array_map(
            fn (string $entryPart): string => $this->withEntryCategories($entryPart, $labels),
            $entryParts,
        ));

        $this->entityManager->clear();
        self::assertSame(30, $this->scalarInt('SELECT COUNT(*) FROM entry_category'));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM category WHERE canonical_key = ?', ['sponsored']));
    }

    public function testACategorySharedByEntriesOfTwoInsertBatchesIsStoredOnceAndLinkedFromBoth(): void
    {
        $user = $this->userFactory->create('wide-categories@example.com');
        $feed = $this->makeFeed('https://wide-categories.example/feed.xml', 'Wide', 'xml');
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01 00:00:00')));
        for ($index = 0; $index < 502; ++$index) {
            $this->makeEntry($feed, 'wide-guid-' . $index, 'Wide ' . $index, '2026-08-02');
        }
        $this->entityManager->flush();
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();

        $this->restorer()->start($this->reload($user), $foundation, 'REPLACE');
        $flushSizes = $this->recordUnitOfWorkSizeAtEveryFlush();
        foreach ($entryParts as $entryPart) {
            $this->entryPartRestorer()->load(
                $this->reload($user),
                $this->withEntryCategories($entryPart, ['Shared']),
            );
        }

        self::assertGreaterThanOrEqual(400, $flushSizes->sizes[0], 'The first batch flushes with its entries managed.');
        self::assertLessThan(
            50,
            $flushSizes->sizes[1],
            'The second batch must start from a unit of work cleared after the first batch categories.',
        );
        $this->entityManager->clear();
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM category'));
        self::assertSame(502, $this->scalarInt('SELECT COUNT(*) FROM entry_category'));
    }

    /** @return object{sizes: list<int>} */
    private function recordUnitOfWorkSizeAtEveryFlush(): object
    {
        $recorder = new class ($this->entityManager) {
            /** @var list<int> */
            public array $sizes = [];

            public function __construct(private readonly EntityManagerInterface $entityManager)
            {
            }

            public function preFlush(): void
            {
                $this->sizes[] = $this->entityManager->getUnitOfWork()->size();
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::preFlush, $recorder);

        return $recorder;
    }

    private function withoutEntryCategories(string $gzip): string
    {
        return $this->withEntryLinesEdited($gzip, static function (array $line): array {
            unset($line['categories']);

            return $line;
        });
    }

    /** @param list<string> $labels */
    private function withEntryCategories(string $gzip, array $labels): string
    {
        return $this->withEntryLinesEdited($gzip, static function (array $line) use ($labels): array {
            $line['categories'] = array_map(
                static fn (string $label): array => ['label' => $label, 'scheme' => null],
                $labels,
            );

            return $line;
        });
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $edit */
    private function withEntryLinesEdited(string $gzip, callable $edit): string
    {
        return $this->withLinesEdited(
            $gzip,
            static fn (array $line): array => 'entry' === ($line['kind'] ?? null) ? $edit($line) : $line,
        );
    }

    /** @param callable(array<string, mixed>): (array<string, mixed>|null) $edit null drops the line */
    private function withLinesEdited(string $gzip, callable $edit): string
    {
        $lines = [];
        foreach ($this->decodedLinesOf($gzip) as $decoded) {
            $edited = $edit($decoded);
            if (null !== $edited) {
                $lines[] = json_encode($edited, \JSON_THROW_ON_ERROR);
            }
        }

        return (string) gzencode(implode("\n", $lines) . "\n");
    }

    public function testAFavoritesLabelsSurviveTheRestoreWithoutDuplicatingTheDefaultLabel(): void
    {
        $source = $this->fullyPopulatedAccount()->create('labels-source@example.com');
        $sourceEntry = $this->fixtureRowsOf($source)['entry'];
        $readLater = new Label($source, 'read later');
        $this->entityManager->persist($readLater);
        $this->attachLabel($readLater, $sourceEntry);
        $foundation = $this->backupOf($source);
        $entryParts = $this->entryPartsOf($source);
        $target = $this->userFactory->create('labels-target@example.com');
        $this->deleteEveryFeed();

        $this->restoreFrom($target, $foundation, $entryParts);

        $targetRows = $this->fixtureRowsOf($this->reload($target));
        self::assertTrue($targetRows['entryState']->isFavorite());
        $targetId = $target->requireId();
        $entryId = $targetRows['entry']->requireId();
        self::assertSame(
            ['Work', 'Read later'],
            array_column($this->entryLabels()->findLabelsByEntryIds($targetId, [$entryId])[$entryId] ?? [], 'name'),
        );
        self::assertSame(
            1,
            $this->scalarInt('SELECT COUNT(*) FROM label WHERE user_id = ? AND LOWER(name) = ?', [
                $targetId,
                'read later',
            ]),
        );
    }

    public function testALabelOnAnUnmarkedArticleComesBackWithItsDate(): void
    {
        $source = $this->fullyPopulatedAccount()->create('label-unmarked-source@example.com');
        $this->removeMarks($source);
        $this->attachLabel(
            $this->labelNamed($source, '2024'),
            $this->fixtureRowsOf($source)['entry'],
            new \DateTimeImmutable('2026-12-01 08:00:00'),
        );

        self::assertSame(
            ['2024' => '2026-12-01 08:00:00', 'Work' => '2026-12-24 10:00:00'],
            $this->restoreAndReadLabelDates($source, $this->entryPartsOf($source)),
        );
    }

    public function testAnUndatedLabelOnAnUnmarkedArticleTakesTheArticlesDate(): void
    {
        $source = $this->fullyPopulatedAccount()->create('label-article-date-source@example.com');
        $this->removeMarks($source);

        self::assertSame(
            ['Work' => '2026-08-03 10:00:00'],
            $this->restoreAndReadLabelDates($source, $this->entryPartsWithUndatedLabels($source)),
        );
    }

    public function testRestoringStatesLoadsNoArticleOnItsOwn(): void
    {
        $user = $this->seededUser('batched-states@example.com');
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();

        $this->startRecordingQueries();
        $this->restoreFrom($user, $foundation, $entryParts);

        self::assertSame([], $this->recordedQueriesMatching('/ FROM entry \w+ WHERE \w+\.id = \?/'));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM entry_state'));
    }

    private function removeMarks(User $account): void
    {
        $this->fixtureRowsOf($account)['entryState']->replaceMarks(EntryMarks::none());
        $this->entityManager->flush();
    }

    /** @return list<string> the entry parts as a version without label dates wrote them */
    private function entryPartsWithUndatedLabels(User $source): array
    {
        return $this->entryPartsWithStatesEdited($source, static function (array $line): array {
            $datedLabels = $line['datedLabels'];
            unset($line['datedLabels']);
            self::assertIsArray($datedLabels);

            return [...$line, 'labels' => array_column($datedLabels, 'name')];
        });
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $edit
     *
     * @return list<string>
     */
    private function entryPartsWithStatesEdited(User $source, callable $edit): array
    {
        return array_map(
            fn (string $part): string => $this->withLinesEdited(
                $part,
                static fn (array $line): array => 'entryState' === ($line['kind'] ?? null) ? $edit($line) : $line,
            ),
            $this->entryPartsOf($source),
        );
    }

    /**
     * @param list<string> $entryParts
     *
     * @return array<mixed> the restored labels' dates by label name
     */
    private function restoreAndReadLabelDates(User $source, array $entryParts): array
    {
        $foundation = $this->backupOf($source);
        $target = $this->userFactory->create('label-date-target@example.com');
        $this->deleteEveryFeed();
        $this->restoreFrom($target, $foundation, $entryParts);

        return $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT label.name, entry_label.labeled_at FROM entry_label JOIN label ON label.id = entry_label.label_id'
            . ' WHERE label.user_id = ? ORDER BY label.name',
            [$target->requireId()],
        );
    }

    public function testAStateLineWithoutLabelsRestoresTheStateAndNoLabel(): void
    {
        $source = $this->fullyPopulatedAccount()->create('unlabeled-source@example.com');
        $foundation = $this->backupOf($source);
        $entryParts = $this->entryPartsWithStatesEdited($source, static function (array $line): array {
            unset($line['datedLabels']);

            return $line;
        });
        $target = $this->userFactory->create('unlabeled-target@example.com');
        $this->deleteEveryFeed();

        $this->restoreFrom($target, $foundation, $entryParts);

        $targetRows = $this->fixtureRowsOf($this->reload($target));
        self::assertTrue($targetRows['entryState']->isFavorite());
        $entryId = $targetRows['entry']->requireId();
        self::assertSame([], $this->entryLabels()->findLabelsByEntryIds($target->requireId(), [$entryId]));
    }

    public function testAReplaceRestoreDropsTheAccountsOldEntryLabelsAndKeepsItsLabels(): void
    {
        $account = $this->fullyPopulatedAccount()->create('relabel@example.com');
        $entryId = $this->fixtureRowsOf($account)['entry']->requireId();
        $accountId = $account->requireId();
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM entry_label WHERE entry_id = ?',
            [$entryId],
        );
        $this->entityManager->clear();
        $foundation = $this->backupOf($this->reload($account));
        $entryParts = $this->entryPartsOf($this->reload($account));
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO entry_label (label_id, entry_id, labeled_at)'
            . ' SELECT id, ?, ? FROM label WHERE user_id = ? AND name = ?',
            [$entryId, '2026-12-24 10:00:00', $accountId, 'Work'],
        );

        $this->restoreFrom($account, $foundation, $entryParts);

        self::assertSame([], $this->entryLabels()->findLabelsByEntryIds($accountId, [$entryId]));
        self::assertSame(
            1,
            $this->scalarInt('SELECT COUNT(*) FROM label WHERE user_id = ? AND name = ?', [$accountId, 'Work']),
        );
    }

    private function entryLabels(): EntryLabelRepository
    {
        $entryLabels = self::getContainer()->get(EntryLabelRepository::class);
        self::assertInstanceOf(EntryLabelRepository::class, $entryLabels);

        return $entryLabels;
    }

    /** @return list<LinkCardContent> */
    private function linkCardsOf(Entry $entry): array
    {
        $linkCards = self::getContainer()->get(LinkCardRepository::class);
        self::assertInstanceOf(LinkCardRepository::class, $linkCards);

        return $linkCards->contentsByEntryIds([$entry->requireId()])[$entry->requireId()] ?? [];
    }

    /**
     * One of every kind of row `FullyPopulatedAccount` seeds for $user, fetched
     * fresh so a caller can compare a source account's rows against a restored
     * account's rows field by field.
     *
     * @return array{user: User, readingSettings: ReadingSettings,
     *     sharingSettings: SharingSettings, feedDirectoryScope: FeedDirectoryScope,
     *     tag: Tag, savedSearch: SavedSearch, feed: Feed, subscription: Subscription,
     *     subscriptionTag: SubscriptionTag, entry: Entry, entryState: EntryState}
     */
    private function fixtureRowsOf(User $user): array
    {
        $userId = $user->requireId();

        $subscription = $this->entityManager->getRepository(Subscription::class)->findOneBy(['user' => $userId]);
        self::assertInstanceOf(Subscription::class, $subscription);
        $subscriptionTags = $subscription->getSubscriptionTags();
        self::assertCount(1, $subscriptionTags);
        $subscriptionTag = array_first($subscriptionTags);
        self::assertInstanceOf(SubscriptionTag::class, $subscriptionTag);

        $feed = $subscription->getFeed();
        // Load it now: the round-trip test deletes every feed row before it reads this one.
        $this->entityManager->initializeObject($feed);

        $entry = $this->entityManager->getRepository(Entry::class)->findOneBy(['feed' => $feed]);
        self::assertInstanceOf(Entry::class, $entry);
        $entryState = $this->entityManager->getRepository(EntryState::class)->findOneBy(['user' => $userId]);
        self::assertInstanceOf(EntryState::class, $entryState);
        $tag = $this->entityManager->getRepository(Tag::class)->findOneBy(['user' => $userId, 'name' => 'Long reads']);
        self::assertInstanceOf(Tag::class, $tag);
        $savedSearch = $this->entityManager->getRepository(SavedSearch::class)->findOneBy(['user' => $userId]);
        self::assertInstanceOf(SavedSearch::class, $savedSearch);

        return [
            'user' => $user,
            'readingSettings' => StoredUserSettings::reading($this->entityManager, $user),
            'sharingSettings' => StoredUserSettings::sharing($this->entityManager, $user),
            'feedDirectoryScope' => StoredUserSettings::feedDirectoryScope($this->entityManager, $user),
            'tag' => $tag,
            'savedSearch' => $savedSearch,
            'feed' => $feed,
            'subscription' => $subscription,
            'subscriptionTag' => $subscriptionTag,
            'entry' => $entry,
            'entryState' => $entryState,
        ];
    }

    /**
     * Compares every BACKED_UP field of $entityClass through its getter, before and after the restore, so a new scalar
     * field needs only a getter. $handledSeparately names the associations the caller compares itself.
     *
     * @param list<string> $handledSeparately
     */
    private function assertFieldsRoundTripped(
        string $entityClass,
        object $source,
        object $target,
        array $handledSeparately = [],
    ): void {
        $fields = array_diff(array_keys(BackupFieldDeclarations::BACKED_UP[$entityClass]), $handledSeparately);
        foreach ($fields as $field) {
            self::assertEquals(
                $this->getterValue($source, $field),
                $this->getterValue($target, $field),
                sprintf(
                    '%s::$%s did not survive the export/restore round trip: the exporter '
                    . 'writes it, but no Line DTO reads it back on restore.',
                    $entityClass,
                    $field,
                ),
            );
        }
    }

    /**
     * Derives the getter from the field's path (`image.url` -> getImageUrl()), trying the bare name first so `isHidden`
     * finds isHidden(), not isIsHidden(), and the last segment last (`dates.createdAt` -> getCreatedAt()).
     */
    private function getterValue(object $entity, string $field): mixed
    {
        if (($entity instanceof Tag || $entity instanceof Subscription) && str_starts_with($field, 'inclusions.')) {
            return $entity->isIncludedIn($this->surfaceSwitchedBy(substr($field, \strlen('inclusions.'))));
        }
        $pascal = implode('', array_map(ucfirst(...), explode('.', $field)));
        $lastSegment = ucfirst(substr((string) strrchr('.' . $field, '.'), 1));
        $candidates = [lcfirst($pascal), 'get' . $pascal, 'is' . $pascal, 'has' . $pascal, 'get' . $lastSegment];
        foreach ($candidates as $method) {
            if (method_exists($entity, $method)) {
                return $entity->$method();
            }
        }

        throw new \LogicException(sprintf(
            '%s has no getter for backed-up field "%s". Give it one, or add "%s" to the '
            . 'handledSeparately list in %s and assert it by hand.',
            $entity::class,
            $field,
            $field,
            self::class,
        ));
    }

    private function surfaceSwitchedBy(string $switchField): InclusionSurface
    {
        foreach (InclusionSurface::cases() as $surface) {
            if ($surface->switchField() === $switchField) {
                return $surface;
            }
        }

        throw new \LogicException(sprintf('No surface is switched by "%s".', $switchField));
    }

    /** @return array<string, int> tag name => position on the subscription */
    private function tagAssignments(Subscription $subscription): array
    {
        $assignments = [];
        foreach ($subscription->getSubscriptionTags() as $subscriptionTag) {
            self::assertInstanceOf(SubscriptionTag::class, $subscriptionTag);
            $assignments[$subscriptionTag->getTag()->getName()] = $subscriptionTag->getPosition();
        }
        ksort($assignments);

        return $assignments;
    }

    public function testRestoreOntoAnEmptyInstanceRecreatesFeeds(): void
    {
        $user = $this->seededUser('empty-instance@example.com');
        $userId = $user->requireId();
        $gzip = $this->backupOf($user);
        $before = $this->subscriptionShapes($userId);
        $this->deleteEveryFeed();

        $result = $this->restorer()->start($this->reload($user), $gzip, 'REPLACE');

        self::assertSame(2, $result->feeds);
        self::assertSame(2, $result->subscriptions);
        self::assertSame(2, $result->tags);
        self::assertSame(2, $result->savedSearches);

        $this->entityManager->clear();
        $feeds = self::getContainer()->get(FeedRepository::class);
        self::assertInstanceOf(FeedRepository::class, $feeds);
        $one = $feeds->findOneBy(['url' => self::ONE_URL]);
        self::assertInstanceOf(Feed::class, $one);
        self::assertSame('Original', $one->getTitle());
        self::assertSame('About Original', $one->getDescription());
        self::assertSame('xml', $one->getSourceFormat());
        // The backup carries no fetch bookkeeping, so a recreated feed is
        // virgin and the next refresh treats it as never fetched.
        self::assertNull($one->getLastFetchedAt());
        self::assertNull($one->getEtag());
        $two = $feeds->findOneBy(['url' => self::TWO_URL]);
        self::assertInstanceOf(Feed::class, $two);
        self::assertSame('scraped', $two->getSourceFormat());

        self::assertSame($before, $this->subscriptionShapes($userId));
    }

    public function testAFeedRowAnotherUserReadsIsNotModified(): void
    {
        $user = $this->seededUser('shared-feed@example.com');
        $gzip = $this->backupOf($user);
        $feedId = $this->scalarInt('SELECT id FROM feed WHERE url = ?', [self::ONE_URL]);
        $this->entityManager->clear();

        $stranger = $this->userFactory->create('feed-stranger@example.com');
        $feed = $this->entityManager->find(Feed::class, $feedId);
        self::assertInstanceOf(Feed::class, $feed);
        $feed->setTitle('Theirs');
        $this->entityManager->persist(
            new Subscription($stranger, $feed, new \DateTimeImmutable('2026-07-03 10:00:00')),
        );
        $this->entityManager->flush();

        $this->restorer()->start($this->reload($user), $gzip, 'REPLACE');

        $this->entityManager->clear();
        $after = $this->entityManager->find(Feed::class, $feedId);
        self::assertInstanceOf(Feed::class, $after);
        self::assertSame('Theirs', $after->getTitle());
    }

    public function testOneLookupReferencesTheKnownFeedAndCreatesTheMissingOne(): void
    {
        $user = $this->seededUser('mixed-feeds@example.com');
        $userId = $user->requireId();
        $gzip = $this->backupOf($user);
        $before = $this->subscriptionShapes($userId);
        $this->entityManager->getConnection()->executeStatement('DELETE FROM feed WHERE url = ?', [self::TWO_URL]);
        $this->entityManager->clear();

        $result = $this->restorer()->start($this->reload($user), $gzip, 'REPLACE');

        self::assertSame(1, $result->feeds);
        self::assertSame(2, $result->subscriptions);
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM feed'));
        self::assertSame($before, $this->subscriptionShapes($userId));
        $this->entityManager->clear();
        $one = $this->entityManager->getRepository(Feed::class)->findOneBy(['url' => self::ONE_URL]);
        self::assertInstanceOf(Feed::class, $one);
        self::assertSame('W/"seeded-etag"', $one->getEtag());
    }

    public function testRefusalHappensBeforeAnyDeletion(): void
    {
        $source = $this->seededUser('fit-source@example.com');
        $gzip = $this->backupOf($source);

        $target = $this->userFactory->create('fit-target@example.com', maxSubscriptions: 1);
        $this->seedRichAccountForCappedTarget($target);
        $targetId = $target->requireId();

        try {
            $this->restorer()->start($this->reload($target), $gzip, 'REPLACE');
            self::fail('The restore accepted a backup that does not fit the account.');
        } catch (BackupDoesNotFitException) {
            // Expected — and nothing may have been deleted by now.
        }

        $this->entityManager->clear();
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM tag WHERE user_id = ?', [$targetId]));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM subscription WHERE user_id = ?', [$targetId]));
        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM entry_state WHERE user_id = ?', [$targetId]));
    }

    public function testWithoutTheConfirmationNothingHappens(): void
    {
        $user = $this->seededUser('unconfirmed@example.com');
        $userId = $user->requireId();
        $gzip = $this->backupOf($user);

        try {
            $this->restorer()->start($this->reload($user), $gzip, null);
            self::fail('The restore ran without the REPLACE confirmation.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('confirm', $exception->errors);
        }

        $this->entityManager->clear();
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM tag WHERE user_id = ?', [$userId]));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM subscription WHERE user_id = ?', [$userId]));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM entry_state WHERE user_id = ?', [$userId]));
    }

    public function testStartRefusesAnEntryPartBeforeDeletingAnything(): void
    {
        $user = $this->accountWithOneSubscription();
        try {
            $this->restorer()->start($user, $this->entryPartGzip(), 'REPLACE');
            self::fail('An entry part started a restore.');
        } catch (InvalidBackupException) {
        }
        self::assertSame(1, $this->subscriptionCount($user));
    }

    public function testStartLoadsTheFoundationAndReportsNoEntries(): void
    {
        $result = $this->restorer()->start($this->emptyAccount(), $this->foundationGzip(), 'REPLACE');

        self::assertSame(1, $result->tags);
        self::assertSame(1, $result->savedSearches);
        self::assertSame(1, $result->subscriptions);
        self::assertSame(0, $result->entries);
    }

    public function testTheFitCheckJudgesTheFoundationsClaimedTotals(): void
    {
        $foundation = $this->foundationGzip(totals: ['entries' => 500_001, 'entryStates' => 0]);
        $this->expectException(BackupDoesNotFitException::class);
        $this->restorer()->start($this->emptyAccount(), $foundation, 'REPLACE');
    }

    public function testARestoreCanBeRerunAfterItself(): void
    {
        $user = $this->seededUser('rerun@example.com');
        $userId = $user->requireId();
        $gzip = $this->backupOf($user);
        $before = $this->subscriptionShapes($userId);
        $this->deleteEveryFeed();

        $this->restorer()->start($this->reload($user), $gzip, 'REPLACE');
        $second = $this->restorer()->start($this->reload($user), $gzip, 'REPLACE');

        // The second run finds every shared row already in place, so it
        // re-creates only what the wipe removed.
        self::assertSame(0, $second->feeds);
        self::assertSame(2, $second->tags);
        self::assertSame(2, $second->savedSearches);
        self::assertSame(2, $second->subscriptions);

        $this->entityManager->clear();
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM feed'));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM tag WHERE user_id = ?', [$userId]));
        self::assertSame($before, $this->subscriptionShapes($userId));
        self::assertSame('de', $this->reload($user)->getLocale());
    }

    /**
     * One feed, every entry favourited, wider than RestoreEntryLoader's 500-row insert batch and 500-row state flush,
     * so every batch's read-back ids and every state must survive.
     */
    private function seedFeedWiderThanOneBatch(User $user, int $entryCount): void
    {
        $feed = $this->makeFeed('https://wide.example/feed.xml', 'Wide', 'xml');
        $this->entityManager->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01 00:00:00')));
        for ($index = 0; $index < $entryCount; ++$index) {
            $entry = $this->makeEntry($feed, 'wide-guid-' . $index, 'Wide ' . $index, '2026-08-02');
            $state = new EntryState($user, $entry);
            StateMarks::markFavorite($state);
            $this->entityManager->persist($state);
        }
        $this->entityManager->flush();
    }

    public function testAnEntryPartWiderThanOneInsertBatchLoadsEveryBatchAndItsStates(): void
    {
        $user = $this->userFactory->create('wide-batch@example.com');
        $this->seedFeedWiderThanOneBatch($user, 502);
        $userId = $user->requireId();
        $foundation = $this->backupOf($user);
        $entryParts = $this->entryPartsOf($user);
        $this->deleteEveryFeed();

        $this->restorer()->start($this->reload($user), $foundation, 'REPLACE');
        $entriesCreated = 0;
        $entryStatesCreated = 0;
        foreach ($entryParts as $entryPart) {
            $result = $this->entryPartRestorer()->load($this->reload($user), $entryPart);
            $entriesCreated += $result->entries;
            $entryStatesCreated += $result->entryStates;
        }

        self::assertSame(502, $entriesCreated);
        self::assertSame(502, $entryStatesCreated);
        $this->entityManager->clear();
        self::assertSame(502, $this->scalarInt('SELECT COUNT(*) FROM entry'));
        self::assertSame(502, $this->scalarInt('SELECT COUNT(*) FROM entry_state WHERE user_id = ?', [$userId]));
    }

    // Pass 1 refuses every content-driven flush failure, so RestoreLoadPassTest proves the flush wrap directly.

    /** @return array<string, int> */
    private function withCountShiftedBy(string $kind, int $delta, mixed $counts): array
    {
        self::assertIsArray($counts);
        $corrected = [];
        foreach ($counts as $countedKind => $count) {
            self::assertIsString($countedKind);
            $corrected[$countedKind] = self::asInt($count);
        }
        $corrected[$kind] += $delta;

        return $corrected;
    }

    /** The headline property: a file that cannot be fully accepted costs the account nothing. */
    public function testAReferentialRefusalLeavesEveryRowInPlace(): void
    {
        $user = $this->seededUser('dangling@example.com');
        $userId = $user->requireId();
        $gzip = $this->withoutTheFirstFeedLine($this->backupOf($user));

        try {
            $this->restorer()->start($this->reload($user), $gzip, 'REPLACE');
            self::fail('The restore accepted a subscription whose feed the file never declares.');
        } catch (InvalidBackupException) {
            // Expected — and nothing may have been deleted by now.
        }

        $this->assertTheSeededAccountSurvived($userId);
    }

    private function assertTheSeededAccountSurvived(int $userId): void
    {
        $this->entityManager->clear();
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM tag WHERE user_id = ?', [$userId]));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM subscription WHERE user_id = ?', [$userId]));
        self::assertSame(2, $this->scalarInt('SELECT COUNT(*) FROM entry_state WHERE user_id = ?', [$userId]));
    }

    /**
     * Drops one feed line and corrects the footer, so the file's grammar is
     * intact and only its subscriptions are left pointing at nothing.
     */
    private function withoutTheFirstFeedLine(string $gzip): string
    {
        $dropped = false;
        $edited = $this->withLinesEdited($gzip, function (array $line) use (&$dropped): ?array {
            $kind = $line['kind'] ?? null;
            if (!$dropped && 'feed' === $kind) {
                $dropped = true;

                return null;
            }
            if ('footer' === $kind) {
                $line['counts'] = $this->withCountShiftedBy('feed', -1, $line['counts']);
            }

            return $line;
        });
        self::assertTrue($dropped, 'the fixture account must carry at least one feed');

        return $edited;
    }

    /** @return list<array<string, mixed>> */
    private function decodedLinesOf(string $gzip): array
    {
        $decodedLines = [];
        foreach (explode("\n", (string) gzdecode($gzip)) as $line) {
            if ('' === $line) {
                continue;
            }
            $decoded = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            $decodedLines[] = $decoded;
        }

        return $decodedLines;
    }

    /** One tag, one subscription and one entry state, so the refusal has something to protect. */
    private function seedRichAccountForCappedTarget(User $user): void
    {
        $feed = new Feed('https://capped.example/feed.xml');
        $this->entityManager->persist($feed);
        $tag = new Tag($user, 'Kept');
        $this->entityManager->persist($tag);
        $subscription = new Subscription($user, $feed, new \DateTimeImmutable('2026-07-04 08:00:00'));
        $subscription->addTag($tag, 0);
        $this->entityManager->persist($subscription);
        $entry = $this->makeEntry($feed, 'guid-capped', 'Capped', '2026-08-07');
        $this->entityManager->persist(new EntryState($user, $entry));
        $this->entityManager->flush();
    }
}
