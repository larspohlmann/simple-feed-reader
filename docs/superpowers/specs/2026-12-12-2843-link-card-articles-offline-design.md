# #2843 Offline: also store the articles behind link cards

## Intent

Social posts in Kept, such as Bluesky, Mastodon and Lemmy, often share a link. Their link cards open the linked page in the app's reader (`?link=`, `GET /api/reader?url&token`). Lars keeps such posts to read the linked article later, including offline. Today the sync stores only the post itself and each entry's own article, so opening a link card offline fails.

## Decided by Lars

- The offline sync also stores the articles behind link cards, for offline reading.

## Goals

- **Backend.** `GET /api/reader` accepts `?for=offline` and then spends the `offline_reader` budget (300 per 5 min), as `/api/entries/{id}/reader?for=offline` does (#2841). Any other value of `for` is a 400. Without `for`, the endpoint is unchanged.
- **What is stored.** For every Kept entry, store the reader article behind each link card: `entry.linkCards` plus each `thread` reply's `linkCard`. Only `http(s)` URLs that carry a `readerToken` are stored.
- **The store.**
  - A new IndexedDB store `linkArticles` (database version 3), keyed by `url`. Each record is `{ url, content: ReaderArticle, readerVersion, entryIds: number[] }`.
  - `entryIds` names the Kept entries that link the page. Unkeeping or removing an entry drops its id, and a record with no ids left is deleted, the same ownership rule that image summaries use.
  - "Delete offline copies" wipes the store.
  - Counts: link articles count towards nothing on the tiles. Their text is small.
- **The sync.**
  - Link articles download in the `articles` phase after the entries' own articles, through the same paced reader queue.
  - Progress and the ETA count them as articles.
  - A link article already stored and current (same reader version) is only claimed for the entry, not fetched again.
  - An extraction that fails (`status !== 'ok'`) is remembered as unextractable under the reader version for the session, like entry articles.
- **Reading.** `ReaderContentService.findLocal` serves a `SignedUrl` target from the stored link article first. The same account and stale-copy rules apply as for `OfflineReading.findArticle`, then the reader cache. "Reload" of a link article replaces the stored copy when one exists.
- **The sync mode rules are unchanged** (#2845): link articles are stored by every pass, whether automatic or Sync now.

## Non-goals

- Images inside link articles are not stored. They follow the online image path and show only while online.
- Links that are not cards (inline links in a post's text) are not stored.
- No change to which entries are Kept.

## Anti-goals

- A link card's article must never be stored for an entry that is no longer Kept.
- Another account's stored link articles must never be served.

## Constraints

- The iOS-client constraint holds: a query parameter on an existing JSON endpoint.
- Both database engines are unaffected, since the backend change is a rate-limiter choice only.
- An IndexedDB version bump must keep every existing store.

## Approaches

1. **A separate `linkArticles` store keyed by URL, with owner ids (picked).** The same page shared by two posts is stored once. Lookup by URL is direct.
2. **Nest the link articles inside each entry's record.** This duplicates pages shared by several posts and makes a lookup by URL a scan.
3. **Put them in the reader cache.** The cache has no ownership or wipe semantics and can be evicted. Rejected.

## Framework check

**Installed:** the Symfony rate limiter (`offline_reader` limiter already configured) and `#[MapQueryParameter]` with a regexp filter, as in `EntryReaderController`. On the frontend, the existing IndexedDB wrapper (`OfflineDatabase`). **Not installed:** nothing applies. An IndexedDB library (idb, Dexie) would replace the existing wrapper for one store, which is not worth a dependency.
