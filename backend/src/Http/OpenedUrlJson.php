<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\User;
use App\Service\Content\Reader\ReaderUrlSignature;

final readonly class OpenedUrlJson
{
    public function __construct(private ReaderUrlSignature $signature)
    {
    }

    /** @return array{entryId: ?int, link: ?array{url: string, readerToken: string}} */
    public function from(User $user, string $url, ?int $entryId): array
    {
        if ($entryId !== null) {
            return ['entryId' => $entryId, 'link' => null];
        }

        return [
            'entryId' => null,
            'link' => ['url' => $url, 'readerToken' => $this->signature->computeUserToken($user, $url)],
        ];
    }
}
