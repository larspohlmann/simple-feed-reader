<?php

declare(strict_types=1);

namespace App\Service\Social\Bluesky;

use App\Entity\SocialAccount;
use App\Service\Foundation\Clock\NaiveUtcClock;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Bluesky\Model\BlueskySentPostModel;
use App\Service\Social\Bluesky\Support\BlueskyRecordUri;
use App\Service\Social\Bluesky\Support\BlueskyStrongRef;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Model\PostDeletion;
use App\Service\Social\Social\Model\SocialPostModel;

/** Writes and deletes records in an account's own repo: likes and reposts of a post, and its own posts. */
final readonly class BlueskyRecords
{
    private const string DATETIME_FORMAT = 'Y-m-d\TH:i:s.v\Z';
    private const string CREATE_RECORD = '/xrpc/com.atproto.repo.createRecord';
    private const string DELETE_RECORD = '/xrpc/com.atproto.repo.deleteRecord';
    private const string GET_RECORD = '/xrpc/com.atproto.repo.getRecord';
    private const string RECORD_NOT_FOUND = 'RecordNotFound';

    public function __construct(
        private BlueskySessions $sessions,
        private NaiveUtcClock $clock,
    ) {
    }

    /** @return string|null the AT URI Bluesky gave the new record */
    public function createAbout(SocialPostModel $post, string $collection): ?string
    {
        $answer = $this->sessions->actAs($post->account, self::CREATE_RECORD, [
            'repo' => $post->account->getIdentity(),
            'collection' => $collection,
            'record' => [
                '$type' => $collection,
                'subject' => BlueskyStrongRef::fromPost($post),
                'createdAt' => $this->now(),
            ],
        ]);

        return JsonNodeModel::fromValue($answer->json())->string('uri');
    }

    /**
     * @param array<string, mixed> $fields    the post record beyond its type and creation time
     * @param string|null          $recordKey null lets Bluesky pick one
     *
     * @throws SocialNetworkUnreachableException when Bluesky answers without the new post's AT URI
     */
    public function createPost(SocialAccount $account, array $fields, ?string $recordKey): BlueskySentPostModel
    {
        $record = ['$type' => BlueskyRecordUri::POST, ...$fields, 'createdAt' => $this->now()];
        $answer = $this->sessions->actAs($account, self::CREATE_RECORD, [
            'repo' => $account->getIdentity(),
            'collection' => BlueskyRecordUri::POST,
            ...(null === $recordKey ? [] : ['rkey' => $recordKey]),
            'record' => $record,
        ]);

        return new BlueskySentPostModel(
            $account,
            self::requireUri($answer->json(), 'Bluesky took the post but named no address for it.'),
            $record,
        );
    }

    /**
     * @return BlueskySentPostModel|null the account's own post under $recordKey, null when it has none
     *
     * @throws SocialNetworkUnreachableException
     */
    public function findPost(SocialAccount $account, string $recordKey): ?BlueskySentPostModel
    {
        $answer = $this->sessions->askAs($account, self::GET_RECORD . '?' . http_build_query([
            'repo' => $account->getIdentity(),
            'collection' => BlueskyRecordUri::POST,
            'rkey' => $recordKey,
        ]));
        if (self::RECORD_NOT_FOUND === JsonNodeModel::fromValue($answer->json())->string('error')) {
            return null;
        }

        $found = BlueskySessions::accepted($answer)->json();

        return new BlueskySentPostModel(
            $account,
            self::requireUri($found, 'Bluesky found the post but named no address.'),
            self::parseRecord($found['value'] ?? null),
        );
    }

    /**
     * Bluesky answers a missing record without a commit, or with a 404.
     *
     * @throws SocialPostRefusedException when $recordUri names no record of $collection
     */
    public function delete(SocialAccount $account, string $collection, string $recordUri): PostDeletion
    {
        $recordKey = BlueskyRecordUri::parseRecordKey(
            BlueskyRecordUri::keepIfInCollection($recordUri, $collection) ?? '',
        )
            ?? throw new SocialPostRefusedException('The address names no Bluesky record of this kind.');
        try {
            $answer = $this->sessions->actAs($account, self::DELETE_RECORD, [
                'repo' => $account->getIdentity(),
                'collection' => $collection,
                'rkey' => $recordKey,
            ]);
        } catch (SocialPostNotFoundException) {
            return PostDeletion::AlreadyGone;
        }

        $committed = JsonNodeModel::fromValue($answer->json())->has('commit');

        return $committed ? PostDeletion::Deleted : PostDeletion::AlreadyGone;
    }

    /** @param array<mixed> $answer */
    private static function requireUri(array $answer, string $withoutOne): string
    {
        return JsonNodeModel::fromValue($answer)->string('uri')
            ?? throw new SocialNetworkUnreachableException($withoutOne);
    }

    /** @return array<string, mixed> */
    private static function parseRecord(mixed $value): array
    {
        return \is_array($value) ? array_filter($value, \is_string(...), \ARRAY_FILTER_USE_KEY) : [];
    }

    private function now(): string
    {
        return $this->clock->now()->format(self::DATETIME_FORMAT);
    }
}
