<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * ~7 000 trending stories with ~19k members and ~17k placements (a few with an AI title, the rest due for one), and
 * Your stream's words, matches and state for every user, enabled for the main one: dev on 2026-12-06.
 */
final readonly class TrendingAndStreamSeeder implements AreaSeederInterface
{
    private const int MINUTE = 60;

    private const int DAY = 86_400;

    /** user id => [stories, seconds before the seed date of their last snapshot] */
    private const array TRENDING_USERS = [1 => [5_935, 0], 2 => [871, 12 * self::DAY], 3 => [174, 0]];

    /** user id => [interest words, matched entries] */
    private const array STREAM_USERS = [1 => [156, 211], 2 => [133, 250], 3 => [38, 64], 4 => [2, 115]];

    private const int STREAM_DAYS = 8;

    private const array VOCABULARY = [
        'harbour', 'festival', 'glacier', 'tram', 'canal', 'opera', 'museum', 'heat pump', 'ferry', 'bakery',
        'synth', 'library', 'orchard', 'lighthouse', 'telescope', 'marathon', 'vinyl', 'volcano', 'monsoon',
        'archive', 'compost', 'kayak', 'chess', 'origami', 'pottery', 'saffron', 'tidal', 'aurora', 'bonsai',
        'carousel', 'dune', 'falcon', 'granite', 'hammock', 'iceberg', 'jasmine', 'lagoon', 'mosaic', 'nebula',
        'oasis',
    ];

    public function seed(SeedContext $context): void
    {
        $this->seedTrending($context);
        $this->seedYourStream($context);
    }

    private function seedTrending(SeedContext $context): void
    {
        $stories = new TrendingStories($context);
        foreach (self::TRENDING_USERS as $userId => [$storyCount, $snapshotSecondsAgo]) {
            $stories->addUser($userId, $storyCount, $snapshotSecondsAgo);
        }

        $context->inserter->insertRows('trending_story', [
            'id', 'first_seen', 'last_seen', 'first_joined_at', 'last_joined_at', 'user_id', 'fallback_title',
            'fallback_entry_id', 'llm_title', 'llm_title_member_count', 'llm_title_attempted_at', 'llm_synopsis',
        ], $stories->storyRows);
        $context->inserter->insertRows('trending_story_entry', [
            'feed_id', 'story_id', 'entry_id', 'article_site', 'shared_link_id', 'joined_at',
        ], $stories->memberRows);
        $context->inserter->insertRows(
            'trending_story_placement',
            ['time_window', 'entry_id', 'story_id', 'user_id'],
            $stories->placementRows,
        );
        $context->inserter->insertRows('trending_snapshot', [
            'time_window', 'built_at', 'entry_count', 'story_count', 'duration_ms', 'peak_memory_bytes',
            'active_feed_count', 'user_id',
        ], $stories->snapshotRows);
        $context->inserter->insertRows('user_story_settings', ['titles_enabled', 'writing_connection_id', 'user_id'], [
            [1, ConnectionsSeeder::MAIN_USER_WRITING_CONNECTION_ID, $context->mainUserId()],
            [1, null, 3],
        ]);
    }

    private function seedYourStream(SeedContext $context): void
    {
        $wordRows = [];
        $entryRows = [];
        $stateRows = [];
        foreach (self::STREAM_USERS as $userId => [$wordCount, $entryCount]) {
            $stems = [];
            for ($index = 0; $index < $wordCount; ++$index) {
                $stems[] = $this->buildStem($index);
                $wordRows[] = $this->buildWordRow($context, \count($wordRows) + 1, $stems[$index], $userId);
            }
            array_push($entryRows, ...$this->buildStreamEntryRows($context, $userId, $stems, $entryCount));
            $stateRows[] = [
                $context->entryIdRange['last'],
                sha1(implode(',', $stems)),
                $context->formatSecondsAgo(10 * self::MINUTE),
                $context->formatSecondsAgo(3 * 3_600),
                $userId,
            ];
        }

        $context->inserter->insertRows(
            'your_stream_settings',
            ['enabled', 'match_precision', 'user_id'],
            [[1, 'narrow', $context->mainUserId()]],
        );
        $context->inserter->insertRows(
            'your_stream_word',
            ['id', 'language', 'stem', 'word', 'weight', 'rarity', 'user_id'],
            $wordRows,
        );
        $context->inserter->insertRows(
            'your_stream_entry',
            ['matched_at', 'score', 'matched_stems', 'user_id', 'entry_id'],
            $entryRows,
        );
        $context->inserter->insertRows('your_stream_state', [
            'matched_up_to_entry_id', 'interest_fingerprint', 'words_checked_at', 'words_built_at', 'user_id',
        ], $stateRows);
    }

    private function buildStem(int $index): string
    {
        $word = self::VOCABULARY[$index % \count(self::VOCABULARY)];
        $round = intdiv($index, \count(self::VOCABULARY));

        return $round === 0 ? $word : $word . $round;
    }

    /** @return list<mixed> */
    private function buildWordRow(SeedContext $context, int $wordId, string $stem, int $userId): array
    {
        $random = $context->random;

        return [
            $wordId,
            $random->isChance(0.08) ? null : $random->pickFrom(['de', 'en']),
            $stem,
            ucfirst($stem),
            $random->pickInt(1, 10) / 10,
            $random->pickInt(2_900, 7_800) / 1_000,
            $userId,
        ];
    }

    /**
     * @param list<string> $stems
     * @return list<list<mixed>>
     */
    private function buildStreamEntryRows(SeedContext $context, int $userId, array $stems, int $count): array
    {
        $random = $context->random;
        $articleRoots = array_values(array_filter(
            $context->collectSubscribedRootEntryIds($userId),
            static fn (int $entryId): bool => !$context->requireEntryFeed($entryId)->isOnNetwork(),
        ));
        $rows = [];
        $recentRoots = $context->collectEntryIdsAged($articleRoots, 0, self::STREAM_DAYS * self::DAY);
        foreach ($random->pickSome($recentRoots, $count) as $entryId) {
            $rows[] = [
                $context->formatSecondsAgo(
                    max(0, $context->secondsAgoByEntry[$entryId] - $random->pickInt(0, 30 * self::MINUTE)),
                ),
                $random->pickInt(1_500, 13_500) / 1_000,
                implode(',', $random->pickSome($stems, $random->pickInt(1, 2))),
                $userId,
                $entryId,
            ];
        }

        return $rows;
    }
}
