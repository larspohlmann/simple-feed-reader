<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * ~51k categories on ~70k articles, 32 saved searches with ~11 700 matches, the main user's 80 recommendation runs
 * and the labels on their favourites, after the dev database on 2026-12-06. Two thousand more articles carry a label,
 * so that a label list has pages to walk, and one rule labelled 500 (#3219).
 */
final readonly class CurationSeeder implements AreaSeederInterface
{
    private const int HOUR = 3_600;

    private const int DAY = 86_400;

    private const int CATEGORISED_ENTRIES = 70_000;

    /** Categories on one entry: [weight, fewest, most] */
    private const array CATEGORIES_PER_ENTRY = [
        [33_569, 1, 1], [4_214, 2, 2], [4_899, 3, 3], [5_150, 4, 4], [4_774, 5, 5], [3_616, 6, 6], [2_790, 7, 7],
        [2_364, 8, 8], [1_838, 9, 9], [1_553, 10, 10], [4_189, 11, 15], [905, 16, 20], [328, 21, 25],
        [303, 26, 30],
    ];

    /** user id => saved searches as [term, matches, mode], in their position order */
    private const array SAVED_SEARCHES = [
        1 => [
            ['alps', 63, 'word'], ['harbour', 17, 'word'], ['tram', 43, 'word'], ['nepal', 169, 'word'],
            ['canal', 69, 'word'], ['museum', 45, 'word'], ['solar eclipse', 41, 'phrase'], ['opera', 141, 'word'],
            ['climat', 711, 'substring'], ['glacier', 164, 'substring'], ['cannabis', 375, 'word'],
            ['phpstan', 24, 'word'], ['ambient', 59, 'word'],
        ],
        2 => [
            ['techno', 197, 'word'], ['altona', 150, 'word'], ['gibran', 7, 'word'], ['ferry', 56, 'word'],
            ['tram', 43, 'word'], ['canal', 69, 'word'], ['india', 2_479, 'word'], ['harbour', 17, 'word'],
            ['solar eclipse', 41, 'phrase'], ['mac mini', 148, 'word'], ['symfony', 113, 'word'],
            ['glacier', 163, 'word'], ['cannabis', 424, 'substring'], ['alps', 63, 'word'], ['opera', 141, 'word'],
            ['climat', 711, 'substring'],
        ],
        3 => [['climate', 2_343, 'substring'], ['mars', 1_198, 'substring'], ['iphone', 1_432, 'substring']],
    ];

    /** user id => saved searches that feed the digest, counted from the first */
    private const array DIGEST_SEARCHES = [1 => 3, 2 => 0, 3 => 3];

    private const int MAIN_USER_RUNS = 80;

    private const int CANCELLED_RUNS = 4;

    private const int FAILED_RUNS = 3;

    private const array LABELS = [
        'Read later', 'Reference', 'Recipes', 'Long reads', 'Work', 'Travel', 'Gifts', 'Music',
    ];

    private const int LABELLED_SAVED_ENTRIES = 13;

    private const int LABELLED_ARTICLES = 2_000;

    private const int LABEL_RULE_ID = 1_000;

    private const int RULE_LABELLED_ARTICLES = 500;

    public function seed(SeedContext $context): void
    {
        $this->seedCategories($context);
        $this->seedSavedSearches($context);
        $this->seedRecommendations($context);
        $this->seedLabels($context);
    }

    private function seedCategories(SeedContext $context): void
    {
        $categoryRows = [];
        for ($categoryId = 1; $categoryId <= CategoryPool::countCategories(); ++$categoryId) {
            $categoryRows[] = [
                $categoryId,
                \sprintf('topic %d', $categoryId),
                $categoryId % 4 === 0 ? 'https://keywords.example/namespaces/des' : '',
            ];
        }
        $context->inserter->insertRows('category', ['id', 'canonical_key', 'scheme'], $categoryRows);
        $context->inserter->insertRows(
            'entry_category',
            ['entry_id', 'category_id', 'position', 'label'],
            $this->buildEntryCategoryRows($context),
        );
    }

    /** @return iterable<list<mixed>> */
    private function buildEntryCategoryRows(SeedContext $context): iterable
    {
        $random = $context->random;
        $categories = new CategoryPool($random);
        foreach ($this->pickCategorisedEntryIds($context) as $entryId) {
            $categoryIds = [];
            for ($missing = $random->pickInRanges(self::CATEGORIES_PER_ENTRY); $missing > 0;) {
                $categoryId = $categories->pickCategoryId();
                if (!isset($categoryIds[$categoryId])) {
                    $categoryIds[$categoryId] = true;
                    --$missing;
                }
            }
            foreach (array_keys($categoryIds) as $position => $categoryId) {
                yield [$entryId, $categoryId, $position, \sprintf('Topic %d', $categoryId)];
            }
        }
    }

    /** @return list<int> the roots of whole article feeds, ~70k of them, ascending */
    private function pickCategorisedEntryIds(SeedContext $context): array
    {
        $entryIds = [];
        foreach ($context->random->shuffle(array_keys($context->rootEntryIdsByFeed)) as $feedId) {
            if (\count($entryIds) >= self::CATEGORISED_ENTRIES) {
                break;
            }
            if (!$context->feedsById[$feedId]->isOnNetwork()) {
                array_push($entryIds, ...$context->rootEntryIdsByFeed[$feedId]);
            }
        }
        sort($entryIds);

        return $entryIds;
    }

    private function seedSavedSearches(SeedContext $context): void
    {
        $random = $context->random;
        $rootIds = array_merge(...array_values($context->rootEntryIdsByFeed));
        $searchRows = [];
        $matchRows = [];
        foreach (self::SAVED_SEARCHES as $userId => $searches) {
            foreach ($searches as $position => [$term, $matches, $mode]) {
                $searchId = \count($searchRows) + 1;
                $searchRows[] = [
                    $searchId,
                    $userId,
                    $term,
                    $mode === 'word' ? 1 : 0,
                    $position,
                    $position < self::DIGEST_SEARCHES[$userId] ? 1 : 0,
                    $mode === 'phrase' ? 1 : 0,
                    $context->entryIdRange['last'],
                    str_replace(' ', '-', $term),
                ];
                foreach ($random->pickSome($rootIds, $matches) as $entryId) {
                    $matchRows[] = [$searchId, $entryId, $context->formatSecondsAgo(
                        max(0, $context->secondsAgoByEntry[$entryId] - $random->pickInt(0, self::HOUR)),
                    )];
                }
            }
        }

        $context->inserter->insertRows('saved_search', [
            'id', 'user_id', 'term', 'whole_word', 'position', 'include_in_digest', 'phrase', 'matched_up_to_entry_id',
            'slug',
        ], $searchRows);
        $context->inserter->insertRows('saved_search_entry', ['saved_search_id', 'entry_id', 'matched_at'], $matchRows);
        $context->inserter->insertRows('saved_search_network_inclusion', ['id', 'network', 'user_id'], [
            [1, 'bluesky', $context->mainUserId()],
            [2, 'lemmy', $context->mainUserId()],
            [3, 'mastodon', $context->mainUserId()],
        ]);
    }

    private function seedRecommendations(SeedContext $context): void
    {
        $random = $context->random;
        $statuses = $random->shuffle([
            ...array_fill(0, self::MAIN_USER_RUNS - self::CANCELLED_RUNS - self::FAILED_RUNS, 'completed'),
            ...array_fill(0, self::CANCELLED_RUNS, 'cancelled'),
            ...array_fill(0, self::FAILED_RUNS, 'failed'),
        ]);
        $runs = [];
        foreach ($statuses as $index => $status) {
            $runs[] = [$context->mainUserId(), $status, (int) ((102 - $index * 93 / self::MAIN_USER_RUNS) * self::DAY)];
        }
        $runs[] = [3, 'completed', 61 * self::DAY];
        $runs[] = [4, 'failed', 120 * self::DAY];

        $runRows = [];
        $itemRows = [];
        $rootIdsByUser = [];
        foreach ($runs as $run) {
            [$userId, $status, $secondsAgo] = $run;
            $runId = \count($runRows) + 1;
            $runRows[] = $this->buildRunRow($context, $runId, $run);
            if ($status !== 'completed') {
                continue;
            }
            $rootIdsByUser[$userId] ??= $context->collectSubscribedRootEntryIds($userId);
            $candidates = $context->collectEntryIdsAged(
                $rootIdsByUser[$userId],
                $secondsAgo,
                $secondsAgo + 2 * self::DAY,
            );
            foreach ($random->pickSome($candidates, $random->pickInt(20, 42)) as $position => $entryId) {
                $itemRows[] = [
                    \count($itemRows) + 1,
                    $position,
                    'Picked for the reader\'s interest in local history and long reads.',
                    $runId,
                    $entryId,
                    $random->pickInt(300, 990),
                ];
            }
        }

        $context->inserter->insertRows('recommendation_run', [
            'id', 'status', 'created_at', 'completed_at', 'error', 'candidate_batches', 'batch_winners', 'batches_done',
            'user_id', 'engine_kind', 'model', 'provider_host',
        ], $runRows);
        $context->inserter->insertRows(
            'recommendation_item',
            ['id', 'position', 'reason', 'recommendation_run_id', 'entry_id', 'score'],
            $itemRows,
        );
        $context->inserter->insertRows(
            'user_recommendation_settings',
            ['id', 'user_id', 'auto_generate_interval_hours', 'profile_interval_hours', 'profile_connection_id'],
            [[1, $context->mainUserId(), 6, 24, null], [2, 2, 12, 168, 3], [3, 3, null, null, null]],
        );
    }

    /**
     * @param array{int, string, int} $run user id, status, seconds before the seed date it started
     * @return list<mixed>
     */
    private function buildRunRow(SeedContext $context, int $runId, array $run): array
    {
        [$userId, $status, $secondsAgo] = $run;
        $isLlm = $context->random->isChance(0.4);

        return [
            $runId,
            $status,
            $context->formatSecondsAgo($secondsAgo),
            $context->formatSecondsAgo($secondsAgo - $context->random->pickInt(60, 400)),
            $status === 'failed' ? 'The provider did not answer in time.' : null,
            '[]',
            '[]',
            $status === 'completed' ? $context->random->pickInt(5, 21) : 0,
            $userId,
            $isLlm ? 'llm' : 'scoring',
            $isLlm ? 'perf-model-mini' : null,
            $isLlm ? 'llm.example' : null,
        ];
    }

    private function seedLabels(SeedContext $context): void
    {
        $labelRows = [];
        foreach (self::LABELS as $position => $name) {
            $labelRows[] = [$position + 1, $name, $context->mainUserId(), $position];
        }
        foreach ($context->otherUserIds as $userId) {
            $labelRows[] = [\count($labelRows) + 1, self::LABELS[0], $userId, 0];
        }
        $context->inserter->insertRows('label', ['id', 'name', 'user_id', 'position'], $labelRows);

        $entryRows = [];
        foreach ($this->pickLabelledEntryIds($context) as $index => $entryId) {
            $labelId = $index % \count(self::LABELS) + 1;
            $entryRows[] = [$labelId, $entryId, $context->formatSecondsAgo($index * self::HOUR)];
        }
        $context->inserter->insertRows('entry_label', ['label_id', 'entry_id', 'labeled_at'], $entryRows);
        $this->seedRuleLabels($context, \count($labelRows) + 1);
    }

    private function seedRuleLabels(SeedContext $context, int $labelId): void
    {
        $userId = $context->mainUserId();
        $context->inserter->insertRows(
            'label',
            ['id', 'name', 'user_id', 'position'],
            [[$labelId, 'By rule', $userId, \count(self::LABELS)]],
        );
        $context->inserter->insertRows('rule', [
            'id', 'action', 'label_id', 'action_target_id', 'kind', 'term', 'normalized_term', 'created_at', 'user_id',
        ], [[
            self::LABEL_RULE_ID, 'label', $labelId, $labelId, 'words', 'council', 'council',
            $context->formatSecondsAgo(self::DAY), $userId,
        ]]);

        $entryRows = [];
        $articles = $context->collectSubscribedRootEntryIds($userId);
        foreach (self::pickEvenly($articles, self::RULE_LABELLED_ARTICLES) as $entryId) {
            $labeledAt = $context->formatSecondsAgo($context->secondsAgoByEntry[$entryId]);
            $entryRows[] = [$labelId, $entryId, $labeledAt, self::LABEL_RULE_ID];
        }
        $context->inserter->insertRows('entry_label', ['label_id', 'entry_id', 'labeled_at', 'rule_id'], $entryRows);
    }

    /** @return list<int> a few saved entries, then articles taken evenly from every subscribed one */
    private function pickLabelledEntryIds(SeedContext $context): array
    {
        $userId = $context->mainUserId();
        $saved = $context->random->pickSome(
            $context->savedEntryIdsByUser[$userId] ?? [],
            self::LABELLED_SAVED_ENTRIES,
        );
        $articles = array_values(array_diff($context->collectSubscribedRootEntryIds($userId), $saved));

        return [...$saved, ...self::pickEvenly($articles, self::LABELLED_ARTICLES)];
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<int> at least $count of them, where there are as many
     */
    private static function pickEvenly(array $entryIds, int $count): array
    {
        $step = max(1, intdiv(\count($entryIds), $count));

        return array_column(array_chunk($entryIds, $step), 0);
    }
}
