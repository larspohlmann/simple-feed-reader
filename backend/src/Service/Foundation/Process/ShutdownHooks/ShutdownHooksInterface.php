<?php

declare(strict_types=1);

namespace App\Service\Foundation\Process\ShutdownHooks;

interface ShutdownHooksInterface
{
    public function registerHook(\Closure $hook): void;
}
