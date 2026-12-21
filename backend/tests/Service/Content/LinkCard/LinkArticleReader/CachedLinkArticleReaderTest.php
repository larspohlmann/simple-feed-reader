<?php

declare(strict_types=1);

namespace App\Tests\Service\Content\LinkCard\LinkArticleReader;

use App\Entity\User;
use App\Service\Content\LinkCard\LinkArticleReader\CachedLinkArticleReader;
use App\Tests\DbTestCase;
use App\Tests\Support\SeedsUsers;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CachedLinkArticleReaderTest extends DbTestCase
{
    use SeedsUsers;

    private const string FIRST = 'https://example.com/first';
    private const string SECOND = 'https://example.com/second';

    private ArrayAdapter $pool;
    private CountingLinkArticleReader $inner;
    private CachedLinkArticleReader $reader;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pool = new ArrayAdapter();
        $this->inner = new CountingLinkArticleReader();
        $this->reader = new CachedLinkArticleReader($this->inner, $this->pool, '1');
        $this->user = $this->user('opened-reader@example.com');
    }

    public function testAPageJustOpenedIsNotReadAgain(): void
    {
        $opened = $this->reader->extract($this->user, self::FIRST);

        $recent = $this->reader->extractRecent($this->user, self::FIRST);

        self::assertSame(1, $this->inner->reads);
        self::assertEquals($opened, $recent);
        self::assertEquals($opened->publishedAt, $recent->publishedAt);
        self::assertEquals($opened->preview, $recent->preview);
    }

    public function testOpeningAlwaysReadsThePage(): void
    {
        $this->reader->extract($this->user, self::FIRST);
        $this->inner->nextTitle = 'Second reading';
        $this->reader->extract($this->user, self::FIRST);

        self::assertSame(2, $this->inner->reads);
        self::assertSame('Second reading', $this->reader->extractRecent($this->user, self::FIRST)->title);
        self::assertSame(2, $this->inner->reads);
    }

    public function testAnotherUsersPageIsNeverAnswered(): void
    {
        $this->reader->extract($this->user, self::FIRST);

        $this->reader->extractRecent($this->user('someone-else@example.com'), self::FIRST);

        self::assertSame(2, $this->inner->reads);
    }

    public function testAnotherAddressIsRead(): void
    {
        $this->reader->extract($this->user, self::FIRST);
        $this->reader->extract($this->user, self::SECOND);

        self::assertSame(self::SECOND, $this->reader->extractRecent($this->user, self::SECOND)->url);
        self::assertSame(self::FIRST, $this->reader->extractRecent($this->user, self::FIRST)->url);
        self::assertSame(3, $this->inner->reads);
    }

    public function testAFailedReadIsNotRemembered(): void
    {
        $this->inner->failing = true;
        $this->reader->extract($this->user, self::FIRST);
        $this->inner->failing = false;

        $recent = $this->reader->extractRecent($this->user, self::FIRST);

        self::assertTrue($recent->ok);
        self::assertSame(2, $this->inner->reads);
    }

    public function testAnotherReaderVersionReadsAgain(): void
    {
        $this->reader->extract($this->user, self::FIRST);
        $newer = new CachedLinkArticleReader($this->inner, $this->pool, '2');

        $newer->extractRecent($this->user, self::FIRST);

        self::assertSame(2, $this->inner->reads);
    }

    public function testAnotherReaderVersionReplacesTheRememberedPage(): void
    {
        $this->reader->extract($this->user, self::FIRST);
        $newer = new CachedLinkArticleReader($this->inner, $this->pool, '2');

        $newer->extract($this->user, self::FIRST);

        self::assertCount(1, $this->pool->getValues());
    }
}
