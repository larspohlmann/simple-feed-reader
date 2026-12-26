<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use Symfony\Component\HttpFoundation\Response;

final class DigestImageResponse
{
    private const int MAX_AGE_SECONDS = 2592000;

    public static function from(DigestImageModel $image): Response
    {
        $response = new Response($image->bytes, Response::HTTP_OK, [
            'Content-Type' => $image->contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
        $response->setCache(['public' => true, 'immutable' => true, 'max_age' => self::MAX_AGE_SECONDS]);

        return $response;
    }
}
