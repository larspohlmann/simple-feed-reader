# Saved-search entries stay out of For you and Your stream (#2819)

## Intent

An entry one of the reader's saved searches has caught is read there. For you and Your stream should bring the
reader something else: the matches of their taste that no saved search holds.

## Decided (grilling, 2026-12-10)

- **Lists:** For you and Your stream (the interest list in `your_stream_entry`). All items is untouched.
- **Every saved search**, no per-search setting.
- **A hit is a `saved_search_entry` row** of one of the reader's saved searches. The saved-searches inclusion scope
  (feed, tag and network switches, thread root, muting) is not consulted: simpler, and the cost is narrow (a feed
  switched into For you or Your stream but out of saved searches loses its saved-search hits in both).
- **At creation only.** The exclusion sits where candidates are built, never where lists are read. Existing For
  you items and Your stream rows stay; a saved search created, deleted or rematched later changes neither list; no
  backfill and no cleanup. Counts and mark-all-read read the same stored rows, so they follow untouched.
- **No sweep ordering.** An entry that reaches a list before the saved-search sweep writes its membership stays
  there; the leak is accepted.
- **Saved-search terms stay interest words** for Your stream: what matches the taste but not the saved search
  still arrives.

## Design

### For you

`RecommendationCandidateRepository::poolScope()` gains a `NOT EXISTS` on `SavedSearchEntry` joined to its
`SavedSearch` of `:user`, on the scope's entry alias. `poolScope` already feeds both the outer pool query and the
duplicate-collapse semi-join, so the collapse picks its representative among eligible copies only.

`forIds()` and `span()` (a resumed run's exact snapshot) stay as they are: the snapshot was taken at creation.

The fragment is `Repository/SavedSearchMemberDql::buildHeld()` (beside `MutedEntryDql`), binding the caller's
`:user`; the saved-search list reads use the same definition narrowed to `:searchIds`.

### Your stream

Matching runs per chunk over many accounts at once (`YourStreamSourceRepository::findCandidates` → one
`StreamCandidateModel` per entry with the user ids whose Your stream feeds carry it), so the exclusion is per
(account, entry) pair, not a per-query `:user` predicate.

`findCandidates` reads, in one query, the pairs of the chunk's candidate entry ids and `$userIds` that hold a
`saved_search_entry` row, and removes each such account from that candidate's `userIds`; a candidate left with
no account is dropped. The matcher then neither scores nor inserts those pairs, so `insertMissing` stays a plain
bulk insert.

`findNewestEntries` (rarity background and the explainer sample) stays as it is: it is the reference corpus, not
membership.

### Cost

`saved_search_entry` already carries `idx_saved_search_entry_entry (entry_id)`; both lookups start from an entry
id (the For you `NOT EXISTS` correlates on it, the Your stream pair query filters `entry_id IN (:chunk)`) and
reach `saved_search.user_id` through the primary key. `composer perf` covers both engines.

## Tests

- For you: a candidate the reader's saved search holds is not in `newestPool`; the same entry held only by
  another user's saved search is; a duplicate group whose one copy is held collapses to the other copy.
- Your stream: `findCandidates` drops the account whose saved search holds the entry and keeps the other account
  on the same entry; an entry held for its only account yields no candidate. A sweep-level test proves no
  `your_stream_entry` row is written for a held pair.
- Both run on the SQLite and MySQL legs.

## Framework check

**Installed:** Doctrine ORM QueryBuilder/DQL, as every exclusion here already uses (`MutedEntryDql`,
`InclusionScopeDql`); nothing in Symfony models a membership exclusion. Using DQL.

**Not installed:** nothing applies; the change is two query predicates over an existing table.
