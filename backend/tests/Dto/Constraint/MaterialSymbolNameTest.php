<?php

declare(strict_types=1);

namespace App\Tests\Dto\Constraint;

use App\Dto\Constraint\MaterialSymbolName;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class MaterialSymbolNameTest extends TestCase
{
    public function testASixtyFourCharacterNameIsAccepted(): void
    {
        self::assertCount(0, Validation::createValidator()->validate(str_repeat('a', 64), new MaterialSymbolName()));
    }

    public function testASixtyFiveCharacterNameIsRejectedForItsLength(): void
    {
        $violations = Validation::createValidator()->validate(str_repeat('a', 65), new MaterialSymbolName());

        self::assertCount(1, $violations);
        self::assertStringContainsString('too long', (string) $violations->get(0)->getMessage());
    }

    public function testANameOutsideTheSymbolAlphabetIsRejected(): void
    {
        $violations = Validation::createValidator()->validate('Star', new MaterialSymbolName());

        self::assertSame('Icon must be a Material Symbol name.', (string) $violations->get(0)->getMessage());
    }
}
