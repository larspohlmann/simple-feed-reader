<?php

declare(strict_types=1);

namespace App\Dto\Constraint;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Compound;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class DigestImageAddress extends Compound
{
    /** @param array<string, mixed> $options */
    protected function getConstraints(array $options): array
    {
        return [
            new Assert\Url(requireTld: false),
            new Assert\Length(max: 255),
            new Assert\Regex(
                pattern: '~[?#]|^[^/]*//[^/]*@~',
                match: false,
                message: 'The address must have no query, fragment or login.',
            ),
        ];
    }
}
