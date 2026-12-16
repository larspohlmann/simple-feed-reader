<?php

declare(strict_types=1);

namespace App\Dto\Reader;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReadSignedUrlRequest
{
    public function __construct(
        #[Assert\NotBlank]
        public string $url = '',
        #[Assert\NotBlank]
        public string $token = '',
        #[Assert\Choice(choices: ['offline'])]
        public ?string $for = null,
    ) {
    }
}
