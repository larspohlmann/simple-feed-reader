<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

/**
 * ~36k subscription days over the last 71, ~11 700 link cards over ~8 800 shared links, ~8 100 share enrichments
 * (nine self-thread ones still queued) and five podcast feeds' 770 transcripts, after the dev database on 2026-12-06.
 */
final readonly class SocialAndHistorySeeder implements AreaSeederInterface
{
    private const int HOUR = 3_600;

    private const int DAY = 86_400;

    /** user id => [share of subscriptions with the whole history, share with 15-49 days]; the rest have 5-14 */
    private const array HISTORY_SHARES = [1 => [0.23, 0.05], 2 => [1.0, 0.0], 3 => [1.0, 0.0], 4 => [1.0, 0.0]];

    /** Entries arrived on a subscription's day: [weight, fewest, most] */
    private const array DAILY_ARRIVALS = [
        [18_042, 0, 0], [6_086, 1, 2], [5_894, 3, 9], [4_606, 10, 49], [1_796, 50, 300],
    ];

    private const int CARD_ENTRIES_ON_NETWORKS = 9_200;

    private const int CARD_ENTRIES_ON_SITES = 1_900;

    /** Cards on one entry: [weight, fewest, most] */
    private const array CARDS_PER_ENTRY = [[10_738, 1, 1], [227, 2, 2], [59, 3, 3], [31, 4, 4], [42, 5, 5]];

    private const int UNREFERENCED_LINKS = 615;

    private const int FLAGGED_UNREFERENCED_LINKS = 561;

    private const int ENRICHED_CARD_ENTRIES = 6_575;

    private const int ENRICHED_POSTS_WITHOUT_CARDS = 1_550;

    private const int QUEUED_SELF_THREADS = 9;

    private const int TRANSCRIBED_FEEDS = 5;

    private const int TRANSCRIPTS_PER_FEED = 154;

    private const array SENTENCES = [
        'So today we are talking about how the city plans to change the way people get around.',
        'I think the interesting part is what happened after the first year, when the numbers came in.',
        'And that is really where the story starts, with a phone call nobody expected that morning.',
        'We reached out to the company for comment, and they sent us a short statement in reply.',
        'If you have been listening for a while, you know we have covered this question before.',
        'Let me read you one of the messages we got from a listener after the last episode.',
    ];

    public function seed(SeedContext $context): void
    {
        $context->inserter->insertRows(
            'subscription_day',
            ['id', 'day', 'arrived', 'read_count', 'subscription_id'],
            $this->buildSubscriptionDayRows($context),
        );
        $cardEntryIds = $this->seedLinkCards($context);
        $this->seedShareEnrichments($context, $cardEntryIds);
        $context->inserter->insertRows('entry_transcript', [
            'id', 'url', 'format', 'language', 'status', 'attempts', 'next_attempt_at', 'paragraphs', 'search_text',
            'entry_id',
        ], $this->buildTranscriptRows($context), 20);
    }

    /** @return iterable<list<mixed>> */
    private function buildSubscriptionDayRows(SeedContext $context): iterable
    {
        $random = $context->random;
        $dayId = 0;
        foreach ($context->subscriptionIdsByUser as $userId => $subscriptionIds) {
            [$wholeShare, $middleShare] = self::HISTORY_SHARES[$userId];
            foreach ($subscriptionIds as $subscriptionId) {
                $draw = $random->pickInt(0, 999) / 1_000;
                $days = match (true) {
                    $draw < $wholeShare => $random->pickInt(66, 71),
                    $draw < $wholeShare + $middleShare => $random->pickInt(15, 49),
                    default => $random->pickInt(5, 14),
                };
                for ($daysAgo = 1; $daysAgo <= $days; ++$daysAgo) {
                    $arrived = $random->pickInRanges(self::DAILY_ARRIVALS);
                    yield [
                        ++$dayId,
                        gmdate('Y-m-d', $context->seededOn->getTimestamp() - $daysAgo * self::DAY),
                        $arrived,
                        $arrived > 0 && $random->isChance(0.03) ? $random->pickInt(1, $arrived) : 0,
                        $subscriptionId,
                    ];
                }
            }
        }
    }

    /** @return list<int> the entries carrying a card */
    private function seedLinkCards(SeedContext $context): array
    {
        $random = $context->random;
        $postIds = [];
        $articleIds = [];
        foreach ($context->feedIdByEntry as $entryId => $feedId) {
            if ($context->feedsById[$feedId]->isOnNetwork()) {
                $postIds[] = $entryId;
            }
        }
        foreach ($context->rootEntryIdsByFeed as $feedId => $rootIds) {
            if (!$context->feedsById[$feedId]->isOnNetwork()) {
                array_push($articleIds, ...$rootIds);
            }
        }
        $cardEntryIds = [
            ...$random->pickSome($postIds, self::CARD_ENTRIES_ON_NETWORKS),
            ...$random->pickSome($articleIds, self::CARD_ENTRIES_ON_SITES),
        ];
        sort($cardEntryIds);

        $links = new SharedLinkPool($context);
        $cardRows = [];
        $firstLinkByEntry = [];
        foreach ($cardEntryIds as $entryId) {
            $secondsAgo = $context->secondsAgoByEntry[$entryId];
            $cards = $random->pickInRanges(self::CARDS_PER_ENTRY);
            for ($position = 0; $position < $cards; ++$position) {
                $linkId = $links->pickForCard($secondsAgo);
                $firstLinkByEntry[$entryId] ??= $linkId;
                $cardRows[] = [\count($cardRows) + 1, $position, $entryId, $linkId];
            }
        }
        for ($index = 0; $index < self::UNREFERENCED_LINKS; ++$index) {
            $links->addUnreferenced(
                $random->pickInt(30 * self::DAY, 90 * self::DAY),
                $index < self::FLAGGED_UNREFERENCED_LINKS ? $random->pickInt(0, 30 * self::DAY) : null,
            );
        }

        $context->inserter->insertRows('shared_link', [
            'id', 'url', 'url_hash', 'title', 'description', 'image_url', 'site_name', 'language', 'language_source',
            'created_at', 'unreferenced_since',
        ], $links->rows, 500);
        $context->inserter->insertRows('link_card', ['id', 'position', 'entry_id', 'shared_link_id'], $cardRows);
        $context->publishLinkCards($firstLinkByEntry, $links->siteBySharedLink);

        return $cardEntryIds;
    }

    /** @param list<int> $cardEntryIds */
    private function seedShareEnrichments(SeedContext $context, array $cardEntryIds): void
    {
        $random = $context->random;
        $hasCard = array_fill_keys($cardEntryIds, true);
        $postsWithoutCards = array_values(array_filter(
            array_keys($context->feedIdByEntry),
            static fn (int $entryId): bool => !isset($hasCard[$entryId])
                && $context->requireEntryFeed($entryId)->isOnNetwork(),
        ));
        $enrichedPosts = $random->pickSome($postsWithoutCards, self::ENRICHED_POSTS_WITHOUT_CARDS);
        $enrichedIds = [...$random->pickSome($cardEntryIds, self::ENRICHED_CARD_ENTRIES), ...$enrichedPosts];
        sort($enrichedIds);

        $rows = [];
        foreach ($enrichedIds as $entryId) {
            $queuedSecondsAgo = max(0, $context->secondsAgoByEntry[$entryId] - $random->pickInt(60, 5 * self::HOUR));
            $rows[] = [
                \count($rows) + 1,
                'link_cards',
                $context->formatSecondsAgo($queuedSecondsAgo),
                null,
                $context->formatSecondsAgo(max(0, $queuedSecondsAgo - $random->pickInt(60, 1_800))),
                $entryId,
            ];
        }
        $enriched = array_fill_keys($enrichedIds, true);
        $freshTimelinePosts = array_values(array_filter(
            $context->collectEntryIdsAged($postsWithoutCards, 0, self::DAY),
            static fn (int $entryId): bool => !isset($enriched[$entryId])
                && $context->requireEntryFeed($entryId)->isTimeline(),
        ));
        foreach ($random->pickSome($freshTimelinePosts, self::QUEUED_SELF_THREADS) as $entryId) {
            $rows[] = [\count($rows) + 1, 'self_thread', $context->formatSecondsAgo(0), null, null, $entryId];
        }

        $context->inserter->insertRows(
            'share_enrichment',
            ['id', 'kind', 'queued_at', 'claimed_at', 'done_at', 'entry_id'],
            $rows,
        );
    }

    /** @return iterable<list<mixed>> */
    private function buildTranscriptRows(SeedContext $context): iterable
    {
        $random = $context->random;
        $podcastFeedIds = array_keys(array_filter(
            $context->rootEntryIdsByFeed,
            static fn (array $rootIds, int $feedId): bool => !$context->feedsById[$feedId]->isOnNetwork()
                && \count($rootIds) >= self::TRANSCRIPTS_PER_FEED,
            ARRAY_FILTER_USE_BOTH,
        ));
        $transcriptId = 0;
        foreach ($random->pickSome($podcastFeedIds, self::TRANSCRIBED_FEEDS) as $feedId) {
            foreach (\array_slice($context->rootEntryIdsByFeed[$feedId], -self::TRANSCRIPTS_PER_FEED) as $entryId) {
                $isFilled = $random->isChance(0.34);
                $paragraphs = $isFilled ? $this->buildParagraphs($random) : null;
                yield [
                    ++$transcriptId,
                    \sprintf('https://podcasts.example/%d/%d/transcript.vtt', $feedId, $entryId),
                    'vtt',
                    null,
                    $isFilled ? 'filled' : 'failed',
                    0,
                    $context->formatSecondsAgo($isFilled
                        ? $random->pickInt(5 * self::DAY, 38 * self::DAY)
                        : $random->pickInt(4 * self::DAY, 11 * self::DAY)),
                    $paragraphs === null ? null : json_encode($paragraphs, JSON_THROW_ON_ERROR),
                    $paragraphs === null ? null : implode(' ', array_column($paragraphs, 'text')),
                    $entryId,
                ];
            }
        }
    }

    /** @return list<array{startSeconds: int, speaker: null, text: string}> */
    private function buildParagraphs(SeedRandom $random): array
    {
        $paragraphs = [];
        $startSeconds = 0;
        for ($index = $random->pickInt(60, 250); $index > 0; --$index) {
            $paragraphs[] = [
                'startSeconds' => $startSeconds,
                'speaker' => null,
                'text' => implode(' ', [
                    $random->pickFrom(self::SENTENCES),
                    $random->pickFrom(self::SENTENCES),
                    $random->pickFrom(self::SENTENCES),
                    $random->pickFrom(self::SENTENCES),
                ]),
            ];
            $startSeconds += $random->pickInt(10, 40);
        }

        return $paragraphs;
    }
}
