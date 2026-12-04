# Self-threads from parent entries (#2658) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A self-thread is its root entry plus the entries whose `parent_id` chains back to it; `thread_post` and
`entry.reply_parent` go away, and no continuation ever shows as its own item.

**Architecture:** `Entry` gains a nullable self-reference `parent` (`parent_id`, `ON DELETE CASCADE`). One
linking service sets it at ingest from the parent's web address (same feed, same author). Every reader surface
filters `parent_id IS NULL` through two shared helpers, mirroring `MutedEntryDql`/`MutedEntrySql`. The list
enricher loads each root's chain as today's `ThreadPostModel` rows, so the API shape and the frontend do not
change. Delete paths remove a chain deepest first; a migration turns `thread_post` rows into continuation entries.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine ORM (DQL + native SQL), MySQL + SQLite, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-11-29-threads-from-reply-parents-design.md`

## Global Constraints

- A **continuation** is an entry with `parent_id IS NOT NULL`. Thread order: `published_at`, then `id`.
- `parent_id` is set only when the parent is stored in the **same feed**, has the **same author**, and is not the
  entry itself or one of its own descendants.
- The API's `thread` (rows `url, publishedAt, html, text, media, linkCard`) and `threadLength`
  (`1 + selfReplyCount`) keep their shape; the frontend does not change.
- A thread renders at most `SelfReplyChain::MAX_REPLIES` (= 4) continuations: at each level the oldest child.
- `self_reply_count` keeps recording the network's count (`recordSelfReplyCount`, keeps the max), through
  `Entry::selectDiscussionCounts()`.
- All actions happen on the root; a continuation id answers 404 on every entry endpoint.
- MySQL stops cascading after 15 levels: every delete path removes a chain explicitly, deepest first.
- Continuations stay out of the backup.
- Migrations are performant on production MySQL (`entry` ~123k rows with large text columns, 3,071 thread posts,
  752 of their cards): no statement makes MySQL copy `entry`, and data moves set-based or in batches, never one
  query per entry row (Lars, 2026-12-04).
- House rules from `CLAUDE.md` apply: method verbs, no comments unless a reader would get the code wrong, PHPMD-clean
  touched files, queries only in `src/Repository`, `Response::HTTP_*`, `declare(strict_types=1)`.
- Gate cadence (#2525): per task, the tests covering the touched code plus `composer cs`/`composer stan` on the
  changed files. No full legs, no `infection:diff`, no `npm run check` until the pre-PR run. Foreground commands
  only: no background shells, no `until`/`sleep` loops.

## Review Focus

1. **A reply that arrives before its parent**, or a post delivered again on a later page: it is linked once both
   are stored and the page carrying the reply is ingested, never left listed twice. Pinned in Task 7
   (`testARedeliveredStoredReplyIsLinkedToItsParent`).
2. **A cycle or self-reference** (a post naming itself, A→B→A from a corrupt answer): the linker refuses it, no
   chain loops at read or delete time. Pinned in Task 5 (`testItRefusesTheEntryItselfAndItsDescendants`).
3. **The same post in two feeds** (a profile feed and a home timeline both subscribed): each feed links its own
   copies; a parent in another feed is never taken. Pinned in Task 5 (`testAParentInAnotherFeedIsNotTaken`).
4. **A chain longer than 15 levels** deleted by retention or post removal on MySQL: everything goes, deepest
   first. Pinned in Task 4 (`testItListsTwentyLevelsDeepestFirst`).
5. **A reply by someone else whose parent is stored** (a home timeline keeps replies to the account): it stays an
   ordinary, listed entry. Pinned in Task 5 (`testAnotherAuthorsReplyStaysARoot`).

---

### Task 1: `Entry::parent` and the schema

**Files:**
- Modify: `backend/src/Entity/Entry.php`
- Create: `backend/migrations/Version20261204120000.php`
- Test: `backend/tests/Entity/EntryParentTest.php`

**Interfaces:**
- Produces: `Entry::setParent(Entry $parent): void`, `Entry::getParent(): ?Entry`,
  `Entry::isBySameAuthorAs(Entry $other): bool`. Mapping: `#[ORM\ManyToOne(targetEntity: self::class)]`,
  `#[ORM\JoinColumn(name: 'parent_id', nullable: true, onDelete: 'CASCADE')]`, index `idx_entry_parent`.

- [ ] **Step 1: Write the failing tests** in `EntryParentTest`:
  - `testANewEntryHasNoParent`: `self::assertNull($entry->getParent())`.
  - `testSetParentKeepsIt`: after `$reply->setParent($root)`, `self::assertSame($root, $reply->getParent())`.
  - `testSameAuthorComparesAuthorUrlsWhenBothHaveOne`: two entries with `authorUrl` `https://m.example/@a` are the
    same author; `https://m.example/@b` is not, even with an equal display name.
  - `testSameAuthorFallsBackToTheNameAndTwoUnnamedEntriesMatch`: no author urls → names compare; two entries with
    no author at all (a profile RSS feed) are the same author.
- [ ] **Step 2: Run** `php bin/phpunit tests/Entity/EntryParentTest.php` — FAIL (undefined method).
- [ ] **Step 3: Implement** the mapping and the three methods on `Entry`. Entry has 14 fields; this makes 15,
  PHPMD's limit. `isBySameAuthorAs` compares `getAuthorUrl()` when both are non-null, else `getAuthor()`.
- [ ] **Step 4: Write the migration** (`Version20261204120000`, shape of `Version20261129210000`): MySQL, as
  separate statements so none copies the table: `ALTER TABLE entry ADD parent_id INT DEFAULT NULL` (instant),
  `CREATE INDEX idx_entry_parent ON entry (parent_id)` (in place), then FK `fk_entry_parent` → `entry(id)`
  `ON DELETE CASCADE` between `SET foreign_key_checks = 0` and `= 1`, as `Version20261120120000` adds
  `canonical_item_id`'s key (in place; the column holds only NULLs); SQLite `ALTER TABLE entry ADD COLUMN parent_id INTEGER
  DEFAULT NULL REFERENCES entry (id) ON DELETE CASCADE` plus the index (no table rebuild, so the FTS triggers stay).
  `down()` drops index, FK and column. Check MySQL's FK/index names against `doctrine:schema:validate` output.
- [ ] **Step 5: Run** the test (PASS), then on the SQLite dev db
  `bin/console doctrine:migrations:migrate --no-interaction && bin/console doctrine:schema:validate`, and the same
  in `docker compose exec php`. Expected: `[OK] The database schema is in sync with the mapping files.`
- [ ] **Step 6: Commit** `feat(#2658): give an entry its parent entry`.

### Task 2: Continuations leave the lists, counts, search and saved searches

**Files:**
- Create: `backend/src/Repository/ThreadRootDql.php`, `backend/src/Repository/ThreadRootSql.php`
- Modify: `EntryScopePredicates.php` (`applyList`, `applySearch`, `inSavedSearches`, `applyIds`),
  `DuplicateCollapseDql::buildSubscribedEntryQuery`, `EntryListRepository` (`getRowForUser`,
  `getOneSubscribedForUser`, `findCompletionRowsForUser`, `unreadMatchQueryBuilder`), `UnreadCountRepository::perSubscription`,
  `SubscriptionEntryCountRepository::forUser`, `EntryStateRepository` (`stateCountsQuery`, `readCountsByFeed`),
  `EntryShareRepository::countForUser`, `MutedEntryRepository::countHiddenByTermForUser`,
  `SubscriptionActivityRepository::countArrivalsPerDay`, `DatabaseSavedSearchMatcher::matchesInOneStatement`,
  `EntryMembershipSweepRepository::idsBetween` (all under `backend/src/Repository/` or the saved-search module)
- Test: `backend/tests/Repository/ContinuationListReadsTest.php`, `ContinuationCountsTest.php`,
  `backend/tests/Support/StoresThreads.php`

**Interfaces:**
- Produces: `ThreadRootDql::restrict(QueryBuilder $qb, EntryAliases $aliases): void`,
  `ThreadRootDql::buildRootOnly(string $entryAlias): string` (`'<alias>.parent IS NULL'`),
  `ThreadRootSql::buildRootOnly(string $entryAlias): string` (`'<alias>.parent_id IS NULL'`).
  Test trait `StoresThreads::persistThread(Feed $feed, int $continuations): array{0: Entry, 1: list<Entry>}`
  (root + chain, each continuation's parent the previous one), built on `MutesEntries::persistEntry`.

- [ ] **Step 1: Write the failing tests**, modelled on `MutedEntryListReadsTest` / `MutedEntryCountsTest`:
  one root with two continuations, all unread, in a subscribed feed.
  - Lists: `listForUser` (all, unread, the saved views through `applyView`, feed/tag scope) returns the root only;
    `listMutedForUser` after muting all three returns the root only; `searchForUser` for a word only the
    continuation holds returns nothing, on SQLite FTS and the LIKE path; `rowsByIdsForUser([root, cont])` returns
    the root; the duplicate attacher never offers a continuation as a copy.
  - Detail/actions: `getRowForUser($continuationId)` and `getOneSubscribedForUser($continuationId)` find nothing.
  - Counts: `perSubscription` unread is `1`; `SubscriptionEntryCountRepository::forUser` is `1`; state counts,
    share count, hidden-by-term count and arrivals-per-day count the root only.
  - Saved searches: a saved search matching a continuation-only word gets no membership row
    (`DatabaseSavedSearchMatcher`, `EntryMembershipSweepRepository::idsBetween`), and `listMembers` lists only roots.
- [ ] **Step 2: Run** `php bin/phpunit tests/Repository/ContinuationListReadsTest.php tests/Repository/ContinuationCountsTest.php` — FAIL.
- [ ] **Step 3: Implement** the two helpers and call them at each listed spot. Put the condition inside the scope
  closures and in `buildSubscribedEntryQuery`, not only on the outer query: an older continuation in a collapse
  semi-join would otherwise hide a listed copy.
- [ ] **Step 4: Run** the two tests plus `tests/Repository/MutedEntry*Test.php` and
  `tests/Controller/Api/EntryControllerTest.php` — PASS.
- [ ] **Step 5: Commit** `feat(#2658): keep continuations out of lists, counts, search and saved searches`.

### Task 3: Continuations leave curation, Trending, history, backup and the search engine

**Files:**
- Modify: `RecommendationCandidateRepository` (`poolScope` — `parent IS NULL` replaces the `replyParent` line;
  `forIds`, `span`), `RecommendationItemRepository::applyForYouCriteria`,
  `ReadingHistoryRepository` (`subscribedEntriesQueryBuilder`, `likedEntriesQueryBuilder`,
  `findInterestEntryIds`), `YourStreamEntryRepository::applyMembership`, `YourStreamSourceRepository::selectEntries`
  (and `findNewestEntries`, `findCandidates`), `TrendingEntryRepository` (`chunkAfter`, `activeFeedCount`),
  `TrendingStoryRepository` (`visibleStories`, `buildMemberCount`, `findOutletHeadlines`, `findCardHeadlines`),
  `TrendingStoryFollowRepository::newCount`, `TrendingStoryEntryListRepository` (`applyMembership`,
  `countSourcesAndShares`, `findSubscribedMemberJoins`), `EntryRepository::findForFeedAfterId` (backup walk),
  `backend/src/Service/Library/Search/EntryIndexer.php`
- Test: `backend/tests/Repository/ContinuationCurationReadsTest.php`, `ContinuationTrendingReadsTest.php`,
  `backend/tests/Service/Library/Search/EntryIndexerTest.php`

**Interfaces:**
- Consumes: `ThreadRootDql`, `ThreadRootSql`, `StoresThreads` (Task 2).
- Produces: `EntryIndexer::index()` skips continuations; `EntryIndexer::forget(list<int>)` is how a newly linked
  entry leaves the engine (Task 5 calls it).

- [ ] **Step 1: Write the failing tests** (models: `MutedEntryCurationReadsTest`, `MutedEntryTrendingReadsTest`,
  `MutedEntryMembershipReadsTest`):
  - For you: a continuation never enters `newestPool`, `forIds`, `span`, `listForYou`, `countForYou`; a stored
    **reply to another author's post** (no parent, a `discussion` with no reply parent) is in the pool again.
  - History: favorites/shared/liked/kept/viewed and interest ids skip a favorited, liked continuation.
  - Your stream: a continuation matching the stream's words gets no membership and no tally.
  - Trending: a continuation carrying the story's link card adds no member, source, headline or follow count.
  - Backup: `findForFeedAfterId` walks the root only.
  - Indexer: indexing `[root, continuation]` sends the root only.
- [ ] **Step 2: Run** them — FAIL.
- [ ] **Step 3: Implement** at each listed spot; native SQL through `ThreadRootSql::buildRootOnly`.
- [ ] **Step 4: Run** the new tests plus `tests/Repository/MutedEntry*Test.php`,
  `tests/Repository/TrendingEntryRepositoryTest.php`, `tests/Repository/RecommendationCandidateRepositoryTest.php` — PASS.
- [ ] **Step 5: Commit** `feat(#2658): keep continuations out of curation, trending, history and backup`.

### Task 4: Deleting a root deletes its chain, deepest first

**Files:**
- Create: `backend/src/Repository/ThreadChainRepository.php` (an `EntityRepository`-less `final` repository over
  `EntityManagerInterface`, or methods on `EntryRepository` if it stays PHPMD-clean — implementer's call)
- Modify: `PostRemovalRepository::deleteEntries`, `RetentionRepository` (`deleteUnprotectedEntries`, and the
  selections `idsPastBoundary`, `staleIdsPastBoundary`, `unsavedIdsInSavedFeed`, `findUnprotectedIds`,
  `rankBoundaryBeyond`, `deletablePastBoundary`: roots only), `SocialFeedRepository::unprotectedPostsAfter`,
  `backend/src/Service/Ingestion/Retention/EntryPruner.php` (tell the index about the chain too),
  `backend/src/Service/Social/Social/LocalPostRemoval.php` (the chain's guids are tombstoned with the root's)
- Test: `backend/tests/Repository/ThreadChainRepositoryTest.php`, `RetentionRepositoryTest.php`,
  `PostRemovalRepositoryTest.php`

**Interfaces:**
- Produces: `ThreadChainRepository::findDescendantIdsDeepestFirst(list<int> $rootIds): list<int>` — every
  descendant, one `parent IN (:ids)` query per level, the deepest level first; stops on an empty level.
  `ThreadChainRepository::findDescendantGuidsByFeed(list<int> $rootIds): array<int, list<string>>` (for tombstones).

- [ ] **Step 1: Write the failing tests**:
  - `testItListsTwentyLevelsDeepestFirst`: a 20-continuation chain → 20 ids, the last continuation first, the
    first continuation last.
  - `testABranchIsListedWithItsLevel`: two children of the root → both before nothing deeper; ids unique.
  - Retention: a root past the boundary with two continuations → all three deleted; a continuation is never
    selected on its own and does not count toward the keep limit (`rankBoundaryBeyond`).
  - Post removal: `deleteEntries([$rootId])` removes the chain; a tombstone exists for each continuation's guid.
- [ ] **Step 2: Run** them — FAIL.
- [ ] **Step 3: Implement**: `deleteEntries` and `deleteUnprotectedEntries` delete
  `[...findDescendantIdsDeepestFirst($ids), ...$ids]` in that order (chunked as today).
- [ ] **Step 4: Run** the three tests plus `tests/Service/Ingestion/Retention/` and
  `tests/Service/Social/Social/LocalPostRemovalTest.php` — PASS.
- [ ] **Step 5: Commit** `feat(#2658): delete a thread's chain with its root`.

### Task 5: The parent linker

**Files:**
- Create: `backend/src/Service/Social/Social/ThreadParents.php`
- Modify: `backend/src/Repository/EntryRepository.php` (lookup by url hash in a feed)
- Test: `backend/tests/Service/Social/Social/ThreadParentsTest.php` (kernel test, real repositories)

**Interfaces:**
- Consumes: `Entry::setParent`, `isBySameAuthorAs` (Task 1); `EntryIndexer::forget` (Task 3).
- Produces: `ThreadParents::linkToParent(Entry $entry, string $parentUrl): bool` — true when it set the parent.
  It finds the parent with `EntryRepository::findOneInFeedByUrlHash(Feed $feed, string $urlHash): ?Entry`
  (hash with the same function `EntryLocation` uses), refuses a different author, the entry itself, an entry
  that already has a parent, and a parent whose ancestor chain contains the entry. On success it walks to the
  root, records the chain depth with `$root->selectDiscussionCounts()->recordSelfReplyCount($depth)`, raises the
  root's share kind to `ShareKind::Link` when the entry's is `Link` and the root's is null, and forgets the
  entry in the search index. No flush.

- [ ] **Step 1: Write the failing tests**:
  - `testItLinksAReplyToItsParentInTheSameFeed`: true, `getParent()` is the parent.
  - `testAParentInAnotherFeedIsNotTaken`: same url stored only in another feed → false.
  - `testAnotherAuthorsReplyStaysARoot` → false, parent null.
  - `testItRefusesTheEntryItselfAndItsDescendants`: parent url = own url → false; A's parent B, then linking B to
    A → false.
  - `testTheRootCountsTheChainDepth`: root ← c1 ← c2, linking c2 → root `getSelfReplyCount()` is `2`; a root
    already holding `5` keeps `5`.
  - `testALinkedCardRaisesTheRootsShareKind`: continuation `ShareKind::Link`, root null → root `Link`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Social/Social/ThreadParentsTest.php` — FAIL.
- [ ] **Step 3: Implement** `ThreadParents` and the repository lookup.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(#2658): link a reply to its stored parent entry`.

### Task 6: Reading a thread from its entries

**Files:**
- Modify: `ThreadChainRepository` (Task 4), `backend/src/Service/Library/EntryList/EntryListRowEnricher.php`
  (`ThreadPostRepository` → `ThreadChainRepository`)
- Test: `ThreadChainRepositoryTest.php`, `EntryListRowEnricherTest.php`, `backend/tests/Http/EntryJsonTest.php`

**Interfaces:**
- Produces: `ThreadChainRepository::findChainsByRootIds(list<int> $rootIds): array<int, list<ThreadPostModel>>`
  — by root id, at most `SelfReplyChain::MAX_REPLIES` rows, each level's oldest child (`published_at`, then
  `id`), each row's `linkCard` the continuation's first card (`LinkCardRepository::contentsByEntryIds`).
  `ThreadPostModel` and `ThreadPostJson` keep their shapes.

- [ ] **Step 1: Write the failing tests**:
  - `testAChainReadsOldestChildPerLevel`: root with children c1 (older) and b1 (newer), c1 ← c2 → rows `[c1, c2]`.
  - `testTheChainStopsAtFourRows`: 6 levels → 4 rows.
  - `testEachRowCarriesItsOwnCard`: c1 with a card, c2 without → `linkCard` set on row 1 only, `null` on row 2.
  - `testARowCarriesUrlDateHtmlAndMedia` from the continuation entry.
  - Enricher: a page of two roots, one with a chain → `threadPosts` filled for that one, `[]` for the other.
- [ ] **Step 2: Run** them — FAIL.
- [ ] **Step 3: Implement**: one query per level over `parent IN (:ids)`, then one card query.
- [ ] **Step 4: Run** the three files plus `tests/Controller/Api/EntryControllerTest.php`,
  `tests/Repository/LinkCardRepositoryTest.php`, `tests/Repository/TrendingEntryRepositoryTest.php` — PASS.
- [ ] **Step 5: Commit** `refactor(#2658): read a thread from its continuation entries`.

### Task 7: Timelines ingest self-replies as entries

**Files:**
- Modify: `ParsedEntryModel` (the parent address moves from `Discussion` to its own `?string $parentUrl`, wither
  `withParentUrl()`, never persisted), `MastodonStatusEntry`, `MastodonTimelinePage`, `MastodonReplyParents`,
  `TimelinePageModel` (`withReplyParents` → `withParentUrls`; `unresolvedReplyParents` → `unresolvedParentIds`),
  `BlueskyTimelinePage`, `IncomingPageStore`, `IncomingFeedModel`, `StoredEntryRefresher` (drops its
  `withReplyParent` line), `ShareEnrichmentQueue::queueOne` (a continuation is never queued `SelfThread`)
- Delete: `TimelineSelfThreads`, `Pass/SelfThreadPlacement`, `Model/TimelineSelfReplyModel`,
  `Model/TimelineThreadsModel`, `Model/TimelinePlanModel`, `Model/PlacedSelfReplyModel`, their tests
  (`TimelineSelfThreadsTest`, `SelfThreadPlacementTest`, `MastodonSelfThreadFoldTest`); `TimelinePageModel::$selfReplies`
- Test: `backend/tests/Service/Ingestion/Refresh/FeedOutcomePersisterTimelineTest.php`,
  `FeedOutcomePersisterBlueskyTest.php`, `MastodonTimelinePageTest.php`, `BlueskyTimelinePageTest.php`

**Interfaces:**
- Consumes: `ThreadParents::linkToParent` (Task 5); thread rendering (Task 6).
- Produces: `IncomingPageStore::store()` order: refresh stored, ingest, settle (queue), flush, **link every page
  entry with a `parentUrl` that has no parent yet — created or already stored — then flush**, `arrived->settle`
  over the created roots only, share enrichment. `FeedRefreshResultModel::fetched()` counts created roots only.

- [ ] **Step 1: Rewrite the tests** (keep the existing cases that still describe behaviour; rename the fold ones):
  - Page builders: a self-reply stays in `parsed->entries` with `parentUrl` = its parent's web address; nothing is
    split out; a reply whose parent is off the page keeps the server id in `unresolvedParentIds`
    (Mastodon) until `MastodonReplyParents` resolves it.
  - `testAPageThreadIsStoredAsLinkedEntries`: root + 2 self-replies on one page → 3 entries, continuation parents
    root then c1; the list API (`EntryControllerTest`-style or `listForUser`) shows one entry whose `thread` has
    2 rows and `threadLength` 3.
  - `testAReplyToAStoredRootIsLinkedOnALaterPage`.
  - `testARedeliveredStoredReplyIsLinkedToItsParent`: the reply is stored first as a root (parent absent), the
    parent arrives on a later page together with the reply again → the reply gets its parent.
  - `testAFifthContinuationIsStoredButNotRendered`: 6-post thread → 6 entries, `thread` has 4 rows,
    `threadLength` 6.
  - `testAContinuationsCardIsItsOwnAndRaisesTheRoot`: the reply's known card lands on the continuation entry,
    root share kind `Link`.
  - The refresh result counts the root only.
- [ ] **Step 2: Run** the four test files — FAIL.
- [ ] **Step 3: Implement**; delete the listed classes.
- [ ] **Step 4: Run** the four files plus `tests/Service/Social/Mastodon/`, `tests/Service/Social/Bluesky/`,
  `tests/Service/Ingestion/` — PASS.
- [ ] **Step 5: Commit** `refactor(#2658): store timeline self-replies as linked entries`.

### Task 8: RSS threads, Bluesky parents, own-post deletion and saved copies

**Files:**
- Create: `backend/src/Service/Social/Social/Factory/ContinuationEntryFactory.php`
- Modify: `SelfThreadFolder` (folds into continuation entries), `SelfThreadEnricher` (`settle`, `foldThread`),
  `PostEnricher` (Bluesky: `linkToParent` replaces `withReplyParent`), `OwnPostDeletion::requireReplyUrls`,
  `SavedPostRepository::copyCompanions`, `EntryLinks` (drop `attachToThreadPost`)
- Delete: `Factory/ThreadPostFactory.php` and its test
- Test: `SelfThreadEnricherTest.php`, `SelfThreadFolderTest.php`, `PostEnricherTest.php`, `OwnPostDeletionTest.php`,
  `SavedPostRepositoryTest.php`, `tests/Support/SelfThreadEnrichers.php`

**Interfaces:**
- Consumes: `ThreadParents::linkToParent` (Task 5), `ThreadChainRepository` (Tasks 4, 6).
- Produces:
  - `ContinuationEntryFactory::build(Entry $parent, EntryCommentModel $reply): Entry` — feed and author of the
    parent, guid and url = `$reply->url`, title `''`, created now, effective date the reply's `publishedAt` in
    UTC (else now), text `$reply->html`, media `$reply->embeds->media`, parent set. Builds, never persists.
  - `SelfThreadFolder::fold(Entry $root, SelfReplyChainModel $chain): void` — for each reply in order: a stored
    entry in the feed with the reply's url is linked (`linkToParent`), else a continuation is built and
    persisted and its card attached with `EntryLinks::attach()`; the next reply's parent is this one. A reply
    without a url ends the fold. Records `$chain->replyCount` on the root.
  - `ThreadChainRepository::findDescendantUrlsDeepestFirst(Entry $root): list<?string>` (own-post deletion).
  - `ThreadChainRepository::hasContinuations(Entry $root): bool` (replaces `ThreadPostRepository::hasAnyFor`).

- [ ] **Step 1: Write the failing tests**:
  - Enricher: `testAStoredReplyIsLinkedInsteadOfCopied` (the 449-duplicate case: root and c1 stored from RSS,
    thread `[c1, c2]` → c1 linked, c2 created, 3 entries in the feed, list shows one);
    `testAReplyProcessedFirstLinksToItsStoredParentAndFoldsNothing` (its `parseParent` answer names a stored
    entry); `testAContinuationsRowIsDroppedUnread` (a row for an entry that has a parent fetches nothing);
    `testALaterRssArrivalOfACreatedContinuationIsSkipped` (ingest a feed item with c2's url → no new entry).
  - Folder: a reply without a url ends the fold; a reply's card lands on its continuation, root share kind `Link`.
  - Bluesky `PostEnricher`: a reply whose parent is stored in the feed by the same author is linked.
  - `OwnPostDeletion`: network deletes go chain deepest first, then the root; a continuation without a url
    still refuses with `SocialPostRefusedException('A reply in the thread has no address.')`.
  - `copyCompanions`: a saved copy of a root with two continuations holds two continuation copies in the saved
    feed, parents remapped to the copies, each with its card.
- [ ] **Step 2: Run** the six test files — FAIL.
- [ ] **Step 3: Implement**; delete `ThreadPostFactory`.
- [ ] **Step 4: Run** the six files plus `tests/Service/Social/`, `tests/Controller/Api/EntryCompletionControllerTest.php` — PASS.
- [ ] **Step 5: Commit** `refactor(#2658): fold fetched threads into continuation entries`.

### Task 9: Migrate `thread_post` away

**Files:**
- Create: `backend/migrations/Version20261204130000.php`, `backend/tests/Migrations/Version20261204130000Test.php`
- Delete: `Entity/ThreadPost.php`, `Entity/ThreadPostContent.php`, `Repository/ThreadPostRepository.php`, their tests
- Modify: `LinkCard` (no `threadPost`; constructor loses its 4th parameter), `LinkCardRepository`
  (`appendToThreadPost` gone; `contentsByEntryIds` drops `card.threadPost IS NULL`), `LinkLandingSql::FIRST_ROOT_CARD`
  → `FIRST_CARD` (the entry's own first card; its four users read roots only after Tasks 2–3), `Discussion` (`$replyParent`, `withReplyParent` gone), `EntryDiscussion` (`reply_parent` column gone),
  `docs/backup.md` (§6.1 loses `ThreadPost`; §6.3 loses `discussion.replyParent` and `threadPost`, gains
  `parent`; `discussion.selfReplyCount`'s reason names continuation entries), `tests/Support/BackupFieldDeclarations.php`
  (`Entry::parent` in `NOT_BACKED_UP`: "A continuation stays out of the file; a restored article shows its root
  post alone (#2658)."), `BackupSchemaCoverageTest` if it names them

**Interfaces:**
- Consumes: the `parent_id` column (Task 1).

- [ ] **Step 1: Write the failing migration test** (pattern: `Version20261120120000Test`, both platforms it
  covers):
  - `testAStoredDuplicateIsLinked`: root R, thread posts at 1 (url U1) and 2 (U2), an entry in R's feed with
    url U1 → after `up()`, that entry's `parent_id` = R, a new entry with url/guid U2 has `parent_id` = the U1
    entry, `thread_post` is gone.
  - `testAThreadPostWithoutAnEntryBecomesOne`: content, media, published date and the post's link card move to
    the new entry; the root keeps its own cards.
  - `testAReplyParentInTheFeedIsLinked`: an entry whose `reply_parent` hashes to another entry's `url_hash` in the
    same feed (same author) gets that `parent_id`; one in another feed does not.
  - `testANullUrlThreadPostEndsItsChain`: positions after it are dropped with it.
  - `testDownIsRefused`: `down()` throws (irreversible: the copies are gone).
  - `testItLinksAndCreatesInBatches`: 50 roots × 4 thread posts migrate with a bounded number of statements
    (count the `addSql`/executed queries; the bound must not grow with the row count).
- [ ] **Step 2: Run** `php bin/phpunit tests/Migrations/Version20261204130000Test.php` — FAIL.
- [ ] **Step 3: Implement** the migration, set-based: read the `thread_post` rows (3k) and the entries with a
  `reply_parent` once, compute url hashes in PHP with the same normalizer ingest uses, then write in batches —
  one pass per position (at most 4): a multi-row `UPDATE … SET parent_id = CASE id …` for matched entries, a
  multi-row `INSERT` for new ones, then one `UPDATE link_card … JOIN` per position for their cards. Every lookup
  hits an index (`uniq_entry_feed_guid`, `idx_entry_url_hash`); drops use one `ALTER TABLE` per table, and
  dropping `entry.reply_parent` must not copy the table (`ALGORITHM=INSTANT` on MySQL 8.0.29+; check the
  server version Docker and Strato run, and if INSTANT is unavailable leave the column dropped by a later
  deploy's migration instead of copying 123k rows now — record which). Steps: (1) backfill from `reply_parent`; (2) per `thread_post` row in
  `entry_id, position` order: link the matching entry in the root's feed by `url_hash`, else insert one (guid =
  url, title `''`, the root's author and feed, created/effective = `published_at` or the root's), its parent the
  previous position's entry or the root, and move its `link_card` rows (`entry_id` = new entry, position from 1);
  (3) drop `link_card.thread_post_id`, `thread_post`, `entry.reply_parent`. Use the platform's url hash function
  as `EntryLocation` stores it; on SQLite rebuild no table (keeps `EntrySearchIndex` triggers) or call
  `EntrySearchIndex::install()` if one is rebuilt.
- [ ] **Step 4: Remove** the entities, repository and fields listed above; update backup docs and declarations.
- [ ] **Step 5: Run** the migration test, `tests/Service/Operations/Backup/`, `tests/Repository/LinkCardRepositoryTest.php`,
  then migrate the SQLite and Docker MySQL dev databases and `doctrine:schema:validate` on both — PASS / in sync.
- [ ] **Step 6: Commit** `refactor(#2658): turn thread posts into continuation entries and drop them`.

### Task 10: One cross-surface pin

**Files:**
- Test: `backend/tests/Controller/Api/EntryControllerThreadTest.php`

- [ ] **Step 1: Write the test** (model: `EntryControllerMutedTest`): ingest a Mastodon timeline page with a root
  and two self-replies through the persister, then over the API: list, unread count, search for a
  continuation-only word, saved search, Your stream, For you, Trending (story with the continuation's card),
  history after liking the root, detail of a continuation id (`Response::HTTP_NOT_FOUND`) — no continuation
  appears anywhere; the root's `thread` has 2 rows. Delete the root's feed → no entry left.
- [ ] **Step 2: Run** it — PASS (no implementation; a FAIL names a surface a task missed: fix it there).
- [ ] **Step 3: Commit** `test(#2658): pin that no surface lists a continuation`.
