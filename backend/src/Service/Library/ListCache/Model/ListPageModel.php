<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

final readonly class ListPageModel
{
    public function __construct(
        public string $json,
        public ListPageSource $source,
        public ?ListPageTimesModel $times = null,
    ) {
    }
}
