<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/** The main user's three-level tag tree over ~1 100 subscription tags, ten muted terms and ~550 muted entries. */
final readonly class TagsAndMutesSeeder implements AreaSeederInterface
{
    /** tag name => parent name; parents come first */
    private const array TAG_TREE = [
        'News' => null, 'Tech' => null, 'Culture' => null, 'Sport' => null, 'Social' => null,
        'World' => 'News', 'Local' => 'News', 'Programming' => 'Tech', 'Hardware' => 'Tech', 'Music' => 'Culture',
        'Film' => 'Culture', 'Football' => 'Sport', 'Cycling' => 'Sport', 'Bluesky' => 'Social',
        'Mastodon' => 'Social',
        'Europe' => 'World', 'Asia' => 'World', 'PHP' => 'Programming', 'Databases' => 'Programming',
        'Keyboards' => 'Hardware', 'Jazz' => 'Music', 'Bundesliga' => 'Football', 'Tour de France' => 'Cycling',
    ];

    /** [kind, term] */
    private const array MUTED_TERMS = [
        ['words', 'crypto'], ['words', 'Super Bowl'], ['words', 'giveaway'], ['words', 'horoscope'],
        ['title', 'sponsored'], ['title', 'live blog'], ['title', 'deal of the day'],
        ['account', '@spam.example'], ['account', '@bot@mastodon.example'], ['category', 'Celebrity'],
    ];

    private const int MUTED_ENTRIES = 550;

    private const int DAY = 86_400;

    public function seed(SeedContext $context): void
    {
        $tagIds = $this->seedTags($context);
        $this->seedSubscriptionTags($context, $tagIds);
        $this->seedMutes($context);
    }

    /** @return list<int> */
    private function seedTags(SeedContext $context): array
    {
        $idsByName = [];
        $positionsByParent = [];
        $rows = [];
        foreach (self::TAG_TREE as $name => $parent) {
            $idsByName[$name] = \count($idsByName) + 1;
            $positionsByParent[$parent ?? ''] = ($positionsByParent[$parent ?? ''] ?? -1) + 1;
            $rows[] = [
                $idsByName[$name],
                $name,
                $context->random->isChance(0.5) ? $context->random->pickFrom(['#e4572e', '#17bebb', '#76b041']) : null,
                $context->random->isChance(0.3) ? $context->random->pickFrom(['star', 'globe', 'music']) : null,
                $context->mainUserId(),
                $positionsByParent[$parent ?? ''],
                $parent === null
                    ? null
                    : $idsByName[$parent] ?? throw new \LogicException('A parent tag must come before its children.'),
            ];
        }
        $context->inserter->insertRows(
            'tag',
            ['id', 'name', 'color', 'icon', 'user_id', 'position', 'parent_id'],
            $rows,
        );

        return array_values($idsByName);
    }

    /** @param list<int> $tagIds */
    private function seedSubscriptionTags(SeedContext $context, array $tagIds): void
    {
        $random = $context->random;
        $rows = [];
        foreach ($context->subscriptionIdsByUser[$context->mainUserId()] as $subscriptionId) {
            $tagCount = match (true) {
                $random->isChance(0.05) => 0,
                $random->isChance(0.26) => 2,
                default => 1,
            };
            foreach ($random->pickSome($tagIds, $tagCount) as $position => $tagId) {
                $rows[] = [$subscriptionId, $tagId, $position];
            }
        }
        $context->inserter->insertRows('subscription_tag', ['subscription_id', 'tag_id', 'position'], $rows);
    }

    private function seedMutes(SeedContext $context): void
    {
        $random = $context->random;
        $lastEntryId = $context->entryIdRange['last'];
        $termRows = [];
        foreach (self::MUTED_TERMS as $index => [$kind, $term]) {
            $termRows[] = [
                $index + 1,
                $kind,
                $term,
                mb_strtolower($term),
                $context->formatSecondsAgo($random->pickInt(10 * self::DAY, 200 * self::DAY)),
                $lastEntryId,
                $lastEntryId,
                $context->mainUserId(),
            ];
        }
        $context->inserter->insertRows('muted_term', [
            'id', 'kind', 'term', 'normalized_term', 'created_at', 'matched_up_to_entry_id',
            'backfill_ceiling_entry_id', 'user_id',
        ], $termRows);

        $entryRows = [];
        $mutableEntryIds = $context->collectSubscribedRootEntryIds($context->mainUserId());
        foreach ($random->pickSome($mutableEntryIds, self::MUTED_ENTRIES) as $entryId) {
            $entryRows[] = [
                $context->formatSecondsAgo($random->pickInt(0, 60 * self::DAY)),
                $context->mainUserId(),
                $entryId,
                $random->pickInt(1, \count($termRows)),
            ];
        }
        $context->inserter->insertRows('muted_entry', ['muted_at', 'user_id', 'entry_id', 'muted_term_id'], $entryRows);
    }
}
