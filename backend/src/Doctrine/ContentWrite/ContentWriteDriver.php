<?php

declare(strict_types=1);

namespace App\Doctrine\ContentWrite;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

final class ContentWriteDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $wrappedDriver, private readonly ContentWriteObserverInterface $observer)
    {
        parent::__construct($wrappedDriver);
    }

    public function connect(#[SensitiveParameter] array $params): Connection
    {
        return new ContentWriteConnection(parent::connect($params), $this->observer);
    }
}
