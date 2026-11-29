<?php

declare(strict_types=1);

namespace App\Tests\Dto\Entry;

use App\Dto\Entry\MutedListParameters;
use App\Exception\ValidationException;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

final class MutedListParametersTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testATermMayNarrowTheMutedList(): void
    {
        (new MutedListParameters(muted: true, mutedTerm: 4))->ensureTermNarrowsMutedList();
        (new MutedListParameters(muted: true))->ensureTermNarrowsMutedList();
        (new MutedListParameters())->ensureTermNarrowsMutedList();
    }

    public function testATermWithoutTheMutedListIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        (new MutedListParameters(mutedTerm: 4))->ensureTermNarrowsMutedList();
    }
}
