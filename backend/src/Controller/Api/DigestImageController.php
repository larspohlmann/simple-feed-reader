<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Http\DigestImageResponse;
use App\Service\Outbound\Mail\Digest\DigestImageStore;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Public and unlimited on purpose (docs/security.md): mail apps hold no token, the name is the access control. */
final readonly class DigestImageController
{
    public function __construct(private DigestImageStore $digestImages)
    {
    }

    #[Route(
        '/api/digest-images/{name}',
        name: 'api_digest_image',
        requirements: ['name' => '[A-Za-z0-9_-]{22}'],
        methods: ['GET'],
    )]
    public function image(string $name): Response
    {
        return DigestImageResponse::from($this->digestImages->requireImage($name));
    }
}
