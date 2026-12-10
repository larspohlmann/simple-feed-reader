<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\Backup\Dto\BackupLine;

use App\Entity\InclusionChange;
use App\Entity\Tag;
use App\Enum\InclusionSurface;
use App\Service\Operations\Backup\Dto\BackupLine\TagLine;
use App\Tests\Support\BackupLineRecords;
use App\Tests\Support\SerializesBackupLines;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TagLineTest extends KernelTestCase
{
    use SerializesBackupLines;

    public function testALineWithoutAParentKeyReadsAsARoot(): void
    {
        $line = self::parseTag(
            ['kind' => 'tag', 'name' => 'Reading', 'color' => null, 'icon' => null, 'position' => 0],
        );

        self::assertNull($line->parent);
    }

    public function testALineNamingAParentCarriesIt(): void
    {
        $line = self::parseTag(
            [
                'kind' => 'tag', 'name' => 'Long reads', 'color' => null, 'icon' => null, 'position' => 1,
                'parent' => 'Reading',
            ],
        );

        self::assertSame('Reading', $line->parent);
    }

    public function testALineWithoutSwitchesReadsAsIncludedEverywhere(): void
    {
        $line = self::parseTag(
            ['kind' => 'tag', 'name' => 'Reading', 'color' => null, 'icon' => null, 'position' => 0],
        );

        foreach (InclusionSurface::cases() as $surface) {
            self::assertTrue($line->inclusions->isIncludedIn($surface), $surface->name);
        }
    }

    public function testALineBuiltWithoutSwitchesIsIncludedEverywhere(): void
    {
        $line = new TagLine('Reading', null, null, 0);

        foreach (InclusionSurface::cases() as $surface) {
            self::assertTrue($line->inclusions->isIncludedIn($surface), $surface->name);
        }
    }

    public function testItReadsTheSwitchesTheLineStates(): void
    {
        $line = self::parseTag([
            'kind' => 'tag', 'name' => 'Noise', 'color' => null, 'icon' => null, 'position' => 0,
            'includeInAllItems' => false, 'includeInForYou' => true, 'includeInSavedSearches' => false,
            'includeInTrending' => false, 'includeInYourStream' => true,
        ]);

        self::assertFalse($line->inclusions->isIncludedIn(InclusionSurface::AllItems));
        self::assertTrue($line->inclusions->isIncludedIn(InclusionSurface::ForYou));
        self::assertFalse($line->inclusions->isIncludedIn(InclusionSurface::SavedSearches));
        self::assertFalse($line->inclusions->isIncludedIn(InclusionSurface::Trending));
        self::assertTrue($line->inclusions->isIncludedIn(InclusionSurface::YourStream));
    }

    public function testItWritesTheTagsSwitches(): void
    {
        $tag = new Tag(BackupLineRecords::user(), 'Noise');
        $tag->changeInclusions(new InclusionChange(allItems: false));
        $tag->changeInclusions(new InclusionChange(savedSearches: false));
        $tag->changeInclusions(new InclusionChange(trending: false));

        self::assertSame(
            '{"kind":"tag","name":"Noise","color":null,"icon":null,"position":0,"parent":null,'
            . '"includeInAllItems":false,"includeInForYou":true,"includeInSavedSearches":false,'
            . '"includeInTrending":false,"includeInYourStream":true}',
            self::lines()->formatLine(TagLine::fromTag($tag)),
        );
    }

    public function testItWritesAChildTagNamingItsParent(): void
    {
        $user = BackupLineRecords::user();
        $tag = new Tag($user, 'Long reads');
        $tag->setColor('#123456');
        $tag->setIcon('flask');
        $tag->setPosition(2);
        $tag->setParent(new Tag($user, 'Reading'));

        self::assertSame(
            '{"kind":"tag","name":"Long reads","color":"#123456","icon":"flask","position":2,"parent":"Reading",'
            . '"includeInAllItems":true,"includeInForYou":true,"includeInSavedSearches":true,"includeInTrending":true,'
            . '"includeInYourStream":true}',
            self::lines()->formatLine(TagLine::fromTag($tag)),
        );
    }

    public function testItWritesARootTagWithANullParent(): void
    {
        self::assertSame(
            '{"kind":"tag","name":"Reading","color":null,"icon":null,"position":0,"parent":null,'
            . '"includeInAllItems":true,"includeInForYou":true,"includeInSavedSearches":true,"includeInTrending":true,'
            . '"includeInYourStream":true}',
            self::lines()->formatLine(TagLine::fromTag(new Tag(BackupLineRecords::user(), 'Reading'))),
        );
    }

    public function testAnOlderLineTakesYourStreamFromForYou(): void
    {
        $line = self::parseTag([
            'kind' => 'tag', 'name' => 'Noise', 'color' => null, 'icon' => null, 'position' => 0,
            'includeInForYou' => false,
        ]);

        self::assertFalse($line->inclusions->isIncludedIn(InclusionSurface::YourStream));
    }

    public function testALineRoundTripsYourStreamApartFromForYou(): void
    {
        $tag = new Tag(BackupLineRecords::user(), 'Noise');
        $tag->changeInclusions(new InclusionChange(forYou: true, yourStream: false));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(self::lines()->formatLine(TagLine::fromTag($tag)), true, flags: \JSON_THROW_ON_ERROR);
        $line = self::parseTag($decoded);

        self::assertTrue($line->inclusions->isIncludedIn(InclusionSurface::ForYou));
        self::assertFalse($line->inclusions->isIncludedIn(InclusionSurface::YourStream));
    }

    /** @param array<string, mixed> $decoded */
    private static function parseTag(array $decoded): TagLine
    {
        $line = self::lines()->parseLine($decoded);
        self::assertInstanceOf(TagLine::class, $line);

        return $line;
    }
}
