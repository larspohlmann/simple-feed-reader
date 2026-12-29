# Polite Feed Polling Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ask publishers less often and accept every "come back later" they send.

**Architecture:** The outbound fetch layer reads the headers; `FeedScheduler` stays the one place that sets `nextFetchAt`. A refresh pass knows whether it honours host waits, and `FeedLane` withholds a feed whose host is waiting.

**Tech Stack:** PHP 8.5, Symfony 8.1, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-29-3345-polite-feed-polling-design.md`

## Global Constraints

- Quiet ceilings: 120 minutes; 360 when the last new entry is more than 3 days old; 720 when more than 7 days old. Never had one: 120. Timelines keep 15.
- Freshness and `<ttl>` are capped at 24 hours. Floors stay 5 and 15 minutes.
- A manual refresh ignores host waits and `nextFetchAt`, as today.
- No migration, no query change, no new dependency, no edit under `tests/PhpStan`.
- PHP as in CLAUDE.md: `final readonly class`, no abbreviations, comments only over the bar there, `Response::HTTP_*`, PHPMD-clean files.
- Commits: `type(#3345): lower-case summary`, no attribution lines.
- Per task: the named tests plus `composer cs` and `composer stan`, from `backend/`, foreground only. The full gates run once, in Task 6.

## Review Focus

- `Retry-After` on a 503 is a past date or garbage: an ordinary failure, not a feed that is never counted as failing. Task 2.
- A host wait runs and the user presses refresh: the feed is asked. Task 3.
- Withheld feeds must not keep `remaining` above 0 or lengthen the host's wait. Task 3.
- `Age` above `max-age`, `Expires: 0` or `-1`: no wait, never a negative one. Task 5.
- `max-age=31536000`: the feed is asked again after a day. Task 5.

---

### Task 1: Both forms of a gzip ETag

**Files:**
- Modify: `backend/src/Service/Outbound/Fetch/Model/RequestTicketModel.php` (`validatorHeaders()`)
- Test: `backend/tests/Service/Outbound/Fetch/Model/RequestTicketModelTest.php`

- [ ] **Step 1: Failing test** `testAGzipSuffixedEtagIsAlsoSentWithoutTheSuffix`, a data provider over the `If-None-Match` a feed ticket carries:

| ETag | `If-None-Match` |
|---|---|
| `"abc-gzip"` | `"abc-gzip", "abc"` |
| `W/"abc-gzip"` | `W/"abc-gzip", W/"abc"` |
| `"abc"` | `"abc"` |
| `"gzip-abc"` | `"gzip-abc"` |
| `"-gzip"` | `"-gzip"` |

- [ ] **Step 2:** Run `php bin/phpunit tests/Service/Outbound/Fetch/Model/RequestTicketModelTest.php`; the first two rows fail.
- [ ] **Step 3:** Add `private static function buildIfNoneMatch(string $etag): string`. One comment line: Apache appends the suffix and then does not recognise it.
- [ ] **Step 4:** Run again: PASS. Run `composer cs` and `composer stan`.
- [ ] **Step 5:** Commit `fix(#3345): a gzip etag is also sent without its suffix`.

### Task 2: A 503 with Retry-After rations, it does not fail

**Files:**
- Modify: `backend/src/Service/Outbound/Fetch/ResponseExchange/FeedResponseExchange.php` (`onHeaders()`), docblock of `Exception/FeedThrottledException.php`
- Test: `backend/tests/Service/Outbound/Fetch/ResponseExchange/FeedResponseExchangeTest.php`, `backend/tests/Service/Outbound/Fetch/BatchFeedFetcher/ConcurrentFeedFetcherTest.php`

**Interfaces:**
- Produces: a 503 whose `Retry-After` names at least `HostThrottle::MINIMUM_WAIT_SECONDS` throws `FeedThrottledException` with `retryAfterSeconds` set; the message names the real status.

- [ ] **Step 1: Failing tests** in `FeedResponseExchangeTest`:
  - `testAnOutageThatNamesItsEndIsAThrottle`: 503 with `Retry-After: 120` throws `FeedThrottledException`, `retryAfterSeconds` 120, message ending `HTTP 503`; the same with an HTTP date 120 seconds ahead of the clock.
  - `testAnOutageWithNoUsableEndIsAFailure` (provider: no header, `soon`, a date in the past, `0`, `59`): throws `FeedUnreachableException` with `statusCode` 503.
- [ ] **Step 2: Failing test** in `ConcurrentFeedFetcherTest`, `testAnOutageThatNamesItsEndIsAskedOnce`: a host with an IPv4 and an IPv6 address answers 503 with `Retry-After: 120`; exactly one request goes out. Follow the file's existing 429 and cross-family tests.
- [ ] **Step 3:** Run both files; the new tests fail.
- [ ] **Step 4:** Implement in `onHeaders()`. `FetchRetryPolicy` already ends on a `FeedThrottledException`; do not change it.
- [ ] **Step 5:** Run both files, `composer cs`, `composer stan`. Commit `feat(#3345): a 503 with retry-after waits as long as the site asks`.

### Task 3: Scheduled refreshes leave a waiting host alone

**Files:**
- Create: `backend/src/Service/Ingestion/Refresh/Model/PassOutcome/HostWaitPassOutcomeModel.php`
- Modify: in `backend/src/Service/Ingestion/Refresh/`: `Pass/RefreshPass.php`, `Pass/PassLane/FeedLane.php`, `Pass/PassOutcomeStore.php`, `PassFetcher/ConcurrentPassFetcher.php`, `RefreshRunner/RefreshRunner.php`, `FeedOutcomePersister.php`, the sealed list in `Model/PassOutcome/PassOutcomeModelInterface.php`; and `backend/src/Service/Ingestion/Feed/FeedScheduler.php`
- Test: `FeedLaneTest`, `FeedSchedulerTest`, `ConcurrentPassFetcherTest`, `RefreshRunnerTest`

**Interfaces:**
- Produces:
  - `RefreshPass::__construct(array $feeds, ClockInterface $clock, int $deadline, FeedClaims $claims, public bool $honoursHostWaits = false)`; `RefreshRunner` passes `!$request->force`.
  - `FeedLane::__construct(RefreshPass $pass, HostThrottle $hostThrottle, int $hostCapacity)`; `ConcurrentPassFetcher` gets `HostThrottle` injected.
  - `FeedLane::settle()` turns a withheld outcome into `HostWaitPassOutcomeModel` (no fields), stored through `PassOutcomeStore::storeHostWait(Feed $feed)` and `FeedOutcomePersister::storeHostWait(Feed $feed)`, both returning `FeedRefreshResultModel` with `FeedOutcome::Throttled`.
  - `FeedScheduler::waitForHost(Feed $feed): void` sets `nextFetchAt` to now plus `HostThrottle::remainingSeconds()`. It never calls `HostThrottle::record()`, whose 60-second minimum would lengthen the wait.

- [ ] **Step 1: Failing tests**
  - `FeedSchedulerTest::testAFeedWaitsForItsHostWithoutLengtheningTheWait`: record 90 seconds for `https://www.reddit.com/r/PHP/.rss`, advance the clock 60 seconds, `waitForHost()` on another reddit feed: `nextFetchAt` is 30 seconds away, `remainingSeconds()` is still 30, no failure, `lastFetchedAt` unchanged.
  - `FeedLaneTest`: `admits()` is false for a feed on a waiting host in a pass that honours waits, true in one that does not, true on another host; a withheld outcome settles as `HostWaitPassOutcomeModel`. Adapt the existing tests to the constructor.
  - `ConcurrentPassFetcherTest::testAThrottledHostGetsNoFurtherRequestInTheSamePass`: three feeds on one host, host capacity 1, the first answers 429 with `Retry-After: 600`, outcomes stored as they land: one request goes out.
  - `RefreshRunnerTest`: with a waiting host, a scheduled run fetches nothing from it, reports the feed as throttled and `remaining` 0, and the feed is not due on the next run; a forced run fetches it.
- [ ] **Step 2:** Run the four files; the new tests fail.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the four files plus `tests/Service/Ingestion/Refresh`, `composer cs`, `composer stan`, `composer tramp`.
- [ ] **Step 5:** Commit `feat(#3345): a scheduled refresh leaves a waiting host alone`.

### Task 4: Slower ceilings for quiet feeds

**Files:**
- Modify: `backend/src/Service/Ingestion/Feed/FeedScheduler.php`
- Test: `backend/tests/Service/Ingestion/Feed/FeedSchedulerTest.php`

- [ ] **Step 1: Failing test** `testAQuietFeedsCeilingFollowsItsLastNewEntry`, provider; the feed's stored interval is 719, then `recordNotModified()`. Clock: 2026-07-21 12:00:00.

| Last new entry | URL | Interval |
|---|---|---|
| never | RSS | 120 |
| 2026-07-18 12:00:00 (exactly 3 days) | RSS | 120 |
| 2026-07-18 11:59:59 | RSS | 360 |
| 2026-07-14 12:00:00 (exactly 7 days) | RSS | 360 |
| 2026-07-14 11:59:59 | RSS | 720 |
| 2026-07-01 00:00:00 | `social:mastodon:1:list:7` | 720 |
| 2026-07-01 00:00:00 | `social:mastodon:1:home` | 15 |

  And `testAQuietFeedSlowsDownStepByStep`: last entry 8 days ago, interval 120; five empty fetches give 180, 270, 405, 608, 720. And `testANewEntryEndsTheQuietPace`: interval 720, `recordSuccess()` with 1 new entry gives 5.
- [ ] **Step 2:** Run the file; the new tests fail except the last.
- [ ] **Step 3:** Implement: `pickPace()` takes its 2-hour ceiling from `private function pickQuietCeiling(Feed $feed): int`. Constants `QUIET_CEILING_MINUTES = 360`, `DORMANT_CEILING_MINUTES = 720`, `QUIET_AFTER_DAYS = 3`, `DORMANT_AFTER_DAYS = 7`.
- [ ] **Step 4:** Run the file, `composer cs`, `composer stan`, `composer md`. Commit `feat(#3345): quiet feeds are asked every 6, then every 12 hours`.

### Task 5: The publisher's minimum wait

**Files:**
- Create: `backend/src/Service/Outbound/Fetch/Support/FreshnessHeader.php`, `backend/src/Service/Ingestion/Feed/Model/PublisherWaitModel.php`, and their tests
- Modify: `Outbound/Fetch/Model/FetchResponseModel.php`, `Outbound/Fetch/ResponseExchange/FeedResponseExchange.php`, `Ingestion/Parser/Model/ParsedFeedModel.php`, `Ingestion/Parser/FeedFormatParser/Rss2Parser.php`, `Ingestion/Refresh/Model/IncomingFeedModel.php`, `Ingestion/Refresh/FeedOutcomePersister.php`, `Ingestion/Refresh/IncomingPageStore.php`, `Ingestion/Feed/FeedScheduler.php`, `Library/Subscription/FirstFetchRecorder.php` (all under `backend/src/Service/`)
- Test: `FeedResponseExchangeTest`, the RSS 2 parser test, `FeedSchedulerTest`, `FeedOutcomePersisterTest`, `FirstFetchRecorderTest`

**Interfaces:**
- Produces:
  - `FreshnessHeader::secondsFrom(ResponseInterface $response, \DateTimeImmutable $now): int`, 0 for none. `$now` stands in for a missing `Date`.
  - `FetchResponseModel::$freshForSeconds` (int), last argument of `fetched()` and `notModified()`, default 0.
  - `ParsedFeedModel::$ttlMinutes` (`?int`, default null).
  - `PublisherWaitModel::__construct(public int $freshForSeconds = 0, public int $ttlMinutes = 0)`, both cut to 24 hours by the constructor, and `::none()`.
  - `IncomingFeedModel::$freshForSeconds` (int, default 0), set by `parsed(ParsedFeedModel $parsed, int $freshForSeconds)`, and `publisherWait(): PublisherWaitModel`.
  - `FeedScheduler::recordSuccess(Feed $feed, int $newEntryCount, PublisherWaitModel $wait)` and `recordNotModified(Feed $feed, PublisherWaitModel $wait)`: the stored interval is at least `ttlMinutes`; `nextFetchAt` is at least `freshForSeconds` away, and freshness never changes the stored interval.

- [ ] **Step 1: Failing test** `FreshnessHeaderTest`, provider; `Date` and the clock are Tue, 21 Jul 2026 12:00:00 GMT:

| Headers | Seconds |
|---|---|
| none | 0 |
| `Cache-Control: public, max-age=900` | 900 |
| `Cache-Control: Max-Age="900"` | 900 |
| `max-age=900` and `Age: 600` | 300 |
| `max-age=900` and `Age: 1000` | 0 |
| `s-maxage=900` | 0 |
| `no-cache, max-age=900` | 0 |
| `max-age=900, no-store` | 0 |
| `max-age=0` and `Expires` in an hour | 0 |
| `max-age=soon` and `Expires` in an hour | 3600 |
| `Expires` in an hour | 3600 |
| `Expires` in an hour, no `Date` | 3600 |
| `Expires: 0`, `Expires: -1`, `Expires` in the past | 0 |

- [ ] **Step 2: Failing tests** elsewhere:
  - `FeedResponseExchangeTest`: a 200 and a 304 with `max-age=900` both carry `freshForSeconds` 900.
  - RSS 2 parser: `<ttl>60</ttl>` gives 60; missing, empty, `abc` and `-5` give null.
  - `FeedSchedulerTest`: new entry and freshness 900: next fetch 12:15:00, interval 5. Freshness 31536000: next fetch a day later. New entry and ttl 60: interval 60. ttl 1: interval 5. ttl 10000: interval 1440. A 304 with freshness 60 on interval 60: next fetch 13:30:00.
  - `FeedOutcomePersisterTest`: a stored 200 and a 304 each move `nextFetchAt` by the response's freshness.
  - `FirstFetchRecorderTest`: a document with ttl 60 gives interval 60.
- [ ] **Step 3:** Run them; they fail. Implement. Existing callers of the two scheduler methods in tests pass `PublisherWaitModel::none()`.
- [ ] **Step 4:** Run the named tests plus `tests/Service/Ingestion` and `tests/Service/Library/Subscription`, `composer cs`, `composer stan`, `composer md`, `composer tramp`.
- [ ] **Step 5:** Commit `feat(#3345): no fetch before max-age or ttl allows it`.

### Task 6: Verify the branch

- [ ] **Step 1:** Whole-branch review, then `/simplify`.
- [ ] **Step 2:** One scheduled refresh on the dev stack (`docker compose restart worker`, then watch one sweep): no new errors in today's dev log, and `next_fetch_at` of feeds quiet for over a week moves past 2 hours.
- [ ] **Step 3:** The pre-PR gates of CLAUDE.md for a backend-only branch, started together: cs, stan, md, tramp, the MySQL leg, `composer infection:pre-pr`, `composer perf`, PhpStorm lint. The coverage map is the last commit.
- [ ] **Step 4:** Push and open the PR against `develop` with `Closes #3345`.
