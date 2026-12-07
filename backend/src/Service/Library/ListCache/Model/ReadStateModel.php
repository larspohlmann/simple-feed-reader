<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Model;

/** A read-state change to one entry; null leaves that flag as it was. */
final readonly class ReadStateModel
{
    public function __construct(public ?bool $isHidden, public ?bool $isViewed)
    {
    }
}
