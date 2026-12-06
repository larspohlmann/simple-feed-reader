<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class StatementFingerprintTest extends TestCase
{
    public function testInListsOfAnyLengthShareAFingerprint(): void
    {
        self::assertSame(
            StatementFingerprint::fromSql('SELECT id FROM entry WHERE id IN (?, ?)'),
            StatementFingerprint::fromSql('SELECT id FROM entry WHERE id IN (?, ?, ?, ?)'),
        );
        self::assertSame(
            'SELECT id FROM entry WHERE id IN (?+)',
            StatementFingerprint::fromSql('SELECT id FROM entry WHERE id IN (?)'),
        );
    }

    public function testLiteralsAndWhitespaceDoNotChangeTheFingerprint(): void
    {
        $left = "SELECT id FROM entry\n  WHERE title = 'it''s' AND feed_id = 42 LIMIT 50";
        $right = "SELECT   id FROM entry WHERE title = 'other' AND feed_id = 7 LIMIT 10";

        self::assertSame(StatementFingerprint::fromSql($left), StatementFingerprint::fromSql($right));
        self::assertSame(
            'SELECT id FROM entry WHERE title = ? AND feed_id = ? LIMIT ?',
            StatementFingerprint::fromSql($left),
        );
    }

    public function testNumbersInsideIdentifiersSurvive(): void
    {
        self::assertSame(
            'SELECT e0_.id FROM entry e0_ WHERE e0_.feed_id = ?',
            StatementFingerprint::fromSql('SELECT e0_.id FROM entry e0_ WHERE e0_.feed_id = 3'),
        );
    }

    public function testMultiRowValuesCollapseToOneTuple(): void
    {
        self::assertSame(
            'INSERT INTO tag (a, b) VALUES (?, ?)+',
            StatementFingerprint::fromSql("INSERT INTO tag (a, b) VALUES (?, ?), (?, ?), ('x', 3)"),
        );
    }

    public function testItMapsAliasesToTables(): void
    {
        $sql = 'SELECT 1 FROM entry e0_ INNER JOIN entry_state e1_ ON e1_.entry_id = e0_.id '
            . 'LEFT JOIN `subscription` AS s2_ ON s2_.feed_id = e0_.feed_id WHERE e0_.id = 1';

        self::assertSame(
            ['e0_' => 'entry', 'e1_' => 'entry_state', 's2_' => 'subscription'],
            StatementFingerprint::tableAliases($sql),
        );
    }

    public function testATableWithoutAliasIsNotAnAlias(): void
    {
        self::assertSame([], StatementFingerprint::tableAliases('SELECT id FROM entry WHERE id = 1 ORDER BY id'));
    }

    public function testTheKeyJoinsOriginAndAShortHash(): void
    {
        $key = StatementFingerprint::key('FooRepository::bar', 'SELECT ?');

        self::assertSame('FooRepository::bar ' . substr(sha1('SELECT ?'), 0, 10), $key);
    }
}
