<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

final readonly class StoredListPageModel
{
    public function __construct(
        public string $json,
        public int $stamp,
        public \DateTimeImmutable $builtAt,
        public \DateTimeImmutable $writtenAt,
    ) {
    }

    public function toTimes(): ListPageTimesModel
    {
        return new ListPageTimesModel($this->builtAt, $this->writtenAt);
    }
}
