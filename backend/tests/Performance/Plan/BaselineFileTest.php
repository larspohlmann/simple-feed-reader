<?php

declare(strict_types=1);

namespace App\Tests\Performance\Plan;

use PHPUnit\Framework\TestCase;

final class BaselineFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/baseline-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testWriteThenReadRoundTrips(): void
    {
        $scenarios = [
            'mark-read' => [
                'B::two aaaaaaaaaa' => $this->entry('feed', null, 12),
                'A::one bbbbbbbbbb' => $this->entry('entry', 'idx_a', 1200),
            ],
        ];

        BaselineFile::write($this->path, $scenarios);
        $read = BaselineFile::read($this->path);

        self::assertEquals($scenarios['mark-read']['A::one bbbbbbbbbb'], $read['mark-read']['A::one bbbbbbbbbb']);
        self::assertEquals($scenarios['mark-read']['B::two aaaaaaaaaa'], $read['mark-read']['B::two aaaaaaaaaa']);
        self::assertNull($read['mark-read']['B::two aaaaaaaaaa']->variants[0]->tables[0]->key);
    }

    public function testEveryVariantWithItsRowsRoundTrips(): void
    {
        $entry = $this->entry('entry', 'idx_a', 1200)->withVariant(
            new StatementPlan([new TablePlan('entry', 'ALL', null, [], 170000)], true, false),
        );

        BaselineFile::write($this->path, ['counts' => ['A::one bbbbbbbbbb' => $entry]]);

        self::assertEquals($entry, BaselineFile::read($this->path)['counts']['A::one bbbbbbbbbb']);
    }

    public function testAnEntryStoresItsOriginSqlHeadAndVariantsOnly(): void
    {
        BaselineFile::write($this->path, ['counts' => ['A::one bbbbbbbbbb' => $this->entry('entry', 'idx_a', 1)]]);
        $contents = (string) file_get_contents($this->path);

        self::assertMatchesRegularExpression(
            '/"A::one bbbbbbbbbb": \{\s+"origin": "A::one",\s+"sql": "SELECT \?",\s+"variants": \[/',
            $contents,
        );
        self::assertStringNotContainsString('fingerprint', $contents);
    }

    public function testTheShortenedSqlHeadKeepsItsEllipsisReadable(): void
    {
        $long = BaselineEntry::fromStatement('A::one', 'SELECT ' . str_repeat('x', 300), new StatementPlan(
            [new TablePlan('entry', 'ref', 'idx_a', ['feed_id'], 1)],
            false,
            false,
        ));

        BaselineFile::write($this->path, ['counts' => ['A::one bbbbbbbbbb' => $long]]);

        self::assertStringContainsString('x…"', (string) file_get_contents($this->path));
    }

    public function testEachTableIsOneLine(): void
    {
        BaselineFile::write($this->path, ['counts' => ['A::one bbbbbbbbbb' => $this->entry('entry', 'idx_a', 1200)]]);

        self::assertStringContainsString(
            '"tables": [' . "\n" . '                        "entry ref idx_a(feed_id) rows 1200"' . "\n",
            (string) file_get_contents($this->path),
        );
    }

    public function testTablesWithoutKeyOrWithAnIndexMergeKeyRoundTrip(): void
    {
        $scan = BaselineEntry::fromStatement('A::one', 'SELECT ?', new StatementPlan(
            [
                new TablePlan('<derived2>', 'ALL', null, [], 7),
                new TablePlan('entry', 'index_merge', 'intersect(IDX_A,PRIMARY)', ['feed_id', 'id'], 3),
            ],
            false,
            false,
        ));

        BaselineFile::write($this->path, ['counts' => ['A::one bbbbbbbbbb' => $scan]]);

        self::assertEquals($scan, BaselineFile::read($this->path)['counts']['A::one bbbbbbbbbb']);
    }

    public function testOutputIsSortedAndEndsWithANewline(): void
    {
        BaselineFile::write($this->path, [
            'zeta' => ['k1 1111111111' => $this->entry('entry', 'i', 1)],
            'alpha' => [
                'b 2222222222' => $this->entry('entry', 'i', 1),
                'a 3333333333' => $this->entry('entry', 'i', 1),
            ],
        ]);
        $contents = (string) file_get_contents($this->path);

        self::assertStringEndsWith("}\n", $contents);
        self::assertLessThan(strpos($contents, '"zeta"'), strpos($contents, '"alpha"'));
        self::assertLessThan(strpos($contents, '"b 2222222222"'), strpos($contents, '"a 3333333333"'));
    }

    public function testReadingAMissingFileFails(): void
    {
        $this->expectException(\RuntimeException::class);

        @BaselineFile::read($this->path);
    }

    private function entry(string $table, ?string $key, int $rows): BaselineEntry
    {
        return BaselineEntry::fromStatement('A::one', 'SELECT ?', new StatementPlan(
            [new TablePlan($table, 'ref', $key, ['feed_id'], $rows)],
            false,
            true,
        ));
    }
}
