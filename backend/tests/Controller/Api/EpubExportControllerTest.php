<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Entry;
use App\Entity\EpubExport;
use App\Entity\EpubExportArticle;
use App\Entity\Feed;
use App\Entity\Label;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\EpubExportStatus;
use App\Repository\EpubExportRepository;
use App\Service\Library\EpubExport\EpubExportFiles;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\LeavesEpubFiles;
use App\Tests\Support\NamesLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class EpubExportControllerTest extends ApiTestCase
{
    use LeavesEpubFiles;
    use NamesLabels;

    private const string EXPORTS = '/api/exports/epub';

    private const array LIMITS = ['view' => 'labeled', 'maxAgeDays' => null, 'maxArticles' => 10];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testQueueingAnswersTheExport(): void
    {
        $user = $this->readerWithLabelledArticles('epub-queue@example.com', 2);

        $this->queue($user, self::LIMITS);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $export = $this->answeredExport();
        self::assertSame(
            ['id', 'name', 'status', 'articleCount', 'preparedCount', 'sizeBytes', 'createdAt'],
            array_keys($export),
        );
        self::assertSame('queued', $export['status']);
        self::assertSame(2, $export['articleCount']);
        self::assertSame(0, $export['preparedCount']);
        self::assertNull($export['sizeBytes']);
    }

    public function testTheArticleLimitIsApplied(): void
    {
        $user = $this->readerWithLabelledArticles('epub-count@example.com', 11);

        $this->queue($user, self::LIMITS);

        self::assertSame(10, $this->answeredExport()['articleCount']);
    }

    public function testALabelNamesTheExport(): void
    {
        $user = $this->readerWithLabelledArticles('epub-label@example.com', 1);
        $label = $this->labelNamed($user, 'Read later');

        $this->queue($user, ['label' => (string) $label->requireId()] + self::LIMITS);

        self::assertSame('Read later', $this->answeredExport()['name']);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function wrongLimits(): iterable
    {
        yield 'an age of two days' => ['maxAgeDays', 2];
        yield 'twenty-six articles' => ['maxArticles', 26];
    }

    #[DataProvider('wrongLimits')]
    public function testAWrongLimitIsRefused(string $field, mixed $value): void
    {
        $user = $this->readerWithLabelledArticles('epub-wrong@example.com', 1);

        $this->queue($user, [$field => $value] + self::LIMITS);

        $this->assertRejectedField($field);
    }

    public function testAMissingAgeIsRefused(): void
    {
        $user = $this->readerWithLabelledArticles('epub-no-age@example.com', 1);

        $this->queue($user, ['view' => 'labeled', 'maxArticles' => 10]);

        $this->assertRejectedField('maxAgeDays');
    }

    public function testAWrongViewIsRefused(): void
    {
        $user = $this->factory()->create('epub-view@example.com');

        $this->queue($user, ['view' => 'all'] + self::LIMITS);

        $this->assertRejectedField('view');
    }

    public function testAForeignLabelIsNotFound(): void
    {
        $user = $this->readerWithLabelledArticles('epub-own-label@example.com', 1);
        $stranger = $this->factory()->create('epub-stranger-label@example.com');
        $foreign = $this->labelNamed($stranger, 'Theirs');

        $this->queue($user, ['label' => (string) $foreign->requireId()] + self::LIMITS);

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
    }

    public function testNothingToExportIsItsOwnProblem(): void
    {
        $user = $this->readerWithLabelledArticles('epub-empty@example.com', 1);

        $this->queue($user, ['maxAgeDays' => 1] + self::LIMITS);

        $this->assertProblem('epub_export_empty', Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testTooManyWaitingExportsAreAProblem(): void
    {
        $user = $this->readerWithLabelledArticles('epub-waiting@example.com', 1);
        for ($index = 0; $index < 25; ++$index) {
            $this->storedExport($user);
        }

        $this->queue($user, self::LIMITS);

        $this->assertProblem('epub_exports_waiting', Response::HTTP_CONFLICT);
    }

    public function testRetryingAnExportThatDidNotFailIsAProblem(): void
    {
        $user = $this->factory()->create('epub-not-failed@example.com');
        $export = $this->storedExport($user);

        $this->request('POST', self::EXPORTS . '/' . $export->requireId() . '/retry', $user);

        $this->assertProblem('epub_export_not_failed', Response::HTTP_CONFLICT);
    }

    public function testRetryingAFailedExportQueuesItAgain(): void
    {
        $user = $this->factory()->create('epub-retry@example.com');
        $export = $this->storedExport($user, EpubExportStatus::Failed);
        $this->storeArticles($export, preparedCount: 1, unpreparedCount: 1);

        $this->request('POST', self::EXPORTS . '/' . $export->requireId() . '/retry', $user);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame('queued', $this->answeredExport()['status']);
        self::assertSame(1, $this->answeredExport()['preparedCount']);
    }

    public function testDeletingAnExportRemovesIt(): void
    {
        $user = $this->factory()->create('epub-delete@example.com');
        $exportId = $this->storedExport($user, EpubExportStatus::Ready)->requireId();

        $this->request('DELETE', self::EXPORTS . '/' . $exportId, $user);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertNull($this->exports()->find($exportId));
    }

    public function testTheListHoldsOnlyTheOwnersExports(): void
    {
        $user = $this->factory()->create('epub-list@example.com');
        $older = $this->storedExport($user);
        $newer = $this->storedExport($user);
        $this->storeArticles($older, preparedCount: 1, unpreparedCount: 2);
        $this->storedExport($this->factory()->create('epub-list-stranger@example.com'));

        $this->request('GET', self::EXPORTS, $user);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $exports = $this->payload($this->client)['exports'];
        self::assertIsArray($exports);
        self::assertSame([$newer->requireId(), $older->requireId()], array_column($exports, 'id'));
        self::assertSame([0, 1], array_column($exports, 'preparedCount'));
    }

    public function testAReadyExportCountsAllArticlesAsPrepared(): void
    {
        $user = $this->factory()->create('epub-ready@example.com');
        $this->storedExport($user, EpubExportStatus::Ready);

        $this->request('GET', self::EXPORTS, $user);

        $exports = $this->payload($this->client)['exports'];
        self::assertIsArray($exports);
        self::assertSame([3], array_column($exports, 'preparedCount'));
        self::assertSame([4], array_column($exports, 'sizeBytes'));
    }

    public function testTheFileComesWithItsNameAndType(): void
    {
        $user = $this->factory()->create('epub-file@example.com');
        $export = $this->storedExport($user, EpubExportStatus::Ready);
        $this->storeBook($export);

        $this->request('GET', self::EXPORTS . '/' . $export->requireId() . '/file', $user);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $headers = $this->client->getResponse()->headers;
        self::assertSame('application/epub+zip', $headers->get('Content-Type'));
        self::assertSame('attachment; filename=simplefeedreader-kept.epub', $headers->get('Content-Disposition'));
        self::assertSame('no-store, private', $headers->get('Cache-Control'));
        self::assertSame('book', $this->client->getInternalResponse()->getContent());
    }

    public function testAnUnfinishedExportHasNoFile(): void
    {
        $user = $this->factory()->create('epub-unfinished@example.com');
        $export = $this->storedExport($user);
        $this->storeBook($export);

        $this->request('GET', self::EXPORTS . '/' . $export->requireId() . '/file', $user);

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
    }

    public function testAReadyExportWhoseFileIsGoneIsNotFound(): void
    {
        $user = $this->factory()->create('epub-gone@example.com');
        $export = $this->storedExport($user, EpubExportStatus::Ready);
        self::getContainer()->get(EpubExportFiles::class)->removeExport($user->requireId(), $export->requireId());

        $this->request('GET', self::EXPORTS . '/' . $export->requireId() . '/file', $user);

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
    }

    /** @return iterable<string, array{string, string, EpubExportStatus}> */
    public static function foreignRequests(): iterable
    {
        yield 'file' => ['GET', '/file', EpubExportStatus::Ready];
        yield 'retry' => ['POST', '/retry', EpubExportStatus::Failed];
        yield 'delete' => ['DELETE', '', EpubExportStatus::Ready];
    }

    #[DataProvider('foreignRequests')]
    public function testAForeignExportIsNotFound(string $method, string $suffix, EpubExportStatus $status): void
    {
        $user = $this->factory()->create('epub-foreign@example.com');
        $export = $this->storedExport($this->factory()->create('epub-owner@example.com'), $status);
        $this->storeBook($export);
        $exportId = $export->requireId();

        $this->request($method, self::EXPORTS . '/' . $exportId . $suffix, $user);

        $this->assertRejected($this->client, Response::HTTP_NOT_FOUND);
        self::assertSame($status, $this->exports()->find($exportId)?->getStatus());
    }

    /** @return iterable<string, array{string, string}> */
    public static function routes(): iterable
    {
        yield 'queue' => ['POST', self::EXPORTS];
        yield 'list' => ['GET', self::EXPORTS];
        yield 'file' => ['GET', self::EXPORTS . '/1/file'];
        yield 'retry' => ['POST', self::EXPORTS . '/1/retry'];
        yield 'delete' => ['DELETE', self::EXPORTS . '/1'];
    }

    #[DataProvider('routes')]
    public function testEveryRouteNeedsAToken(string $method, string $uri): void
    {
        $this->client->request($method, $uri);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /** @param array<string, mixed> $body */
    private function queue(User $user, array $body): void
    {
        $this->postJsonBody($this->client, self::EXPORTS, $body, $this->bearerFor($user));
    }

    private function request(string $method, string $uri, User $user): void
    {
        $this->client->request($method, $uri, server: $this->bearerFor($user));
    }

    /** @return array<mixed> */
    private function answeredExport(): array
    {
        $export = $this->payload($this->client)['export'];
        self::assertIsArray($export);

        return $export;
    }

    private function assertProblem(string $type, int $status): void
    {
        $this->assertRejected($this->client, $status);
        self::assertSame($type, $this->payload($this->client)['type']);
    }

    private function assertRejectedField(string $field): void
    {
        $this->assertProblem('validation_error', Response::HTTP_UNPROCESSABLE_ENTITY);
        $errors = $this->payload($this->client)['errors'];
        self::assertIsArray($errors);
        self::assertSame([$field], array_keys($errors));
    }

    private function exports(): EpubExportRepository
    {
        return self::getContainer()->get(EpubExportRepository::class);
    }

    private function readerWithLabelledArticles(string $email, int $count): User
    {
        $user = $this->factory()->create($email);
        $feed = $this->subscribedFeed($user);
        $label = $this->labelNamed($user, 'Read later');
        for ($index = 0; $index < $count; ++$index) {
            $this->labelledEntry($feed, $label);
        }

        return $user;
    }

    private function subscribedFeed(User $user): Feed
    {
        $feed = new Feed('https://epub.example/' . uniqid('', true) . '.xml');
        $this->entityManager()->persist($feed);
        $this->entityManager()->persist(new Subscription($user, $feed, new \DateTimeImmutable('2026-01-01')));
        $this->entityManager()->flush();

        return $feed;
    }

    private function labelledEntry(Feed $feed, Label $label): void
    {
        $this->attachLabel($label, $this->entry($feed));
    }

    private function entry(Feed $feed): Entry
    {
        $moment = new \DateTimeImmutable('2026-07-01T00:00:00Z');
        $entry = new Entry($feed, uniqid('entry', true), null, 'An article', $moment, $moment);
        $this->entityManager()->persist($entry);
        $this->entityManager()->flush();

        return $entry;
    }

    private function storedExport(User $user, EpubExportStatus $status = EpubExportStatus::Queued): EpubExport
    {
        $this->removeEpubFilesLater($user);
        $export = new EpubExport(
            $user,
            'Kept',
            'simplefeedreader-kept.epub',
            3,
            new \DateTimeImmutable('2026-12-25 10:00:00'),
        );
        if ($status === EpubExportStatus::Ready) {
            $export->finish(3, 4);
        }
        if ($status === EpubExportStatus::Failed) {
            $export->fail();
        }
        $this->entityManager()->persist($export);
        $this->entityManager()->flush();

        return $export;
    }

    private function storeArticles(EpubExport $export, int $preparedCount, int $unpreparedCount): void
    {
        $feed = $this->subscribedFeed($export->getUser());
        for ($position = 0; $position < $preparedCount + $unpreparedCount; ++$position) {
            $article = new EpubExportArticle($export, $this->entry($feed), $position);
            if ($position < $preparedCount) {
                $article->markPrepared();
            }
            $this->entityManager()->persist($article);
        }
        $this->entityManager()->flush();
    }

    private function storeBook(EpubExport $export): void
    {
        self::getContainer()->get(EpubExportFiles::class)->saveBook(
            $export,
            static function (string $path): void {
                file_put_contents($path, 'book');
            },
        );
    }
}
