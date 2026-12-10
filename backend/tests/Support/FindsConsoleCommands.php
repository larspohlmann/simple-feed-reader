<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;

trait FindsConsoleCommands
{
    private function findCommand(string $name): Command
    {
        return (new Application(self::$kernel ?? self::bootKernel()))->find($name);
    }
}
