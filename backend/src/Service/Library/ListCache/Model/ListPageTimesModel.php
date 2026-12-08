<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

final readonly class ListPageTimesModel
{
    public function __construct(public ?\DateTimeImmutable $builtAt, public \DateTimeImmutable $writtenAt)
    {
    }
}
