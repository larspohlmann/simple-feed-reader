<?php

declare(strict_types=1);

namespace App\Service\Library\Mute\Model;

final readonly class AuthorHandleModel
{
    public function __construct(public string $full, public string $name)
    {
    }
}
