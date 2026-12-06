# Account backup carries entry categories (#2747)

## Intent
A restore brings back each restored article's feed-declared categories, so category mutes (#2745) match restored articles and the category line shows again.

## Goals
- Export: every `entry` line carries `categories`, a list of `{label, scheme}` in declared order (EntryCategory position), read in one batched query per entry batch like link cards.
- Restore: for the entries the restore creates (not ones the instance already holds), write the categories through the same normalisation as ingest (trim, de-dupe on canonical key + scheme, cap 30, Category find-or-create) right after the entries are inserted, so `RestoredEntryFinisher`'s settle (mute matching) sees them.
- Optional field: no schema version bump; a file without it restores entries without categories, as today.
- docs/backup.md: describe the field; move `Category`/`EntryCategory` out of the "left out" table.

## Non-goals
- No change to existing entries' categories on restore.
- No re-match pass of its own: the finisher's settle already matches.

## Approaches
1. **Reuse `EntryCategoryWriter`** (chosen): generalise its input from `[Entry, ParsedEntryModel]` to entries paired with raw `ParsedCategoryModel` lists, so ingest and restore share normalisation and Category resolution.
2. Native DBAL insert in `EntryBatchInserter`: fits the restore's bulk style but duplicates normalisation and find-or-create.

## Left to the builder
The exact export query shape; how the loader pairs created ids with lines (the existing `recordCreatedIds` map by guid hash).
