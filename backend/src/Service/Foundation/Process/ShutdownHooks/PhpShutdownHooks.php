<?php

declare(strict_types=1);

namespace App\Service\Foundation\Process\ShutdownHooks;

final readonly class PhpShutdownHooks implements ShutdownHooksInterface
{
    public function registerHook(\Closure $hook): void
    {
        register_shutdown_function($hook);
    }
}
