<?php

declare(strict_types=1);

namespace App\Service\Library\EpubExport\Support;

use Dom\Element;

final class KeptAttributes
{
    private const array CELL_ATTRIBUTES = ['colspan', 'rowspan'];

    private const array OWN_ATTRIBUTES = [
        'img' => ['alt'],
        'ol' => ['start'],
        'th' => [...self::CELL_ATTRIBUTES, 'scope'],
        'td' => self::CELL_ATTRIBUTES,
    ];

    private const array GLOBAL_ATTRIBUTES = ['xml:lang', 'lang', 'dir', 'title'];

    private const array SOURCE_ATTRIBUTES = ['xml:lang' => 'lang'];

    private const array ATTRIBUTE_KEYWORDS = ['scope' => ['row', 'col', 'rowgroup', 'colgroup']];

    private function __construct()
    {
    }

    /** @return array<string, string> */
    public static function readAttributes(Element $source, string $elementName): array
    {
        $kept = [];
        foreach ([...self::listOwnAttributes($elementName), ...self::GLOBAL_ATTRIBUTES] as $attribute) {
            $value = $source->getAttribute(self::SOURCE_ATTRIBUTES[$attribute] ?? $attribute);
            if ($value === null) {
                continue;
            }

            $keywords = self::ATTRIBUTE_KEYWORDS[$attribute] ?? null;
            if ($keywords !== null) {
                $value = strtolower(mb_trim($value));
                if (!\in_array($value, $keywords, true)) {
                    continue;
                }
            }

            $kept[$attribute] = XmlText::clean($value);
        }

        return $kept;
    }

    /** @return list<string> */
    public static function listOwnAttributes(string $elementName): array
    {
        return self::OWN_ATTRIBUTES[$elementName] ?? [];
    }
}
