<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Service\Library\ListCache\ListPageStore;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\ListCache\RequiresListCacheRedis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ListCacheSwitchedListenerTest extends ApiTestCase
{
    use RequiresListCacheRedis;

    private const string SETTINGS = '/api/admin/settings';
    private const string PAGE_KEY = 'v=all;s=;t=;g=;n=|desc';
    private const int READER_ID = 9002;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        self::requireRedisUrl();
        $this->client = self::createClient();
        $this->authenticate($this->client, $this->admin());
    }

    public function testTurningItOffFlushes(): void
    {
        $this->storePage();

        $this->putListCacheEnabled(false);

        self::assertNull($this->store()->findPage(self::READER_ID, self::PAGE_KEY));
    }

    public function testTurningItOnFlushesToo(): void
    {
        $this->putListCacheEnabled(false);
        $this->storePage();

        $this->putListCacheEnabled(true);

        self::assertNull($this->store()->findPage(self::READER_ID, self::PAGE_KEY));
    }

    public function testSavingWithoutAChangeFlushesNothing(): void
    {
        $this->storePage();

        $this->putListCacheEnabled(true);

        self::assertSame('page', $this->store()->findPage(self::READER_ID, self::PAGE_KEY));
    }

    private function storePage(): void
    {
        $store = $this->store();
        self::assertTrue($store->savePageIfGeneration(
            self::READER_ID,
            self::PAGE_KEY,
            'page',
            $store->readGeneration(self::READER_ID),
        ));
    }

    private function putListCacheEnabled(bool $enabled): void
    {
        $this->client->jsonRequest('PUT', self::SETTINGS, [
            'requireEmailConfirmation' => true,
            'requireApproval' => true,
            'publicBaseUrl' => null,
            'passkeyRpId' => null,
            'passkeyRpName' => null,
            'passkeySignInEnabled' => false,
            'listCacheEnabled' => $enabled,
        ]);
        self::assertResponseIsSuccessful();
    }

    private function store(): ListPageStore
    {
        $store = self::getContainer()->get(ListPageStore::class);
        self::assertInstanceOf(ListPageStore::class, $store);

        return $store;
    }
}
