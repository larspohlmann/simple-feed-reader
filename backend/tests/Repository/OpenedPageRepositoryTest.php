<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\OpenedPage;
use App\Entity\User;
use App\Enum\FeedLanguage;
use App\Repository\OpenedPageRepository;
use App\Tests\DbTestCase;
use App\Tests\Support\OpenedPages;
use App\Tests\Support\SeedsUsers;

final class OpenedPageRepositoryTest extends DbTestCase
{
    use SeedsUsers;

    private const string URL = 'https://example.com/page';
    private const string OPENED_AT = '2026-12-16 10:00:00';

    public function testASecondInsertOfTheSameAddressUpdatesTheRowAndRaisesNothing(): void
    {
        $user = $this->user('opened-twice@example.com');
        self::assertFalse($this->repository()->hasForUser($user, self::URL));
        OpenedPages::store($this->entityManager, $user, self::URL, new \DateTimeImmutable(self::OPENED_AT));
        $this->entityManager->clear();

        $this->repository()->upsert(new OpenedPage(
            $user,
            self::URL,
            'Second',
            FeedLanguage::German,
            new \DateTimeImmutable('2026-12-17 11:00:00'),
        ));

        self::assertTrue($this->entityManager->isOpen());
        $page = $this->requirePage($user, self::URL);
        self::assertSame('Second', $page->getTitle());
        self::assertSame(FeedLanguage::German, $page->getLanguage());
        self::assertEquals(new \DateTimeImmutable('2026-12-17 11:00:00'), $page->getOpenedAt());
        self::assertCount(1, $this->repository()->findAll());
    }

    public function testAddressesThatDifferAnywhereAreDifferentPages(): void
    {
        $user = $this->user('opened-spellings@example.com');
        $urls = [self::URL, self::URL . '#part', self::URL . '?utm_source=share', 'https://example.com/PAGE'];

        $openedAt = new \DateTimeImmutable(self::OPENED_AT);
        foreach ($urls as $url) {
            $this->repository()->upsert(new OpenedPage($user, $url, 'Title', null, $openedAt));
        }

        foreach ($urls as $url) {
            self::assertSame($url, $this->requirePage($user, $url)->getUrl());
        }
    }

    public function testAnotherUsersPageIsNotFound(): void
    {
        $owner = $this->user('opened-owner@example.com');
        $stranger = $this->user('opened-stranger@example.com');
        OpenedPages::store($this->entityManager, $owner, self::URL, new \DateTimeImmutable(self::OPENED_AT));

        self::assertTrue($this->repository()->hasForUser($owner, self::URL));
        self::assertFalse($this->repository()->hasForUser($stranger, self::URL));
        self::assertNull($this->repository()->findForUser($stranger, self::URL));
    }

    public function testATitleLongerThanItsColumnIsCut(): void
    {
        $user = $this->user('opened-long-title@example.com');

        $this->repository()->upsert(new OpenedPage(
            $user,
            self::URL,
            str_repeat('ä', 501),
            null,
            new \DateTimeImmutable(self::OPENED_AT),
        ));

        self::assertSame(str_repeat('ä', 500), $this->requirePage($user, self::URL)->getTitle());
    }

    private function requirePage(User $user, string $url): OpenedPage
    {
        $page = $this->repository()->findForUser($user, $url);
        self::assertInstanceOf(OpenedPage::class, $page);

        return $page;
    }

    private function repository(): OpenedPageRepository
    {
        return OpenedPages::repository($this->entityManager);
    }
}
