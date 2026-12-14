<?php

declare(strict_types=1);

namespace App\Service\Operations\Queue\QueueDepthList;

use App\Service\Operations\Queue\Model\QueueDepthModel;

interface QueueDepthListInterface
{
    /** @return list<QueueDepthModel> */
    public function all(): array;
}
