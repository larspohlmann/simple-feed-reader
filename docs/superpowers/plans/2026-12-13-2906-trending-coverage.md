# Trending coverage (#2906, step 3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Trending counts article sources by publisher site and ranks stories by coverage, then buzz.

**Architecture:** `TrendingSourcesSql` gets an article-site fragment replacing the article-feed one inside `sources()`; `TrendingStoryRepository::rankedForUser()` selects coverage and buzz separately and orders by them.

**Tech Stack:** PHP 8.5, Doctrine DBAL native SQL on SQLite and MySQL, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-13-2906-trending-coverage-design.md`

## Global Constraints

- Article sources = `COUNT(DISTINCT CASE WHEN member_feed.network IS NULL THEN COALESCE(story_member.article_site, <a per-feed key that cannot collide with a site>) END)`.
- Social sources unchanged (distinct author, else feed, of members sharing a story card).
- Order: coverage DESC, buzz DESC, `story.last_seen` DESC, `story.id` DESC.
- The build's `TrendingStoryModel::outletCount()` stays per feed.
- SQL runs unchanged on SQLite and MySQL (the existing `SHARES` fragment's `CONCAT` shows what both accept).
- CLAUDE.md rules; per task the touched tests plus cs/stan/md on changed files.

## Review Focus

1. Three feeds of one site plus one feed of another count 2 article sources — pinned below.
2. An article member with a NULL `article_site` still counts once per feed — pinned below.
3. Two stories with equal coverage order by buzz — pinned below.
4. The reader's minimum and the "two article feeds or two sites" floor still admit a story of two sites — pinned below.
5. The story page's source count (`TrendingStoryEntryListRepository`) shows the site count too — pinned below.

---

### Task 1: Sources by site, ranked by coverage then buzz

**Files:**
- Modify: `backend/src/Repository/TrendingSourcesSql.php`, `backend/src/Repository/TrendingStoryRepository.php`
- Test: `backend/tests/Repository/TrendingStoryRepositoryTest.php` (or the Trending read test that already covers source counts — follow where `outletCount` is asserted today), `backend/tests/Repository/TrendingStoryEntryListRepositoryTest.php` (or its existing equivalent)

- [ ] **Step 1: Write the failing tests**
  - `testFeedsOfOneSiteCountAsOneSource` — a story with members from three feeds whose articles are on `example-broadcaster.de` and one on `other-paper.de` → ranked `outletCount` 2 (plus any social accounts, none here).
  - `testAnArticleWithoutASiteCountsByItsFeed` — two article members with NULL `article_site` in two feeds → 2.
  - `testEqualCoverageRanksTheStoryWithMoreSharesFirst` — two stories with 2 article sites each, one also shared by 2 social accounts → that one first, even when its `last_seen` is older.
  - `testWiderCoverageOutranksMoreShares` — 3 sites and no shares vs 2 sites and 3 sharing accounts → the 3-site story first.
  - Story page: its source count for the first fixture is 2.
- [ ] **Step 2: Run, expect FAIL** — the touched test files.
- [ ] **Step 3: Implement** the fragment and the ordering (select coverage and buzz as columns, keep `outlet_count` = their sum for the minimum and the card).
- [ ] **Step 4: Run** `php bin/phpunit tests/Repository tests/Service/Curation/Trending tests/Controller/Api/TrendingControllerTest.php`, plus the MySQL file runs for the repository tests if the Docker stack is up; cs/stan/md on changed files.
- [ ] **Step 5: Commit** — `feat(#2906): Trending counts sources by site and ranks by coverage`
