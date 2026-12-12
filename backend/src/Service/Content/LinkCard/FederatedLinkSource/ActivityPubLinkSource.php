<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\FederatedLinkSource;

use App\Service\Content\LinkCard\Support\ActivityPubLink;
use App\Service\Outbound\Fetch\Exception\FetchException;
use App\Service\Outbound\Fetch\GuardedApiClient;
use App\Service\Outbound\Fetch\Model\ApiBudgetModel;
use App\Service\Outbound\Fetch\Model\ApiRequestModel;
use App\Service\Outbound\Fetch\Model\ResponseSizeLimit;

/** Runs inside the entry request, so its budget is short. */
final readonly class ActivityPubLinkSource implements FederatedLinkSourceInterface
{
    public const float BUDGET_SECONDS = 3.0;

    private const string ACCEPT = 'application/activity+json, '
        . 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"';

    public function __construct(private GuardedApiClient $api)
    {
    }

    public function findLinkedUrl(string $objectUrl): ?string
    {
        try {
            $response = $this->api->sendWithin(
                ApiRequestModel::get($objectUrl, ['Accept' => self::ACCEPT]),
                new ApiBudgetModel(self::BUDGET_SECONDS, self::BUDGET_SECONDS, ResponseSizeLimit::Api),
            );
        } catch (FetchException) {
            return null;
        }

        return $response->isSuccessful() ? ActivityPubLink::parseLinkedUrl($response->json()) : null;
    }
}
