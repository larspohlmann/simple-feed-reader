<?php

declare(strict_types=1);

namespace App\Tests\Service\Foundation\EntryTrait\Support;

use App\Enum\EntryTrait;
use App\Service\Foundation\EntryTrait\Support\AddressTraits;
use App\Tests\Support\ShortAddresses;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

final class AddressTraitsTest extends TestCase
{
    #[DataProviderExternal(ShortAddresses::class, 'provideAddresses')]
    public function testDetectsAShortByItsAddress(string $url, bool $isShort): void
    {
        self::assertSame($isShort, AddressTraits::detectTraits($url)->has(EntryTrait::YouTubeShort));
    }

    public function testNoAddressHasNoTrait(): void
    {
        self::assertSame(0, AddressTraits::detectTraits(null)->toBits());
    }
}
