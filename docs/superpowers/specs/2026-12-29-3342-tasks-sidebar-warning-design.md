# Sidebar warning when background tasks are stuck (#3342)

## Why

On 2026-12-29 the machine that calls `POST /maintenance/tick` dropped off the network. Two hours later 348 of 422
feeds were due, and an admin noticed only by opening Settings › Tasks. The admin should see it in the reader, but only
when something is wrong: a queue that is catching up settles by itself and must not warn.

## Behaviour

- **When.** The warning counts the tasks without a good run for over an hour, or for the Tasks page's late limit where
  that is longer (hourly and daily tasks: two intervals). A good run is one that kept up, or found nothing to do.
- **What it ignores.** A single failed run, and the "Piling up" status. A task that fails on every run counts once its
  last good run is old enough.
- **Never had a good run.** Not counted: a task a deploy just added would warn until its first run. The Tasks page
  shows it as late.
- **What it says.** One line with a warning glyph: "19 background tasks are behind", with a singular form, in all four
  languages. The whole line links to Settings › Tasks.
- **Where.** Above the "All items" card: on the phone directly below the "Feeds" title, on desktop below the search
  field. Hidden while organising and while offline.
- **In the settings menu.** The "Background tasks" entry wears the same warning glyph, named with the same text; while
  the Admin group is closed, its heading wears it. The menu asks for the count when it opens.
- **On the Tasks page.** While the count is above 0, a warning box above the table says why, in one of two forms:
  - Some tasks are stuck: "2 tasks have had no good run for over an hour: Feed refresh, Link cards."
  - Nothing has been attempted for over an hour: when the last background task ran, and what to check: the cron job that
    calls the maintenance tick, or the worker, whichever ran last.
- **No dismissing.** It goes away once the tasks have had a good run.

The Tasks page keeps its statuses and its table. A task can read "Late" there for up to an hour before the sidebar warns.

## Server

`GET /api/admin/tasks/overdue-count` answers `{"overdue": 19}`. `ROLE_ADMIN` applies through the `^/api/admin/` rule.
It is a bearer-token JSON request like any other, so a native client can use it.

It reads the task runs (at most 27 rows). Only for an overdue task it also asks whether that task's feature is in use,
with the checks the tick already runs. It reads no queue depth, so it needs no cache.

`GET /api/admin/tasks` additionally marks each task with `overdue`, by the same rule, and carries `stopped`: null, or the
driver that ran last and since when, once nothing has been attempted for over an hour.

The rules for the expected interval, the late limit and the newest driver live in `PlannedTaskOverview` today. They move
to one service that the overview and the new count share; the overview's results do not change. A task only one driver
runs counts only while that driver is the newest one, so an install that changed drivers does not warn about the old
driver's tasks. Failed messages waiting after the worker is gone show on the Tasks page only.

## Client

A store beside the other sidebar counts, on `StaleGatedLoad`, asked on load and by the existing `SidebarCountsPoll`.
It sends no request unless the user is an admin. A failed request keeps the last answer. During an outage the change
marker stands still, so the poll's five-minute floor applies: an open reader warns at most about five minutes after
the hour is up, and clears as late.

## Approaches

1. **A count from the task runs alone (chosen).** Cheap, always current. It does not see a task that runs well while its
   queue keeps growing; that shows on the Tasks page.
2. **The full overview behind a five-minute Symfony cache.** Sees growing queues, but costs every queue's depth, a cache
   pool and its decorator, and warns while feeds catch up.
3. **The sidebar reads the full tasks list.** No new endpoint, but every page load pays about 1.2 s on the dev stack,
   against about 0.3 s for the existing counts.

## Left out

Dismissing, naming the worst task, a configurable threshold, mail or push.

## Framework check

**Installed:** Symfony routing and `access_control`, and Angular signals with `HttpClient` through the sidebar's own
`StaleGatedLoad`. `symfony/cache` was considered and is not needed without the queue depths. Symfony Scheduler and
Messenger have no "has not run for an hour" check; the runs table (#2923) already holds that.
**Not installed:** nothing applies. An external cron monitor would watch the tick from outside, but is a service each
operator would have to set up.

## Tests

- Count: under and over an hour; hourly and daily tasks at two intervals; one failure against repeated failures; a
  growing queue; an unused feature; a task without a good run yet; no rows at all; the outage of 2026-12-29.
- Endpoint: an admin's answer, 403 for a user, 401 without a token.
- Client: no request for a non-admin, the poll asks again, a failure keeps the last value, singular and plural, the
  link, hidden at zero, while organising and offline.
- The look is signed off on a real render: light and dark, desktop and phone.
