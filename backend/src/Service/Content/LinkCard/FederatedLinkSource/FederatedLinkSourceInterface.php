<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\FederatedLinkSource;

interface FederatedLinkSourceInterface
{
    public function findLinkedUrl(string $objectUrl): ?string;
}
