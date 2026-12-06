# SQL performance suite — design (#2755)

## Intent

#2753 showed how a query-plan regression slips through: one index added for threads (#2658,
`idx_entry_parent`) made MySQL drive the per-subscription counts from `parent_id IS NULL`, and
`/api/subscriptions/counts` went from ~128 ms to 3–8 s. Every test stayed green: the suite runs small
fixtures, on SQLite, and checks results, not the plan MySQL picks.

This suite fails when one of the queries that can slow the app down changes plan or grows past a row
budget, on MySQL, at realistic size, before the branch becomes a PR.

## Goals

- Cover every query that can slow the app down: the reader's requests **and** the worker's background
  jobs, not only the counts.
- Deterministic verdicts: the result must not depend on machine load (other sessions run MySQL gates on
  the same Docker MySQL at the same time).
- A failure names the scenario and the repository method that sent the statement, and says what changed.
- Removing the #2753 covering index makes the suite fail and names the counts queries.

## Non-goals

- **No CI job** (Lars, 2026-12-06): a local gate only.
- **No SQLite plans.** Production runs MySQL; the native SQLite leg is a dev-speed convenience.
- No wall-time assertions. Timings are printed for information, never asserted.
- No black-box HTTP timing against the Docker stack.

## Anti-goals

- A suite that is flaky, or whose baseline gets regenerated whenever it complains, so it blesses the
  regression it was meant to catch.
- Hand-written copies of the SQL: they drift from the code on the first repository change.

## Approaches considered

1. **Capture the app's own SQL, check its plan** — chosen. Scenarios call the real services/repositories
   in-kernel; a DBAL middleware records every statement; each one is `EXPLAIN FORMAT=JSON`ed and checked.
   Cannot drift from the code.
2. Hand-written SQL copies — rejected, drift.
3. Timing endpoints on the Docker stack — rejected: says *that* but not *why*, noisy under concurrent
   load, and e2e-style runs only work from the checkout that owns the stack.

## Which queries (the inventory)

Ranked from the dev MySQL's `performance_schema.events_statements_summary_by_digest` (total time over the
stack's life) plus the reader paths the app hits constantly. Each scenario names its entry point; the
statements it emits are what get checked.

**Requests (reader):**

| Scenario | Entry point (service level) | Hot statements inside |
|---|---|---|
| counts poll / boot | `SurfaceTallies::buildTallies` (all of `SubscriptionTallyReader` + trending unopened tally) | `UnreadCountRepository::perSubscription`, `SubscriptionEntryCountRepository::forUser`, `EntryStateRepository::stateCountsForUser`, `RecommendationItemRepository::countForYou`, `YourStreamEntryRepository::countMembersAndUnread`, `TrendingStoryRepository::rankedForUser` |
| entry list, per view | `EntryListRepository::listForUser` for all items, feed, tag (with descendants), group, network, unread, favorites, kept, viewed, liked, muted; first page and a keyset page 2 | `EntryProjection`, `DateOrderedPage` (+ `JOIN_PREFIX` hint), `EntryDuplicateAttacher` |
| For you list | `ForYouFeed::page` | `RecommendationItemRepository::listForYou` |
| Your stream list | `YourStreamEntryRepository::listMembers` | |
| saved searches | `SavedSearchTallies` (list), `SavedSearchEntries::list` all and one | `unreadMemberIdsBySavedSearch`, `memberCountsBySavedSearch`, `listMembers` |
| trending | `TrendingStories::forReader`, `TrendingStoryEntries::list` | `rankedForUser`, `shownEntriesByStory`, `viewedStoryIds`, `rowsByIdsForUser`, story entry counts |
| search (LIKE fallback) | `LikeEntrySearch::search` | `EntryListRepository::searchForUser` |
| mark-read, every scope | `MarkReadService::mark` (all/feed/tag/network/group), `MarkEntriesReadService`, For you, Your stream, saved search, search, trending story | `hideUnreadInFeedsUntil`, `hideUnreadAmong`, the copy-propagation statements, each scope's `unread…IdsUpTo` |
| reading activity | `ReadingActivityCounter` | `SubscriptionDayRepository::rowsSince` |
| label tallies | `LabelRepository::countTalliesForUser` | |
| For you run status | `RecommendationForYouSummaryProvider` | `countForYouIncludingRead` |

**Background (worker):**

| Scenario | Entry point | Hot statements inside |
|---|---|---|
| prune | `EntryPruner::prune` | `RetentionRepository::rankBoundaryBeyond` (top by total time), `feedIdsOverCap`, `deletablePastBoundary`, `deleteEmptyCompletedRuns`, `SharedLinkRepository::sweepUnreferenced`, `CanonicalItemRepository::deleteUnreferenced` |
| subscription history | `SubscriptionHistoryRecorder` | `SubscriptionDayRepository` |
| trending rebuild | `TrendingSnapshotBuilder` for one user | `TrendingEntryRepository::activeFeedCount`, `chunkAfter` |
| story AI due | `StoryTitleTask` due lookup | `TrendingStoryRepository::findStoriesDueForTitle` |
| Your stream sweep | `YourStreamBackground` / `YourStreamWordBuilder` | `YourStreamSourceRepository::findNewestEntries`, `findEntries` |
| saved-search membership sweep | `SettledCeiling` + one sweep tick | `EntryMembershipSweepRepository::settledCeilingId` |
| refresh ingest lookups | the per-feed lookups a refresh runs (duplicate/url-hash lookup, `ShareEnrichmentRepository::hasPendingForFeed`) | |

The builder may merge or split scenarios; the coverage above is the requirement. A scenario that has to
reach a service whose collaborators make a network call (LLM, HTTP) stubs those collaborators — only the
SQL is under test.

## What it asserts

Per captured statement (fingerprinted: SQL with literals normalised, plus the repository method found
from the call stack):

1. **Hard rules**, independent of any baseline, so regenerating the baseline cannot bless them:
   - no `access_type: ALL` (full scan) on a large table — `entry`, `entry_state`, `entry_category`,
     `subscription_day`, `trending_story_entry`, `saved_search_entry`, `link_card`, `shared_link`,
     `canonical_item` — in any scenario;
   - no `using_filesort` / `using_temporary_table` on a request scenario's statement that touches `entry` when
     MySQL estimates more than 10,000 rows going into the sort or temporary table (Lars, 2026-12-06: a sort over
     a bounded per-user set — a page, a story, the user's mutes or saved-search members — passes; a sort over
     entry volume fails; the baseline still catches a plan change on any of them).
   - Exceptions live in one allow-list in the suite, each with its reason and issue number. Background
     statements that legitimately scan (e.g. `feedIdsOverCap` grouping all roots) go there.
2. **Plan snapshot**: a committed baseline (JSON, one entry per fingerprint) records per table in the
   plan: access type, chosen key, `used_key_parts`, filesort/temporary flags, and the estimated rows
   examined. A changed key or access type fails; an estimated-rows figure above **2×** its baseline fails;
   a new fingerprint fails until it is added to the baseline; a fingerprint no longer emitted is reported
   (stale) and fails, so the baseline stays exact.
3. `composer perf:update` rewrites the baseline. Its diff is the review artifact: a PR that changes a plan
   shows the old and new access path side by side.

Estimates come from `EXPLAIN` and table statistics, not execution, so concurrent load on the shared
MySQL does not change a verdict. After seeding, `ANALYZE TABLE` runs on every table so statistics are
fresh; persistent stats with a fixed `innodb_stats_persistent_sample_pages` on the perf tables keep
them stable between runs (builder: verify stability by running twice on a fresh seed).

A failure message reads like:
`counts poll: UnreadCountRepository::perSubscription — entry: key idx_entry_feed_root_covering → idx_entry_parent, rows 1.2k → 168k`.

## Data

- A dedicated database, `feedreader_test_perf`, on the Docker MySQL (`127.0.0.1:33306`), allowed by
  the `feedreader` user's `feedreader\_test%` grant and clear of the other legs' `feedreader_test<N>`.
- Schema from **migrations** (`doctrine:migrations:migrate`), not ORM metadata, so the indexes are the
  ones production gets.
- A deterministic generator (fixed seed) shaped after the dev database (2026-12-06): one main user with
  ~900 subscriptions, three more users with ~200, ~20 and ~10; ~980 feeds, some on networks
  (Mastodon/Bluesky/Lemmy) and some profile feeds; **~170k entries**, ~1.5 % thread replies (`parent_id`),
  ~12.5k canonical items shared across feeds, url-hash duplicates across feeds; entries spread over the
  retention window, some feeds over the cap; entry_state with reads, favorites, kept, viewed;
  `marked_read_until` on some subscriptions; ~550 muted entries and some muted terms; a tag tree with
  `subscription_tag`; ~280k `entry_category`; saved searches with members; a recommendation run with
  items; Your stream settings, words and entries; trending stories with entries and placements;
  ~33k `subscription_day`; shared links, link cards, share enrichments.
- Inserted with bulk DBAL statements; target under ~2 minutes for a fresh seed.
- Re-seeded only when needed: a marker table records the generator version and a hash of `migrations/`;
  `composer perf` reseeds when either differs, otherwise reuses the database. Scenarios that write
  (mark-read, prune) run inside a transaction that is rolled back, so the dataset stays as seeded.

## Where it lives and how it runs

- `backend/tests/Performance/` — its own PHPUnit testsuite, excluded from the default suite (like
  `tests/E2e`), so `php bin/phpunit`, ParaTest and Infection never run it.
- The seeder lives under `tests/Performance` too (it is test tooling, not a production command) and is
  run by a composer script.
- **`composer perf`** (→ `bin/perf.sh`): runs only when the branch changes queries. It diffs
  `origin/develop...HEAD` plus the working tree; if nothing under `backend/src/Repository/`,
  `backend/src/Entity/`, `backend/src/Enum/`, `backend/src/Doctrine/`, `backend/migrations/`,
  `backend/config/packages/doctrine.yaml` or `backend/tests/Performance/` changed, it prints that it
  skipped and why, and exits 0. `composer perf -- --force` runs regardless. It checks the Docker MySQL is
  reachable and fails with the `docker compose up -d` hint otherwise. Works from a worktree (in-kernel,
  native PHP against the published port — not the bind-mounted container).
- Timings per scenario are printed after the run, labelled as informational.

## Workflow changes

- CLAUDE.md: `composer perf` in the command list; in "Gate cadence", the pre-PR set gains `composer perf`
  (it skips itself when no query changed). Not in CI.
- `docs/performance-suite.md`: how to read a failure, when updating the baseline is right (an intended
  plan change, reviewed in the baseline diff) and when it is not (a regression: fix the query or index),
  how to add a scenario, how to add an allow-list entry.

## Proof the suite works

- With #2753's covering index `idx_entry_feed_root` dropped from the perf database, the suite fails and
  names `UnreadCountRepository::perSubscription` and `SubscriptionEntryCountRepository::forUser`.
  First spike of the plan: confirm the seeded data makes MySQL pick `idx_entry_parent` without the
  covering index, as it does on the dev database; tune the data shape until it does.
- Each hard rule is shown to fail once by a deliberate break (a scenario query with the index hint
  removed or a forced full scan).
- Two consecutive runs on one seed produce the same verdict and the same baseline.

## Optimising the hot statements (Lars, 2026-12-06)

Optimisations the suite or the inventory turns up are made **in this branch**: when a hot statement
breaks a hard rule or reads far more than it needs, fix the query or add/replace the index (a migration
on MySQL and SQLite, as #2753 does) instead of allow-listing it. Each fix is its own commit with the
before/after `EXPLAIN` (and `EXPLAIN ANALYZE` time on the dev database, informational) in the commit
body and the PR. The allow-list is only for a scan that is inherent to the job (e.g. a background
grouping over all roots) and cites #2755 with the reason; no new issues are opened for findings.
Every optimisation keeps the results identical: the existing functional tests must stay green.

## Findings rulings (Lars, 2026-12-06)

- Hard rule 2 carries the 10,000-row threshold above.
- Plan variants (Lars, 2026-12-06): on the shared Docker MySQL the optimizer's estimates shift with buffer-pool
  residency, so ~15 statements flip between near-tie plans run to run, and frozen statistics did not help. The
  baseline therefore records every plan variant a statement shows: `composer perf:update` runs the suite three times
  and stores each distinct plan per statement; a run fails when a statement shows a plan not among its recorded
  variants, or reads more than 2× the rows of its closest recorded variant. A newly accepted variant appears in the
  `baseline.json` diff for review. The #2753 regression still fails: `idx_entry_parent` is never a recorded variant.
- Reading activity: besides the covering index, `LiveDayCounter` counts live only the subscription/day pairs that
  lack stored history (usually today), not the whole window for every subscription; functional tests prove the
  activity numbers are unchanged.

## Calls made (builder check)

- **The #2753 index and the baseline.** The hard rules do not catch #2753 (its bad plan is a `ref` on
  `idx_entry_parent`, not a scan); only the snapshot does, so the committed baseline must never be
  generated without the covering index. #2753 merged on 2026-12-06 and develop is merged into this
  branch, so `idx_entry_feed_root` (migration `Version20261206120000`) is in place; the proof drops it
  by hand on the perf database.
- **Data spike.** The shape above is a starting point. The builder may go beyond it (more entries,
  another reply share or per-feed spread) and may read the dev database's distributions read-only to
  copy them. If no shape makes MySQL pick `idx_entry_parent` without the covering index, stop and report.
- **Skip paths** also include `backend/src/Pagination/`.
- **Dates.** Seeded data is relative to the seed date, which the marker table records; a seed older than
  7 days is rebuilt, so trending windows and retention cut-offs see the same distribution.
- **MySQL version** (Lars, 2026-12-06): plans are checked on the Docker MySQL 8.4 only, one baseline.
  Strato's 8.0.36 is not checked; a regression specific to 8.0 is accepted as out of reach.

## Left to the builder

- Fingerprint normalisation details and the baseline file layout.
- How the call stack is mapped to the repository method (first `App\Repository` frame).
- Exact row counts per table, within the shape above.
- How each scenario obtains its service (container `get` in the test kernel is fine).

## Plan pins replace the snapshot (Lars, 2026-12-06)

The recorded-variant baseline did not hold either: besides near-tie variants, MySQL's sampled statistics drift
mid-session on the shared server, and ~25 statements moved to another `entry` key between two compare runs. Lars
chose to compare less: the per-statement snapshot (`baseline.json`, variants, `composer perf:update`, the 2× rows
rule) is removed. The suite keeps

- the hard rules (full scan of a large table; a sort or temporary table over more than 10,000 estimated rows on a
  request reading `entry`), and
- explicit **plan pins**, written per hot statement in its scenario: "origin O reads table T with key K" — the
  index decisions this branch and #2753 made (the counts use `idx_entry_feed_root`, the arrival count
  `idx_entry_feed_created`, the read count `idx_entry_state_viewed_at`, …). A pin whose origin no longer runs fails
  too, so a pin cannot silently go stale.
  A pin checks the statement's first read of T (its outer walk); later reads of T in subqueries may use other
  keys, since one list statement reads `entry` four or five times. Join order is not pinned.

Dropping `idx_entry_feed_root` still fails the suite and names both counts queries, through their pins. This
supersedes the "Plan snapshot" and "Plan variants" parts above.
