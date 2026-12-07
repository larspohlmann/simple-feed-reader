<?php

declare(strict_types=1);

namespace App\Service\Operations\Worker\Handler;

use App\Service\Library\ListCache\ListPageRebuilder;
use App\Service\Operations\Worker\Message\RebuildListPages;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RebuildListPagesHandler
{
    public function __construct(private ListPageRebuilder $rebuilder)
    {
    }

    public function __invoke(RebuildListPages $message): void
    {
        $this->rebuilder->rebuildDirty();
    }
}
