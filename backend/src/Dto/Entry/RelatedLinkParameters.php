<?php

declare(strict_types=1);

namespace App\Dto\Entry;

use Symfony\Component\Validator\Constraints as Assert;

/** The link whose stories a related-articles list reads. */
final readonly class RelatedLinkParameters
{
    public function __construct(
        #[Assert\NotBlank]
        public string $url = '',
    ) {
    }
}
