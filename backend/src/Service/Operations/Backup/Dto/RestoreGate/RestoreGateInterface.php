<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\RestoreGate;

use App\Service\Operations\Backup\Exception\InvalidBackupException;

/** What a restore demands of a line beyond its types; only the read path applies it. */
interface RestoreGateInterface
{
    /**
     * @throws InvalidBackupException
     */
    #[\NoDiscard]
    public function requireRestorable(): static;
}
