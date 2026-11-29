<?php

declare(strict_types=1);

namespace App\Entity;

final readonly class LabelStyle
{
    public function __construct(
        public ?string $color = null,
        public ?string $icon = null,
    ) {
    }
}
