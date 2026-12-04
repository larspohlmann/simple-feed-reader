<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\EntryAuthor;
use PHPUnit\Framework\TestCase;

final class EntryAuthorTest extends TestCase
{
    public function testSameAuthorComparesProfileUrlsWhenBothHaveOne(): void
    {
        $first = new EntryAuthor('Ann', 'https://m.example/@a');

        self::assertTrue($first->isSameAs(new EntryAuthor('Ann', 'https://m.example/@a')));
        self::assertFalse($first->isSameAs(new EntryAuthor('Ann', 'https://m.example/@b')));
    }

    public function testSameAuthorFallsBackToTheNameAndTwoUnnamedAuthorsMatch(): void
    {
        self::assertTrue((new EntryAuthor('Ann'))->isSameAs(new EntryAuthor('Ann')));
        self::assertFalse((new EntryAuthor('Ann'))->isSameAs(new EntryAuthor('Bob')));
        self::assertTrue((new EntryAuthor())->isSameAs(new EntryAuthor()));
        self::assertFalse((new EntryAuthor('Ann'))->isSameAs(new EntryAuthor()));
        self::assertFalse((new EntryAuthor('Ann', 'https://m.example/@a'))->isSameAs(new EntryAuthor('Bob')));
    }
}
