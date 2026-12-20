<?php

declare(strict_types=1);

namespace App\Dto\Social;

use App\Service\Social\Publishing\Model\MediaReferenceModel;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class PostMediaItem
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $id = '',
        #[Assert\Length(max: 10000)]
        public string $altText = '',
    ) {
    }

    public static function identify(self $item): string
    {
        return $item->id;
    }

    public function toReference(): MediaReferenceModel
    {
        return new MediaReferenceModel($this->id, $this->altText);
    }
}
