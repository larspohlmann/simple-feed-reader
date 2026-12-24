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
    public function testARuleMayNarrowTheMutedList(): void
    {
        (new MutedListParameters(muted: true, mutedTerm: 4))->ensureRuleNarrowsMutedList();
        (new MutedListParameters(muted: true))->ensureRuleNarrowsMutedList();
        (new MutedListParameters())->ensureRuleNarrowsMutedList();
    }

    public function testARuleWithoutTheMutedListIsRefused(): void
    {
        $this->expectException(ValidationException::class);

        (new MutedListParameters(mutedTerm: 4))->ensureRuleNarrowsMutedList();
    }
}
