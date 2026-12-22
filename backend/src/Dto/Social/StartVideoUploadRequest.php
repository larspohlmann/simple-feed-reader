<?php

declare(strict_types=1);

namespace App\Dto\Social;

use App\Service\Social\Media\Model\VideoFactsModel;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class StartVideoUploadRequest
{
    public function __construct(
        #[Assert\Positive]
        public int $sizeBytes,
        #[Assert\NotBlank]
        public string $mimeType,
        #[Assert\Positive]
        public ?int $width = null,
        #[Assert\Positive]
        public ?int $height = null,
        #[Assert\PositiveOrZero]
        public ?int $durationMs = null,
    ) {
    }

    public function toFacts(): VideoFactsModel
    {
        return new VideoFactsModel($this->sizeBytes, $this->width, $this->height, $this->durationMs);
    }
}
