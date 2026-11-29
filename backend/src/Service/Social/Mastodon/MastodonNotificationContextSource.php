<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon;

use App\Entity\NotificationContext;
use App\Entity\NotificationSubject;
use App\Entity\SocialAccount;
use App\Enum\SocialNetwork;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Mastodon\MastodonAccountApi;
use App\Service\Social\Mastodon\Support\MastodonStatusKey;
use App\Service\Social\Notification\Model\FetchedNotificationModel;
use App\Service\Social\Notification\NotificationContextSource\NotificationContextSourceInterface;
use App\Service\Social\Notification\Support\Excerpt;
use App\Service\Social\Social\Exception\SocialNetworkThrottledException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;
use App\Service\Social\Social\Exception\SocialPostNotFoundException;
use App\Service\Social\Social\Exception\SocialPostRefusedException;
use App\Service\Social\Social\Exception\SocialTokenScopeMissingException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: SocialNetwork::Mastodon->value)]
final readonly class MastodonNotificationContextSource implements NotificationContextSourceInterface
{
    private const int STATUSES_PER_CALL = 20;

    public function __construct(private MastodonAccountApi $mastodon)
    {
    }

    public function findSubjects(SocialAccount $account, array $fresh): array
    {
        $statuses = [];
        foreach (array_chunk(self::answeredIds($fresh), self::STATUSES_PER_CALL) as $ids) {
            $statuses += $this->findStatuses($account, $ids);
        }
        $rootHashes = $this->findRootHashes($account, self::unresolvedThreadMemberIds($fresh, $statuses));

        $subjects = [];
        foreach ($fresh as $row) {
            $subject = self::addRootKey(self::findAnsweredSubject($row, $statuses), $row, $rootHashes);
            if ($subject !== null) {
                $subjects[$row->remoteId] = $subject;
            }
        }

        return $subjects;
    }

    /** @param array<string, string> $rootHashes root key hash by thread member id */
    private static function addRootKey(
        ?NotificationSubject $answered,
        FetchedNotificationModel $row,
        array $rootHashes,
    ): ?NotificationSubject {
        $threadMemberId = $row->references->threadMemberId;
        $rootHash = $threadMemberId === null ? null : $rootHashes[$threadMemberId] ?? null;
        if ($rootHash === null) {
            return $answered;
        }
        $subject = $answered ?? $row->subject;

        return $subject->withKeys($subject->keys->withRoot($rootHash));
    }

    /**
     * @param list<string> $threadMemberIds
     * @return array<string, string> root key hash by thread member id
     */
    private function findRootHashes(SocialAccount $account, array $threadMemberIds): array
    {
        $hashes = [];
        foreach ($threadMemberIds as $id) {
            try {
                $answer = $this->mastodon->askAboutPost($account, '/api/v1/statuses/' . rawurlencode($id) . '/context');
            } catch (SocialPostNotFoundException | SocialPostRefusedException) {
                continue;
            } catch (
                SocialNetworkThrottledException | SocialNetworkUnreachableException | SocialTokenScopeMissingException
            ) {
                break;
            }

            $hash = MastodonStatusKey::parseStatusKey(JsonNodeModel::fromValue($answer->json())->first('ancestors'))
                ?->keyHash();
            if ($hash !== null) {
                $hashes[$id] = $hash;
            }
        }

        return $hashes;
    }

    /**
     * @param list<FetchedNotificationModel> $rows
     * @param array<string, JsonNodeModel> $statuses
     * @return list<string>
     */
    private static function unresolvedThreadMemberIds(array $rows, array $statuses): array
    {
        return self::distinctIds(array_map(
            static fn (FetchedNotificationModel $row): ?string => self::isAnsweringATopLevelPost($row, $statuses)
                ? null
                : $row->references->threadMemberId,
            $rows,
        ));
    }

    /** @param array<string, JsonNodeModel> $statuses */
    private static function isAnsweringATopLevelPost(FetchedNotificationModel $row, array $statuses): bool
    {
        $answeredId = $row->references->answeredId;

        return $answeredId !== null && isset($statuses[$answeredId]) && !self::isReply($statuses[$answeredId]);
    }

    private static function isReply(JsonNodeModel $status): bool
    {
        return $status->string('in_reply_to_id') !== null;
    }

    /**
     * @param list<FetchedNotificationModel> $rows
     * @return list<string>
     */
    private static function answeredIds(array $rows): array
    {
        return self::distinctIds(array_map(
            static fn (FetchedNotificationModel $row): ?string => $row->references->answeredId,
            $rows,
        ));
    }

    /**
     * @param list<?string> $ids
     * @return list<string>
     */
    private static function distinctIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn (?string $id): bool => $id !== null)));
    }

    /**
     * @param list<string> $ids
     * @return array<string, JsonNodeModel> status by id
     */
    private function findStatuses(SocialAccount $account, array $ids): array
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

    /** @param array<string, JsonNodeModel> $statuses */
    private static function findAnsweredSubject(FetchedNotificationModel $row, array $statuses): ?NotificationSubject
    {
        $answeredId = $row->references->answeredId;
        if ($answeredId === null || !isset($statuses[$answeredId])) {
            return null;
        }
        $answered = $statuses[$answeredId];
        $context = self::withAnsweredExcerpt($row->subject->context, $answered);
        if (self::isReply($answered)) {
            $context = $context->withOnComment();
        }

        $keys = $row->subject->keys->withAnswered(MastodonStatusKey::parseStatusKey($answered)?->keyHash());

        return $row->subject->withContext($context)->withKeys($keys);
    }

    private static function withAnsweredExcerpt(
        NotificationContext $context,
        JsonNodeModel $answered,
    ): NotificationContext {
        $excerpt = Excerpt::cutHtml($answered->text('content'));
        if ($excerpt === null) {
            return $context;
        }

        return $context->withAnsweredExcerpt($excerpt);
    }
}
