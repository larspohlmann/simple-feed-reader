<?php

declare(strict_types=1);

namespace App\Doctrine\ContentWrite;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class ContentWriteStatement extends AbstractStatementMiddleware
{
    /** @param list<string> $tables */
    public function __construct(
        Statement $wrappedStatement,
        private readonly ContentWriteConnection $connection,
        private readonly array $tables,
    ) {
        parent::__construct($wrappedStatement);
    }

    public function execute(): Result
    {
        $result = parent::execute();
        if ((int) $result->rowCount() > 0) {
            $this->connection->recordWrites($this->tables);
        }

        return $result;
    }
}
