# Sort Kept, Favorites and Liked by the date added (#3129)

## Intent

Kept, Favorites and Liked list entries by publish date, so an old article saved today sinks out of sight.
They should list by when the reader added the mark, newest first; the newest/oldest toggle applies to that date.

## Design (agreed with Lars)

- **Dates replace the flags.** `entry_state.is_favorite` and `is_kept` go; nullable `favorited_at` and `kept_at`
  take their place, null meaning "no" — the model `liked_at` already uses. `EntryMarks` carries the two dates
  instead of the booleans; marking stamps the clock's now, unmarking clears, a merge keeps the earlier date (as
  likes do), and re-marking an already marked entry keeps its date.
- **Migration** (MySQL and SQLite): add the columns, fill them from the entry's effective (publish) date where the
  flag is set, drop the flags, add `(user_id, favorited_at)` and `(user_id, kept_at)` indexes. Existing lists keep
  their order; new marks land on top.
- **Kept and Favorites** order and keyset-page by their column: two new `EntryListSort` cases, next to `ViewedAt`
  and `SharedAt`, with the instants on `EntryListRowMarks`.
- **Liked** orders by the newest of the local `entry_state.liked_at`, the reader's `social_like.liked_at` and an
  upvote's `discussion_vote.voted_at` (score up) on the entry's canonical item, computed in the list query. Nothing
  is denormalised. No index serves this sort; acceptable at per-reader like counts, verified with `composer perf`.
- **API unchanged:** responses keep `isFavorite`/`isKept` booleans, derived from the dates (iOS constraint).
- **Backups** write the two dates. Older backup lines carrying booleans still restore, filled with the entry's
  effective date, the migration's rule.
- **Recommender history** (`ReadingHistoryRepository`) picks favorites and kept by the new dates, so "most recent"
  means most recently added (Claude's call, stated to Lars).

## Approaches

- Keep the flags and add dates beside them (as `isViewed`/`viewedAt`): two facts that can disagree. Rejected by Lars.
- Liked: a stored combined "liked at" on `entry_state`, kept current by all three like sources — indexed, but a
  second copy of the same fact that drifts on sync and un-like. Lars chose the computed sort.

## Non-goals

Other lists keep publish-date order. No frontend change beyond what the unchanged API already gives.

## Left to the builder

The exact DQL for the Liked instant on both engines, how the SQLite migration rebuilds `entry_state`, and the
backup line's field names.

## Framework check

**Installed:** Doctrine ORM/Migrations and Symfony Clock; using those (columns, migration, `ClockInterface` for the
stamp).
**Not installed:** a timestampable extension (gedmo/stof) — does not fit: the stamp is per mark, set and cleared by
domain code, not on persist/update.
