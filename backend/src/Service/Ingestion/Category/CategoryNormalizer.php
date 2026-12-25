<?php

declare(strict_types=1);

namespace App\Service\Ingestion\Category;

use App\Service\Foundation\Text\Support\Whitespace;
use App\Service\Ingestion\Category\Model\NormalizedCategoryModel;
use App\Service\Ingestion\Parser\Model\ParsedCategoryModel;

/**
 * Turns the raw categories a feed declared for one entry into the rows to
 * persist: trimmed, de-duplicated on (canonical key, scheme), capped against
 * abusive feeds. Pure — no I/O.
 */
final readonly class CategoryNormalizer
{
    private const int MAX_PER_ENTRY = 30;
    private const int LABEL_MAX = 128;
    private const int SCHEME_MAX = 255;

    /**
     * @param list<ParsedCategoryModel> $raw
     *
     * @return list<NormalizedCategoryModel>
     */
    public function normalize(array $raw): array
    {
        $byIdentity = [];
        foreach ($raw as $category) {
            $normalized = $this->normalizeOne($category);
            if ($normalized === null) {
                continue;
            }
            $byIdentity[$normalized->identity()] ??= $normalized;
            if (\count($byIdentity) >= self::MAX_PER_ENTRY) {
                break;
            }
        }

        return array_values($byIdentity);
    }

    private function normalizeOne(ParsedCategoryModel $category): ?NormalizedCategoryModel
    {
        $label = mb_trim($category->label);
        if ($label === '') {
            return null;
        }

        return new NormalizedCategoryModel(
            $this->truncate(mb_strtolower(Whitespace::collapse($label)), self::LABEL_MAX),
            $this->truncate($label, self::LABEL_MAX),
            $this->truncate(mb_trim($category->scheme ?? ''), self::SCHEME_MAX),
        );
    }

    private function truncate(string $text, int $maxLength): string
    {
        return mb_rtrim(mb_substr($text, 0, $maxLength));
    }
}
