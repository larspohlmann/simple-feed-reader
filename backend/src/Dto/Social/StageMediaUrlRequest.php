<?php

declare(strict_types=1);

namespace App\Dto\Social;

use Symfony\Component\Validator\Constraints as Assert;

final class StageMediaUrlRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Url]
        public readonly string $url,
    ) {
    }
}
