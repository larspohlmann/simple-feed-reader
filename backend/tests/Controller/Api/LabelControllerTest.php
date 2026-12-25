<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EntryState;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\LabelPositions;
use App\Entity\Subscription;
use App\Entity\User;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\NamesLabels;
use App\Tests\Support\StateMarks;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class LabelControllerTest extends ApiTestCase
{
    use NamesLabels;

    public function testAnonymousIsRejected(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/labels');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testNewAccountListsReadLater(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-new@example.com'));

        $body = $this->send($client, 'GET', '/api/labels', $headers);

        self::assertResponseIsSuccessful();
        self::assertSame(
            [
                'labels' => [
                    $this->tally($this->firstLabelId($body), 'Read later', 0, 0, 0, 0),
                ],
                'unlabeled' => ['favoriteCount' => 0, 'keptCount' => 0],
                'labeledCount' => 0,
                'unreadLabeledCount' => 0,
            ],
            $body,
        );
    }

    public function testCreateTrimsAndRejectsCaseInsensitiveDuplicate(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-create@example.com'));

        $created = $this->send($client, 'POST', '/api/labels', $headers, ['name' => '  Work ']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($created['label']);
        self::assertSame('Work', $created['label']['name']);

        $conflict = $this->send($client, 'POST', '/api/labels', $headers, ['name' => 'work']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('label_name_taken', $conflict['type']);

        $longest = str_repeat('a', 60);
        $this->send($client, 'POST', '/api/labels', $headers, ['name' => $longest]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->send($client, 'POST', '/api/labels', $headers, ['name' => $longest . 'a']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $blank = $this->send($client, 'POST', '/api/labels', $headers, ['name' => '   ']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('validation_error', $blank['type']);
    }

    public function testRenameToOwnCaseVariantSucceeds(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-rename@example.com'));
        $listed = $this->send($client, 'GET', '/api/labels', $headers);
        $readLaterId = $this->firstLabelId($listed);
        $created = $this->send($client, 'POST', '/api/labels', $headers, ['name' => 'Work']);
        self::assertIsArray($created['label']);
        $workId = $created['label']['id'];
        self::assertIsInt($workId);

        $renamed = $this->send($client, 'PATCH', '/api/labels/' . $readLaterId, $headers, [
            'name' => 'READ LATER',
            'color' => null,
            'icon' => null,
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['label' => ['id' => $readLaterId, 'name' => 'READ LATER', 'color' => null, 'icon' => null]],
            $renamed,
        );

        $this->send($client, 'PATCH', '/api/labels/' . $workId, $headers, [
            'name' => str_repeat('a', 61),
            'color' => null,
            'icon' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $conflict = $this->send($client, 'PATCH', '/api/labels/' . $workId, $headers, [
            'name' => 'read later',
            'color' => null,
            'icon' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('label_name_taken', $conflict['type']);
    }

    public function testUpdateTrimsTheName(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-trim@example.com'));
        $labelId = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));

        $updated = $this->send($client, 'PATCH', '/api/labels/' . $labelId, $headers, [
            'name' => '  Recipes ',
            'color' => null,
            'icon' => null,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['label' => ['id' => $labelId, 'name' => 'Recipes', 'color' => null, 'icon' => null]],
            $updated,
        );
    }

    public function testUpdateStoresColourAndIcon(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-style@example.com'));
        $labelId = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));
        $style = ['name' => 'Recipes', 'color' => '#ff8800', 'icon' => 'restaurant'];

        $updated = $this->send($client, 'PATCH', '/api/labels/' . $labelId, $headers, $style);

        self::assertResponseIsSuccessful();
        self::assertSame(['label' => ['id' => $labelId] + $style], $updated);
        $listed = $this->send($client, 'GET', '/api/labels', $headers);
        self::assertIsArray($listed['labels']);
        self::assertSame($this->tally($labelId, 'Recipes', 0, 0, 0, 0, '#ff8800', 'restaurant'), $listed['labels'][0]);
    }

    public function testUpdateWithoutStyleIsRejectedAndKeepsTheStyle(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-style-missing@example.com'));
        $labelId = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));
        $styled = ['name' => 'Recipes', 'color' => '#ff8800', 'icon' => 'restaurant'];
        $this->send($client, 'PATCH', '/api/labels/' . $labelId, $headers, $styled);

        $this->send($client, 'PATCH', '/api/labels/' . $labelId, $headers, ['name' => 'Recipes']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $listed = $this->send($client, 'GET', '/api/labels', $headers);
        self::assertIsArray($listed['labels']);
        self::assertSame($this->tally($labelId, 'Recipes', 0, 0, 0, 0, '#ff8800', 'restaurant'), $listed['labels'][0]);
    }

    public function testUpdateWithNullStyleClearsIt(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-style-clear@example.com'));
        $labelId = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));
        $this->send($client, 'PATCH', '/api/labels/' . $labelId, $headers, [
            'name' => 'Recipes',
            'color' => '#ff8800',
            'icon' => 'restaurant',
        ]);

        $cleared = $this->send($client, 'PATCH', '/api/labels/' . $labelId, $headers, [
            'name' => 'Recipes',
            'color' => null,
            'icon' => null,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['label' => ['id' => $labelId, 'name' => 'Recipes', 'color' => null, 'icon' => null]],
            $cleared,
        );
    }

    #[DataProvider('malformedStyles')]
    public function testUpdateRejectsMalformedStyle(string $field, string $value): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-style-bad@example.com'));
        $labelId = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));

        $payload = ['name' => 'Recipes', 'color' => null, 'icon' => null, $field => $value];
        $problem = $this->send($client, 'PATCH', '/api/labels/' . $labelId, $headers, $payload);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertIsArray($problem['errors']);
        self::assertArrayHasKey($field, $problem['errors']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedStyles(): iterable
    {
        yield 'colour name' => ['color', 'orange'];
        yield 'short hex' => ['color', '#ff88'];
        yield 'capitalised icon' => ['icon', 'Restaurant'];
        yield 'icon with a space' => ['icon', 'rest aurant'];
    }

    public function testTakenNameLeavesTheStyleUntouched(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-style-taken@example.com'));
        $this->send($client, 'POST', '/api/labels', $headers, ['name' => 'Work']);
        $labelId = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));

        $conflict = $this->send($client, 'PATCH', '/api/labels/' . $labelId, $headers, [
            'name' => 'work',
            'color' => '#ff8800',
            'icon' => 'restaurant',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('label_name_taken', $conflict['type']);
        $listed = $this->send($client, 'GET', '/api/labels', $headers);
        self::assertIsArray($listed['labels']);
        self::assertSame($this->tally($labelId, 'Read later', 0, 0, 0, 0), $listed['labels'][0]);
    }

    public function testNewLabelHasNoStyle(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-style-new@example.com'));

        $created = $this->send($client, 'POST', '/api/labels', $headers, ['name' => 'X']);

        self::assertSame(
            ['label' => ['id' => $this->createdLabelId($created), 'name' => 'X', 'color' => null, 'icon' => null]],
            $created,
        );
    }

    public function testForeignLabelIsNotFound(): void
    {
        $client = self::createClient();
        $ownerHeaders = $this->jsonBearerFor($this->factory()->create('label-owner@example.com'));
        $foreignId = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $ownerHeaders));
        $headers = $this->jsonBearerFor($this->factory()->create('label-intruder@example.com'));

        $this->send($client, 'PATCH', '/api/labels/' . $foreignId, $headers, [
            'name' => 'Mine now',
            'color' => null,
            'icon' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->send($client, 'DELETE', '/api/labels/' . $foreignId, $headers);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testCountsSplitByCollectionAndCountEachArticleOnce(): void
    {
        $client = self::createClient();
        $entityManager = $this->entityManager();
        $user = $this->factory()->create('label-counts@example.com');
        $headers = $this->jsonBearerFor($user);
        $work = new Label($user, 'Work');
        $entityManager->persist($work);
        $subscription = $this->subscribe($user);
        $entryA = $this->entry($subscription->getFeed(), 'a');
        $entryB = $this->entry($subscription->getFeed(), 'b');
        $entryC = $this->entry($subscription->getFeed(), 'c');
        $leftBoth = $this->entry($subscription->getFeed(), 'd');
        $this->state($user, $entryA, favorite: true, kept: true);
        $this->state($user, $entryB, favorite: false, kept: true);
        $this->state($user, $entryC, favorite: true, kept: false);
        $this->state($user, $leftBoth, favorite: false, kept: false);
        $this->attachLabel($work, $entryA);
        $this->attachLabel($work, $entryC);
        $this->attachLabel($work, $leftBoth);

        $body = $this->send($client, 'GET', '/api/labels', $headers);

        self::assertSame(
            [
                $this->tally($this->firstLabelId($body), 'Read later', 0, 0, 0, 0),
                $this->tally($work->requireId(), 'Work', 2, 1, 3, 3),
            ],
            $body['labels'],
        );
        self::assertSame(['favoriteCount' => 0, 'keptCount' => 1], $body['unlabeled']);
        self::assertSame(3, $body['labeledCount']);

        $entityManager->remove($subscription);
        $entityManager->flush();

        $unsubscribed = $this->send($client, 'GET', '/api/labels', $headers);
        self::assertIsArray($unsubscribed['labels']);
        foreach ($unsubscribed['labels'] as $label) {
            self::assertIsArray($label);
            self::assertSame([0, 0, 0], [$label['favoriteCount'], $label['keptCount'], $label['articleCount']]);
        }
        self::assertSame(['favoriteCount' => 0, 'keptCount' => 0], $unsubscribed['unlabeled']);
        self::assertSame(0, $unsubscribed['labeledCount']);
    }

    public function testAnArticleWithTwoLabelsCountsOnceInTheTotal(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('label-total@example.com');
        $feed = $this->subscribe($user)->getFeed();
        $article = $this->entry($feed, 'two-labels');
        $this->entry($feed, 'no-label');
        $this->attachLabel($this->labelNamed($user, 'Read later'), $article);
        $this->attachLabel($this->labelNamed($user, 'Work'), $article);

        $body = $this->send($client, 'GET', '/api/labels', $this->jsonBearerFor($user));

        self::assertIsArray($body['labels']);
        self::assertSame([1, 1], array_column($body['labels'], 'articleCount'));
        self::assertSame(1, $body['labeledCount']);
    }

    public function testAnotherUsersLabelsCountForNobodyElse(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('label-total-own@example.com');
        $stranger = $this->factory()->create('label-total-stranger@example.com');
        $feed = $this->subscribe($user)->getFeed();
        $this->attachLabel($this->labelNamed($stranger, 'Theirs'), $this->entry($feed, 'theirs'));

        $body = $this->send($client, 'GET', '/api/labels', $this->jsonBearerFor($user));

        self::assertSame(0, $body['labeledCount']);
    }

    public function testTheLabeledTotalLeavesOutThreadReplies(): void
    {
        $client = self::createClient();
        $user = $this->factory()->create('label-total-thread@example.com');
        $feed = $this->subscribe($user)->getFeed();
        $reply = $this->entry($feed, 'reply');
        $reply->setParent($this->entry($feed, 'root'));
        $this->attachLabel($this->labelNamed($user, 'Work'), $reply);

        $body = $this->send($client, 'GET', '/api/labels', $this->jsonBearerFor($user));

        self::assertSame(0, $body['labeledCount']);
    }

    public function testListFollowsPositionNotName(): void
    {
        $client = self::createClient();
        $entityManager = $this->entityManager();
        $user = $this->factory()->create('label-order@example.com');
        $headers = $this->jsonBearerFor($user);
        $alpha = new Label($user, 'Alpha');
        $alpha->moveTo(new LabelPositions(1, 0, 0));
        $beta = new Label($user, 'Beta');
        $beta->moveTo(new LabelPositions(0, 1, 1));
        $entityManager->persist($alpha);
        $entityManager->persist($beta);
        $entityManager->flush();

        $body = $this->send($client, 'GET', '/api/labels', $headers);

        self::assertIsArray($body['labels']);
        self::assertSame(['Read later', 'Beta', 'Alpha'], array_column($body['labels'], 'name'));
    }

    public function testListBreaksPositionTiesById(): void
    {
        $client = self::createClient();
        $entityManager = $this->entityManager();
        $user = $this->factory()->create('label-order-tie@example.com');
        $headers = $this->jsonBearerFor($user);
        $entityManager->persist(new Label($user, 'Zulu'));
        $entityManager->flush();
        $entityManager->persist(new Label($user, 'Alpha'));
        $entityManager->flush();

        $body = $this->send($client, 'GET', '/api/labels', $headers);

        self::assertIsArray($body['labels']);
        self::assertSame(['Read later', 'Zulu', 'Alpha'], array_column($body['labels'], 'name'));
    }

    public function testCreatedLabelsListInCreationOrder(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-order-created@example.com'));
        $this->send($client, 'POST', '/api/labels', $headers, ['name' => 'zebra']);
        $this->send($client, 'POST', '/api/labels', $headers, ['name' => 'Apple']);

        $body = $this->send($client, 'GET', '/api/labels', $headers);

        self::assertIsArray($body['labels']);
        self::assertSame(['Read later', 'zebra', 'Apple'], array_column($body['labels'], 'name'));
    }

    public function testReorderPersistsTheOrder(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-reorder@example.com'));
        $readLater = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));
        $work = $this->createdLabelId($this->send($client, 'POST', '/api/labels', $headers, ['name' => 'Work']));
        $home = $this->createdLabelId($this->send($client, 'POST', '/api/labels', $headers, ['name' => 'Home']));

        $this->send($client, 'PATCH', '/api/labels/reorder', $headers, ['labelIds' => [$home, $readLater, $work]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $body = $this->send($client, 'GET', '/api/labels', $headers);
        self::assertIsArray($body['labels']);
        self::assertSame(['Home', 'Read later', 'Work'], array_column($body['labels'], 'name'));
        self::assertSame(
            [
                ['labeled' => 0, 'favorites' => 2, 'kept' => 2],
                ['labeled' => 1, 'favorites' => 0, 'kept' => 0],
                ['labeled' => 2, 'favorites' => 1, 'kept' => 1],
            ],
            array_column($body['labels'], 'positions'),
        );
    }

    public function testReorderOfFavoritesLeavesTheOtherOrders(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-reorder-favorites@example.com'));
        $readLater = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));
        $work = $this->createdLabelId($this->send($client, 'POST', '/api/labels', $headers, ['name' => 'Work']));
        $home = $this->createdLabelId($this->send($client, 'POST', '/api/labels', $headers, ['name' => 'Home']));

        $this->send($client, 'PATCH', '/api/labels/reorder', $headers, [
            'collection' => 'favorites',
            'labelIds' => [$home, $readLater, $work],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $body = $this->send($client, 'GET', '/api/labels', $headers);
        self::assertIsArray($body['labels']);
        self::assertSame(['Read later', 'Work', 'Home'], array_column($body['labels'], 'name'));
        self::assertSame(
            [
                ['labeled' => 0, 'favorites' => 1, 'kept' => 0],
                ['labeled' => 1, 'favorites' => 2, 'kept' => 1],
                ['labeled' => 2, 'favorites' => 0, 'kept' => 2],
            ],
            array_column($body['labels'], 'positions'),
        );
    }

    public function testReorderTakesTheOnlyLabelAlone(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-reorder-single@example.com'));
        $readLater = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));

        $this->send($client, 'PATCH', '/api/labels/reorder', $headers, ['labelIds' => [$readLater]]);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
    }

    public function testReorderOfAStaleSetIsAProblem(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-reorder-stale@example.com'));
        $this->send($client, 'POST', '/api/labels', $headers, ['name' => 'Work']);
        $readLater = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));

        $this->send($client, 'PATCH', '/api/labels/reorder', $headers, ['labelIds' => [$readLater]]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('malformedReorderBodies')]
    public function testReorderOfAMalformedBodyIsAProblem(array $payload): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-reorder-bad@example.com'));

        $this->send($client, 'PATCH', '/api/labels/reorder', $headers, $payload);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedReorderBodies(): iterable
    {
        yield 'empty list' => [['labelIds' => []]];
        yield 'missing key' => [[]];
        yield 'non-integer id' => [['labelIds' => ['abc']]];
        yield 'negative id' => [['labelIds' => [-1]]];
    }

    public function testReorderOfAnUnknownCollectionIsAProblem(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-reorder-unknown@example.com'));
        $readLater = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));

        $this->send($client, 'PATCH', '/api/labels/reorder', $headers, [
            'collection' => 'unlabeled',
            'labelIds' => [$readLater],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testReorderRefusesAnotherUsersLabelLikeAnyStaleSet(): void
    {
        $client = self::createClient();
        $headers = $this->jsonBearerFor($this->factory()->create('label-reorder-own@example.com'));
        $stranger = new Label($this->factory()->create('label-reorder-other@example.com'), 'Theirs');
        $this->entityManager()->persist($stranger);
        $this->entityManager()->flush();
        $readLater = $this->firstLabelId($this->send($client, 'GET', '/api/labels', $headers));

        $body = $this->send($client, 'PATCH', '/api/labels/reorder', $headers, [
            'labelIds' => [$readLater, $stranger->requireId()],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('labelIds must list exactly all of your labels.', $body['detail']);
    }

    public function testDeleteRemovesItFromEveryEntry(): void
    {
        $client = self::createClient();
        $entityManager = $this->entityManager();
        $user = $this->factory()->create('label-delete@example.com');
        $label = new Label($user, 'Doomed');
        $entityManager->persist($label);
        $entry = $this->entry($this->subscribe($user)->getFeed(), 'x');
        $this->state($user, $entry, favorite: true, kept: false);
        $this->attachLabel($label, $entry);
        $labelId = $label->requireId();
        $entryId = $entry->requireId();

        $this->send($client, 'DELETE', '/api/labels/' . $labelId, $this->jsonBearerFor($user));

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame(0, $this->countRows('entry_label', 'label_id', $labelId));
        self::assertSame(1, $this->countRows('entry_state', 'entry_id', $entryId));
        self::assertSame(0, $this->countRows('label', 'id', $labelId));
    }

    private function countRows(string $table, string $column, int $value): int
    {
        $count = $this->entityManager()->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . ' = ?', [$value]);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    /** @return array<string, int|string|array<string, int>|null> */
    private function tally(
        int $id,
        string $name,
        int $favorites,
        int $kept,
        int $articles,
        int $unread,
        ?string $color = null,
        ?string $icon = null,
    ): array {
        return [
            'id' => $id,
            'name' => $name,
            'color' => $color,
            'icon' => $icon,
            'favoriteCount' => $favorites,
            'keptCount' => $kept,
            'articleCount' => $articles,
            'unreadCount' => $unread,
            'ruleCount' => 0,
            'positions' => ['labeled' => 0, 'favorites' => 0, 'kept' => 0],
        ];
    }

    private function subscribe(User $user): Subscription
    {
        $feed = new Feed('https://label-counts.example/' . uniqid('', true) . '.xml');
        $subscription = new Subscription($user, $feed, new \DateTimeImmutable('2026-07-01T00:00:00Z'));
        $this->entityManager()->persist($feed);
        $this->entityManager()->persist($subscription);
        $this->entityManager()->flush();

        return $subscription;
    }

    private function entry(Feed $feed, string $guid): Entry
    {
        $moment = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry($feed, $guid, 'https://label-counts.example/' . $guid, 'Post ' . $guid, $moment, $moment);
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();

        return $entry;
    }

    private function state(User $user, Entry $entry, bool $favorite, bool $kept): void
    {
        $state = new EntryState($user, $entry);
        if ($favorite) {
            StateMarks::markFavorite($state);
        }
        if ($kept) {
            StateMarks::markKept($state);
        }
        $this->entityManager()->persist($state);
        $this->entityManager()->flush();
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $payload
     * @return array<mixed>
     */
    private function send(
        KernelBrowser $client,
        string $method,
        string $uri,
        array $headers,
        ?array $payload = null,
    ): array {
        $client->request(
            $method,
            $uri,
            server: $headers,
            content: null === $payload ? null : json_encode($payload, \JSON_THROW_ON_ERROR),
        );
        $content = (string) $client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $body = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    /** @param array<mixed> $body */
    private function createdLabelId(array $body): int
    {
        self::assertIsArray($body['label']);
        self::assertIsInt($body['label']['id']);

        return $body['label']['id'];
    }

    /** @param array<mixed> $body */
    private function firstLabelId(array $body): int
    {
        self::assertIsArray($body['labels']);
        $first = $body['labels'][0];
        self::assertIsArray($first);
        self::assertIsInt($first['id']);

        return $first['id'];
    }
}
