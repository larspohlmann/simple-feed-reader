<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Content\LinkCard\FederatedLinkSource\FederatedLinkSourceInterface;

final class StubFederatedLinkSource implements FederatedLinkSourceInterface
{
    /** @var list<string> */
    private array $askedUrls = [];

    /** @param array<string, string> $linkedUrlsByObject */
    public function __construct(private readonly array $linkedUrlsByObject = [])
    {
    }

    public function findLinkedUrl(string $objectUrl): ?string
    {
        $this->askedUrls[] = $objectUrl;

        return $this->linkedUrlsByObject[$objectUrl] ?? null;
    }

    /** @return list<string> */
    public function askedUrls(): array
    {
        return $this->askedUrls;
    }
}
