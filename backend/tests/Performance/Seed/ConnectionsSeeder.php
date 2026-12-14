<?php

declare(strict_types=1);

namespace App\Tests\Performance\Seed;

use App\Service\Outbound\Fetch\Exception\FeedUnreachableException;

/**
 * Two readers with a ready AI connection (one with a second, scoring-only one), one whose connection has no model
 * chosen, a connected account for three readers and one needing a reconnect, and five Bluesky profile feeds the
 * main reader's account was refused on: the rows the planned tasks' activity checks read.
 */
final readonly class ConnectionsSeeder implements AreaSeederInterface
{
    private const int REFUSED_PROFILE_FEEDS = 5;

    /** Per connection: [id, user id, model, scoring protocol] */
    private const array CONNECTIONS = [
        [1, 1, 'perf-model-mini', null],
        [2, 1, 'perf-scorer', 'ranking'],
        [3, 2, 'perf-model-mini', null],
        [4, 3, null, null],
    ];

    /** Per account: [id, user id, network, status] */
    private const array ACCOUNTS = [
        [1, 1, 'bluesky', 'connected'],
        [2, 2, 'mastodon', 'connected'],
        [3, 3, 'bluesky', 'needs_reconnect'],
        [4, 4, 'lemmy', 'connected'],
    ];

    /** user id => the connection the account has switched on */
    private const array ACTIVE_CONNECTION_BY_USER = [1 => 1, 2 => 3, 3 => 4];

    public function seed(SeedContext $context): void
    {
        $context->inserter->insertRows(
            'user_ai_settings',
            [
                'id', 'name', 'base_url', 'api_key_ciphertext', 'api_key_nonce', 'api_key_salt', 'api_key_hint',
                'model', 'scoring_protocol', 'user_id',
            ],
            array_map(static fn (array $connection): array => [
                $connection[0],
                \sprintf('Perf connection %d', $connection[0]),
                'https://llm.example/v1',
                'perf-ciphertext',
                'perf-nonce',
                'perf-salt',
                'perf',
                $connection[2],
                $connection[3],
                $connection[1],
            ], self::CONNECTIONS),
        );
        foreach (self::ACTIVE_CONNECTION_BY_USER as $userId => $connectionId) {
            $context->inserter->execute(
                'UPDATE app_user SET active_ai_config_id = ? WHERE id = ?',
                [$connectionId, $userId],
            );
        }
        $context->inserter->execute(
            'UPDATE user_story_settings SET writing_connection_id = ? WHERE user_id = ?',
            [1, 1],
        );
        $this->seedSocialAccounts($context);
        $this->refuseProfileFeeds($context);
    }

    private function seedSocialAccounts(SeedContext $context): void
    {
        $connectedAt = $context->formatSecondsAgo(90 * 86_400);
        $context->inserter->insertRows(
            'social_account',
            [
                'id', 'network', 'identity', 'handle', 'service_url', 'credential_ciphertext', 'credential_nonce',
                'credential_salt', 'credential_hint', 'status', 'connected_at', 'user_id',
            ],
            array_map(static fn (array $account): array => [
                $account[0],
                $account[2],
                \sprintf('perf-identity-%d', $account[0]),
                \sprintf('perf%d.example', $account[0]),
                \sprintf('https://%s.example', $account[2]),
                'perf-ciphertext',
                'perf-nonce',
                'perf-salt',
                'perf',
                $account[3],
                $connectedAt,
                $account[1],
            ], self::ACCOUNTS),
        );
    }

    private function refuseProfileFeeds(SeedContext $context): void
    {
        $refused = [];
        foreach ($context->subscribedFeedIdsByUser[1] ?? [] as $feedId) {
            $feed = $context->feedsById[$feedId];
            if ($feed->network === 'bluesky' && !$feed->isTimeline()) {
                $refused[] = $feedId;
            }
            if (\count($refused) === self::REFUSED_PROFILE_FEEDS) {
                break;
            }
        }
        foreach ($refused as $feedId) {
            $context->inserter->execute(
                'UPDATE feed SET last_error_message = ? WHERE id = ?',
                [FeedUnreachableException::STATUS_MARKER . '403', $feedId],
            );
        }
    }
}
