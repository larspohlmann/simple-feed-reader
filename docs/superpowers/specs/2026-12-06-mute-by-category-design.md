# Mute by category (#2745)

## Intent
Let a reader mute entries by a feed-declared category (the comma-separated list under the article), the way a Title term mutes by the whole title.

## Goals
- New muted-term kind `category`; an entry is muted when any of its category labels matches the term start to end.
- Case-insensitive, NFC, whitespace-collapsed (title normalisation); `*`/`?` wildcards with the title-style vagueness rule (two letters or digits).
- Matches on arrival and on backfill when a term is added; backup/restore carries the kind.
- Frontend: fourth kind choice, labels in de/en/fr/es, "muted by category" in the muted-posts list.

## Non-goals
- A Title term does not also read categories.
- No re-match on rewrite: categories are write-once at ingest.
- No migration: the kind is a string column.

## Approaches
1. **Match displayed labels via `EntryCategoryRepository::labelsByEntryIds()`** (chosen): matches what the reader sees; one batched lookup per match run.
2. Match `category.canonical_key`: already lower-cased, but truncated and not what the reader sees.
3. Load categories through an `Entry` collection: needs a new ORM association; rejected as heavier.

## Decided
- Label = `entry_category.label` (display label), normalised with `MutedTermText::normalizeWords`.
- Pattern = `MutedTermText::buildTitlePattern`, applied per label.
- Backfill prefilter: `EXISTS` on `entry_category.label LIKE :fragment`.

## Left to the builder
Exact i18n wording. The labels reach `MutedEntryTextModel` as built: the matcher reads them once per run via `EntryCategoryRepository::labelsByEntryIds()` and passes them to `MutedEntryTextFactory::buildForTerms()` as `$categoryLabels`.
