<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Social\Exception\SocialCredentialsRejectedException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Exception\SocialTokenScopeMissingException;

/** Statuses by their id on the account's server, twenty per request; a batch the server will not show, or throttles, is left out. */
final readonly class MastodonStatusLookup
{
    private const int STATUSES_PER_CALL = 20;

    public function __construct(private MastodonAccountApi $mastodon)
    {
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, JsonNodeModel> status by id
     *
     * @throws SocialCredentialsRejectedException
     */
    public function findStatuses(SocialAccount $account, array $ids): array
    {
        $statuses = [];
        foreach (array_chunk($ids, self::STATUSES_PER_CALL) as $batch) {
            $statuses += $this->findBatch($account, $batch);
        }

        return $statuses;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, JsonNodeModel>
     *
     * @throws SocialCredentialsRejectedException
     */
    private function findBatch(SocialAccount $account, array $ids): array
    {
        $query = implode('&', array_map(static fn (string $id): string => 'id[]=' . rawurlencode($id), $ids));
        try {
            $answer = $this->mastodon->askAboutPost($account, '/api/v1/statuses?' . $query);
        } catch (
            SocialPostNotFoundException | SocialPostRefusedException | SocialTokenScopeMissingException
            | SocialNetworkUnreachableException
        ) {
            return [];
        }

        $statuses = [];
        foreach (JsonNodeModel::parseNodes($answer->json()) ?? [] as $status) {
            $id = $status->string('id');
            if ($id !== null) {
                $statuses[$id] = $status;
            }
        }

        return $statuses;
    }
}
