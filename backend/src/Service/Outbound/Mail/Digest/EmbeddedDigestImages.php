<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest;

use App\Service\Outbound\Mail\Digest\Model\DigestImageModel;
use App\Service\Outbound\Mail\Digest\Model\DigestImageSetModel;
use App\Service\Outbound\Mail\Digest\Model\EmbeddedImageModel;

final readonly class EmbeddedDigestImages
{
    /** @param array<string, DigestImageModel> $images by source URL */
    public function attachImages(array $images): DigestImageSetModel
    {
        $parts = [];
        $sourceByUrl = [];

        foreach ($images as $url => $image) {
            $cid = 'img' . substr(hash('xxh128', $url), 0, 16);
            $parts[] = new EmbeddedImageModel($cid, $image->bytes, $image->contentType);
            $sourceByUrl[$url] = 'cid:' . $cid;
        }

        return new DigestImageSetModel($parts, $sourceByUrl);
    }
}
