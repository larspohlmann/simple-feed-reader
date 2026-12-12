<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\ArticleSummary;

final class ArticleSummaryJson
{
    /** @return array{text: string, source: string|null, model: string|null, createdAt: string}|null */
    public static function saved(?ArticleSummary $summary): ?array
    {
        if ($summary === null) {
            return null;
        }

        return [
            'text' => $summary->getText(),
            'source' => $summary->getSource()?->value,
            'model' => $summary->getModel(),
            'createdAt' => $summary->getCreatedAt()
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format(\DateTimeInterface::ATOM),
        ];
    }
}
