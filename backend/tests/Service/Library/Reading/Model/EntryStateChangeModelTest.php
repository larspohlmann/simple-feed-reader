<?php

declare(strict_types=1);

namespace App\Tests\Service\Library\Reading\Model;

use App\Service\Library\Reading\Model\EntryStateChangeModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryStateChangeModelTest extends TestCase
{
    /** @return iterable<string, array{EntryStateChangeModel, bool}> */
    public static function changes(): iterable
    {
        yield 'unfavouriting' => [new EntryStateChangeModel(isFavorite: false), true];
        yield 'unkeeping' => [new EntryStateChangeModel(isKept: false), true];
        yield 'unsharing' => [new EntryStateChangeModel(isShared: false), true];
        yield 'favouriting' => [new EntryStateChangeModel(isFavorite: true), false];
        yield 'keeping' => [new EntryStateChangeModel(isKept: true), false];
        yield 'sharing' => [new EntryStateChangeModel(isShared: true), false];
        yield 'reading' => [new EntryStateChangeModel(isHidden: false, isViewed: false), false];
        yield 'nothing' => [new EntryStateChangeModel(), false];
    }

    #[DataProvider('changes')]
    public function testRemovesProtectionOnlyWhenItClearsAFavouriteKeptOrShare(
        EntryStateChangeModel $change,
        bool $isRemovingProtection,
    ): void {
        self::assertSame($isRemovingProtection, $change->isRemovingProtection());
    }
}
