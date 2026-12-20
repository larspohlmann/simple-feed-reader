<?php

declare(strict_types=1);

namespace App\Tests\Service\Social\Media;

use App\Service\Social\Media\Exception\StagedMediaNotFoundException;
use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedMediaModel;
use App\Service\Social\Media\StagedMediaStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class StagedMediaStoreTest extends TestCase
{
    public function testAnotherUsersIdReadsAsAbsent(): void
    {
        $store = new StagedMediaStore(new ArrayAdapter());
        $store->saveMedia($this->media('abc', ownerId: 1));

        $this->expectException(StagedMediaNotFoundException::class);

        $store->requireOwned(2, 'abc');
    }

    public function testAnUnknownIdReadsAsAbsent(): void
    {
        $this->expectException(StagedMediaNotFoundException::class);

        (new StagedMediaStore(new ArrayAdapter()))->requireOwned(1, 'nope');
    }

    public function testTheOwnerReadsBackExactlyWhatWasStored(): void
    {
        $store = new StagedMediaStore(new ArrayAdapter());
        $media = $this->media('abc', ownerId: 1);
        $store->saveMedia($media);

        self::assertEquals($media, $store->requireOwned(1, 'abc'));
    }

    public function testAnEntryTheCacheLostReadsAsAbsent(): void
    {
        $cache = new ArrayAdapter();
        $store = new StagedMediaStore($cache);
        $store->saveMedia($this->media('abc', ownerId: 1));
        $cache->clear();

        $this->expectException(StagedMediaNotFoundException::class);

        $store->requireOwned(1, 'abc');
    }

    private function media(string $id, int $ownerId): StagedMediaModel
    {
        return new StagedMediaModel(
            $id,
            $ownerId,
            MediaType::Image,
            'image/png',
            "\x89PNG-binary\0\xff",
            4,
            3,
            false,
            'data:image/jpeg;base64,AAAA',
        );
    }
}
