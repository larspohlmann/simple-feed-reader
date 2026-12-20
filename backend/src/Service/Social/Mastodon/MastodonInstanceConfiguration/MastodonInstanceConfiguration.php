<?php

declare(strict_types=1);

namespace App\Service\Social\Mastodon\MastodonInstanceConfiguration;

use App\Entity\SocialAccount;
use App\Service\Foundation\Json\Model\JsonNodeModel;
use App\Service\Social\Mastodon\MastodonAccountApi;
use App\Service\Social\Mastodon\MastodonApiClient;
use App\Service\Social\Mastodon\Model\MastodonInstanceLimitsModel;
use App\Service\Social\Media\MediaStaging;
use App\Service\Social\Publishing\Model\MediaLimitsModel;
use App\Service\Social\Social\Exception\SocialCredentialsRejectedException;
use App\Service\Social\Social\Exception\SocialNetworkUnreachableException;

final readonly class MastodonInstanceConfiguration implements MastodonInstanceConfigurationInterface
{
    private const string INSTANCE = '/api/v2/instance';
    private const int DEFAULT_MAX_CHARACTERS = 500;
    private const int DEFAULT_MAX_ATTACHMENTS = 4;
    private const int DEFAULT_MAX_BYTES = 16_777_216;
    private const int DEFAULT_MAX_PIXELS = 33_177_600;
    private const int DEFAULT_MAX_ALT_TEXT = 1500;

    public function __construct(
        private MastodonAccountApi $accountApi,
        private MastodonApiClient $mastodon,
    ) {
    }

    public function readLimits(SocialAccount $account): MastodonInstanceLimitsModel
    {
        $answer = $this->fetchInstance($account);
        $instance = $answer ?? [];
        $configuration = JsonNodeModel::fromValue($instance)->node('configuration');
        $declaredMaxCharacters = $configuration->node('statuses')->int('max_characters');

        return new MastodonInstanceLimitsModel(
            $declaredMaxCharacters ?? self::DEFAULT_MAX_CHARACTERS,
            self::buildMediaLimits($configuration, self::readSupportedTypes($instance)),
            $declaredMaxCharacters,
            null !== $answer,
        );
    }

    /** @param array<mixed>|null $supportedTypes */
    private static function buildMediaLimits(JsonNodeModel $configuration, ?array $supportedTypes): MediaLimitsModel
    {
        $attachments = $configuration->node('media_attachments');
        $maxBytes = $attachments->int('image_size_limit') ?? self::DEFAULT_MAX_BYTES;

        return new MediaLimitsModel(
            $configuration->node('statuses')->int('max_media_attachments') ?? self::DEFAULT_MAX_ATTACHMENTS,
            self::selectImageTypes($supportedTypes),
            $maxBytes,
            $attachments->int('image_matrix_limit') ?? self::DEFAULT_MAX_PIXELS,
            $attachments->int('description_limit') ?? self::DEFAULT_MAX_ALT_TEXT,
            true,
            $maxBytes,
        );
    }

    /**
     * @param array<mixed> $instance
     *
     * @return array<mixed>|null
     */
    private static function readSupportedTypes(array $instance): ?array
    {
        $configuration = $instance['configuration'] ?? null;
        $attachments = \is_array($configuration) ? ($configuration['media_attachments'] ?? null) : null;
        $supported = \is_array($attachments) ? ($attachments['supported_mime_types'] ?? null) : null;

        return \is_array($supported) ? $supported : null;
    }

    /**
     * @param array<mixed>|null $supportedTypes
     *
     * @return list<string>
     */
    private static function selectImageTypes(?array $supportedTypes): array
    {
        if (null === $supportedTypes) {
            return MediaStaging::ACCEPTED_TYPES;
        }

        return array_values(array_filter(
            MediaStaging::ACCEPTED_TYPES,
            static fn (string $type): bool => \in_array($type, $supportedTypes, true),
        ));
    }

    /** @return array<mixed>|null null when the instance could not be asked */
    private function fetchInstance(SocialAccount $account): ?array
    {
        try {
            $answer = $this->mastodon->answer($this->accountApi->authorizedGet($account, self::INSTANCE));
        } catch (SocialNetworkUnreachableException | SocialCredentialsRejectedException) {
            return null;
        }

        return $answer->isSuccessful() ? $answer->json() : null;
    }
}
