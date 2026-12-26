<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Outbound\Image\Model\ProxiedImageModel;
use Symfony\Component\HttpFoundation\Response;

final class ProxiedImageResponse
{
    private const int MAX_AGE_SECONDS = 86400;

    public static function from(ProxiedImageModel $image): Response
    {
        $response = ForeignImageResponse::from($image->bytes, $image->contentType);
        $response->setCache(['private' => true, 'max_age' => self::MAX_AGE_SECONDS]);

        return $response;
    }
}
