<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Service\Operations\Settings\PublicBaseUrl\PublicBaseUrlInterface;

/**
 * Builds absolute reader deep links from the public base URL every account email uses, so a digest link cannot point
 * where a verification link would not. Only images may load from an address the account names.
 */
final readonly class DigestLinkBuilder
{
    public function __construct(private PublicBaseUrlInterface $publicBaseUrl)
    {
    }

    public function entryUrl(int $entryId): string
    {
        return $this->base() . '?entry=' . $entryId;
    }

    /** @param string $path below the base URL, a bare query string included */
    public function pageUrl(string $path): string
    {
        return $this->base() . $path;
    }

    public function settingsUrl(): string
    {
        return $this->base() . 'settings/email-digest';
    }

    public function imageUrl(string $name, ?string $imageBaseUrl): string
    {
        return $this->base($imageBaseUrl) . 'api/digest-images/' . $name;
    }

    private function base(?string $accountAddress = null): string
    {
        return rtrim($accountAddress ?? $this->publicBaseUrl->get(), '/') . '/';
    }
}
