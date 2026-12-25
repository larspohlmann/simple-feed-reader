<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Repository\EntryAliases;
use PHPUnit\Framework\TestCase;

final class EntryAliasesTest extends TestCase
{
    public function testScopeKeysReadTheirOwnAliases(): void
    {
        $primary = EntryAliases::primary();
        $collapse = EntryAliases::collapse();

        self::assertSame('s.id', $primary->subscriptionKey());
        self::assertSame('nf.network', $primary->networkKey());
        self::assertSame('s2.id', $collapse->subscriptionKey());
        self::assertSame('nf2.network', $collapse->networkKey());
    }

    public function testAPrefixKeepsEveryAliasApart(): void
    {
        self::assertEquals(
            new EntryAliases('allE', 'allEs', 'allEsh', 'allS', 'allNf'),
            EntryAliases::primary()->withPrefix('all'),
        );
        self::assertEquals(EntryAliases::primary(), EntryAliases::primary()->withPrefix(''));
    }

    public function testOnlyTheQuerysOwnEntriesArePrimary(): void
    {
        self::assertTrue(EntryAliases::primary()->isPrimary());
        self::assertFalse(EntryAliases::collapse()->isPrimary());
        self::assertFalse(EntryAliases::primary()->withPrefix('total')->isPrimary());
    }
}
