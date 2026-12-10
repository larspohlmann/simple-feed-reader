<?php

declare(strict_types=1);

namespace App\Service\Operations\Backup\Support;

use App\Entity\InclusionSwitches;
use App\Enum\InclusionSurface;
use App\Service\Operations\Backup\Exception\InvalidBackupException;

/** The five includeIn… wire keys of a tag or subscription line, and the `inclusions` object they fold into. */
final class InclusionSwitchWire
{
    private function __construct()
    {
    }

    private static function buildKey(InclusionSurface $surface): string
    {
        return 'includeIn' . ucfirst($surface->switchField());
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return array<string, mixed>
     *
     * @throws InvalidBackupException
     */
    public static function foldSwitches(array $decoded): array
    {
        $switches = [];
        foreach (InclusionSurface::cases() as $surface) {
            $wireKey = self::buildKey($surface);
            $fallback = InclusionSurface::YourStream === $surface ? $switches['forYou'] : true;
            $value = \array_key_exists($wireKey, $decoded) ? $decoded[$wireKey] : $fallback;
            if (!\is_bool($value)) {
                throw new InvalidBackupException(sprintf('Field "%s" is missing or not a boolean.', $wireKey));
            }
            $switches[$surface->switchField()] = $value;
            unset($decoded[$wireKey]);
        }

        $decoded['inclusions'] = $switches;

        return $decoded;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    public static function flattenSwitches(array $fields, InclusionSwitches $switches): array
    {
        $flattened = [];
        foreach ($fields as $key => $value) {
            if ('inclusions' !== $key) {
                $flattened[$key] = $value;
                continue;
            }

            foreach (InclusionSurface::cases() as $surface) {
                $flattened[self::buildKey($surface)] = $switches->isIncludedIn($surface);
            }
        }

        return $flattened;
    }
}
