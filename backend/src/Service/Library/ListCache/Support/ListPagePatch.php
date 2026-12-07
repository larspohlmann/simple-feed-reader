<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Support;

use App\Service\Library\ListCache\Model\ReadStateModel;

/** Applies read-state changes to the JSON of a stored list page without rebuilding it. */
final class ListPagePatch
{
    private const int ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP
        | JSON_HEX_QUOT;

    private function __construct()
    {
    }

    /**
     * @param array<int, ReadStateModel> $states by entry id
     *
     * @return string|null the patched page, the input itself when no row changed, null when the page must be evicted
     */
    public static function withReadStates(string $pageJson, array $states, bool $isUnreadView): ?string
    {
        if ($isUnreadView && self::marksAnyUnread($states)) {
            return null;
        }

        $page = json_decode($pageJson, false, 512, JSON_THROW_ON_ERROR);
        if (!$page instanceof \stdClass || !is_array($page->entries ?? null)) {
            return $pageJson;
        }

        if (!self::patchRows($page->entries, $states)) {
            return $pageJson;
        }
        if ($isUnreadView) {
            $page->entries = array_values(array_filter($page->entries, self::isVisibleInUnreadView(...)));
        }

        return json_encode($page, self::ENCODE_FLAGS);
    }

    private static function isVisibleInUnreadView(mixed $row): bool
    {
        return $row instanceof \stdClass && ($row->isHidden ?? false) !== true;
    }

    /**
     * @param array<int, ReadStateModel> $states
     */
    private static function patchRows(mixed $rows, array $states): bool
    {
        if (!is_array($rows)) {
            return false;
        }

        $changed = false;
        foreach ($rows as $row) {
            $changed = self::patchRow($row, $states) || $changed;
        }

        return $changed;
    }

    /**
     * @param array<int, ReadStateModel> $states
     */
    private static function marksAnyUnread(array $states): bool
    {
        foreach ($states as $state) {
            if ($state->isHidden === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, ReadStateModel> $states
     */
    private static function patchRow(mixed $row, array $states): bool
    {
        if (!$row instanceof \stdClass) {
            return false;
        }

        $changed = self::applyState($row, is_int($row->id ?? null) ? ($states[$row->id] ?? null) : null);
        foreach (['duplicates', 'foldedShares'] as $field) {
            $changed = self::patchRows($row->{$field} ?? null, $states) || $changed;
        }

        return $changed;
    }

    private static function applyState(\stdClass $row, ?ReadStateModel $state): bool
    {
        if ($state === null) {
            return false;
        }

        $changed = false;
        foreach (['isHidden' => $state->isHidden, 'isViewed' => $state->isViewed] as $field => $value) {
            if ($value === null || ($row->{$field} ?? null) === $value) {
                continue;
            }
            $row->{$field} = $value;
            $changed = true;
        }

        return $changed;
    }
}
