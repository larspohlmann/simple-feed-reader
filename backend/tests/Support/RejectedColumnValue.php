<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Driver\AbstractException as DriverAbstractException;
use Doctrine\DBAL\Exception\DriverException;

/** The plain `DriverException` MySQL's "Incorrect string value" arrives as; SQLite accepts such a value. */
final class RejectedColumnValue
{
    public static function exception(): DriverException
    {
        return new DriverException(
            new class ("Incorrect string value for column 'summary'", 'HY000', 1366) extends DriverAbstractException {
            },
            null,
        );
    }
}
