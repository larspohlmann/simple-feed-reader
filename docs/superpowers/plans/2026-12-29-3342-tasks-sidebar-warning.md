# Sidebar Warning for Stuck Background Tasks Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Admins see one line at the top of the reader's sidebar while background tasks have had no good run for over an hour.

**Architecture:** The timing rules in `PlannedTaskOverview` move to a stateless service it shares with a new `OverdueTaskCount`, which reads only the task runs. `GET /api/admin/tasks/overdue-count` serves the number; a store on `StaleGatedLoad` reads it on load and with `SidebarCountsPoll`, and a small component shows it.

**Tech Stack:** Symfony 8.1, PHPUnit; Angular 22 signals, Transloco, Jest.

**Spec:** `docs/superpowers/specs/2026-12-29-3342-tasks-sidebar-warning-design.md`

## Global Constraints

- Overdue: the last good run (`keptUpAt`) is older than `max(3600, late limit)` seconds; exactly at the limit is not overdue. The late limit stays `max(2 × expected, expected + 300)`.
- "Piling up", a single failure and a task without any good run never count. No queue depth is read.
- The Tasks page's results do not change.
- Response: `{"overdue": <int>}`. Admin only through the existing `^/api/admin/` rule; a non-admin's client sends no request.
- No new dependency, no cache, no dismissing.
- PHP: `final readonly class`, no abbreviations, no comments unless the bar in CLAUDE.md is met, PHPMD-clean files, `Response::HTTP_*`. SCSS: sibling file, theme tokens only.
- Commits: `type(#3342): lower-case summary`, no attribution lines.
- Per task: targeted tests, plus `composer cs` and `composer stan` for PHP. The full gates run once, in Task 4.
- The Docker stack serves the main checkout, which another session uses. Never run `docker compose up` from here or switch its branch. Jest runs in a one-off container (`JEST` below), from the repo root:

```bash
docker run --rm -v "$PWD/frontend:/app" -v simple-feed-reader_frontend-node-modules:/app/node_modules:ro -w /app "$(docker inspect -f '{{.Config.Image}}' simple-feed-reader-frontend-1)" ./node_modules/.bin/jest <paths>
```

- `backend/vendor` must be a real directory, not a symlink (`test ! -L backend/vendor`); otherwise replace the link with `cp -R` of the main checkout's vendor.

## Review Focus

- A retired driver's rows (worker replaced by a tick): its sole-driver tasks must not warn forever. Task 1.
- A feature switched off while its last good run is old: no warning. Task 1.
- The account loads after the sidebar is built: an admin still gets the first request. Task 2 and 3.
- Sign-out and sign-in as a non-admin in the same tab: the old number is gone and nothing is requested. Task 2.
- The count endpoint fails: the last number stays and nothing else in the sidebar changes. Task 2.

---

### Task 1: Overdue count and its endpoint

**Files:**
- Create: `backend/src/Service/Operations/PlannedTask/PlannedTaskExpectations.php`, `backend/src/Service/Operations/PlannedTask/OverdueTaskCount.php`, `backend/src/Http/Admin/OverdueTasksJson.php`
- Modify: `backend/src/Entity/PlannedTaskRun.php`, `backend/src/Service/Operations/PlannedTask/PlannedTaskOverview.php`, `backend/src/Controller/Admin/AdminTaskController.php`, `backend/config/services.yaml:242`
- Test: `backend/tests/Service/Operations/PlannedTask/OverdueTaskCountTest.php`, `backend/tests/Controller/Admin/AdminTaskControllerTest.php`, `backend/tests/Service/Operations/PlannedTask/PlannedTaskOverviewTest.php` (constructor only)

**Interfaces — Produces:**
- `PlannedTaskRun::getLastAttemptAt(): ?\DateTimeImmutable` (latest of started, missed, failed; moved from the overview's `findLastAttemptAt()`)
- `PlannedTaskExpectations(int $tickIntervalSeconds)` with
  - `resolveExpectedSeconds(PlannedTask $task, ?PlannedTaskDriver $driver): int`
  - `resolveLateSeconds(int $expectedSeconds): int`
  - `isSoleDriverSilent(PlannedTask $task, array $runs, \DateTimeImmutable $now): bool` — false for a task any driver runs; `$runs` is `array<string, PlannedTaskRun>`; the 24 hours stay
- `OverdueTaskCount(PlannedTaskRunsInterface $runs, PlannedTaskExpectations $expectations, PlannedTaskActivity $activity, NaiveUtcClock $clock)` with `countOverdue(): int`
- `OverdueTasksJson::from(int $overdue): array{overdue: int}`

- [ ] **Step 1: Move the rules.** Bodies move unchanged. `PlannedTaskOverview` takes `PlannedTaskExpectations` in place of `$tickIntervalSeconds`; `isHidden()` keeps its waiting-work exception and asks `isSoleDriverSilent()` for the rest. In `services.yaml` the `$tickIntervalSeconds` argument moves to `PlannedTaskExpectations`.
- [ ] **Step 2: Prove nothing moved.** Change only the constructor call in `PlannedTaskOverviewTest`. Run `php bin/phpunit tests/Service/Operations/PlannedTask tests/Controller/Admin/AdminTaskControllerTest.php tests/EventListener/PlannedTaskRunListenerTest.php`. Expected: PASS. Commit: `refactor(#3342): one home for a planned task's expectations`.
- [ ] **Step 3: Write `OverdueTaskCountTest`**, with the run and clock helpers of `PlannedTaskOverviewTest`, tick interval 300, each case asserting `countOverdue()`:

| Test | Runs | Expected |
|---|---|---|
| `testNothingRecordedIsNotOverdue` | none | 0 |
| `testARunAnHourAgoIsNotOverdue` | Refresh, tick, −3600 s | 0 |
| `testARunOverAnHourAgoIsOverdue` | Refresh, tick, −3601 s | 1 |
| `testAnHourlyTaskGetsTwoIntervals` | Digests −7200 s; then −7201 s | 0; 1 |
| `testADailyTaskGetsTwoIntervals` | PlannerStatistics −172800 s; then −172801 s | 0; 1 |
| `testASingleFailureIsNotOverdue` | Refresh kept up −600 s, started and failed −10 s | 0 |
| `testATaskFailingForOverAnHourIsOverdue` | Refresh kept up −3601 s, started and failed −10 s | 1 |
| `testATaskWithoutAGoodRunIsNotCounted` | Refresh started and failed −2 hours, never kept up | 0 |
| `testAnUnusedFeatureIsNotCounted` | Trending −2 hours, `UnusedFeatureUse(Trending)` | 0 |
| `testFeaturesAreNotAskedWhileNothingIsOverdue` | Trending −10 s, `UnusedFeatureUse(Trending)` | 0, and `questions` is 0 |
| `testARetiredDriversOwnTaskIsNotCounted` | EntryCleanup, scheduler, −25 hours; Refresh, tick, −10 s | 0 |
| `testATasksOwnDriverStillActiveIsCounted` | EntryCleanup, scheduler, −2 hours; Refresh, scheduler, −10 s | 1 |
| `testAStoppedTickMakesEveryTaskOverdue` | Refresh, LinkCards, Trending, MaintenanceTick, tick, all −2 hours | 4 |

- [ ] **Step 4: Run it.** Expected: FAIL, class `OverdueTaskCount` not found.
- [ ] **Step 5: Implement `OverdueTaskCount`.** `private const int MINIMUM_SECONDS = 3600`. Collect the overdue runs first; return 0 when there are none, so the usual request costs one query; only then ask `PlannedTaskActivity::findInactiveTasks()`.
- [ ] **Step 6: Run it.** Expected: PASS.
- [ ] **Step 7: Write the endpoint tests** in `AdminTaskControllerTest` for `GET /api/admin/tasks/overdue-count`: 401 without a token, 403 for a reader, `['overdue' => 0]` for an admin with nothing recorded, and `['overdue' => 1]` with a persisted Refresh run whose `keptUpAt` is two hours old. Run: FAIL with 404.
- [ ] **Step 8: Add the action** `overdueCount(): JsonResponse`, route `/overdue-count`, name `api_admin_tasks_overdue_count`, GET. Run the Step 2 command: PASS. Then `composer cs`, `composer stan`, `composer md`.
- [ ] **Step 9: Commit** `feat(#3342): count the background tasks without a good run for an hour`.

### Task 2: Store and poll

**Files:**
- Create: `frontend/src/app/reader/overdue-tasks-api.ts`, `frontend/src/app/reader/state/overdue-tasks.store.ts` and `.spec.ts`
- Modify: `frontend/src/app/reader/shell/sidebar-counts-poll.service.ts` and `.spec.ts`, `frontend/src/testing/feature-count-testing.ts`

**Interfaces:**
- Consumes: `GET /api/admin/tasks/overdue-count` → `{ overdue: number }`
- Produces: `OverdueTasksApi.overdueTasks(): Observable<{ overdue: number }>` (in `reader`, which may not import `admin`); `OverdueTasksStore` (root) with `count: Signal<number>` and `reloadIfStale(): void`; `stubOverdueTasks()` and `FeatureCountStubs.overdueTasks`, provided by `provideFeatureCountStubs()`

- [ ] **Step 1: Write the store spec** after `notification-count.store.spec.ts`, with a stubbed `AuthService` whose `isAdmin` can change:
  - `asks nothing for a non-admin`: `reloadIfStale()`, `ctrl.expectNone(url)`, `count()` is 0
  - `loads the count for an admin`: answer `{ overdue: 19 }`, `count()` is 19
  - `asks once the account turns out to be an admin`: a refused call before does not stamp the window, so the next one asks at once
  - `asks again only once its answer is stale`: nothing within `SIDEBAR_RELOAD_INTERVAL_MS`, one request after it
  - `keeps the last count when the read fails`: 19 stays after a 500
  - `forgets the count at sign-out`: 0 after `TokenStore.clear()`, and a request on the wire is cancelled
- [ ] **Step 2: Run it** with `JEST src/app/reader/state/overdue-tasks.store.spec.ts`. Expected: FAIL, module not found.
- [ ] **Step 3: Implement** the API method and the store on `StaleGatedLoad`, `accountSignal(0)` and `onIdentityChange`. The admin check sits in `reloadIfStale()`, before the load.
- [ ] **Step 4: Extend the poll spec:** the steady tick, a regained tab and a long-hidden tick each call `overdueTasks.reloadIfStale`. Run: FAIL. Add the store to `reloadFeatureCountsIfStale()`. Run both specs: PASS.
- [ ] **Step 5: Commit** `feat(#3342): the sidebar poll asks for overdue tasks as admin`.

### Task 3: The warning in the sidebar

**Files:**
- Create: `frontend/src/app/reader/shell/sidebar/sidebar-task-warning.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar.component.{ts,html,spec.ts}`, `frontend/public/i18n/{en,de,fr,es}.json`, `docs/design-language.md` (the users of `<app-warning-box>`)

**Interfaces — Consumes:** `OverdueTasksStore.count()`, `OverdueTasksStore.reloadIfStale()`, `AuthService.isAdmin()`

Copy, under `reader`, beside `trialDayLeft`:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `taskBehind` | 1 background task is behind | 1 Hintergrundaufgabe hängt | 1 tâche de fond est en retard | 1 tarea en segundo plano está atrasada |
| `tasksBehind` | {{count}} background tasks are behind | {{count}} Hintergrundaufgaben hängen | {{count}} tâches de fond sont en retard | {{count}} tareas en segundo plano están atrasadas |

- [ ] **Step 1: Write the component spec:** asks the store once when created; renders nothing at 0; at 1 shows the singular text; at 19 shows "19 background tasks are behind"; is one link to `/settings/admin/tasks`; the glyph is `aria-hidden`.
- [ ] **Step 2: Write the sidebar spec cases:** shown to an admin as the element right before the first `.views-group` card; absent for a non-admin, while organising and while offline; appears when the account loads after the sidebar was built. Run both specs: FAIL.
- [ ] **Step 3: Implement `SidebarTaskWarningComponent`** (`app-sidebar-task-warning`, OnPush). Its constructor calls `reloadIfStale()`. The template is an `<a routerLink>` around `<app-warning-box>` with the global `.warning-glyph` and `.warning-text`; the host takes no space at 0 (`display: contents`). Text at `--fs-sm`, no underline, the focus ring visible, and an inline margin in the airy sidebar, whose body has no gap. `SidebarComponent` renders it behind `auth.isAdmin() && !organising() && !offline()`.
- [ ] **Step 4: Run both specs and the i18n specs.** Expected: PASS.
- [ ] **Step 5: Name the sidebar warning** in the design language's list of `<app-warning-box>` users.
- [ ] **Step 6: Commit** `feat(#3342): admins see stuck background tasks in the sidebar`.

### Task 5: The Tasks page explains the warning

Added on request after Task 3, together with the menu icon (already built).

**Files:**
- Rename: `OverdueTaskCount` → `backend/src/Service/Operations/PlannedTask/OverdueTasks.php`, its test likewise
- Create: `backend/src/Service/Operations/PlannedTask/Model/OverdueTasksModel.php`, `.../Model/StoppedDriverModel.php`
- Modify: `PlannedTaskExpectations`, `PlannedTaskOverview` (call only), `AdminTaskController`, `PlannedTasksJson` and their tests; `frontend/src/app/admin/admin.models.ts`, `admin-api.ts`, `frontend/src/app/settings/admin/tasks/tasks-section.component.{ts,html,scss,spec.ts}`, `frontend/public/i18n/{en,de,fr,es}.json`, `docs/design-language.md` (users of `<app-warning-box>`)

**Interfaces — Produces:**
- `PlannedTaskExpectations::findNewestRun(array $runs): ?PlannedTaskRun`, the run with the latest attempt; replaces `findNewestDriver()`, whose callers read `?->getDriver()`
- `StoppedDriverModel(PlannedTaskDriver $driver, \DateTimeImmutable $since)`
- `OverdueTasksModel(list<PlannedTask> $tasks, ?StoppedDriverModel $stopped)`
- `OverdueTasks::findOverdue(): OverdueTasksModel`; `stopped` is set when the newest attempt is more than 3600 s old, exactly 3600 s is not. No extra query.
- `PlannedTasksJson::from(array $statuses, OverdueTasksModel $overdue)`: each task gains `overdue: bool`, the top level gains `stopped: {driver: string, since: string}|null` (`DATE_ATOM`). `/overdue-count` keeps its response.
- `PlannedTaskDto.overdue: boolean`; `StoppedDriverDto { driver: 'scheduler' | 'tick'; since: string }`; `AdminApi.tasks()` answers `{ tasks, stopped }`

Copy, under `settings.tasks.warning`; `{{tasks}}` is the overdue tasks' translated names in the order of the response, joined by ", "; `{{ago}}` is `formatAgo(stopped.since)`:

| Key | en | de |
|---|---|---|
| `stuckOne` | 1 task has had no good run for over an hour: {{tasks}}. | 1 Aufgabe ist seit über einer Stunde nicht mehr gut durchgelaufen: {{tasks}}. |
| `stuck` | {{count}} tasks have had no good run for over an hour: {{tasks}}. | {{count}} Aufgaben sind seit über einer Stunde nicht mehr gut durchgelaufen: {{tasks}}. |
| `stopped.tick` | The last background task ran {{ago}}. Check the cron job that calls the maintenance tick. | Zuletzt lief eine Hintergrundaufgabe {{ago}}. Prüfe den Cronjob, der den Wartungs-Tick aufruft. |
| `stopped.scheduler` | The last background task ran {{ago}}. Check that the worker is running. | Zuletzt lief eine Hintergrundaufgabe {{ago}}. Prüfe, ob der Worker läuft. |

| Key | fr | es |
|---|---|---|
| `stuckOne` | 1 tâche n'a pas abouti depuis plus d'une heure : {{tasks}}. | 1 tarea lleva más de una hora sin completarse bien: {{tasks}}. |
| `stuck` | {{count}} tâches n'ont pas abouti depuis plus d'une heure : {{tasks}}. | {{count}} tareas llevan más de una hora sin completarse bien: {{tasks}}. |
| `stopped.tick` | La dernière tâche de fond a tourné {{ago}}. Vérifiez la tâche cron qui appelle le tick de maintenance. | La última tarea en segundo plano se ejecutó {{ago}}. Comprueba la tarea cron que llama al tick de mantenimiento. |
| `stopped.scheduler` | La dernière tâche de fond a tourné {{ago}}. Vérifiez que le worker est en marche. | La última tarea en segundo plano se ejecutó {{ago}}. Comprueba que el worker esté en marcha. |

- [ ] **Step 1: Rename and widen the service, tests first.** The existing cases assert `count($model->tasks)`. New: which tasks are named; `stopped` null at −3600 s and set at −3601 s with driver and time; null while any task was attempted recently, even as a miss or a failure; null with no rows; the newest attempt's driver wins.
- [ ] **Step 2: Endpoint and mapper, tests first.** The list marks an overdue task and not a healthy one, `stopped` in both forms; `/overdue-count` is unchanged.
- [ ] **Step 3: Component spec first:** no box when nothing is overdue, even with `stopped` set; one and several stuck tasks by name; both stopped texts, which win over the stuck text; the box goes when a refresh finds nothing overdue. The box sits above `.scroll`, inside the loaded branch.
- [ ] **Step 4: Implement, run the specs, commit** `feat(#3342): the tasks page explains the warning`.

### Task 4: Sign-off, review, gates, PR

- [ ] **Step 1: Render it for sign-off.** Serve the worktree's frontend natively on a spare port, with the count response stubbed to 19 and to 1. Screenshots for Lars: light and dark, desktop and phone width, boxed and airy sidebar. Wait for the sign-off; apply corrections.
- [ ] **Step 2: Whole-branch review,** then `/simplify`.
- [ ] **Step 3: Gates, once.** Backend: `composer cs`, `stan`, `md`, `tramp`, `composer infection:pre-pr`, `composer perf`, and the MySQL leg natively against a database named `feedreader_test_wt3342`. The two test legs share the worktree's cache, so they run one after the other. Frontend: `npm run check` and `npm run build`, with Jest apart from the test legs. PhpStorm does not analyse worktrees; the PR says so.
- [ ] **Step 4: Commit the coverage map last,** push, and open the PR into `develop` with `Closes #3342`: what the warning covers, its cost per request, what was left out. Do not merge, tag or deploy.
