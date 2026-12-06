# Mark all read: counts lag Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** After Mark all read, the list's header count and its sidebar badge drop to 0 at once, and the counts request that corrects every other badge answers in a fraction of a second instead of 3–8 s.

**Architecture:** A covering index on `entry (feed_id, parent_id, effective_date, canonical_item_id)` lets MySQL answer both per-subscription count queries from the index, per subscription feed, instead of driving them from `idx_entry_parent` and reading every full entry row. In the SPA, `SubscriptionsStore` gains one optimistic edit that zeroes the marked list's own badge; `MarkReadActions` applies it on confirm and reloads the counts when the mark-read fails.

**Tech Stack:** Symfony 8.1 / Doctrine Migrations (MySQL 8.4 + SQLite), Angular 20 signals, Jest.

**Spec:** GitHub issue #2753 (`gh issue view 2753`).

## Global Constraints

- Index name `idx_entry_feed_root`, columns exactly `(feed_id, parent_id, effective_date, canonical_item_id)`; `idx_entry_parent` stays (the `fk_entry_parent` foreign key and child lookups need it).
- Migrations: MySQL and SQLite only, abort on any other platform, as `Version20261204120000` does.
- Optimistic scope (issue ruling): only the marked list's own badge goes to 0 — All items, feed, tag, group, network (incl. `feedKind`), For you, Your stream. Search, saved searches, a saved search and a Trending story are left to their reloads. Parent tags, the groups and All items after marking one feed wait for the server.
- Gate cadence per CLAUDE.md: per task only the tests covering the change plus `composer cs`/`composer stan` on changed files (backend) or the relevant spec in the container (frontend). No full legs, no `npm run check`, no `infection:diff` during tasks.
- Commits `type(#2753): lower-case summary`; no attribution lines.
- Foreground commands only: no background shells, no `sleep`/`until` loops.

## Review Focus

1. **A counts poll already in flight when the user confirms.** Its answer was counted before the mark-read; it must not put the zeroed badge back up. Today `quietFetch` always adopts `unreadTotals`, `yourStream` and the rest even when overtaken ("only the server edits the totals"), which stops being true once the totals take a local edit — Task 2 pins it.
2. **The mark-read request fails** (offline, 5xx): the zeroed badge must come back, through a counts reload — Task 2 pins it.
3. **Network list narrowed to `feedKind: 'search'`:** that badge is the sum of the search feeds' own `unreadCount`, not a server total, so those rows must be zeroed — Task 2 pins it.
4. **Marking one tag:** a sibling tag's badge and an unrelated feed's badge stay as they were — Task 2 pins it.
5. **The migration leaves nothing for a later migration's comparator to rebuild** on SQLite (the #2658 trap) — Task 1 pins it.

---

### Task 1: Covering index for the per-subscription counts

**Files:**
- Create: `backend/migrations/Version20261206120000.php`
- Modify: `backend/src/Entity/Entry.php:23` (add the `#[ORM\Index]` next to `idx_entry_parent`)
- Test: `backend/tests/Migrations/Version20261206120000Test.php`

**Interfaces:**
- Produces: index `idx_entry_feed_root` on `entry`; nothing in PHP code consumes it by name.

- [ ] **Step 1: Write the failing test** — follow `tests/Migrations/Version20261204120000Test.php` (in-memory SQLite, `require_once` the migration, a minimal `entry` table with `id`, `feed_id`, `parent_id`, `effective_date`, `canonical_item_id`):
  - `testItIndexesEveryEntryOfAFeedWithTheColumnsTheCountsRead()`: after `up()` + executing `getSql()`, `introspectTable('entry')->getIndex('idx_entry_feed_root')->getColumns()` is `['feed_id', 'parent_id', 'effective_date', 'canonical_item_id']`.
  - ~~`testALaterMigrationFindsNothingToRebuild()`: same shape as the #2658 test — the comparator diff of the migrated schema against its clone yields `[]`.~~ Dropped: it compares a schema to its own clone, so it cannot fail.
  - `testDownDropsTheIndex()`: after `up()`, run `down()` and its SQL; `hasIndex('idx_entry_feed_root')` is false.

- [ ] **Step 2: Run it to verify it fails**

  Run: `php bin/phpunit tests/Migrations/Version20261206120000Test.php`
  Expected: FAIL (migration file missing).

- [ ] **Step 3: Implement `Version20261206120000`** — description `'Covering index for the per-subscription counts (#2753).'`; `up()`: `CREATE INDEX idx_entry_feed_root ON entry (feed_id, parent_id, effective_date, canonical_item_id)` on both platforms; `down()`: `DROP INDEX idx_entry_feed_root ON entry` on MySQL, `DROP INDEX idx_entry_feed_root` on SQLite; platform guard and `isTransactional()` as in `Version20261204120000`. Map it in `Entry.php`: `#[ORM\Index(name: 'idx_entry_feed_root', columns: ['feed_id', 'parent_id', 'effective_date', 'canonical_item_id'])]`.

- [ ] **Step 4: Run the test and the mapping check**

  Run: `php bin/phpunit tests/Migrations/Version20261206120000Test.php` → PASS.
  Run: `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` then `docker compose exec php bin/console doctrine:schema:validate` → "The database schema is in sync with the mapping files."

- [ ] **Step 5: Prove the plan change on the dev MySQL** — `EXPLAIN` the two queries from today's dev log (`ls -t var/log/dev-*.log | head -1`; the `SELECT s0_.id AS id_0, COUNT(e1_.id)` statements of an `api_subscriptions_counts` request, parameters substituted) in the `mysql` container. Expected: `entry` is read through `idx_entry_feed_root` as a covering index lookup with `feed_id=s0_.feed_id, parent_id=NULL`. Time `GET /api/subscriptions/counts` before (numbers in #2753) and after; quote both in the report.

- [ ] **Step 6: Lint and commit**

  Run: `composer cs` and `composer stan` on the three files → clean.

  ```bash
  git add backend/migrations/Version20261206120000.php backend/src/Entity/Entry.php backend/tests/Migrations/Version20261206120000Test.php
  git commit -m "perf(#2753): covering index for the per-subscription counts"
  ```

### Task 2: The marked list's badge drops to 0 on confirm

**Files:**
- Modify: `frontend/src/app/reader/state/subscriptions.store.ts` (new public method; `quietFetch`)
- Modify: `frontend/src/app/reader/shell/mark-read-actions.service.ts` (`markAllReadNow`)
- Test: `frontend/src/app/reader/state/subscriptions.store.spec.ts`, `frontend/src/app/reader/shell/mark-read-actions.service.spec.ts`

**Interfaces:**
- Consumes: `MarkReadTarget` from `reader/query/mark-read-target.ts`.
- Produces: `SubscriptionsStore.markTargetRead(target: MarkReadTarget): void`.

- [ ] **Step 1: Write the failing store tests** in `subscriptions.store.spec.ts`, a `describe('markTargetRead')` that loads a fixture with two tags, two plain feeds, a Bluesky search feed and a Bluesky profile feed, and non-zero, all-different totals (allItems 41, forYou 7, tags 5→12 and 6→9, groups tags 17 / feeds 23, networks bluesky 13, networkProfiles bluesky 4, yourStream unreadCount 3):
  - `it('zeroes All items and nothing else')`: `markTargetRead({ scope: 'all' })` → `totalUnread()` 0; tag 6 still 9 in `tagTree()`; every feed keeps its `unreadCount`.
  - `it("zeroes one feed's row and leaves All items to the server")`: `{ scope: 'feed', id }` → that subscription's `unreadCount` 0, the other feed unchanged, `totalUnread()` still 41.
  - `it('zeroes one tag and leaves its sibling')`: `{ scope: 'tag', id: 5 }` → tag 5's node `unreadCount` 0, tag 6 still 9.
  - `it('zeroes one feed group')`: `{ scope: 'group', group: 'feeds' }` → `feedGroupCounts().feeds.unreadCount` 0, `.tags.unreadCount` 17.
  - `it('zeroes a network, its profiles and its searches as the badge the list shows')`: one case each — no `feedKind` → that section's `unreadCount` 0; `feedKind: 'profile'` → `groups.profile.unreadCount` 0; `feedKind: 'search'` → `groups.search.unreadCount` 0 (the search feed's own `unreadCount` is 0).
  - `it('zeroes For you and Your stream')`: `forYouUnread()` 0; `yourStream().unreadCount` 0 with `entryCount` unchanged.
  - `it('leaves every badge as it was for a list the sidebar does not count')`: `{ scope: 'search', term: 'x' }` → `unreadTotals()` and `subscriptions()` keep their identity.
  - `it('keeps a zeroed badge down against a counts answer sent before it')`: start `reloadCountsQuietly()`, call `markTargetRead({ scope: 'all' })`, flush the pending counts request with `allItems: 41` → `totalUnread()` still 0, and the store has sent a second counts request (the overtaken reload asks again).

- [ ] **Step 2: Run to verify they fail**

  Run: `docker compose exec -T frontend npx jest src/app/reader/state/subscriptions.store.spec.ts`
  Expected: FAIL (`markTargetRead` is not a function).

- [ ] **Step 3: Implement `markTargetRead(target: MarkReadTarget): void`** in `SubscriptionsStore`. Every branch registers itself through `++this.localEdits` (rows through `patchSubscriptions`, which already does). Totals edits produce a new `UnreadTotals` (new `Map`s, never mutate the stored one). Network `feedKind: 'search'` zeroes the rows of that network's search feeds (`isSearchFeed` and `networkOf` from `social-sections.ts`); Your stream keeps its `entryCount`. Scopes `search`, `saved-searches`, `saved-search`, `trending-story` do nothing. In `quietFetch`, move the overtaken check above the totals: an overtaken answer adopts only the Trending and notification counts, then calls `whenOvertaken()`.

- [ ] **Step 4: Run the store spec** → PASS (the existing `quietFetch` cases included).

- [ ] **Step 5: Write the failing actions tests** in `mark-read-actions.service.spec.ts`, beside the existing recounting cases:
  - `it('drops the list badge before the mark-read answers')`: mark a feed's list read while the `markRead` stub returns a `Subject` that has not emitted → that feed's `unreadCount` is already 0.
  - `it('asks for the counts again when the mark-read fails')`: the stub errors → `reloadCountsQuietly` was called once and `savedSearches.load` was not.

- [ ] **Step 6: Run to verify they fail**

  Run: `docker compose exec -T frontend npx jest src/app/reader/shell/mark-read-actions.service.spec.ts`
  Expected: the two new cases FAIL.

- [ ] **Step 7: Implement in `markAllReadNow`**: call `this.subscriptions.markTargetRead(target)` before the request, and hand `runThenReload` the request piped through `tap({ error: () => this.subscriptions.reloadCountsQuietly() })`. `EntriesStore.runThenReload` keeps its signature.

- [ ] **Step 8: Run both specs** → PASS. For each new pin, break the line it guards (e.g. drop the `localEdits` bump, drop the `tap`), quote the FAIL, restore from a scratchpad copy.

- [ ] **Step 9: Commit**

  ```bash
  git add frontend/src/app/reader/state/subscriptions.store.ts frontend/src/app/reader/state/subscriptions.store.spec.ts frontend/src/app/reader/shell/mark-read-actions.service.ts frontend/src/app/reader/shell/mark-read-actions.service.spec.ts
  git commit -m "feat(#2753): the marked list's badge drops to 0 on confirm"
  ```
