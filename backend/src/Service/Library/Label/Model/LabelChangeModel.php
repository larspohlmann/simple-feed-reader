<?php

declare(strict_types=1);

namespace App\Service\Library\Label\Model;

use App\Entity\LabelStyle;

final readonly class LabelChangeModel
{
    public function __construct(
        public string $name,
        public LabelStyle $style,
    ) {
    }
}
