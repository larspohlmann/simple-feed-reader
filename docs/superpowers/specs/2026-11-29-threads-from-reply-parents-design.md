# Self-threads from parent entries (#2658)

## Intent

A self-thread is stored today as `thread_post` copies under its root entry. Where a continuation also arrives as
an entry of its own (a Mastodon profile RSS feed), it shows twice: inside the root's thread and as its own item
(449 entries on Strato). Copies also split state: a like, read mark, link card or language lands on either the
entry or the copy, never both.

After this change a thread is its root entry plus the entries that point at it as their parent, by entry id.
`thread_post` goes away, and so does the parent's web address that #2657 stored.

## Decisions (Lars)

- **Full model**: continuations become entries everywhere, hidden from every list and rendered inside their root.
- **The parent is an entry id**: `entry.parent_id`, a reference to the parent entry. No root column: the root
  is the end of the parent chain. It replaces `entry.reply_parent` (#2657's web address), which is refactored away.
- **A deleted root takes its continuations with it**, the whole chain.
- **All actions happen on the root**: read, save, like, label, delete. A continuation has no actions of its own,
  as a thread post has none today.
- **Every stored reply has a stored parent**: a timeline keeps a reply only when it continues its author's
  thread or answers the account (`MastodonTimelinePage::isShown`, `BlueskyTimelinePage`), so no "reply with an
  unknown parent" case is designed for. The retry of unresolved parents from the issue is dropped.

## Goals

- No continuation ever shows as its own item: entry lists, unread counts, search, saved searches, magazine,
  For you, Your stream, Trending, notifications, history.
- A thread renders exactly as today: the API's `thread` and `threadLength` keep their shape, so the frontend
  does not change.
- A continuation's link card, media and language live on its own entry.
- Deleting a root (retention, own-post deletion, post removal, feed removal, account wipe) deletes its chain.

## Non-goals

- Per-post actions inside a thread.
- Showing threads longer than today's cap (`SelfReplyChain::MAX_REPLIES` = 4 folded replies); `threadLength`
  still comes from `self_reply_count`, the network's full count.
- Replies from other people inside a thread.

## Anti-goals

- A continuation counted as unread, matched by a saved search, or listed on any surface.
- A continuation left behind without its root, which would surface as a fragment.

## Model

- `Entry` gains `parent` (`ManyToOne` to `Entry`, column `parent_id`, nullable, `ON DELETE CASCADE`, indexed).
  Where it lives (the `EntryDiscussion` embeddable, replacing `replyParent`, or `Entry` itself) is the
  builder's call within PHPMD's limits; `Discussion::$replyParent` and its wither go.
- **Continuation** := `parent_id IS NOT NULL`. Every reader surface filters `parent_id IS NULL`.
- Set `parent_id` only when the parent is stored in the **same feed** and has the same author. A reply that
  answers the account but whose parent is not stored keeps `parent_id` null and is an ordinary entry; For you's
  #2657 reply check moves to `parent_id IS NULL`, so such a reply can be recommended again (accepted: every
  stored reply has a stored parent, see Decisions).
- Thread order: `published_at`, then `id`.

## Ingestion

- **API timelines** (`TimelineSelfThreads`, `SelfThreadPlacement`): self-replies are no longer dropped from the
  page and folded as copies. They are ingested as entries like any other, and after the flush assigns ids each
  one gets `parent_id` = the stored entry its parent address names (in the page or already stored). Matching
  goes by the parent's address once, at ingest; from then on by id. `thread_post` positions are gone, so the
  placement logic reduces to "find the parent entry".
- **RSS** (`SelfThreadEnricher`): the thread fetched from the network creates continuation entries for the
  replies not stored yet, and links stored ones (the 449-duplicate case) by setting `parent_id`. A later RSS
  arrival of the same post is skipped by `EntryDeduplicator` (guid or url hash).
- `self_reply_count` keeps recording the network's count; `threadLength` reads it as today.
- **Side work skips continuations**: share-enrichment for self-threads (a continuation is never a root), saved
  search matching, Your stream, Trending, recommendation. Link-card enrichment and search indexing still run on
  a continuation (its card renders in the thread; search excludes continuations at query time).
- A continuation's link card raises the root's share kind to `Link`, as a thread post's card does today.

## Reading

- `EntryListRowEnricher` loads the continuations of a page's roots (one query by `parent_id IN`, repeated per
  level; at most `MAX_REPLIES` levels from timelines, possibly more from RSS) and their link cards, and hands
  them to `EntryJson` as today's `ThreadPostModel` rows.
- `ThreadPostJson` keeps its row shape (`url, publishedAt, html, text, media, linkCard`).
- `LinkLandingSql`'s "first root card" (`thread_post_id IS NULL`) becomes "card of a root entry".
- **Every surface**: the shared list conditions (`EntryScopePredicates`, `DuplicateCollapseDql`, the unread
  counts) gain `parent_id IS NULL`; repositories that build their own conditions (Trending, Your stream, saved
  searches, recommendation, history, notifications, subscription counts, export) each gain it. A test stores a
  thread and asserts no continuation appears on any surface.

## Deleting

- The FK cascades. **MySQL stops cascading after 15 levels**, and an RSS thread can be longer, so every delete
  path removes the chain explicitly, deepest first, before the root (`RowIds::delete` callers:
  `RetentionRepository`, `PostRemovalRepository`; and `LocalPostRemoval`, `ConfirmedDeletion`).
- Retention only selects roots; a continuation goes with its root, never before it.
- `OwnPostDeletion` takes the reply addresses from the continuation entries instead of `thread_post`.

## Saved copies

- `SavedPostRepository::copyCompanions` copies the continuation entries into the saved feed with `parent_id`
  remapped to the copies, and their link cards, instead of copying `thread_post` rows.

## Backup

- Continuations stay out of the backup, as thread posts are today ("A restored article shows its root post
  alone"). `docs/backup.md` and `BackupSchemaCoverageTest` lose the `ThreadPost`, `threadPost` and
  `discussion.replyParent` rows and gain `parent` as not backed up.

## Migration (MySQL and SQLite)

1. Add `parent_id` (+ index, FK).
2. Backfill from `reply_parent`: `parent_id` = the entry in the same feed whose `url_hash` matches the hash of
   `reply_parent` (same author). This links the 449 existing duplicates.
3. Each `thread_post` row with no matching entry in its root's feed becomes a continuation entry (guid = its
   url, content, media, published date, `parent_id` = the previous position's entry, or the root at position 1);
   its link card moves to the new entry.
4. Drop `link_card.thread_post_id`, `thread_post`, `entry.reply_parent`.

Strato today: 3,071 thread posts under 1,705 roots, at most 4 per root, 752 link cards on thread posts,
122,888 entries. `reply_parent` is not deployed yet, so on Strato the step-2 backfill runs on what #2657's
migration wrote from `thread_post` in the same deploy.

## Approaches considered

1. **Parent entry id (picked)**: one indexed column, cheap `IS NULL` list check, FK cascade on delete.
2. **Root column**: same list check, but a second fact to keep in step with the parent. Rejected by Lars: the
   root follows from the parent ids.
3. **Match the stored parent address at read time**: no id, but every list does a text join, and deletes need
   app code throughout. Rejected: the parent should be an id.
4. **Membership table** replacing `thread_post`: every list needs a `NOT EXISTS`, and the cascade removes only
   the membership row. Rejected.

## Left to the builder

- Where `parent` lives on `Entry` (entity vs. `EntryDiscussion`), within PHPMD.
- The guid of a continuation entry created from a fetched thread or a `thread_post` row, as long as a later RSS
  or timeline arrival of the same post deduplicates against it.
- The exact SQL of the migration per dialect.
