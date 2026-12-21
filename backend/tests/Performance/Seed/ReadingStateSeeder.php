<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/** The main user's ~4 000 entry states (mostly read, some viewed, a few favourites and kept) and a second reader's. */
final readonly class ReadingStateSeeder implements AreaSeederInterface
{
    private const int MAIN_USER_STATES = 4_000;

    private const int SECOND_USER_STATES = 350;

    private const int DAY = 86_400;

    private const int MINUTE = 60;

    public function seed(SeedContext $context): void
    {
        $mainUserRows = $this->buildStateRows($context, $context->mainUserId(), self::MAIN_USER_STATES);
        $context->inserter->insertRows('entry_state', [
            'user_id', 'entry_id', 'is_hidden', 'hidden_at', 'favorited_at', 'kept_at', 'is_viewed', 'viewed_at',
            'liked_at',
        ], [
            ...$mainUserRows,
            ...$this->buildStateRows($context, $context->otherUserIds[0], self::SECOND_USER_STATES),
        ]);
        $context->publishSavedEntries($context->mainUserId(), array_values(array_map(
            static fn (array $row): int => $row[1],
            array_filter($mainUserRows, static fn (array $row): bool => $row[4] !== null || $row[5] !== null),
        )));
    }

    /** @return list<array{int, int, int, string|null, string|null, string|null, int, string|null, string|null}> */
    private function buildStateRows(SeedContext $context, int $userId, int $count): array
    {
        $random = $context->random;
        $rows = [];
        foreach ($random->pickSome($context->collectSubscribedRootEntryIds($userId), $count) as $entryId) {
            $isFavorite = $random->isChance(0.02);
            $isKept = $random->isChance(0.015);
            $isViewed = $random->isChance(0.2);
            $isHidden = $random->isChance(0.8) || !($isFavorite || $isKept || $isViewed);
            $rows[] = [
                $userId,
                $entryId,
                $isHidden ? 1 : 0,
                $isHidden ? $context->formatSecondsAgo($random->pickInt(0, 30 * self::DAY)) : null,
                $isFavorite ? $context->formatSecondsAgo(self::DAY + $entryId * self::MINUTE) : null,
                $isKept ? $context->formatSecondsAgo(self::DAY + $entryId * self::MINUTE + self::MINUTE / 2) : null,
                $isViewed ? 1 : 0,
                $isViewed ? $context->formatSecondsAgo($random->pickInt(0, 30 * self::DAY)) : null,
                $random->isChance(0.005) ? $context->formatSecondsAgo($random->pickInt(0, 7 * self::DAY)) : null,
            ];
        }

        return $rows;
    }
}
