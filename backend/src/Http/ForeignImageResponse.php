<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Response;

/** Image bytes somebody else wrote, served so a browser runs nothing in them. */
final class ForeignImageResponse
{
    public static function from(string $bytes, string $contentType): Response
    {
        return new Response($bytes, Response::HTTP_OK, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
