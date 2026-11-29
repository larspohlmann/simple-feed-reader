<?php

declare(strict_types=1);

namespace App\Dto\Label;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ReorderLabelsRequest
{
    /** @param list<int> $labelIds every label of the reader, in their new order */
    public function __construct(
        #[Assert\Count(min: 1)]
        #[Assert\All([new Assert\Type('integer'), new Assert\Positive()])]
        public array $labelIds = [],
    ) {
    }
}
