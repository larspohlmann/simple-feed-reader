<?php

declare(strict_types=1);

namespace App\Http\Factory;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

final readonly class EpubFileResponseFactory
{
    public function download(string $path, string $filename): BinaryFileResponse
    {
        $response = new BinaryFileResponse($path, headers: ['Content-Type' => 'application/epub+zip'], public: false);
        $response->setContentDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
