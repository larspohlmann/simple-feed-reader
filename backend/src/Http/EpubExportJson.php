<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\EpubExport;
use App\Enum\EpubExportStatus;

/**
 * @phpstan-type EpubExportRow array{
 *     id: int, name: string, status: string, articleCount: int, preparedCount: int, sizeBytes: ?int,
 *     createdAt: string
 * }
 */
final class EpubExportJson
{
    /**
     * @param array<int, int> $preparedCounts by export id; an export without a prepared article may be missing
     *
     * @return EpubExportRow
     */
    public static function one(EpubExport $export, array $preparedCounts): array
    {
        // A ready export has no article rows left to count.
        $preparedCount = $export->getStatus() === EpubExportStatus::Ready
            ? $export->getArticleCount()
            : $preparedCounts[$export->requireId()] ?? 0;

        return [
            'id' => $export->requireId(),
            'name' => $export->getName(),
            'status' => $export->getStatus()->value,
            'articleCount' => $export->getArticleCount(),
            'preparedCount' => $preparedCount,
            'sizeBytes' => $export->getSizeBytes(),
            'createdAt' => $export->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param list<EpubExport> $exports
     * @param array<int, int> $preparedCounts by export id
     *
     * @return array{exports: list<EpubExportRow>}
     */
    public static function list(array $exports, array $preparedCounts): array
    {
        return [
            'exports' => array_map(
                static fn (EpubExport $export): array => self::one($export, $preparedCounts),
                $exports,
            ),
        ];
    }
}
