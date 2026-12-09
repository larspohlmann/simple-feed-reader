# List cache: every write declares its effect (#2807) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every unsafe `/api/` route declares its list-cache effect, so a write that changes nothing on a cached page leaves every page a hit, read-state writes (copies included) patch pages in place, per-reader writes stop setting the install-wide content token, and the views a write did break are rebuilt after an early response.

**Architecture:** A method attribute `#[ListCacheEffect(ListCacheWriteEffect::…)]` on each write action, enforced by a router test. `ListCacheInvalidationListener` reads it on `kernel.controller` into a request-scoped holder (`DeclaredWrites`, `ResetInterface`), which `ListContentWrites` consults to keep per-reader tables off the content token and which `ReaderWrites` uses to note views that went stale. Services whose effect only they know record through `ReaderWrites` (read states with copies, mute exemptions, entry deletions). One decision, `CurrentListPages::findCurrentPage`, serves reads and drives a new stale-only rebuild used by the dirty path and by `kernel.terminate`.

**Tech Stack:** PHP 8.5, Symfony 8.1 (HttpKernel controller attributes, `kernel.terminate`, `ResetInterface`), Doctrine DBAL/ORM on MySQL 8.4 and SQLite, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-10-list-cache-write-effects-design.md` (approved, binding). Route evidence: `docs/superpowers/plans/2026-12-10-list-cache-write-effects-routes.md`. Read both before any task.

## Global Constraints

- **A wrong `None` is worse than a needless miss**: any doubtful route is `ReaderWide`; a service in doubt records `ReaderWide`.
- **Nothing is rebuilt inside a write unless `EarlyResponseInterface::allowsWorkAfterResponse()` is true**; Strato's write requests get no slower.
- **Domain code knows no HTTP** (`DomainKnowsNoHttpRule`): services record through `ReaderWrites`/`MuteExemptionWrites` (`Service/Library/ListCache`), never through request attributes. `DeclaredWrites` holds no `Request`.
- **Queries live in `src/Repository`**; every new query runs on MySQL and SQLite (both production engines) and uses an existing index; no new index, no migration.
- **One threshold constant:** `ReaderWrites::MAX_PATCHED_STATES = 500`. A single `recordReadStates` call with more states records `ReaderWide` instead.
- **`UserChangeKind::ReaderWide` keeps the stored value `'unclassified'`** (no migration, no data change).
- **Both stores and Off:** with Off, `user_change` recording still happens and every rebuild is a no-op.
- **Naming:** CLAUDE.md verb table (`find…` null when absent, `has…`/`is…` bool, `record…`/`note…` as the tree already uses); no `of…`/`…Of`; role folders per `docs/architecture.md` §10; `Response::HTTP_*`, never a literal status.
- **No comments** unless a future reader would get the code wrong without one; one line. Exception the spec pins: the three `None` routes `api_entries_complete`, `api_admin_retention_update`, `api_me_delete` carry a one-line reason.
- **No PHPStan ignores, baselines, or edits under `backend/tests/PhpStan`.** Every touched `src` file PHPMD-clean (`vendor/bin/phpmd analyze <file>`); no count-driven splits.
- **Commits:** `type(#2807): lower-case summary`, no attribution lines. Before each commit run `git status --short; git branch --show-current`; commit only on `feature/2807-list-cache-write-effects`, staging only the task's files (the checkout is shared).
- **Gate cadence per task** (CLAUDE.md #2525): only the task's covering tests (`php bin/phpunit <files>` natively; a repository test with a new query also in Docker: `docker compose exec -T php php bin/phpunit <file>`), `vendor/bin/phpcs <changed files>`, `vendor/bin/phpstan analyse --memory-limit=1G <changed files>`, `vendor/bin/phpmd analyze <changed src files>`. No full legs, no `infection:diff`, no `composer perf` until the pre-PR run. Foreground commands only.

## Review Focus

- **A declared route that answers non-2xx after committing per-reader rows** (`EntryStateUpdater::apply` flushes, spreads, then `deleteIfUnprotected` throws; a label attach that fails after the insert): the caller's pages must miss (`ReaderWide` recorded) and the content token must stay unset. Pinned in Task 7 (`testAFailedDeclaredWriteAfterAReaderTableWriteRecordsReaderWide`, `testAFailedDeclaredWriteWithoutAReaderTableWriteRecordsNothing`).
- **`mark-read-batch` with ids the reader does not follow** (another reader's entries, deleted ids; `findExistingIds` keeps foreign ones and `spreadToItemCopies` then marks the reader's own copies of their items): no row of the reader's page may stay stale and no foreign id may break the patch. Pinned in Task 3 (`testABatchWithAForeignEntryPatchesTheReadersOwnCopy`).
- **The test stub vs the real early response**: `StubEarlyResponse` answers `true` by default and the container is rebuilt per `KernelBrowser` request, so a functional test sees the FPM path; the CLI and Strato (`FastCgiEarlyResponse`, no `fastcgi_finish_request`) see `false`. The Strato path must only mark the reader dirty and rebuild nothing in the request. Pinned in Task 9 (`testWithoutAnEarlyResponseAReaderWideWriteOnlyMarksTheReaderDirty`, direct listener call with the stub set to `false`).
- **Off store**: recording continues, `DeclaredWrites` still keeps per-reader writes off the token, and the terminate rebuild is a no-op that throws nothing. Pinned in Task 9 (`testOffStillRecordsAndRebuildsNothingAfterTheResponse`).
- **SQLite vs MySQL for the new queries** (`MutedEntryRepository::hasMutedEntryOrItemCopy`, `::hasMutedWithLabel`, `EntryReadMarkRepository`'s copy-id select): same answers on both engines, index-backed (`muted_entry` primary key, `idx_entry_canonical_item`, `entry_label` primary key). Pinned by running Task 3's and Task 5's repository tests natively and in Docker MySQL; plans are checked once by the pre-PR `composer perf` (MarkRead scenario).

---

## File Structure

**Created**
- `backend/src/Controller/Attribute/ListCacheEffect.php` — the method attribute.
- `backend/src/Service/Library/ListCache/Model/ListCacheWriteEffect.php` — the enum.
- `backend/src/Service/Library/ListCache/Model/ListRebuildReach.php` — enum `AllViews`, `StaleViews`.
- `backend/src/Service/Library/ListCache/DeclaredWrites.php` — request-scoped holder (`ResetInterface`).
- `backend/src/Service/Library/ListCache/MuteExemptionWrites.php` — records `ReaderWide` when an exemption change touches a muted entry.
- `backend/src/Service/Library/ListCache/CurrentListPages.php` — the one hit/patch/miss decision.
- Tests: `tests/Controller/Attribute/ListCacheEffectTest.php`, `tests/Service/Library/ListCache/ReaderWritesTest.php`, `tests/Service/Library/ListCache/MuteExemptionWritesTest.php`, `tests/Service/Library/ListCache/DeclaredWritesTest.php`, `tests/Service/Library/ListCache/ListPageRebuilderTest.php`, `tests/Service/Library/Reading/EntrySharesTest.php`, `tests/Service/Library/Label/EntryLabelingTest.php`, `tests/Controller/Api/ListCacheWriteEffectsTest.php`.

**Modified**: every controller file that holds one of the 149 write actions; `ListCacheInvalidationListener`; `ReaderWrites`; `ListContentWrites`; `ListPageRebuilder`; `CachedEntryListPages`; `UserChanges`, `UserChangeRepository`, `App\Enum\UserChangeKind`; `EntryReadMarkRepository`, `CopySelection`, `MutedEntryRepository`; `CopyReadStatePropagator`, `EntryReadMarker`, the six scope mark-read services, `EntryStateUpdater`, `Model/EntryStateChangeModel`, `EntryShares`, `EntryLiking`, `DiscussionVotes`, `EntryLabeling`, `LabelEditor`; `docs/list-cache.md`; tests that build these by hand (`DiscussionVotesTest`, `RestoreEntryLoaderTest`, `CachedEntryListPagesTest`, `ListCacheContractTestCase`, `ListCacheWarmCommandTest`) and tests that name `Unclassified`.

## Pinned values

| Name | Value |
|---|---|
| `ListCacheWriteEffect` cases | `None`, `ReadState`, `RecordedByService`, `ReaderWide`, `Refresh` (pure enum, no backing) |
| `UserChangeKind::ReaderWide` | `'unclassified'` (renamed case, stored value kept) |
| `ReaderWrites::MAX_PATCHED_STATES` | `500` |
| `ListCacheInvalidationListener::REBUILD_SECONDS` | `300` (unchanged; reused for the stale rebuild) |
| `ListContentWrites::SHARED_TABLES` | `canonical_item`, `entry`, `entry_category`, `feed`, `lemmy_post`, `link_card`, `saved_entry_origin`, `share_enrichment`, `shared_link` |
| `ListContentWrites::READER_TABLES` | `discussion_vote`, `entry_label`, `entry_share`, `entry_state`, `label`, `muted_entry`, `network_exclusion`, `social_account`, `social_feed`, `social_like`, `subscription`, `subscription_tag`, `tag` (each verified against its entity: a `user`/`socialAccount` owner column, or owned through `label`/`subscription`) |
| Copy flags recorded per `CopyReadChange` | `Read` → hidden `true`, viewed `false`; `Unread` → `false`, `false`; `Viewed` → `true`, `true`; `Unviewed` → `null`, `false` (what `EntryReadMarkRepository::buildFlagColumns` writes) |

### The classification (Task 1)

Every route not listed here is `None`.

| Effect | Routes |
|---|---|
| `ReadState` (1) | `api_entries_mark_read_batch` |
| `RecordedByService` (15) | `api_entries_for_you_mark_read`, `api_entries_search_mark_read`, `api_entries_saved_searches_mark_read`, `api_entries_saved_search_one_mark_read`, `api_entries_trending_story_mark_read`, `api_entries_your_stream_mark_read`, `api_entries_state`, `api_entries_like`, `api_entries_unlike`, `api_entries_vote`, `api_entries_repost`, `api_entries_social_quote`, `api_entry_labels_attach`, `api_entry_labels_detach`, `api_labels_delete` |
| `ReaderWide` (24) | `api_entries_mark_read`, `api_entries_delete_post`, `api_muted_terms_create`, `api_muted_terms_delete`, `api_exclude_network`, `api_include_network`, `api_onboarding_subscribe`, `api_opml_import`, `api_me_social_accounts_import`, `api_me_social_accounts_connect_bluesky`, `api_me_social_accounts_connect_mastodon`, `api_me_social_accounts_connect_lemmy`, `api_me_social_accounts_disconnect`, `api_account_restore_start`, `api_account_restore_entries`, `api_subscriptions_create`, `api_subscriptions_update`, `api_subscriptions_move`, `api_subscriptions_bulk_update`, `api_subscriptions_bulk_unsubscribe`, `api_subscriptions_delete`, `api_subscriptions_search_query`, `api_tags_update`, `api_tags_delete` |
| `Refresh` (1) | `api_refresh` |
| `None` (108), three with a reason comment | `api_entries_complete` (shared content only; the content token rebuilds every reader), `api_admin_retention_update` (stores windows; the sweep deletes later and sets the content token), `api_me_delete` (`ListCacheAccountRemovalListener` forgets the reader) |

`api_entries_state` sits in both the spec's `ReadState` and `RecordedByService` rows; one route carries one attribute, so it is `RecordedByService` and `EntryStateUpdater` records the entry's own read flags too (Task 5). `api_refresh` gets its own case instead of a special route match.

---

### Task 1: The declaration, its router test, and the classification of all 149 routes

**Files:**
- Create: `backend/src/Controller/Attribute/ListCacheEffect.php`, `backend/src/Service/Library/ListCache/Model/ListCacheWriteEffect.php`
- Modify: every write action under `backend/src/Controller/Api/` and `backend/src/Controller/Admin/` named in the route table (`docs/superpowers/plans/2026-12-10-list-cache-write-effects-routes.md`, "action" column)
- Test: `backend/tests/Controller/Attribute/ListCacheEffectTest.php`

**Interfaces:**
- Produces: `#[\Attribute(\Attribute::TARGET_METHOD)] final readonly class ListCacheEffect { public function __construct(public ListCacheWriteEffect $effect) }`; `enum ListCacheWriteEffect { case None; case ReadState; case RecordedByService; case ReaderWide; case Refresh; }`.

- [ ] **Step 1: Write the failing test** (`final class ListCacheEffectTest extends KernelTestCase`)

```php
// Unsafe = methods empty, or any method outside GET/HEAD/OPTIONS/TRACE; path starts with '/api/'.
// _controller 'Class::method' (or 'Class' => '__invoke') resolved to \ReflectionMethod; attributes read from the method only.
public function testEveryUnsafeApiRouteDeclaresExactlyOneListCacheEffect(): void
{
    self::assertSame([], $this->collectRoutesWithoutExactlyOneEffect()); // list of route names, so the failure names them
    self::assertCount(149, $this->collectUnsafeApiRoutes());
}

public function testTheDeclaredEffectsMatchTheClassification(): void
{
    // EXPECTED: const array<string, ListCacheWriteEffect> of the 41 non-None routes in the plan's table
    foreach ($this->collectUnsafeApiRoutes() as $name => $method) {
        self::assertSame(self::EXPECTED[$name] ?? ListCacheWriteEffect::None, $this->readEffect($method), $name);
    }
}
```

- [ ] **Step 2: Run it to see it fail** — `php bin/phpunit tests/Controller/Attribute/ListCacheEffectTest.php`; expected FAIL listing all 149 route names (class `ListCacheEffect` missing first).
- [ ] **Step 3: Create the enum and the attribute**, then annotate every write action per the classification table (`#[ListCacheEffect(ListCacheWriteEffect::…)]` directly above `#[Route]`). Re-check each listed route against its service per the route-table evidence; a route whose evidence disagrees with the table goes `ReaderWide` and is reported in the commit message. The three reasoned `None` routes carry their one-line comment (text in the table). The listener is not touched in this task.
- [ ] **Step 4: Prove the guard** — delete the attribute from `TagController`'s `api_tags_reorder` action, run the test, expect FAIL naming `api_tags_reorder`; restore it.
- [ ] **Step 5: Run to pass** — same command; expected PASS. `vendor/bin/phpcs` and `vendor/bin/phpstan analyse --memory-limit=1G` on `src/Controller` and the new files.
- [ ] **Step 6: Commit** — `feat(#2807): every api write declares its list cache effect`.

---

### Task 2: `ReaderWide` replaces `Unclassified`; the patch threshold

**Files:**
- Modify: `backend/src/Enum/UserChangeKind.php`, `backend/src/Repository/UserChangeRepository.php`, `backend/src/Service/Foundation/UserChanges/UserChanges.php`, `backend/src/Service/Library/ListCache/ReaderWrites.php`, `backend/src/EventListener/ListCacheInvalidationListener.php` (call the renamed method only)
- Modify (rename references): `tests/Service/Foundation/UserChanges/UserChangesTest.php`, `tests/Service/Foundation/UserChanges/Model/UserChangeLogModelTest.php`, `tests/Service/Library/ListCache/EntryListPages/CachedEntryListPagesTest.php`, `tests/Service/Library/ListCache/ListCacheUpkeepTest.php`, `tests/Service/Library/ListCache/Contract/ListCacheContractTestCase.php`, `tests/Service/Operations/Worker/Handler/RebuildListPagesHandlerTest.php`, `tests/EventListener/ListCacheInvalidationListenerTest.php`, `tests/Migrations/Version20261114160000Test.php`, `tests/Performance/Scenario/UserChangeScenarioTest.php`
- Test: `backend/tests/Service/Library/ListCache/ReaderWritesTest.php` (new, `DbTestCase` + `SeedsUsers` + `ReadsListCacheServices`)

**Interfaces:**
- Produces: `UserChangeKind::ReaderWide = 'unclassified'`; `UserChangeRepository::insertReaderWide(int $userId, \DateTimeImmutable $createdAt): void`; `UserChanges::recordReaderWide(int $userId): void`; `ReaderWrites::MAX_PATCHED_STATES = 500`; `ReaderWrites::recordReaderWide(int $userId): void` (renamed `recordOtherWrite`: records and marks the reader dirty); `ReaderWrites::recordReadStates(int $userId, list<RecordedEntryStateModel> $states): void` (more than 500 → `recordReaderWide`; any state with `isHidden === false` also marks the reader dirty).

- [ ] **Step 1: Write the failing tests**

```php
public function testUpToTheThresholdReadStatesAreRecordedAsEntryStates(): void
{   // 500 states (ids 1..500, hidden true) → 500 changes, all EntryState; reader not dirty
}
public function testAboveTheThresholdOneReaderWideChangeIsRecordedInstead(): void
{   // 501 states → kinds === [UserChangeKind::ReaderWide]; marks()->takeDirtyUsers() === [$userId]
}
public function testAMarkUnreadMarksTheReaderDirty(): void
{   // [new RecordedEntryStateModel(7, false, null)] → one EntryState change; takeDirtyUsers() === [$userId]
}
public function testRecordingReaderWideMarksTheReaderDirty(): void
{   // kinds === [ReaderWide]; takeDirtyUsers() === [$userId]
}
// UserChangesTest: rename testRecordedChangesComeBackInOrderAfterTheStamp's unclassified record to recordReaderWide; assert stored kind column === 'unclassified'.
```

- [ ] **Step 2: Run to fail** — `php bin/phpunit tests/Service/Library/ListCache/ReaderWritesTest.php tests/Service/Foundation/UserChanges`.
- [ ] **Step 3: Implement** the renames and the threshold (one `count($states) > self::MAX_PATCHED_STATES` guard in `recordReadStates`). Update every listed test reference.
- [ ] **Step 4: Run to pass** — the two paths above plus `tests/EventListener/ListCacheInvalidationListenerTest.php tests/Service/Library/ListCache tests/Service/Operations/Worker/Handler/RebuildListPagesHandlerTest.php tests/Migrations/Version20261114160000Test.php`; cs/stan/md on changed src files.
- [ ] **Step 5: Commit** — `refactor(#2807): reader-wide changes and one patch threshold`.

---

### Task 3: Copy propagation reports the copies it changed

**Files:**
- Modify: `backend/src/Repository/CopySelection.php`, `backend/src/Repository/EntryReadMarkRepository.php`, `backend/src/Service/Library/Reading/CopyReadStatePropagator.php`, `backend/src/Service/Library/Reading/EntryReadMarker.php`, `backend/src/Service/Library/Reading/EntryStateUpdater.php`
- Test: `backend/tests/Repository/EntryReadMarkRepositoryTest.php`, `backend/tests/Service/Library/Reading/CopyReadStatePropagatorTest.php`, `backend/tests/Service/Library/Reading/EntryReadMarkerTest.php`, `backend/tests/Service/Library/Reading/EntryStateUpdaterTest.php`, `backend/tests/Controller/Api/ListCacheWriteEffectsTest.php` (new, `ApiTestCase` + `SwitchesListCache`, Filesystem store via `switchToEmptyListCacheStore`)

**Interfaces:**
- Consumes: `ReaderWrites::recordReadStates` (Task 2).
- Produces: `CopySelection::fromCopyIds(list<int> $copyIds): self` (predicate `copy.id IN (:copies)`); `EntryReadMarkRepository::spreadToItemCopies(CopyReadChange, ReadMarking, list<int>): list<int>` and `::spreadToAddressCopies(...): list<int>` — the copy ids the change altered (one `SELECT copy.id` with the existing join, `$copies->predicate` and `buildAlteredPredicate`, then the existing upsert over `CopySelection::fromCopyIds`); `spreadReadFromFeedsUntil` stays `void` and selects nothing. `CopyReadStatePropagator::spreadChange(int, Entry, EntryStateChangeModel): list<RecordedEntryStateModel>`; `::spreadRead(int, list<int>): list<RecordedEntryStateModel>` (flags per the pinned table). `EntryReadMarker::markEntriesRead` records the copy states of all chunks in one `recordReadStates` call (the listener still records the batch's own ids). `EntryStateUpdater::apply` records `spreadChange`'s states.

- [ ] **Step 1: Write the failing tests**

```php
// EntryReadMarkRepositoryTest
public function testSpreadingToItemCopiesReturnsOnlyTheCopiesItAltered(): void
{   // item with A (source), B unread copy, C copy already read → returns [B id]; C untouched
}
public function testSpreadingToACopyInAnUnfollowedFeedReturnsNothing(): void {}
// CopyReadStatePropagatorTest
public function testSpreadReadReportsEachCopyAsHiddenAndNotViewed(): void
{   // assertEquals([new RecordedEntryStateModel($copyId, true, false)], $states)
}
public function testSpreadChangeReportsUnviewedCopiesWithoutAHiddenFlag(): void
{   // change isViewed false on a viewed source with a viewed copy → [(copyId, null, false)]
}
// EntryReadMarkerTest
public function testMarkingEntriesRecordsTheCopiesItMarked(): void
{   // markEntriesRead([A]) → user_change has exactly (B, true, false); not A (the listener owns A)
}
// EntryStateUpdaterTest
public function testReadMirrorsToTheSubscribedSiblingAndRecordsIt(): void
{   // isHidden true on A → recorded states contain (sibling, true, false)
}
// ListCacheWriteEffectsTest (functional)
public function testMarkingAnEntryReadPatchesItsCopyOnAnotherView(): void
{   // two subscriptions, entries A and B linked to one item (CanonicalItems::linkAsIngested);
    // open GET /api/entries?view=all&subscription=<B sub>&limit=100; POST mark-read-batch [A];
    // refetch: X-List-Source 'cache-patched', B's isHidden true, body equals EntryListPageJson::buildPage for that query
}
public function testABatchWithAForeignEntryPatchesTheReadersOwnCopy(): void
{   // A in a feed only another reader follows, B the reader's copy of A's item; batch [A, 999999]
    // → 2xx; refetch view: 'cache-patched', B hidden, equals the DB page
}
```

- [ ] **Step 2: Run to fail** — `php bin/phpunit` on the five test files.
- [ ] **Step 3: Implement** per the Interfaces block; the flag mapping is a private static in `CopyReadStatePropagator` (an `App\Enum` may not name a Service model).
- [ ] **Step 4: Run to pass** — the five files natively; `EntryReadMarkRepositoryTest` also via `docker compose exec -T php php bin/phpunit tests/Repository/EntryReadMarkRepositoryTest.php` (MySQL); cs/stan/md on changed src files.
- [ ] **Step 5: Commit** — `feat(#2807): copies a read state reaches are recorded for patching`.

---

### Task 4: Scope mark-read records the ids it marked

**Files:**
- Modify: `backend/src/Service/Library/Reading/EntryReadMarker.php`, `ForYouMarkReadService.php`, `SearchMarkReadService.php`, `SavedSearchMarkReadService.php`, `TrendingStoryMarkReadService.php`, `YourStreamMarkReadService.php` (all in `backend/src/Service/Library/Reading/`)
- Test: `backend/tests/Service/Library/Reading/EntryReadMarkerTest.php`, `ForYouMarkReadServiceTest.php`, `SearchMarkReadServiceTest.php`, `SavedSearchMarkReadServiceTest.php`, `TrendingStoryMarkReadServiceTest.php`, `YourStreamMarkReadServiceTest.php`, `backend/tests/Controller/Api/ListCacheWriteEffectsTest.php`

**Interfaces:**
- Consumes: Task 3's copy states; `ReaderWrites::recordReadStates`.
- Produces: `EntryReadMarker::markListedEntriesRead(int $userId, list<int> $entryIds): void` — marks like `markEntriesRead` and records the listed ids as `(id, true, null)` plus the copy states in **one** `recordReadStates` call (so the threshold counts both). Both public methods share one private chunk loop returning the copy states. The six services call `markListedEntriesRead`; `MarkEntriesReadService` keeps `markEntriesRead`.

- [ ] **Step 1: Write the failing tests**

```php
// EntryReadMarkerTest
public function testMarkingListedEntriesRecordsTheIdsAndTheirCopies(): void
{   // [A] with copy B → states (A, true, null) and (B, true, false)
}
public function testMarkingNoListedEntriesRecordsNothing(): void {}
// each of the five service tests, one test each, e.g. SearchMarkReadServiceTest:
public function testMarkingTheSearchReadRecordsTheMarkedEntries(): void
{   // kinds all EntryState; entry ids === the ids the service marked
}
// ListCacheWriteEffectsTest
public function testYourStreamMarkReadServesTheUnreadPagePatched(): void
{   // open unread view; POST /api/entries/your-stream/mark-read {until}; refetch 'cache-patched', marked rows gone, equals DB page
}
```

- [ ] **Step 2: Run to fail**, **Step 3: implement**, **Step 4: run to pass** — the seven test files; cs/stan/md on changed src.
- [ ] **Step 5: Commit** — `feat(#2807): scope mark-read records the entries it marked`.

---

### Task 5: Mute exemptions and entry deletion record `ReaderWide`

**Files:**
- Create: `backend/src/Service/Library/ListCache/MuteExemptionWrites.php`
- Modify: `backend/src/Repository/MutedEntryRepository.php`, `backend/src/Service/Library/Reading/EntryShares.php`, `EntryStateUpdater.php`, `Model/EntryStateChangeModel.php`, `backend/src/Service/Social/Social/EntryLiking.php`, `DiscussionVotes.php`, `backend/src/Service/Library/Label/EntryLabeling.php`, `LabelEditor.php`; hand-built tests `tests/Service/Social/Social/DiscussionVotesTest.php`, `tests/Service/Operations/Backup/Pass/RestoreEntryLoaderTest.php` (pass the container's `MuteExemptionWrites`)
- Test: `backend/tests/Repository/MutedEntryRepositoryTest.php`, `backend/tests/Service/Library/ListCache/MuteExemptionWritesTest.php` (new, `DbTestCase` + `MutesEntries` + `SeedsUsers`), `tests/Service/Library/Reading/EntrySharesTest.php` (new), `EntryStateUpdaterTest.php`, `tests/Service/Social/Social/EntryLikingTest.php`, `DiscussionVotesTest.php`, `tests/Service/Library/Label/EntryLabelingTest.php` (new), `LabelEditorTest.php`

**Interfaces:**
- Consumes: `ReaderWrites::recordReaderWide`, `::recordReadStates`.
- Produces:
  - `MutedEntryRepository::hasMutedEntryOrItemCopy(int $userId, int $entryId, ?int $canonicalItemId): bool` — `muted_entry` for the user on the entry, or on any entry with that canonical item (`idx_entry_canonical_item`); `LIMIT 1`.
  - `MutedEntryRepository::hasMutedWithLabel(int $userId, int $labelId): bool` — `muted_entry` joined to `entry_label` on the label.
  - `MuteExemptionWrites::recordExemptionChange(int $userId, Entry $entry): void` and `::recordLabelRemoval(int $userId, int $labelId): void` (call **before** the delete) — `recordReaderWide` exactly when the matching `has…` is true, else nothing.
  - `EntryStateChangeModel::hasMarkChange(): bool` (favourite or kept given), `::hasReadStateChange(): bool` (hidden or viewed given).
  - Hooks: `EntryShares::record` (when it returned a time) and `::remove`; `EntryLiking::like`/`unlike`; `DiscussionVotes::vote`; `EntryLabeling::attach`/`detach` (not `attachByName`, whose callers are `ReaderWide` restores); `LabelEditor::delete`; `EntryStateUpdater::apply` — `recordReadStates([own flags from the updated EntryState, ...copy states])` when `hasReadStateChange()`, `recordExemptionChange` when `hasMarkChange()`, `recordReaderWide` when `isDeleted`.
- Audit step for the spec's "entries created or deleted for the reader": the 15 `RecordedByService` routes' services were read for entry creation/deletion; only `SavedPostDiscard::deleteIfUnprotected` (via `EntryStateUpdater`) does. The implementer re-confirms `SocialResponses::respond` → `PostWriting::publish` persists no `Entry`; if one does, it records `recordReaderWide` there with a test like the ones below.

- [ ] **Step 1: Write the failing tests**

```php
// MutedEntryRepositoryTest
public function testAMutedEntryIsFound(): void {}
public function testAMutedCopyOfTheItemIsFound(): void {}
public function testAnotherReadersMuteIsNotFound(): void {}
public function testAMutedEntryCarryingTheLabelIsFound(): void {}
public function testALabelOnUnmutedEntriesFindsNothing(): void {}
// MuteExemptionWritesTest
public function testAnExemptionChangeOnAnUnmutedEntryRecordsNothing(): void {}      // findSince(userId, 0)->isEmpty()
public function testAnExemptionChangeOnAMutedCopyRecordsReaderWide(): void {}       // kinds === [ReaderWide]
public function testRemovingALabelThatExemptsAMutedEntryRecordsReaderWide(): void {}
// one pair per hook, e.g. EntryLabelingTest
public function testAttachingALabelToAMutedEntryRecordsReaderWide(): void {}
public function testAttachingALabelToAnUnmutedEntryRecordsNothing(): void {}
// EntrySharesTest: testSharingAMutedEntryRecordsReaderWide / testSharingWhileSharesAreNotRecordedRecordsNothing
// EntryLikingTest: testLikingAMutedEntryLocallyRecordsReaderWide
// DiscussionVotesTest: testUpvotingAPostWhoseCopyIsMutedRecordsReaderWide
// LabelEditorTest: testDeletingALabelOnAMutedEntryRecordsReaderWide
// EntryStateUpdaterTest
public function testAReadStateChangeRecordsTheEntryAndItsCopies(): void {}         // (A, true, false) first
public function testFavouritingAnUnmutedEntryRecordsNothing(): void {}
public function testUnfavouritingASavedPostThatIsDiscardedRecordsReaderWide(): void {} // isDeleted true; kinds contain ReaderWide
```

- [ ] **Step 2: Run to fail**, **Step 3: implement**, **Step 4: run to pass** — all listed test files natively; `MutedEntryRepositoryTest` also in Docker MySQL; cs/stan/md on every changed src file (`EntryStateUpdater` stays PHPMD-clean: the recording goes to one private method).
- [ ] **Step 5: Commit** — `feat(#2807): mute exemptions and discarded saved posts record reader-wide`.

---

### Task 6: The listener reads the declaration

**Files:**
- Create: `backend/src/Service/Library/ListCache/DeclaredWrites.php`
- Modify: `backend/src/EventListener/ListCacheInvalidationListener.php`
- Test: `backend/tests/EventListener/ListCacheInvalidationListenerTest.php`, `backend/tests/Service/Library/ListCache/DeclaredWritesTest.php`, `backend/tests/Controller/Api/EntryListCacheTest.php`, `backend/tests/Controller/Api/ListCacheWriteEffectsTest.php`

**Interfaces:**
- Produces: `final class DeclaredWrites implements ResetInterface` with `recordDeclaredEffect(ListCacheWriteEffect $effect): void`, `findDeclaredEffect(): ?ListCacheWriteEffect`, `reset(): void` (Tasks 7 and 9 add notes). Listener: `onController(ControllerEvent $event): void` on `KernelEvents::CONTROLLER` — main request, unsafe `/api/` path, `WRITING_USER_ID` set → the single `$event->getAttributes(ListCacheEffect::class)` effect into `DeclaredWrites`. `onRequest` resets `DeclaredWrites` for a main request. `onResponse` (2xx only in this task) matches the declared effect: `None`, `RecordedByService` → nothing; `ReadState` → `parseBatchMarkRead` then `recordReadStates`, unparseable → `recordReaderWide`; `ReaderWide` → `recordReaderWide`; `Refresh` → `settleRefreshSlice`. `NEUTRAL_ROUTES`, the `match ($route)` and `parseEntryState`/`changesMoreThanReadState`/`READ_STATE_FIELDS` are deleted.

- [ ] **Step 1: Write / change the tests**

```php
// ListCacheInvalidationListenerTest
// delete testEveryNeutralRouteExists
public function testAnUndeclaredWriteRecordsNothing(): void
{   // direct onResponse with no declared effect → countAllChanges() === 0
}
public function testAReaderWideWriteRecordsOneReaderWideChangeAndMarksTheReaderDirty(): void
{   // PATCH /api/subscriptions/{id} {customTitle} → kinds === [ReaderWide]; takeDirtyUsers() === [$userId]
}
public function testANoneWriteRecordsNothing(): void
{   // PUT /api/admin/settings (SettingsRequests::instance-shaped body) by an admin with an opened page → findChanges(admin) === []
}
// testAnAdminDeletingAReader…: rename to testAnAdminDeletingAReaderForgetsTheirOpensAndRecordsNothingForTheAdmin; assert [] for the admin
// testOffStillRecordsChanges: second write becomes the subscription rename → [EntryState, ReaderWide]
// testASuccessfulWriteWithAnUnparseableBodyRecordsReaderWide: declared ReadState via DeclaredWrites, body '{"ids":' → [ReaderWide]
// refresh tests: declare ListCacheWriteEffect::Refresh on DeclaredWrites instead of relying on the route name
// DeclaredWritesTest: testResetForgetsTheDeclaredEffect
// EntryListCacheTest: testStarEvicts → testStarringAnUnmutedEntryKeepsEveryPage (expectBuildsOnEveryList(0))
// ListCacheWriteEffectsTest
public function testLabellingAnUnmutedEntryKeepsThePageAHit(): void   // X-List-Source 'cache'
public function testLabellingAMutedEntryMakesThePageMiss(): void      // 'database-cached', equals DB page
public function testNotificationsSeenKeepsThePageAHit(): void         // POST /api/me/notifications/seen {network:'lemmy', upTo:1}
public function testEachEffectCaseRecordsWhatItDeclares(): void
{   // data provider over real routes: None (notifications seen) → []; ReadState (batch [A]) → [EntryState];
    // RecordedByService (PUT label on a muted entry) → [ReaderWide]; ReaderWide (subscription rename) → [ReaderWide]
}
```

- [ ] **Step 2: Run to fail** — the four test files.
- [ ] **Step 3: Implement** per Interfaces.
- [ ] **Step 4: Run to pass** — the four files plus `tests/Controller/Admin/AdminSettingsControllerTest.php`; cs/stan/md on changed src.
- [ ] **Step 5: Commit** — `feat(#2807): the listener records what each route declares`.

---

### Task 7: Per-reader writes in a declared request leave the content token alone

**Files:**
- Modify: `backend/src/Service/Library/ListCache/ListContentWrites.php`, `DeclaredWrites.php`, `backend/src/EventListener/ListCacheInvalidationListener.php`
- Test: `backend/tests/Service/Library/ListCache/ListContentWritesTest.php`, `DeclaredWritesTest.php`, `backend/tests/EventListener/ListCacheInvalidationListenerTest.php`, `backend/tests/Controller/Api/ListCacheWriteEffectsTest.php`

**Interfaces:**
- Consumes: `DeclaredWrites::findDeclaredEffect`.
- Produces: `ListContentWrites::SHARED_TABLES`, `::READER_TABLES` (pinned), `WATCHED_TABLES = [...SHARED_TABLES, ...READER_TABLES]`; `DeclaredWrites::noteReaderTableWrite(): void`, `::hasReaderTableWrite(): bool`. `recordWrites`: a shared table sets the token, except `canonical_item` while the declared effect is `RecordedByService`; a reader table sets the token outside a declared request and is noted inside one. Listener `onResponse` on a non-2xx main response with a declared effect: `hasReaderTableWrite()` → `recordReaderWide`; nothing else.
- The `canonical_item` exemption is narrowed to `RecordedByService` because the request path also writes `cross_post_hash` (`CanonicalItemWriter`, run by `EntryIngestor` and `StoredEntryRefresher` inside `api_refresh` and any first-fetching `ReaderWide` route); those keep setting the token.

- [ ] **Step 1: Write the failing tests**

```php
// ListContentWritesTest
public function testEveryWatchedTableIsSharedOrPerReaderNotBoth(): void
{   // array_intersect(SHARED_TABLES, READER_TABLES) === []; count(WATCHED_TABLES) === 22
}
public function testAReaderTableWrittenInsideADeclaredRequestLeavesTheTokenAlone(): void
{   // declare ReaderWide; recordWrites(['entry_label']) → findUnseenContentToken() null; hasReaderTableWrite() true
}
public function testAReaderTableWrittenOutsideADeclaredRequestSetsTheToken(): void
{   // the CLI/worker case: entry_state UPDATE through the app connection with nothing declared → token not null
}
public function testASharedTableWrittenInsideADeclaredRequestSetsTheToken(): void {}
public function testACanonicalItemWriteInsideARecordedByServiceRequestLeavesTheTokenAlone(): void {}
public function testACanonicalItemWriteInsideARefreshSetsTheToken(): void {}
// ListCacheInvalidationListenerTest
public function testAFailedDeclaredWriteAfterAReaderTableWriteRecordsReaderWide(): void
{   // declare RecordedByService; recordWrites(['entry_state']); onResponse with Response::HTTP_INTERNAL_SERVER_ERROR
    // → kinds === [ReaderWide]; findUnseenContentToken() null
}
public function testAFailedDeclaredWriteWithoutAReaderTableWriteRecordsNothing(): void {}
// ListCacheWriteEffectsTest
public function testALabelAttachLeavesTheContentTokenUnset(): void {}
public function testAnUpvoteLeavesTheContentTokenUnset(): void
{   // DiscussionVotes over the routed social API as DiscussionVotesTest wires it; PUT /api/entries/{id}/vote → token null
}
```

- [ ] **Step 2: Run to fail**, **Step 3: implement**, **Step 4: run to pass** — the four files plus `tests/Service/Operations/Worker/Handler/RebuildListPagesHandlerTest.php` (token path unchanged); cs/stan/md.
- [ ] **Step 5: Commit** — `feat(#2807): reader tables written in a declared request skip the content token`.

---

### Task 8: Stale-only rebuild, one decision shared with reads

**Files:**
- Create: `backend/src/Service/Library/ListCache/CurrentListPages.php`, `backend/src/Service/Library/ListCache/Model/ListRebuildReach.php`
- Modify: `backend/src/Service/Library/ListCache/EntryListPages/CachedEntryListPages.php`, `ListPageRebuilder.php`, `ReaderWrites.php`; hand-built `tests/Service/Library/ListCache/EntryListPages/CachedEntryListPagesTest.php`, `tests/Service/Library/ListCache/Contract/ListCacheContractTestCase.php`, `tests/Command/ListCacheWarmCommandTest.php`
- Test: `backend/tests/Service/Library/ListCache/ListPageRebuilderTest.php` (new, `ApiTestCase` + `SwitchesListCache`; builds counted with `CountingEntryListPages::$builds` from the current container)

**Interfaces:**
- Produces: `CurrentListPages::findCurrentPage(int $userId, ListViewModel $view, ListOrder $order): ?ListPageModel` — the body of today's `CachedEntryListPages::findCurrentPage` plus the `findPage` read (`cache`, `cache-patched`, or null). `CachedEntryListPages` takes `CurrentListPages` instead of `UserChanges` and calls it. `enum ListRebuildReach { case AllViews; case StaleViews; }`. `ListPageRebuilder::rebuildStaleViews(int $userId): void` (no deadline; no-op when the store is unavailable). `rebuildDirty`: without an unseen token the dirty readers are rebuilt `StaleViews`; with one, every reader with opens `AllViews` (as today). `rebuildUser` and `rebuildEveryone` stay `AllViews`. Per view and order, `StaleViews` skips the fill when `findCurrentPage` is not null. `ReaderWrites::rebuildStaleViews(int $userId): void` forwards.

- [ ] **Step 1: Write the failing tests**

```php
public function testAStaleOnlyRebuildLeavesAPageThatWouldHitAlone(): void          // builds === 0
public function testAStaleOnlyRebuildLeavesAPatchablePageAlone(): void              // EntryState (A, true, null) recorded; builds === 0
public function testAStaleOnlyRebuildRebuildsEveryViewAfterAReaderWideChange(): void
{   // unread + all opened; recordReaderWide; builds === 4; each stored page's stamp === findLatestId(userId)
}
public function testAStaleOnlyRebuildRebuildsOnlyTheUnreadViewAfterAMarkUnread(): void
{   // entry read, both views warm; record (A, false, null) → builds === 2; the all-view page keeps its old builtAt
}
public function testTheDirtyPathRebuildsOnlyStaleViews(): void                     // markUserDirty, no token → builds === 0
public function testAContentTokenStillRebuildsEveryOpenedView(): void              // markContentChanged → builds === 4
public function testAStaleOnlyRebuildWithTheStoreOffDoesNothing(): void            // Off → builds === 0, no exception
```

- [ ] **Step 2: Run to fail**, **Step 3: implement**, **Step 4: run to pass** — `ListPageRebuilderTest`, `CachedEntryListPagesTest`, `tests/Service/Library/ListCache/Contract`, `tests/Command/ListCacheWarmCommandTest.php`, `RebuildListPagesHandlerTest`, `tests/Service/Operations/Maintenance/MaintenanceSweep/ListPagesTickSweepTest.php`; cs/stan/md.
- [ ] **Step 5: Commit** — `feat(#2807): dirty readers rebuild only the views that would miss`.

---

### Task 9: Rebuild the broken views after the response

**Files:**
- Modify: `backend/src/Service/Library/ListCache/DeclaredWrites.php`, `ReaderWrites.php`, `backend/src/EventListener/ListCacheInvalidationListener.php`
- Test: `backend/tests/EventListener/ListCacheInvalidationListenerTest.php`, `backend/tests/Service/Library/ListCache/ReaderWritesTest.php`, `backend/tests/Controller/Api/EntryListCacheTest.php`, `backend/tests/Controller/Api/ListCacheWriteEffectsTest.php`

**Interfaces:**
- Consumes: `ReaderWrites::rebuildStaleViews` (Task 8).
- Produces: `DeclaredWrites::noteStaleViews(): void`, `::hasStaleViews(): bool`; `ReaderWrites` takes `DeclaredWrites` and notes stale views in `recordReaderWide` and in `recordReadStates` when a state has `isHidden === false`. Listener: after recording (2xx or failure), when `hasStaleViews()` and `allowsWorkAfterResponse()`, sets request attribute `REBUILD_STALE_AFTER_RESPONSE = '_list_cache_rebuild_stale_after_response'` to the user id; `onTerminate` extends the time limit (`REBUILD_SECONDS`) and calls `rebuildStaleViews` for it, `rebuildUser` for the existing refresh attribute. Without an early response nothing more happens (Task 2 already marked the reader dirty).

- [ ] **Step 1: Write the failing tests**

```php
// ListCacheInvalidationListenerTest
public function testAReaderWideWriteRebuildsTheStaleViewsAfterTheResponse(): void
{   // warm unread page; declare ReaderWide; onResponse 2xx; page unchanged; onTerminate → stored stamp === findLatestId
}
public function testWithoutAnEarlyResponseAReaderWideWriteOnlyMarksTheReaderDirty(): void
{   // earlyResponse()->allowsWorkAfterResponse = false; onTerminate → page unchanged; takeDirtyUsers() contains userId
}
public function testTheStaleRebuildRaisesAnExistingTimeLimit(): void                // '300', as the refresh pair does
// ReaderWritesTest: testAMarkUnreadNotesStaleViews, testAReadOnlyBatchNotesNothing
// EntryListCacheTest (terminate now runs under StubEarlyResponse):
//   testMarkUnreadEvictsUnreadPages → testMarkUnreadServesEveryListFromTheCache (expectBuildsOnEveryList(0)), and the
//   evicting tests (mark-all-read, mute term, unsubscribe, rename) expect 0 refetch builds and still equal the DB page
// ListCacheWriteEffectsTest — the issue's done-when
public function testAfterAnAdminSettingsSaveTheListIsServedFromTheCache(): void     // 'cache'
public function testAfterNotificationsSeenTheListIsServedFromTheCache(): void       // 'cache'
public function testAfterLabellingAnUnmutedEntryTheListIsServedFromTheCache(): void // 'cache'
public function testAfterAMarkUnreadEveryListIsServedFromTheCache(): void           // unread 'cache' (rebuilt in terminate), all 'cache-patched'
public function testOffStillRecordsAndRebuildsNothingAfterTheResponse(): void       // Off: subscription rename → [ReaderWide], 2xx, no exception
```

- [ ] **Step 2: Run to fail**, **Step 3: implement**, **Step 4: run to pass** — the four files; cs/stan/md.
- [ ] **Step 5: Commit** — `feat(#2807): broken views are rebuilt after an early response`.

---

### Task 10: `docs/list-cache.md`

**Files:**
- Modify: `docs/list-cache.md` (sections "Freshness", "Rebuilding", "Cost")

- [ ] **Step 1: Rewrite** "Freshness": the five declared effects and who records each; `ReaderWide` (stored as `unclassified`); copies recorded with read states; the 500-state threshold; mute exemptions and discarded saved posts; the content token covers `SHARED_TABLES` always and `READER_TABLES` only outside a declared request, `canonical_item` exempt in `RecordedByService` requests; a failed declared write that touched a reader table records `ReaderWide`. "Rebuilding": stale-only for dirty readers and after the response (FPM only, 300 s), full for the content token and a completed refresh. "Cost": one muted-entry lookup per exemption write; one copy-id select per spread. Add the rule for new routes: the router test fails until the action carries `#[ListCacheEffect]`.
- [ ] **Step 2: Commit** — `docs(#2807): the list cache's declared write effects`.

---

## Self-review notes

- Spec coverage: declaration + router test (T1), classification (T1), `recordReaderWide` (T2), scope mark-read + threshold (T2, T4), copies (T3), mute exemptions + deletions (T5), listener over the attribute + `Refresh` case (T6), token split + response-time decision + `canonical_item` (T7), stale-only shared decision (T8), terminate rebuild + done-when (T9), docs (T10). Background writers are untouched by design (nothing outside a declared request changes).
- Each task lands green: services record through `ReaderWrites` (T3–T5) while the listener still records its old way; double rows are harmless until T6 removes the old parse. T6 flips `testStarEvicts`; T9 flips the evicting refetch counts because terminate now rebuilds under the stub.
- Names cross-checked: `recordReaderWide`, `recordReadStates`, `rebuildStaleViews`, `findCurrentPage`, `findDeclaredEffect`, `noteReaderTableWrite`/`hasReaderTableWrite`, `noteStaleViews`/`hasStaleViews`, `markListedEntriesRead`, `hasMutedEntryOrItemCopy`, `hasMutedWithLabel`, `recordExemptionChange`, `recordLabelRemoval`.
