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
        self::assertNull($read['mark-read']['B::two aaaaaaaaaa']->plan->tables[0]->key);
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
        return new BaselineEntry('SELECT ?', new StatementPlan(
            [new TablePlan($table, 'ref', $key, ['feed_id'], $rows)],
            false,
            true,
        ));
    }
}
