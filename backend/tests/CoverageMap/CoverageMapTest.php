<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

use PHPUnit\Framework\TestCase;

final class CoverageMapTest extends TestCase
{
    private const string FEED_XML = <<<'XML'
        <phpunit><file name="Feed.php" path="/">
          <class name="App\Feed"><method name="title" signature="title()" start="5" end="7" crap="1" coverage="100"/>
          <method name="unused" signature="unused()" start="9" end="10" crap="1" coverage="0"/></class>
          <coverage><line nr="5"><covered by="App\Tests\FeedTest::testTitle"/></line>
          <line nr="6"><covered by="App\Tests\FeedTest::testTitle"/><covered by="App\Tests\ListTest::testAll"/></line>
          <line nr="9"/></coverage></file></phpunit>
        XML;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/coverage-map-' . bin2hex(random_bytes(6));
        foreach (['src/Feed.php', 'src/Tag.php', 'tests/FeedTest.php', 'tests/ListTest.php'] as $file) {
            $this->writeFile($file, $file);
        }
        $this->writeFile('report/coverage-xml/Feed.php.xml', self::FEED_XML);
        $this->writeFile('report/coverage-xml/Tag.php.xml', str_replace('Feed.php', 'Tag.php', self::FEED_XML));
        $this->writeFile('report/junit.xml', <<<'XML'
            <testsuites><testsuite name="App\Tests\FeedTest">
              <testcase name="testTitle" class="App\Tests\FeedTest" time="1.5"/>
              <testcase name="testMore" class="App\Tests\FeedTest" time="2.5"/></testsuite>
              <testsuite name="App\Tests\ListTest"><testcase name="testAll" class="App\Tests\ListTest" time="0.2"/>
            </testsuite></testsuites>
            XML);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    public function testARunRecordsLinesOfChangedFilesAndReachOfAllFiles(): void
    {
        $map = $this->updateMap(new CoverageMap(), ['src/Feed.php']);

        self::assertSame(['src/Feed.php'], array_keys($map->sourceCoverages));
        self::assertSame(['title' => '5-7'], $map->sourceCoverages['src/Feed.php']->methods);
        self::assertSame(
            ['tests/FeedTest.php' => '5-6', 'tests/ListTest.php' => '6'],
            $map->sourceCoverages['src/Feed.php']->linesByTest,
        );
        self::assertSame(['tests/FeedTest.php', 'tests/ListTest.php'], $map->findTestsReaching(['src/Tag.php']));
        self::assertSame(4.0, $map->testRecords['tests/FeedTest.php']->seconds);
    }

    public function testAnUpdateKeepsOtherEntriesAndDropsDeletedFiles(): void
    {
        $this->writeFile('tests/OtherTest.php', 'other');
        $earlier = new CoverageMap(
            [
                'src/Feed.php' => ['tests/OtherTest.php'],
                'src/Tag.php' => ['tests/OtherTest.php', 'tests/GoneTest.php'],
                'src/Gone.php' => ['tests/OtherTest.php'],
            ],
            [
                'tests/FeedTest.php' => new TestRecord('old', 3.0),
                'tests/GoneTest.php' => new TestRecord('old', 1.0),
            ],
        );

        $map = $this->updateMap($earlier, ['src/Feed.php']);

        self::assertSame(['tests/FeedTest.php', 'tests/ListTest.php'], $map->reachingTests['src/Feed.php']);
        self::assertSame(
            ['tests/OtherTest.php', 'tests/FeedTest.php', 'tests/ListTest.php'],
            $map->reachingTests['src/Tag.php'],
        );
        self::assertArrayNotHasKey('src/Gone.php', $map->reachingTests);
        self::assertSame(['tests/FeedTest.php', 'tests/ListTest.php'], array_keys($map->testRecords));
        self::assertSame(3.0, $map->testRecords['tests/FeedTest.php']->seconds, 'a similar time is not rewritten');
        self::assertNotSame('old', $map->testRecords['tests/FeedTest.php']->testHash);
    }

    public function testTheFilesGiveBackTheSameMap(): void
    {
        $map = $this->updateMap(new CoverageMap(), ['src/Feed.php', 'src/Tag.php']);
        $files = new CoverageMapFiles($this->directory);

        $files->write($map);

        self::assertEquals($map, $files->read());
        self::assertEquals(new CoverageMap(), new CoverageMapFiles($this->directory . '/none')->read());
    }

    public function testARunOfOneTestKeepsTheLinesOfTheOthers(): void
    {
        $this->writeFile('tests/OtherTest.php', 'other');
        $hash = (string) sha1_file($this->directory . '/src/Feed.php');
        $linesByTest = ['tests/OtherTest.php' => '12', 'tests/FeedTest.php' => '3', 'tests/GoneTest.php' => '4'];

        $sameSource = $this->updateMap(
            new CoverageMap(sourceCoverages: ['src/Feed.php' => new SourceCoverage($hash, [], $linesByTest)]),
            ['src/Feed.php'],
        );
        $editedSource = $this->updateMap(
            new CoverageMap(sourceCoverages: ['src/Feed.php' => new SourceCoverage('old', [], $linesByTest)]),
            ['src/Feed.php'],
        );

        self::assertSame(
            ['tests/OtherTest.php' => '12', 'tests/FeedTest.php' => '5-6', 'tests/ListTest.php' => '6'],
            $sameSource->sourceCoverages['src/Feed.php']->linesByTest,
        );
        self::assertSame(
            ['tests/OtherTest.php', 'tests/FeedTest.php', 'tests/ListTest.php'],
            $sameSource->reachingTests['src/Feed.php'],
        );
        self::assertArrayNotHasKey('tests/OtherTest.php', $editedSource->sourceCoverages['src/Feed.php']->linesByTest);
    }

    public function testTheGapHoldsOnlyWhatChangedSinceTheRun(): void
    {
        $changes = new BranchChanges(['src/Feed.php'], [], ['tests/FeedTest.php', 'tests/ListTest.php']);
        $map = $this->updateMap(new CoverageMap(), ['src/Feed.php']);

        self::assertTrue(MapGap::between($map, $changes, $this->directory)->isEmpty());

        $this->writeFile('tests/FeedTest.php', 'edited');
        $gap = MapGap::between($map, $changes, $this->directory);
        self::assertSame([[], ['tests/FeedTest.php']], [$gap->sources, $gap->tests]);

        $this->writeFile('src/Feed.php', 'edited');
        self::assertSame(['src/Feed.php'], MapGap::between($map, $changes, $this->directory)->sources);
    }

    public function testUnknownFilesAndDeletedTestsAreGaps(): void
    {
        $map = $this->updateMap(new CoverageMap(), ['src/Feed.php']);
        $this->writeFile('tests/NewTest.php', 'new');
        $changes = new BranchChanges(['src/Feed.php', 'src/Tag.php'], [], ['tests/NewTest.php']);

        self::assertSame('src/Tag.php, tests/NewTest.php', MapGap::between($map, $changes, $this->directory)->format());
        unlink($this->directory . '/tests/ListTest.php');
        self::assertContains('src/Feed.php', MapGap::between($map, $changes, $this->directory)->sources);
    }

    public function testBranchesWriteOnlyTheirOwnDirectory(): void
    {
        $map = $this->updateMap(new CoverageMap(), ['src/Feed.php']);
        $this->openStore('first')->write($map);
        $this->openStore('first')->foldBranches([]);
        $base = $this->readDirectory('/map/base');
        $this->writeFile('tests/NewTest.php', 'new');
        $added = new CoverageMap(
            ['src/Tag.php' => ['tests/FeedTest.php', 'tests/NewTest.php']],
            ['tests/NewTest.php' => new TestRecord((string) sha1('new'), 1.0)],
        );

        $this->openStore('feature/second')->write($added);
        $this->openStore('third')->write(new CoverageMap(['src/Tag.php' => ['tests/OtherTest.php']]));

        self::assertSame($base, $this->readDirectory('/map/base'));
        self::assertEquals(
            new CoverageMap(['src/Tag.php' => ['tests/NewTest.php']], $added->testRecords),
            new CoverageMapFiles($this->directory . '/map/branches/feature-second')->read(),
        );
        self::assertSame(
            ['tests/FeedTest.php', 'tests/ListTest.php', 'tests/NewTest.php', 'tests/OtherTest.php'],
            $this->openStore('any')->read()->reachingTests['src/Tag.php'],
        );
    }

    public function testFoldingKeepsTheReachAndDropsLinesAndBranches(): void
    {
        $this->openStore('first')->write($this->updateMap(new CoverageMap(), ['src/Feed.php']));

        $this->openStore('fix/open')->write(new CoverageMap(['src/Tag.php' => ['tests/OpenTest.php']]));

        $this->openStore('develop')->foldBranches(['fix/open', 'main']);

        $map = $this->openStore('any')->read();
        self::assertSame(['tests/FeedTest.php', 'tests/ListTest.php'], $map->reachingTests['src/Feed.php']);
        self::assertSame([], $map->sourceCoverages);
        self::assertDirectoryDoesNotExist($this->directory . '/map/branches/first');
        self::assertDirectoryExists($this->directory . '/map/branches/fix-open');
        self::assertNotContains(
            'tests/OpenTest.php',
            new CoverageMapFiles($this->directory . '/map/base')->read()->reachingTests['src/Tag.php'],
        );
    }

    public function testTheEntryThatFitsTheCurrentFileWins(): void
    {
        $current = new SourceCoverage((string) sha1_file($this->directory . '/src/Feed.php'), [], []);
        $outdated = new CoverageMap(sourceCoverages: ['src/Feed.php' => new SourceCoverage('old', [], [])]);
        $fitting = new CoverageMap(sourceCoverages: ['src/Feed.php' => $current]);
        $overlay = new CoverageMapOverlay($this->directory);

        self::assertSame($current, $overlay->combine($outdated, $fitting)->sourceCoverages['src/Feed.php']);
        self::assertSame($current, $overlay->combine($fitting, $outdated)->sourceCoverages['src/Feed.php']);
    }

    public function testTheReportForInfectionHoldsTheChangedFilesOnly(): void
    {
        $map = $this->updateMap(new CoverageMap(), ['src/Feed.php', 'src/Tag.php']);
        $output = $this->directory . '/output';

        new InfectionReport($map, $this->directory)->write(['src/Feed.php'], $output);

        $index = (string) file_get_contents($output . '/coverage-xml/index.xml');
        self::assertStringContainsString('href="Feed.php.xml"', $index);
        self::assertStringNotContainsString('Tag.php.xml', $index);
        $source = (string) file_get_contents($output . '/coverage-xml/Feed.php.xml');
        self::assertStringContainsString('<method name="title" start="5" end="7" coverage="100"/>', $source);
        self::assertStringContainsString('<line nr="5"><covered by="App\Tests\FeedTest::test"/></line>', $source);
        $junit = (string) file_get_contents($output . '/junit.xml');
        self::assertStringContainsString($this->directory . '/tests/FeedTest.php" time="2"', $junit);
    }

    public function testLineRangesGoBothWays(): void
    {
        self::assertSame('3,5-7,9', LineRanges::format([7, 5, 3, 6, 9, 5]));
        self::assertSame([3, 5, 6, 7, 9], LineRanges::parse('3,5-7,9'));
    }

    /** @param list<string> $changedSources */
    private function updateMap(CoverageMap $map, array $changedSources): CoverageMap
    {
        return new CoverageMapUpdate(new BranchChanges($changedSources, [], []), $this->directory)
            ->apply($map, new CoverageReport($this->directory . '/report', $this->directory));
    }

    private function openStore(string $branch): CoverageMapStore
    {
        return new CoverageMapStore($this->directory . '/map', $this->directory, $branch);
    }

    /** @return array<string, string|false> */
    private function readDirectory(string $directory): array
    {
        $files = glob($this->directory . $directory . '/*') ?: [];

        return array_combine($files, array_map(file_get_contents(...), $files));
    }

    private function writeFile(string $file, string $content): void
    {
        $path = $this->directory . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }
        file_put_contents($path, $content);
    }
}
