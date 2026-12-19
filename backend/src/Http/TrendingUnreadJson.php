<?php

declare(strict_types=1);

namespace App\Http;

final class TrendingUnreadJson
{
    /**
     * @param array<int, list<int>> $unreadByStory
     *
     * @return array{stories: list<array{id: int, unreadEntryIds: list<int>}>}
     */
    public static function from(array $unreadByStory): array
    {
        $stories = [];
        foreach ($unreadByStory as $storyId => $unreadEntryIds) {
            $stories[] = ['id' => $storyId, 'unreadEntryIds' => $unreadEntryIds];
        }

        return ['stories' => $stories];
    }
}
