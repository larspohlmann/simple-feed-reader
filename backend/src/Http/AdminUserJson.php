<?php

declare(strict_types=1);

namespace App\Http;

use App\Dto\Admin\AdminUserAccount;
use App\Dto\Admin\AdminUserFootprint;
use App\Dto\Admin\AdminUserLimits;
use App\Entity\User;
use App\Service\Operations\Admin\Model\UserFootprintModel;

/**
 * The admin view of one account and of the approval queue, built field by field so a column added to User never
 * reaches an admin's browser by default. The builders never query.
 */
final class AdminUserJson
{
    /**
     * @param list<User>               $users
     * @param array<int, list<string>> $providersByUserId
     * @param array<int, int>          $feedCounts
     * @param array<int, int>          $tagCounts
     *
     * @return list<array<string, mixed>>
     */
    public static function listRows(
        array $users,
        array $providersByUserId,
        array $feedCounts,
        array $tagCounts,
    ): array {
        return array_map(
            static fn (User $user): array => [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'status' => $user->getStatus()->value,
                'roles' => $user->getRoles(),
                'createdAt' => $user->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'approvedAt' => $user->getApprovedAt()?->format(\DateTimeInterface::ATOM),
                // How this person signed up: an OAuth account has no verification mail to chase and may
                // carry an `@oauth.invalid` placeholder, which both look like anomalies without it.
                'identities' => $providersByUserId[$user->requireId()] ?? [],
                // Footprint at a glance. A user with none of either is absent
                // from the batched counts, hence the ?? 0.
                'feedsCount' => $feedCounts[$user->requireId()] ?? 0,
                'tagsCount' => $tagCounts[$user->requireId()] ?? 0,
                'lastLoginAt' => $user->getLastLoginAt()?->format(\DateTimeInterface::ATOM),
                'trialEndsAt' => TrialEndJson::formatTrialEnd($user),
                'maxSubscriptions' => $user->getMaxSubscriptions(),
            ],
            $users,
        );
    }

    /**
     * @param list<string> $identities the provider names, loaded by the caller
     */
    public static function account(User $user, array $identities): AdminUserAccount
    {
        return new AdminUserAccount(
            id: $user->requireId(),
            email: $user->getEmail(),
            status: $user->getStatus()->value,
            roles: $user->getRoles(),
            locale: $user->getLocale(),
            createdAt: $user->getCreatedAt()->format(\DateTimeInterface::ATOM),
            approvedAt: $user->getApprovedAt()?->format(\DateTimeInterface::ATOM),
            lastLoginAt: $user->getLastLoginAt()?->format(\DateTimeInterface::ATOM),
            identities: $identities,
        );
    }

    public static function limits(User $user): AdminUserLimits
    {
        return new AdminUserLimits(
            trialEndsAt: TrialEndJson::formatTrialEnd($user),
            maxSubscriptions: $user->getMaxSubscriptions(),
        );
    }

    public static function footprint(UserFootprintModel $footprint): AdminUserFootprint
    {
        return new AdminUserFootprint(
            feedsCount: $footprint->feedsCount,
            tagsCount: $footprint->tagsCount,
            feedsLimit: $footprint->feedsLimit,
            staleFeedsCount: $footprint->staleFeedsCount,
            lastRefreshAt: $footprint->lastRefreshAt?->format(\DateTimeInterface::ATOM),
            dormant: $footprint->dormant,
        );
    }
}
