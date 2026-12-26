<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\EntryTraits;
use App\Entity\EntryTraitsChange;
use App\Enum\EntryTrait;
use PHPUnit\Framework\TestCase;

final class EntryTraitsTest extends TestCase
{
    public function testANewSetHasNoTrait(): void
    {
        self::assertFalse(new EntryTraits()->has(EntryTrait::YouTubeShort));
        self::assertSame(0, new EntryTraits()->toBits());
        self::assertSame(0, EntryTraits::fromTraits()->toBits());
    }

    public function testASetHasTheTraitsItIsBuiltFrom(): void
    {
        $short = EntryTraits::fromTraits(EntryTrait::YouTubeShort);

        self::assertTrue($short->has(EntryTrait::YouTubeShort));
        self::assertSame(1, $short->toBits());
    }

    public function testASetOfOtherTraitsDoesNotHaveThisOne(): void
    {
        self::assertFalse(new EntryTraits(6)->has(EntryTrait::YouTubeShort));
        self::assertTrue(new EntryTraits(7)->has(EntryTrait::YouTubeShort));
    }

    public function testAChangeKeepsTheTraitsItDoesNotName(): void
    {
        $short = EntryTraits::fromTraits(EntryTrait::YouTubeShort);

        self::assertSame(7, new EntryTraits(6)->changedBy(new EntryTraitsChange(added: $short))->toBits());
        self::assertSame(6, new EntryTraits(7)->changedBy(new EntryTraitsChange(removed: $short))->toBits());
    }

    public function testAChangeToWhatIsAlreadySoChangesNothing(): void
    {
        $short = EntryTraits::fromTraits(EntryTrait::YouTubeShort);

        self::assertSame(7, new EntryTraits(7)->changedBy(new EntryTraitsChange(added: $short))->toBits());
        self::assertSame(6, new EntryTraits(6)->changedBy(new EntryTraitsChange(removed: $short))->toBits());
        self::assertSame(6, new EntryTraits(6)->changedBy(new EntryTraitsChange())->toBits());
    }

    public function testOnlyAChangeThatNamesNoTraitIsEmpty(): void
    {
        $short = EntryTraits::fromTraits(EntryTrait::YouTubeShort);

        self::assertTrue(new EntryTraitsChange()->isEmpty());
        self::assertFalse(new EntryTraitsChange(added: $short)->isEmpty());
        self::assertFalse(new EntryTraitsChange(removed: $short)->isEmpty());
    }

    public function testItNamesTheTraitsItHas(): void
    {
        self::assertSame(['youtube_short'], new EntryTraits(7)->toNames());
        self::assertSame([], new EntryTraits()->toNames());
    }

    public function testItIsBuiltFromTheNamesItKnows(): void
    {
        self::assertSame(1, EntryTraits::fromNames('podcast', 'youtube_short', 'youtube_short')->toBits());
        self::assertSame(0, EntryTraits::fromNames()->toBits());
    }
}
