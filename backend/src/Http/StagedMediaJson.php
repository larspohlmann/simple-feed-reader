<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Social\Media\Model\StagedMediaModel;

final class StagedMediaJson
{
    /** @return array{id: string, mediaType: string, mimeType: string, width: int, height: int, animated: bool, preview: string} */
    public static function from(StagedMediaModel $media): array
    {
        return [
            'id' => $media->id,
            'mediaType' => $media->type->value,
            'mimeType' => $media->mimeType,
            'width' => $media->width,
            'height' => $media->height,
            'animated' => $media->animated,
            'preview' => $media->preview,
        ];
    }
}
