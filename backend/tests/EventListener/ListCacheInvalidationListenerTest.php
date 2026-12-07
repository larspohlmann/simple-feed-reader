<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\User;
use App\EventListener\ListCacheInvalidationListener;
use App\Service\Library\ListCache\ListPageStore;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\NetworkFeedSubscriptions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

final class ListCacheInvalidationListenerTest extends ApiTestCase
{
    private const string UNREAD_PAGE = 'v=unread;s=;t=;g=;n=|desc';

    public function testEveryNeutralRouteExists(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);

        foreach (ListCacheInvalidationListener::NEUTRAL_ROUTES as $route) {
            self::assertNotNull($router->getRouteCollection()->get($route), $route);
        }
    }

    public function testGetAndFailedRequestsDoNothing(): void
    {
        [$client, $user, $entryId] = $this->warmUnreadPage();
        $generation = $this->store()->readGeneration($user->requireId());

        $client->request('GET', '/api/subscriptions');
        self::assertResponseIsSuccessful();
        $this->sendJson($client, 'PATCH', '/api/entries/999999/state', ['isHidden' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->sendJson($client, 'POST', '/api/entries/mark-read-batch', ['ids' => []]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->sendJson($client, 'POST', '/api/entries/state', ['ids' => [$entryId]]);
        self::assertResponseIsSuccessful();

        self::assertSame($generation, $this->store()->readGeneration($user->requireId()));
        self::assertNotNull($this->store()->findPage($user->requireId(), self::UNREAD_PAGE));

        $this->sendJson($client, 'POST', '/api/entries/mark-read-batch', ['ids' => [$entryId]]);
        self::assertResponseIsSuccessful();
        self::assertSame($generation + 1, $this->store()->readGeneration($user->requireId()));
    }

    /**
     * @return array{KernelBrowser, User, int}
     */
    private function warmUnreadPage(): array
    {
        if ('' === (string) getenv('REDIS_URL')) {
            self::markTestSkipped('REDIS_URL is empty on this leg; the list cache runs against Docker.');
        }

        $client = self::createClient();
        $user = $this->signIn($client, 'quiet-requests@example.com');
        $fixtures = new NetworkFeedSubscriptions($this->entityManager());
        $entry = $fixtures->persistPost(
            $fixtures->subscribe($user, 'https://example.com/quiet.xml'),
            'quiet-post',
            '2026-10-04T00:00:00Z',
        );
        $client->request('GET', '/api/entries?view=unread&limit=100');
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->store()->findPage($user->requireId(), self::UNREAD_PAGE));

        return [$client, $user, $entry->requireId()];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function sendJson(KernelBrowser $client, string $method, string $url, array $body): void
    {
        $client->request(
            $method,
            $url,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function store(): ListPageStore
    {
        $store = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $store);

        return $store;
    }
}
