<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Foundation\Process\ShutdownHooks\ShutdownHooksInterface;

final class RecordingShutdownHooks implements ShutdownHooksInterface
{
    /** @var list<\Closure> */
    public array $hooks = [];

    public function registerHook(\Closure $hook): void
    {
        $this->hooks[] = $hook;
    }

    public function runHooks(): void
    {
        foreach ($this->hooks as $hook) {
            $hook();
        }
    }
}
