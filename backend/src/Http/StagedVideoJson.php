<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Social\Media\Model\MediaType;
use App\Service\Social\Media\Model\StagedVideoModel;

final class StagedVideoJson
{
    /**
     * The staged-image shape, with what only a video has.
     *
     * @return array{
     *     id: string, mediaType: string, mimeType: string, width: ?int, height: ?int,
     *     durationMs: ?int, sizeBytes: int, animated: false, preview: null
     * }
     */
    public static function from(StagedVideoModel $video): array
    {
        return [
            'id' => $video->id,
            'mediaType' => MediaType::Video->value,
            'mimeType' => $video->mimeType,
            'width' => $video->facts->width,
            'height' => $video->facts->height,
            'durationMs' => $video->facts->durationMs,
            'sizeBytes' => $video->facts->sizeBytes,
            'animated' => false,
            'preview' => null,
        ];
    }
}
