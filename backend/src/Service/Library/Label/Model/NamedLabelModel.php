<?php

declare(strict_types=1);

namespace App\Service\Library\Label\Model;

final readonly class NamedLabelModel
{
    public function __construct(
        public string $name,
        public \DateTimeImmutable $labeledAt,
    ) {
    }
}
