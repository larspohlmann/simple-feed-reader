<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Social\Media\Model\VideoUploadModel;

final class VideoUploadJson
{
    /** @return array{id: string, chunkBytes: int, chunkCount: int} */
    public static function from(VideoUploadModel $upload): array
    {
        return [
            'id' => $upload->id,
            'chunkBytes' => VideoUploadModel::CHUNK_BYTES,
            'chunkCount' => $upload->countChunks(),
        ];
    }
}
