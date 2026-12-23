# Muted terms — design

Status: approved 2026-11-29, #2649.

## Intent

A user asked to hide paywalled articles: Golem marks them `(g+)` at the start of the title. Rather than a
paywall feature for one user, every user gets a list of **muted terms**. An entry that matches one is hidden
from every browsing view, non-destructively: nothing is deleted, and removing the term brings its entries
back. In the networks (Mastodon, Bluesky, Lemmy) a term can also name an **account**, hiding what that
account posts.

## Goals

- Per-user muted terms of three kinds: **Words** (match the entry's text), **Account** (match a network
  post's author handle) and **Title** (match the entry's whole title, #2671).
- A matching entry disappears from every browsing surface and from every count: entry lists of every scope,
  unread counts, the magazine, For you, Your Stream, trending, search (both engines), saved searches and their
  mail digests, reading history.
- Entries the user picked on purpose stay: an entry the user starred (`EntryState::isFavorite`), kept for
  later (`EntryState::isKept`), liked (`EntryState::likedAt`), shared (`EntryShare`) or labelled
  (`EntryLabel`) is never hidden by a mute.
- A mute belongs to the entry whose text matched, not to its copies: a Mastodon share of a muted Golem
  article stays visible when its own text does not match.
- The reader shows no count of what the mutes hide. Settings opens the muted page, a Settings page: "Show all
  muted posts" under the term list, and each term's "N hidden" for what that term hides. The page is a plain
  list, newest first, each row tagged with the term that hid it (a page narrowed to one term is headed by it
  instead). An entry opened from it reads normally.
- A Settings section to add and remove terms, showing how many entries each one hides.
- Reads stay cheap however many terms a user has: matching happens once per entry, not per page load.

## Non-goals

- No paywall detection. `PaywallSignals` stays a reader-view verdict.
- No matching against fetched full article text (there is none stored) or transcripts.
- No per-feed scoping of a term: a term applies to all of the user's feeds.
  (Superseded by #3195: [muted terms for chosen feeds](2026-12-23-3195-mute-chosen-feeds-design.md).)
- No author terms on RSS/Atom feeds: their authors have no handle, only a display name.
- No muting of who *boosted* a post: a boost stores only the original author.
- No regex, wildcards or search operators.

## Anti-goals

- **An entry that flashes up and then vanishes.** A new entry must be matched before any list can show it.
- **A layout that reshuffles.** Muted entries never slot back into the list they were hidden from; the
  magazine planner keeps its stable prefix (`frontend/src/app/reader/list/magazine/magazine-planner.ts:45`).
  The muted page is a plain list, never a magazine layout.
- **Losing what the user saved.** Starred and kept entries never disappear.
- **Read-time string scanning.** No `LIKE '%term%'` in any list or count query.

## Matching rules

- **Words term.** Case-insensitive literal text, no operators: `(g+)` means those four characters.
  Each end of the term that is a letter or digit must meet a word edge (`Bayern` does not hit `Oberbayern`,
  `Anzeige:` does not hit `Strafanzeige:`, #2669); an end that is punctuation matches anywhere (`(g+)`). Matched against the entry's title (`title`) and the
  feed-supplied summary (`summary`, HTML stripped to text). Not `content_html`.
- **Title term.** The entry's whole title, normalised as a Words term is (case, whitespace, NFC), equals the
  term. The summary is not read; a title that only contains the term does not match.
- **Account term.** Matched against the handle derived from the entry's `author_url`, for entries of network
  feeds only:
  - Mastodon `https://host/@name` → `name@host`
  - Bluesky `https://bsky.app/profile/name.bsky.social` → `name.bsky.social`
  - Lemmy `https://host/u/name` → `name@host`

  The user types the handle with or without a leading `@`. A term with an instance part (`name@host`, or a
  full Bluesky handle) must match exactly; a bare `name` matches that name on any instance, and on Bluesky
  the handle's first label (`alice` matches `alice.bsky.social` and `alice.example.com`, never
  `alicesmith.bsky.social`). A Bluesky author with only a DID and no handle matches no account term.
  Case-insensitive.
- One normaliser builds the comparable form of a term and of an entry once; arrival, backfill and re-match
  all call it, so the three paths cannot disagree.

## Approaches considered

- **A. A per-user match table filled when entries arrive (chosen).** New entries are matched against the
  terms of their feed's subscribers right where they are stored; a new term triggers a one-time backfill over
  the user's existing entries; removing a term deletes its rows. Every view adds one indexed `NOT EXISTS`.
  Cost: derived state to keep right on every path that creates entries or changes their text.
- **B. Filter at read time.** A `NOT (title LIKE … OR summary LIKE …)` per term in every query. Nothing to
  keep in sync, always exact. Rejected: unindexable string scans on every list, count and candidate query,
  growing with each term, on Strato's shared MySQL.
- **C. Reuse saved searches** (each term a hidden saved search). Rejected: the search index tokeniser drops
  punctuation, so `(g+)` would match every `g`; and the membership sweep only sees entries after
  `SettledCeiling::SETTLE_SECONDS` (60 s) on the maintenance tick, so muted entries would flash up first.

Lars chose A.

## Data

- `muted_term` — `id`, `user_id` (FK, cascade), `kind` (`words` | `account` | `title`), `term` (as typed, ≤ 100
  chars), `created_at`, a backfill high-water mark (`matched_up_to_entry_id`, like `SavedSearch`). Unique on
  (user, kind, normalised term). Limit per user: 100 terms (builder may tune; say so in the PR).
- `muted_entry` — (`user_id`, `entry_id`) primary key, `muted_term_id` (FK, cascade), `muted_at`. Cascades
  with the entry and the term. One row per (user, entry); the first matching term is the one shown as the
  reason. Removing a term deletes its rows, then re-checks those entries against the user's remaining terms
  so an entry muted by two terms stays muted.
- Backup: `muted_term` is backed up (it is user input; `NetworkExclusion` is the pattern in
  `tests/Support/BackupFieldDeclarations.php`). `muted_entry` is derived and wholly dropped, like
  `SavedSearchEntry`; restore rebuilds it by backfilling every restored term. Both documented in
  `docs/backup.md` (enforced by `BackupSchemaCoverageTest`).

## Write paths (backend)

1. **Arrival.** `Service/Ingestion/Refresh/IncomingPageStore.php:62-66` — after the flush, next to
   `indexer->index($createdEntries)`, match the created entries against the terms of the feed's subscribers
   and insert the rows in one statement. The same call goes into
   `Service/Library/Subscription/FirstFetchRecorder.php` (first fetch on subscribe) and the backup restore
   finisher (`Service/Operations/Backup/RestoredEntryFinisher.php`). Saved-post copies
   (`SavedPostRescue`) are kept entries and need none.
2. **Text that changes later.** Share enrichment rewrites `summary` after arrival
   (`Service/Content/LinkCard/EntryCardWriter.php`, `Service/Social/BlueskyPost/EntryEmbedWriter/EntryEmbedWriter.php`,
   `Service/Social/Share/EntryShareClassifier.php`); each already re-indexes. Each also re-matches the entries
   it rewrote, for all their subscribers. `SavedSearchRematch` is the shape to follow.
3. **Term added.** Saved synchronously; the backfill runs in the background over the user's subscribed
   entries up to the current max entry id, in id-bounded batches with an SQL prefilter (`LIKE` on the
   normalised needle) and the PHP normaliser deciding. Driven by the worker and the maintenance tick, like
   `SavedSearchMembershipSweep::sweepOne` (`SavedSearchEditor.php:62`), so it completes on Strato too. Entries
   arriving meanwhile are covered by (1).
4. **Term removed.** Delete its rows, re-check those entries against the remaining terms, synchronously.
5. **Subscribing later to a feed** whose existing entries match a term: covered by running the user's terms
   over that feed's entries when the subscription is created (same backfill, scoped to the feed).
6. Unsubscribing needs nothing: views are gated by the subscription join, and rows cascade with the entry.

All queries live in `src/Repository` (`QueriesLiveInRepositoriesRule`).

## Read paths (backend)

One predicate builder, `MutedEntryDql::notMuted(entryAlias, stateAlias)`, rendering
`NOT EXISTS (muted_entry for this user and entry)` OR the entry is starred, kept, liked, shared by the user
or carries one of the user's labels, plus a native SQL twin for the native queries (as
`TrendingInclusionSql` twins `InclusionScopeDql`). It is applied:

- in `Repository/EntryScopePredicates.php` (`applyList`, `applySearch`, `applyIds`, `inSavedSearches`,
  `unread`), which covers `EntryListRepository`, `UnreadCountRepository::perSubscription`,
  `SavedSearchEntryRepository`, `TrendingStoryEntryListRepository`, and search via `rowsByIdsForUser`
  (Meilisearch) and `searchForUser` (LIKE). The Favorites, Kept, Liked, Shared and label views skip it:
  everything there is exempt;
- inside the scope closure handed to `DuplicateCollapseDql`, so the collapse picks its surviving copy among
  unmuted copies. Without it a muted lowest-id copy takes the group's slot and the unmuted share vanishes with
  it;
- in every count shown to the user, totals included, not just unread: `SubscriptionEntryCountRepository`,
  saved-search `memberCountsBySavedSearch`, label counts and the trending story tallies.
  `SubscribedEntryCountRepository` stays unfiltered, because it is the restore's storage ceiling and not a
  displayed count;
- next to every `InclusionScopeDql::restrict` call that the scope predicates do not already cover:
  `UnreadCountRepository::allItems`, `YourStreamEntryRepository::applyMembership`,
  `RecommendationItemRepository`, `RecommendationCandidateRepository` (so For you never spends a slot on a
  muted entry), `ReadingHistoryRepository`;
- in the native trending queries (`TrendingStoryRepository::rankedForUser`, `TrendingStoryEntryListRepository`
  native counts): a story's counts leave muted members out, and a story with no unmuted member is not shown.
  Clustering input (`TrendingEntryRepository`) is shared across users and stays unfiltered;
- mail digests inherit it through `SavedSearchEntryRepository::unreadMemberIdsForUserSince`.

`EntryListRepository::getRowForUser` (deep link to one entry) stays unscoped, which is what lets the muted
page open an entry normally.

A test per surface proves the predicate is applied: a muted entry is absent, a starred muted entry is present.

## API (iOS-viable: bearer, JSON, problem+json)

- `GET /api/me/muted-terms` → terms with `id`, `kind`, `term`, `mutedCount`, `backfilling` (bool).
- `POST /api/me/muted-terms` `{kind, term}` → 201 with the term; 409 problem on a duplicate, 422 on an empty,
  overlong or over-limit term, 422 on an account term that is no handle.
- `DELETE /api/me/muted-terms/{id}` → 204.
- `GET /api/entries` (`EntryController::list`) gains a `muted=1` flag, valid on view=all only, with no
  narrower scope, so it lists exactly what Settings counts: `?view=all&muted=1` returns every muted row of
  every subscription, read or not and feeds switched out of All items included, newest first, each with
  `mutedBy: {kind, term}`, and skips duplicate collapse. `mutedTerm=<id>` narrows it to the rows that term
  hides, the same attribution as the term's `mutedCount`, and the page then names it at the top as
  `mutedTerm: {kind, term}`; another user's term → 404, `mutedTerm` without `muted=1` → 422. Any other view
  or scope with `muted=1` → 422 problem.
- No entry page carries a muted count.

## Frontend

- **Muted page.** A Settings sub-page under Muted terms, inside the Settings layout (the Settings menu on the
  left, no reader sidebar, no animation): `/settings/muted-terms/hidden`, headed "Muted posts", or
  `/settings/muted-terms/hidden/<termId>`, headed by the term's reason line. A plain list of settings rows (no
  magazine planner, no layout switch), newest first, each row with its source and date and, on the all-terms
  page, the term that hid it; "Load more" follows the cursor. A row opens the entry in the reader. Its back link
  returns to the Muted terms section; browser Back returns to Settings.
- **Settings.** A "Muted terms" section (`settings/settings-sections.ts`, `settings/settings.routes.ts`),
  modelled on the network-exclusions section: an input with a Words / Account switch, the list of terms with
  their kind, a "matching…" state while backfilling, else the hidden count under the term, linked to that
  term's muted page when above 0, a remove button, and "Show all muted posts" under the list while any term
  exists; both link to the muted page inside Settings. Strings in de, en, fr, es.
- After adding or removing a term the open list and counts reload.
- Follow `docs/design-language.md` for tokens and the row component; no new hex or px values.

## Decisions

Lars: approach A; the muted page is its own page with a plain list; a mute belongs to the matching copy only;
liked, shared and labelled entries are exempt like starred and kept; no count in the reader, the muted page
reached from Settings only, as a Settings page, overall or per term.

Claude's calls (overrule in review): every count leaves muted entries out; the muted page lists every muted
post, read or not and from every feed, so it agrees with the Settings count; Bluesky bare names match the
handle's first label; title + summary only; Words terms need a word edge at each end that is a letter or
digit; backup keeps terms and rebuilds matches.

## Left to the builder

- Exact batch sizes, the worker message and tick wiring for the backfill.
- Whether the handle is derived per match from `author_url` or stored as a column at arrival (if stored,
  existing rows need a migration backfill).
- The name of the per-surface predicate builder and the native twin.
- The exact limit on terms per user.
