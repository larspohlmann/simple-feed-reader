<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\Curation\Trending\Model\StoryFaceModel;

final readonly class StoryCardJson
{
    /**
     * @return array{
     *     id: int,
     *     title: string,
     *     synopsis: string|null,
     *     outletCount: int,
     *     shareCount: int,
     *     rising: bool,
     *     newSourceCount: int,
     *     newSourcesSince: string,
     *     memberCount: int,
     *     followed: bool,
     *     createdAt: string,
     *     lastAddedAt: string,
     * }
     */
    public function from(StoryFaceModel $face): array
    {
        return [
            'id' => $face->storyId,
            'title' => $face->heading->title,
            'synopsis' => $face->heading->synopsis,
            'outletCount' => $face->sources->outletCount,
            'shareCount' => $face->sources->shareCount,
            'rising' => $face->sources->newSources->isRising(),
            'newSourceCount' => $face->sources->newSources->count,
            'newSourcesSince' => $face->sources->newSources->since->format(\DateTimeInterface::ATOM),
            'memberCount' => $face->memberCount,
            'followed' => $face->followed,
            'createdAt' => $face->lifespan->createdAt->format(\DateTimeInterface::ATOM),
            'lastAddedAt' => $face->lifespan->lastAddedAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
