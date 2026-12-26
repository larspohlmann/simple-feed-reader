<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Service\Outbound\Mail\Digest\DigestImageStore;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\HttpFoundation\Response;

final class DigestImageControllerTest extends ApiTestCase
{
    private const string UNSTORED_NAME = 'AAAAAAAAAAAAAAAAAAAAAA';

    public function testAStoredImageIsServedWithoutALogin(): void
    {
        $client = self::createClient();
        $path = $this->parseLinkedPath($this->storeImage());

        $client->request('GET', $path);

        $response = $client->getResponse();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('JPEG', $response->getContent());
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertTrue($response->headers->hasCacheControlDirective('immutable'));
        self::assertSame('2592000', $response->headers->getCacheControlDirective('max-age'));
    }

    public function testAHeadRequestAnswersWithoutABody(): void
    {
        $client = self::createClient();
        $path = $this->parseLinkedPath($this->storeImage());

        $client->request('HEAD', $path);

        self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        self::assertSame('', $client->getResponse()->getContent());
    }

    public function testAnUnknownImageIsAProblem(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/digest-images/' . self::UNSTORED_NAME);

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        self::assertSame('digest_image_not_found', $this->payload($client)['type']);
    }

    public function testANameOfTheWrongShapeIsNotFound(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/digest-images/too-short');

        $this->assertRejected($client, Response::HTTP_NOT_FOUND);
        self::assertSame('not_found', $this->payload($client)['type']);
    }

    private function storeImage(): string
    {
        /** @var DigestImageStore $images */
        $images = self::getContainer()->get(DigestImageStore::class);

        return $images->saveImage(new DigestImageModel('JPEG', 'image/jpeg'));
    }

    private function parseLinkedPath(string $name): string
    {
        /** @var DigestLinkBuilder $links */
        $links = self::getContainer()->get(DigestLinkBuilder::class);

        return (string) parse_url($links->imageUrl($name, null), PHP_URL_PATH);
    }
}
