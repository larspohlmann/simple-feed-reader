# SQL performance suite

A black-box check that the queries the app sends to MySQL still read the tables the way
we decided they should (#2755). It seeds a deterministic dataset, runs the hot paths
(entry list, counts, search, mark-read, curation, activity, prune, background sweeps),
captures every `SELECT`/`UPDATE`/`DELETE` they emit, and runs `EXPLAIN FORMAT=JSON` on each.
MySQL 8.4 only; it is **not** part of CI and not part of the SQLite leg.

**Contents:**
[1 What it checks](#1-what-it-checks) ·
[2 Running it](#2-running-it) ·
[3 Reading a failure](#3-reading-a-failure) ·
[4 Moving a pin, or fixing the query](#4-moving-a-pin-or-fixing-the-query) ·
[5 Adding a scenario](#5-adding-a-scenario) ·
[6 Adding an allow-list entry](#6-adding-an-allow-list-entry) ·
[7 The dataset](#7-the-dataset)

---

## 1. What it checks

Three checks run on every captured statement, plus the pins a scenario declares.

- **Hard rules** (`tests/Performance/Plan/HardRules.php`):
  - a full scan (`ALL`) of a large table (`entry`, `entry_state`, `entry_category`,
    `subscription_day`, `trending_story_entry`, `saved_search_entry`, `link_card`,
    `shared_link`, `canonical_item`);
  - on a *request* scenario that reads `entry`: a filesort or a temporary table over more
    than 10,000 estimated rows (`MAX_SORT_INPUT_ROWS`), or over an unknown number of rows.
    Background scenarios are exempt from the sort rule, not from the full-scan rule.
- **Unknown tables** (`SchemaTables`): a table name in the plan that is neither a schema
  table nor a derived one means an alias the plan reader could not map, which would slip
  past the hard rules. That fails too.
- **Plan pins** (`PlanPin`): "statements from origin O read table T first with key K",
  written per hot statement in its scenario. They hold the index decisions the branch
  made (the counts use `idx_entry_feed_root`, the read count `idx_entry_state_viewed_at`, …).
  - A pin checks the statement's **first** read of its table, the outer walk. Later
    reads of the same table (subqueries, joins) may use other keys.
  - Join order is not pinned.
  - A pin whose origin emitted no statement fails, so a pin cannot go stale silently.

### Why pins and not a snapshot

An earlier design recorded every statement's plan and compared it with a baseline. On the
shared Docker MySQL, plans for near-tie statements flip between runs (buffer-pool
residency, InnoDB statistics drifting mid-session): about 25 statements moved to another
`entry` key between two compare runs with no code change. A snapshot therefore fails for
reasons unrelated to the code. Do not add one back; pin the decision you care about.

## 2. Running it

From `backend/`, with the Docker stack up (`docker compose up -d`; MySQL on
`127.0.0.1:33306`):

```bash
composer perf             # skipped unless a query-bearing file changed
composer perf -- --force  # run regardless
```

`bin/perf.sh` skips (exit 0) when nothing under these paths differs from the base, in
commits, the working tree or untracked files: `backend/src/Repository/`,
`backend/src/Entity/`, `backend/src/Enum/`, `backend/src/Doctrine/`,
`backend/src/Pagination/`, `backend/migrations/`, `backend/config/packages/doctrine.yaml`,
`backend/tests/Performance/`.

The dataset is reused for up to 7 days, and every scenario runs at its seed date: the seeders
date every row back from midnight UTC of the seed day, and `PerfTestCase` freezes the clock
there, so the trending day window and the other "recent" reads see the rows laid out for them
whatever the hour or the dataset's age (#2891). Every run starts with `ANALYZE TABLE` on all
tables. Each scenario's writes are rolled back, InnoDB's in-memory row counts are not, so
without the refresh a reused dataset drifts towards "empty" tables run by run and plans
flip to full scans of tables the optimizer thinks hold no rows (#2821).

| Variable | Effect |
|---|---|
| `PERF_DIFF_BASE` | Ref the skip check diffs against; default `origin/develop`. If it does not resolve the script stops and says to fetch it (or use `--force`). |
| `PERF_DATABASE_URL` | Overrides the database URL; otherwise it is derived from the `php` container's `DATABASE_URL`, pointed at the host port and the perf database. |

It runs in the pre-PR gate (see `CLAUDE.md`, Testing) and never in CI.

## 3. Reading a failure

A failing scenario prints `Scenario::testName: N finding(s):` and one line per finding,
each starting with the origin (`Repository::method`) of the statement. The kinds:

```text
UnreadCountRepository::perSubscription: full scan of entry
EntryListRepository::findPage: filesort over ~48,200 rows on a request reading entry
EntryListRepository::findPage: temporary table over an unknown number of rows on a request reading entry
SomeRepository::find: EXPLAIN names e2, neither a schema table nor a virtual one, so the hard rules cannot judge it
SubscriptionEntryCountRepository::forUser — entry: expected key idx_entry_feed_root, got idx_entry_feed_created
SubscriptionEntryCountRepository::forUser — entry: expected key idx_entry_feed_root, but the origin emitted no statement
SubscriptionEntryCountRepository::forUser — entry: expected key idx_entry_feed_root, but no statement from the origin reads entry
```

(The class and method names are examples; the message wording is the code's.)

- *full scan / filesort / temporary table*: a hard rule. Find the query and the index it
  lost or never had.
- *EXPLAIN names …*: the plan reader met a name it cannot map; fix the reader or the
  query's alias handling in `tests/Performance/Plan/`.
- *expected key … got …*: a pin. `got none` is a read without any key.
- *emitted no statement / reads no entry*: the scenario no longer reaches the pinned
  query (refactored away, renamed origin, or the data no longer triggers it). Update the
  pin's origin or the scenario; do not delete the pin to get green.

## 4. Moving a pin, or fixing the query

Move a pin when the new key is an intended index decision: you added, replaced or dropped
an index on purpose and the scenario diff in the PR shows the pin changing with it, where a
reviewer sees it.

Fix the query or the index instead when the change was not intended: a dropped index, a
predicate that stopped matching one, a new filter on a non-leading column. A pin that
moves in a PR with no index decision behind it is the suite working.

## 5. Adding a scenario

Scenarios live in `tests/Performance/Scenario/*ScenarioTest.php`, extend `PerfTestCase`
and read like this (`CountsScenarioTest`):

```php
$this->assertScenario(
    ScenarioKind::Request,
    static fn () => $tallies->buildTallies($user, TrendingWindow::Day),
    new PlanPin('UnreadCountRepository::perSubscription', 'entry', 'idx_entry_feed_root'),
);
```

- `ScenarioKind::Request` for what a user's HTTP request triggers (gets the sort rule),
  `ScenarioKind::Background` for workers and sweeps.
- Fetch services with `$this->service(...)`, the user with `$this->mainUser()`, ids with
  `$this->seededIds()`. The scenario must emit at least one explainable statement.
- Pin each statement whose key is a decision: origin (`Class::method` of the first
  `App\Repository` frame in the backtrace, else the first `App\` frame, as in the messages
  above), table, key. Run the scenario once and take the keys
  from the plan, then check each is the one you meant, not just the one it picked.
- Use `captureStatements()` plus `assertPlans()` when the scenario needs steps between.

## 6. Adding an allow-list entry

`tests/Performance/Plan/AllowList.php` exempts one origin from one hard rule
(`full-scan`, `filesort`, `temporary-table`). An entry carries `origin`, `rule`, a
`reason` that says why the cost is by design (with a measurement), and the `issue` that
decided it. No entry without all four. The only one today is the unreferenced-link sweep
doing a full scan by design.

## 7. The dataset

The database is `feedreader_test_perf` in `DATABASE_URL`; the test environment's
`dbname_suffix` makes it `feedreader_test_perf_test`. The seed is deterministic
(`SeedRandom`, seed 2755), so two checkouts see the same data.

`tests/Performance/bootstrap.php` reseeds (drop, create, migrate, seed) when
`Seed/SeedMarker.php` says the dataset is not current: the marker table is missing or
empty, the source hash differs (a migration or a `tests/Performance/Seed` class, tests
excepted, added, removed or edited), or the seed is more than 7 days old. Otherwise the run reuses it.
