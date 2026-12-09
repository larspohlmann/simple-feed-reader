<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryMarks;
use App\Entity\InstanceSettingsUpdate;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\DebugAudience;
use App\Enum\ListCacheStore;
use App\Enum\UserChangeKind;
use App\Http\EntryListPageJson;
use App\Repository\EntryQuery;
use App\Service\Library\SavedPosts\SavedFeeds;
use App\Service\Operations\Settings\InstanceSettings;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\LemmyPostCopies;
use App\Tests\Support\ListCache\SwitchesListCache;
use App\Tests\Support\NetworkFeedSubscriptions;
use App\Tests\Support\SavedPostFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

final class ListCacheWriteEffectsTest extends ApiTestCase
{
    use SwitchesListCache;

    private const int MISSING_ENTRY_ID = 999999;

    public function testMarkingAnEntryReadPatchesItsCopyOnAnotherView(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'copy-patch@example.com');
        $copies = LemmyPostCopies::persistPair($this->entityManager(), $reader);
        $this->showListSources();
        $this->fetchSubscriptionPage($client, $copies->all);

        $this->markReadBatch($client, [$copies->localCopy->requireId()]);

        $this->assertPatchedPageHidesTheCopy($client, $reader, $copies->all, $copies->allCopy);
    }

    public function testABatchWithAForeignEntryPatchesTheReadersOwnCopy(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'foreign-batch@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $foreignOwner = $this->factory()->create('foreign-owner@example.com');
        $foreignFeed = $fixtures->subscribe($foreignOwner, LemmyPostCopies::LOCAL_FEED)->getFeed();
        $ownSubscription = $fixtures->subscribe($reader, LemmyPostCopies::ALL_FEED);
        $foreign = LemmyPostCopies::persistCopy($this->entityManager(), $foreignFeed, 'foreign-copy');
        $ownCopy = LemmyPostCopies::persistCopy($this->entityManager(), $ownSubscription->getFeed(), 'own-copy');
        $this->showListSources();
        $this->fetchSubscriptionPage($client, $ownSubscription);

        $this->markReadBatch($client, [$foreign->requireId(), self::MISSING_ENTRY_ID]);

        $this->assertPatchedPageHidesTheCopy($client, $reader, $ownSubscription, $ownCopy);
    }

    public function testUnfavouritingASavedPostThatIsDiscardedMakesThePageMiss(): void
    {
        $client = self::createClient();
        $reader = $this->signIn($client, 'discarded-saved-post@example.com');
        $savedFeeds = self::getContainer()->get(SavedFeeds::class);
        self::assertInstanceOf(SavedFeeds::class, $savedFeeds);
        $subscription = $savedFeeds->ensureSubscription($reader, null);
        $saved = SavedPostFixtures::entry(
            $this->entityManager(),
            $subscription->getFeed(),
            'discarded-saved-post',
            'https://news.example.com/discarded',
        );
        $state = SavedPostFixtures::state($this->entityManager(), $reader, $saved);
        $state->replaceMarks(new EntryMarks(true, false, null));
        $this->entityManager()->flush();
        $this->showListSources();
        self::assertNotNull($this->findIsHidden($this->fetchSubscriptionPage($client, $subscription), $saved));

        $client->request(
            Request::METHOD_PATCH,
            '/api/entries/' . $saved->requireId() . '/state',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['isFavorite' => false], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        $page = $this->fetchSubscriptionPage($client, $subscription);

        self::assertContains(UserChangeKind::ReaderWide, $this->collectRecordedKinds($reader->requireId()));
        self::assertSame('database-cached', $client->getResponse()->headers->get('X-List-Source'));
        self::assertNull($this->findIsHidden($page, $saved));
    }

    private function showListSources(): void
    {
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);
        $settings->update(
            new InstanceSettingsUpdate(true, true, null, null, null, debugAudience: DebugAudience::Everyone),
        );
        $this->switchToEmptyListCacheStore(ListCacheStore::Filesystem);
    }

    private function assertPatchedPageHidesTheCopy(
        KernelBrowser $client,
        User $reader,
        Subscription $subscription,
        Entry $copy,
    ): void {
        $page = $this->fetchSubscriptionPage($client, $subscription);

        self::assertSame('cache-patched', $client->getResponse()->headers->get('X-List-Source'));
        self::assertTrue($this->findIsHidden($page, $copy));
        self::assertSame(
            $this->pageJson()->buildPage(new EntryQuery(
                $reader->requireId(),
                subscriptionId: $subscription->requireId(),
                limit: EntryQuery::MAX_LIMIT,
            ))->json,
            $page,
        );
    }

    private function fetchSubscriptionPage(KernelBrowser $client, Subscription $subscription): string
    {
        $client->request('GET', '/api/entries?view=all&limit=100&subscription=' . $subscription->requireId());
        self::assertResponseIsSuccessful();

        return (string) $client->getResponse()->getContent();
    }

    /** @param list<int> $entryIds */
    private function markReadBatch(KernelBrowser $client, array $entryIds): void
    {
        $client->request(
            'POST',
            '/api/entries/mark-read-batch',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['ids' => $entryIds], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
    }

    private function findIsHidden(string $page, Entry $entry): ?bool
    {
        $decoded = json_decode($page, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['entries']);
        foreach ($decoded['entries'] as $row) {
            self::assertIsArray($row);
            if ($row['id'] === $entry->requireId()) {
                self::assertIsBool($row['isHidden']);

                return $row['isHidden'];
            }
        }

        return null;
    }

    private function pageJson(): EntryListPageJson
    {
        $pageJson = self::getContainer()->get(EntryListPageJson::class);
        self::assertInstanceOf(EntryListPageJson::class, $pageJson);

        return $pageJson;
    }
}
