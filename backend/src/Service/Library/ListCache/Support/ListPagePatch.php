<?php

declare(strict_types=1);

namespace App\Service\Library\ListCache\Support;

use App\Service\Foundation\UserChanges\Model\RecordedEntryStateModel;

/** Applies read-state changes to the JSON of a stored list page without rebuilding it. */
final class ListPagePatch
{
    private const int ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP
        | JSON_HEX_QUOT;
    private const array NESTED_ROW_FIELDS = ['duplicates', 'foldedShares'];

    private function __construct()
    {
    }

    /**
     * @param array<int, RecordedEntryStateModel> $states by entry id
     *
     * @return string|null the patched page, the input itself when no row changed, null when the page is a miss
     */
    public static function withReadStates(string $pageJson, array $states, bool $isUnreadView): ?string
    {
        try {
            $page = json_decode($pageJson, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!$page instanceof \stdClass) {
            return $pageJson;
        }
        $rows = is_array($page->entries ?? null) ? $page->entries : [];
        if ($isUnreadView && self::marksUnreadAnEntryOffThePage($rows, $states)) {
            return null;
        }
        if (!self::patchRows($rows, $states)) {
            return $pageJson;
        }
        if ($isUnreadView) {
            $page->entries = array_values(array_filter($rows, self::isVisibleInUnreadView(...)));
        }

        return json_encode($page, self::ENCODE_FLAGS);
    }

    private static function isVisibleInUnreadView(mixed $row): bool
    {
        return $row instanceof \stdClass && ($row->isHidden ?? false) !== true;
    }

    /**
     * @param array<mixed> $rows
     * @param array<int, RecordedEntryStateModel> $states
     */
    private static function marksUnreadAnEntryOffThePage(array $rows, array $states): bool
    {
        $unreadEntryIds = array_keys(array_filter(
            $states,
            static fn (RecordedEntryStateModel $state): bool => $state->isHidden === false,
        ));
        if ($unreadEntryIds === []) {
            return false;
        }

        return array_diff($unreadEntryIds, self::collectEntryIds($rows)) !== [];
    }

    /**
     * @return list<int> the ids of the rows and of the copies nested in them
     */
    private static function collectEntryIds(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }

        $entryIds = [];
        foreach ($rows as $row) {
            if (!$row instanceof \stdClass) {
                continue;
            }
            if (is_int($row->id ?? null)) {
                $entryIds[] = $row->id;
            }
            foreach (self::NESTED_ROW_FIELDS as $field) {
                array_push($entryIds, ...self::collectEntryIds($row->{$field} ?? null));
            }
        }

        return $entryIds;
    }

    /**
     * @param array<int, RecordedEntryStateModel> $states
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
     * @param array<int, RecordedEntryStateModel> $states
     */
    private static function patchRow(mixed $row, array $states): bool
    {
        if (!$row instanceof \stdClass) {
            return false;
        }

        $changed = self::applyState($row, is_int($row->id ?? null) ? ($states[$row->id] ?? null) : null);
        foreach (self::NESTED_ROW_FIELDS as $field) {
            $changed = self::patchRows($row->{$field} ?? null, $states) || $changed;
        }

        return $changed;
    }

    private static function applyState(\stdClass $row, ?RecordedEntryStateModel $state): bool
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
