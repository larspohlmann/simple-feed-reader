<?php

declare(strict_types=1);

namespace App\Tests\Dto\Entry;

use App\Dto\Entry\MutedListParameters;
use App\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

final class MutedListParametersTest extends TestCase
{
    public function testTheMutedListNarrowsToItsTerm(): void
    {
        self::assertSame(4, (new MutedListParameters(muted: true, mutedTerm: 4))->requireMutedTermId());
        self::assertNull((new MutedListParameters(muted: true))->requireMutedTermId());
        self::assertNull((new MutedListParameters())->requireMutedTermId());
    }

    public function testATermWithoutTheMutedListIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        (new MutedListParameters(mutedTerm: 4))->requireMutedTermId();
    }
}
