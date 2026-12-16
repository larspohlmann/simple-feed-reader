<?php

declare(strict_types=1);

namespace App\Service\Content\Reader\Media\Model;

use App\Service\Content\Chapter\Model\EmbedAddressModel;

/** `details` names the embed to the provider's own account of it, when we can ask for one. */
final readonly class EmbedTargetModel
{
    public function __construct(
        public string $url,
        public ?string $posterUrl,
        public string $label,
        public ?EmbedAddressModel $details = null,
    ) {
    }
}
