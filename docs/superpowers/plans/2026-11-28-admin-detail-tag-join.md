# Admin Detail Without the Tag Join Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `GET /api/admin/users/{id}` stops loading every subscription's tags (and the tag entities) just to compute the footprint (#2625).

**Architecture:** The footprint needs only each subscribed feed's `lastFetchedAt` and a tag count. A new scalar finder returns the fetch times; `TagRepository::countForUser()` (exists) gives the count. `UserStatistics::forUser()` keeps its stale/newest/dormant rules and takes those two values instead of entity lists.

**Tech Stack:** Symfony 8.1, Doctrine ORM, PHPUnit.

**Spec:** issue #2625; parent spec `docs/superpowers/specs/2026-11-28-admin-user-page-design.md` ("drops `tags` and `subscriptions` (and … the queries that load them)").

## Global Constraints

- CLAUDE.md applies: queries live in `src/Repository/`, verb table (`find…` for lookups, `count…` for counts), no comments unless needed, PHPMD-clean touched files, `Response::HTTP_*` in tests.
- Wire shape and values unchanged: `footprint.{feedsCount, tagsCount, feedsLimit, staleFeedsCount, lastRefreshAt, dormant}` keep today's semantics — `feedsCount` counts ALL the user's subscriptions (`SubscriptionSet::All`, saved and private feeds included); stale is inclusive at exactly 7 days; a never-fetched feed is stale.
- Datetimes are naive UTC: the fetch times come back as `\DateTimeImmutable` via Doctrine's type conversion, not parsed strings.

## Review Focus

1. A user with no subscriptions — empty list, `lastRefreshAt` null, `staleFeedsCount` 0 (existing test `testAnAccountWithoutFeedsHasNeverRefreshed`).
2. Mixed never-fetched and fetched feeds on MySQL and SQLite — nulls survive the scalar query (repository test).
3. Query cost does not grow with subscription or tag count, and no query touches `subscription_tag` (controller test).

---

### Task 1: Footprint from fetch times and a tag count

**Files:**
- Modify: `backend/src/Repository/SubscriptionRepository.php` — add `findFeedFetchTimesForUser(int $userId): list<?\DateTimeImmutable>` (join `s.feed f`, select `f.lastFetchedAt`, `s.user = :userId`, no tag join, no ordering needed).
- Modify: `backend/src/Service/Operations/Admin/UserStatistics.php` — `forUser(User $user, array $feedFetchTimes, int $tagsCount): UserFootprintModel` with `@param list<?\DateTimeImmutable> $feedFetchTimes`; `countStale`/`newestFetch` iterate the timestamps.
- Modify: `backend/src/Controller/Admin/AdminUserController.php` `detail()` — `findFeedFetchTimesForUser($userId)` and `$this->tags->countForUser($userId)`; drop `findForUserWithTags`, `tags->findForUser` and any import/constructor parameter that becomes unused here.
- Test: `backend/tests/Repository/SubscriptionRepositoryTest.php` (or the closest existing subscription repository test), `backend/tests/Service/Operations/Admin/UserStatisticsTest.php`, `backend/tests/Controller/Admin/AdminUserControllerTest.php`.

**Interfaces:**
- Produces: `SubscriptionRepository::findFeedFetchTimesForUser(int $userId): list<?\DateTimeImmutable>`; `UserStatistics::forUser(User $user, list<?\DateTimeImmutable> $feedFetchTimes, int $tagsCount): UserFootprintModel`.

- [ ] **Step 1: Tests first**
  - Repository: `testFeedFetchTimesListOneEntryPerSubscriptionWithNullForNeverFetched` — user with three subscriptions (fetched at `2026-07-20 08:00:00`, never fetched, fetched at `2026-07-30 10:00:00`) plus another user's subscription: result has 3 entries, sorted for comparison, `[null, '2026-07-20T08:00:00', '2026-07-30T10:00:00']` (format each non-null as `Y-m-d\TH:i:s`, assert `\DateTimeImmutable` instances).
  - `UserStatisticsTest`: replace the `subscriptions()`/`tags()` helpers with plain timestamp lists and an int; every existing test keeps its assertions.
  - Controller: rename `testTheDetailCostsTheSameNumberOfQueriesHoweverManySubscriptionsAndTagsExist` → `testTheDetailFootprintCostsTwoReadsHoweverManySubscriptionsAndTagsExist`; expected `['subscriptions' => 1, 'tags' => 1, 'subscriptionTags' => 0]` at both sizes, counting `from subscription_tag`/`join subscription_tag` matches for the new key (use `QueryRecorder::queriesMatching`; check the SQL the ORM emits for the join table name first). Update its docblock and the fixture helper to say what it guards.
- [ ] **Step 2: Run** `php bin/phpunit --filter 'AdminUserControllerTest|UserStatisticsTest|SubscriptionRepositoryTest'` — expect FAIL.
- [ ] **Step 3: Implement** the three changes.
- [ ] **Step 4: Run** the same filter — PASS; also the MySQL leg for the repository test (`DATABASE_URL` to the Docker MySQL, `feedreader_test_wt…` db name); `composer cs`, `composer stan`, PHPMD on the three `src` files.
- [ ] **Step 5: Commit** `perf(#2625): the admin user detail reads fetch times and a tag count, not every feed's tags`
