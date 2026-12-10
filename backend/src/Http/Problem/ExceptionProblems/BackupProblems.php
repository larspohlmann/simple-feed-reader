<?php

declare(strict_types=1);

namespace App\Http\Problem\ExceptionProblems;

use App\Http\Problem\MessageProblem;
use App\Service\Operations\Backup\Exception\BackupDoesNotFitException;
use App\Service\Operations\Backup\Exception\BackupLoadFailedException;
use App\Service\Operations\Backup\Exception\InvalidBackupException;
use Symfony\Component\HttpFoundation\Response;

final readonly class BackupProblems implements ExceptionProblemsInterface
{
    public function problems(): array
    {
        return [
            BackupDoesNotFitException::class => new MessageProblem(
                'backup_does_not_fit',
                'The backup does not fit this account',
                Response::HTTP_CONFLICT,
            ),
            InvalidBackupException::class => new MessageProblem(
                'invalid_backup',
                'Invalid backup file',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            BackupLoadFailedException::class => new MessageProblem(
                'backup_load_failed',
                'The backup could not be loaded',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
        ];
    }
}
