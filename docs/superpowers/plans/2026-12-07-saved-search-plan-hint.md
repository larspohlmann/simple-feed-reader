# Saved searches: membership queries skip idx_entry_feed_root Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On MySQL 8.0, the saved-search list, tallies and mark-read start from the memberships again instead of walking every subscribed feed through `idx_entry_feed_root`.

**Architecture:** A new `EntryPlanHint` case renders `NO_INDEX(<entry alias> idx_entry_feed_root)` on the outer SELECT through the existing `EntryPlanHintWalker`; the four `SavedSearchEntryRepository` reads that filter entries to saved-search membership apply it. SQLite reads the hint as a comment, so one SQL string serves both engines. `idx_entry_feed_root` stays (the counts need it).

**Tech Stack:** Symfony 8.1, Doctrine ORM custom output walker, MySQL 8.0.36 (Strato) / 8.4 (Docker), SQLite.

**Spec:** GitHub issue #2769 (`gh issue view 2769`).

## Global Constraints

- Hint text exactly `NO_INDEX(<sql alias of e> idx_entry_feed_root)`, built from `EntryPlanHint::FEED_ROOT_INDEX_NAME` and the resolved `ENTRY_DQL_ALIAS`; no raw SQL index names in repositories.
- `idx_entry_feed_root` and its migration stay untouched.
- Hinted queries: `SavedSearchEntryRepository::listMembers`, `unreadMemberIdsBySavedSearch`, `unreadMemberIdsUpTo`, `unreadMemberIdsForUserSince`. `memberCountsBySavedSearch` keeps its `SavedSearchMemberWalk` hint.
- Commits `type(#2769): lower-case summary`; no attribution lines.
- Gate cadence per CLAUDE.md: during the task only the covering tests plus `composer cs`/`composer stan` on changed files.

## Review Focus

1. **A hinted query that already carries a custom output walker or another hint** (e.g. a path that goes through `DateOrderedPage`): a second `EntryPlanHintWalker::apply` would overwrite the first — the test pins one hint per statement.
2. **The collapse subquery's own entry alias** (`DuplicateCollapseDql`): the hint must name the outer entry's SQL alias, not the subquery's — the test regex pins the alias the outer `FROM entry` uses.
3. **SQLite:** the `/*+ … */` comment must not break the SQLite leg — the test runs there natively.

---

### Task 1: Membership-restricted saved-search reads skip idx_entry_feed_root

**Files:**
- Modify: `backend/src/Doctrine/EntryPlanHint.php` (new case + match arm)
- Modify: `backend/src/Repository/SavedSearchEntryRepository.php` (the four reads)
- Test: `backend/tests/Repository/SavedSearchMembershipReadsTest.php`, and the walker's own test if one exists (`grep -rl EntryPlanHint backend/tests`)

**Interfaces:**
- Produces: `EntryPlanHint::SavedSearchMembershipFilter`, whose `optimizerHint()` returns `NO_INDEX(<entry sql alias> idx_entry_feed_root)`.

- [ ] **Step 1: Write the failing tests** in `SavedSearchMembershipReadsTest`, following `testMemberCountsQueryDrivesFromTheSearchThenItsMembershipsThenTheEntry` (QueryRecorder, count the matching statements):
  - `testListMembersSkipsTheFeedRootWalk()`, `testUnreadMemberIdsBySavedSearchSkipsTheFeedRootWalk()`, `testUnreadMemberIdsUpToSkipsTheFeedRootWalk()`, `testUnreadMemberIdsForUserSinceSkipsTheFeedRootWalk()`: after the call, exactly one recorded statement matches `#^SELECT /\*\+ NO_INDEX\((\w+) idx_entry_feed_root\) \*/ .* FROM entry \1 #` (the hint names the alias of the outer `FROM entry`).
  - If the walker/enum has a unit test, add the `SavedSearchMembershipFilter` arm there with the same expected text.
- [ ] **Step 2: Run them to verify they fail**
  Run: `php bin/phpunit tests/Repository/SavedSearchMembershipReadsTest.php` → the four new tests FAIL (no hinted statement).
- [ ] **Step 3: Implement** the case `SavedSearchMembershipFilter` (docblock one line: what it blocks and why — MySQL 8.0 walks every subscribed root through it) and apply it with `EntryPlanHintWalker::apply($query, EntryPlanHint::SavedSearchMembershipFilter)` in the four reads (`getQuery()` first, then the result call, as `memberCountsBySavedSearch` does; `EntryProjection::scalarIds` takes a QueryBuilder — add a `Query`-taking path or hint before calling, without changing other callers' behaviour).
- [ ] **Step 4: Run the tests** → PASS; break-test each pin (drop the apply line in one read, quote the FAIL, restore from a scratchpad copy). Also run `tests/Repository/SavedSearchEntryRepositoryTest.php` (or whichever tests cover these four reads: `grep -rl "listMembers\|unreadMemberIds" backend/tests`) → PASS.
- [ ] **Step 5: Docker MySQL check** — `docker compose exec php php bin/phpunit tests/Repository/SavedSearchMembershipReadsTest.php` → PASS (MySQL accepts the hint).
- [ ] **Step 6: Lint and commit** — `composer cs`, `composer stan` on the changed files → clean.

  ```bash
  git add backend/src/Doctrine/EntryPlanHint.php backend/src/Repository/SavedSearchEntryRepository.php backend/tests/Repository/SavedSearchMembershipReadsTest.php
  git commit -m "perf(#2769): saved-search membership reads skip the feed-root walk"
  ```

### Controller check after the task (not an implementer step)

Replay the four hinted statements read-only on Strato's MySQL 8.0.36 (SQL piped to `php-cli` over ssh, nothing written) with and without the hint; expected: hinted ≈ 0.05–0.1 s vs ~1.1–1.5 s unhinted, plan starting from `saved_search`/`saved_search_entry`.
