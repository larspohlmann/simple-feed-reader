<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\Exception\DigestImageNotFoundException;
use App\Service\Outbound\Mail\Digest\Exception\DigestImageNotStoredException;
use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/** Holds the pictures that mails link to; the name comes from the bytes, so the same picture is stored once. */
final readonly class DigestImageStore
{
    private const int NAME_HASH_BYTES = 16;

    public function __construct(
        #[Target('digest.image.cache')]
        private CacheItemPoolInterface $digestImages,
    ) {
    }

    /** @throws DigestImageNotStoredException */
    public function saveImage(DigestImageModel $image): string
    {
        $name = $this->buildName($image->bytes);
        $item = $this->digestImages->getItem($this->keyFor($name));
        if (!$this->digestImages->save($item->set($image->toCacheEntry()))) {
            throw new DigestImageNotStoredException('The digest image ' . $name . ' could not be stored.');
        }

        return $name;
    }

    /** @throws DigestImageNotFoundException */
    public function requireImage(string $name): DigestImageModel
    {
        $stored = $this->digestImages->getItem($this->keyFor($name))->get();

        return DigestImageModel::fromCacheEntryOrNull($stored)
            ?? throw new DigestImageNotFoundException('No digest image ' . $name . '.');
    }

    private function buildName(string $bytes): string
    {
        $hash = substr(hash('sha256', $bytes, true), 0, self::NAME_HASH_BYTES);

        return Base64UrlSafe::encodeUnpadded($hash);
    }

    private function keyFor(string $name): string
    {
        return 'image.' . $name;
    }
}
