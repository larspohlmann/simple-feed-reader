<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Dto\BackupLine;

/**
 * The foundation header's declared entry and entry-state counts across every
 * entry part of the backup — a restore's completeness check before it trusts
 * the parts it was actually given.
 */
final readonly class BackupTotals
{
    public function __construct(public int $entries, public int $entryStates)
    {
    }
}
