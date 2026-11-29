<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class RecordingHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    /** @var \ArrayObject<int, ResponseInterface> */
    private \ArrayObject $returned;

    public static function over(HttpClientInterface $client): self
    {
        $recording = new self($client);
        $recording->returned = new \ArrayObject();

        return $recording;
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $response = $this->client->request($method, $url, $options);
        $this->returned->append($response);

        return $response;
    }

    public function lastResponse(): ResponseInterface
    {
        foreach (array_reverse($this->returned->getArrayCopy()) as $response) {
            return $response;
        }

        throw new \LogicException('No response was returned yet');
    }
}
