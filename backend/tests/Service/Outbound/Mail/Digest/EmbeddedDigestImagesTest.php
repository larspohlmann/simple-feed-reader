<?php

declare(strict_types=1);

namespace App\Tests\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\EmbeddedDigestImages;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use App\Service\Outbound\Mail\Digest\Model\EmbeddedImageModel;
use PHPUnit\Framework\TestCase;

final class EmbeddedDigestImagesTest extends TestCase
{
    public function testEveryImageIsAPartNamedByItsSourceUrl(): void
    {
        $set = (new EmbeddedDigestImages())->attachImages([
            'https://site/favicon.ico' => new DigestImageModel('PNG', 'image/png'),
            'https://cdn/1.jpg' => new DigestImageModel('JPG', 'image/jpeg'),
        ]);

        $faviconCid = 'img' . substr(hash('xxh128', 'https://site/favicon.ico'), 0, 16);
        $thumbnailCid = 'img' . substr(hash('xxh128', 'https://cdn/1.jpg'), 0, 16);
        self::assertEquals(
            [
                new EmbeddedImageModel($faviconCid, 'PNG', 'image/png'),
                new EmbeddedImageModel($thumbnailCid, 'JPG', 'image/jpeg'),
            ],
            $set->images,
        );
        self::assertSame('cid:' . $faviconCid, $set->findSource('https://site/favicon.ico'));
        self::assertSame('cid:' . $thumbnailCid, $set->findSource('https://cdn/1.jpg'));
    }
}
