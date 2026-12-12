<?php

declare(strict_types=1);

namespace App\Dto\Summary;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class GenerateLinkSummaryRequest
{
    public function __construct(
        #[Assert\NotBlank]
        public string $url = '',
        #[Assert\NotBlank]
        public string $token = '',
        #[Assert\NotBlank]
        #[Assert\Length(max: GenerateEntrySummaryRequest::TEXT_MAX_LENGTH)]
        public string $text = '',
    ) {
    }
}
