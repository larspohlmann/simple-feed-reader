<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\AiProviderSettings;
use App\Service\Curation\Summary\Model\SummarySettingsModel;

/** The summary settings' state. `connection` is the one that would write; `availability` says whether summaries can be written now. */
final class SummarySettingsJson
{
    /** @return array<string, mixed> */
    public static function state(SummarySettingsModel $settings): array
    {
        return [
            'enabled' => $settings->enabled,
            'connectionId' => $settings->storedConnection?->getId(),
            'connection' => null === $settings->connection ? null : self::connection($settings->connection),
            'candidates' => array_map(self::connection(...), $settings->candidates),
            'availability' => self::availability($settings->writingConnection()),
        ];
    }

    /** @return array{available: bool, model: ?string} */
    public static function availability(?AiProviderSettings $writingConnection): array
    {
        return ['available' => null !== $writingConnection, 'model' => $writingConnection?->getModel()];
    }

    /** @return array{id: ?int, name: ?string, baseUrl: string, model: ?string} */
    private static function connection(AiProviderSettings $connection): array
    {
        return [
            'id' => $connection->getId(),
            'name' => $connection->getName(),
            'baseUrl' => $connection->getBaseUrl(),
            'model' => $connection->getModel(),
        ];
    }

    private function __construct()
    {
    }
}
