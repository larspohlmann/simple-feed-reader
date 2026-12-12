<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\AiProviderSettings;
use App\Service\Curation\Summary\Model\SummarySettingsModel;

/** The summary settings' state. `connection` is the one that writes; null means none can. */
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
        ];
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
