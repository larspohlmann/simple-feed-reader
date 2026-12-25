<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Model;

final readonly class EpubExportLimitsModel
{
    public const array AGE_DAYS = [1, 7, 30];

    public const array ARTICLE_COUNTS = [10, 25, 50];

    public function __construct(public ?int $maxAgeDays, public int $maxArticles)
    {
        if ($maxAgeDays !== null && !\in_array($maxAgeDays, self::AGE_DAYS, true)) {
            throw new \InvalidArgumentException(\sprintf('No export reaches back %d days.', $maxAgeDays));
        }
        if (!\in_array($maxArticles, self::ARTICLE_COUNTS, true)) {
            throw new \InvalidArgumentException(\sprintf('No export holds %d articles.', $maxArticles));
        }
    }

    public function findOldestDate(\DateTimeImmutable $now): ?\DateTimeImmutable
    {
        return $this->maxAgeDays === null ? null : $now->modify(\sprintf('-%d days', $this->maxAgeDays));
    }
}
