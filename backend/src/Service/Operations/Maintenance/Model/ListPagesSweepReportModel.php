<?php

declare(strict_types=1);

namespace App\Service\Operations\Maintenance\Model;

final readonly class ListPagesSweepReportModel
{
    public function __construct(
        public int $rebuiltUsers,
        public int $deferredUsers,
        public int $prunedChanges,
    ) {
    }

    public static function none(): self
    {
        return new self(0, 0, 0);
    }
}
