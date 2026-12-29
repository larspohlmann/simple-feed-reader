# Scheduling "For You" generation

Each account can have its "For You" recommendations generated on a schedule.
The cadence lives in **Settings → For You → Auto-generate**: *only
manually* (default), or every 1, 3, 6, 12, or 24 hours. A run is due when the
account's newest run is at least one interval old.

The interest profile has its own schedule in **Settings → For You**: *only
manually*, or every 6, 12 or 24 hours, every 2 days or weekly. A profile run is
due one interval after the account's newest profile run, whatever its outcome,
and a due account without a connection that can build the profile is skipped.
Accounts that had auto-generate on were moved to a daily profile when this
shipped (#1351). Profile runs have their own due finder (`DueProfileRunFinder`)
and are started and advanced by the same drivers as recommendation runs, below.

## With the background worker

On an install that runs the `worker` container, nothing else is needed. The
worker starts due runs every five minutes and advances them to completion.
It does the same for profile runs: it starts due ones every five minutes
(`StartDueProfileRuns`) and ticks active ones every ten seconds
(`AdvanceProfileRuns`).
If the worker stops, open tabs and the on-demand drainer take over its active
runs once its heartbeat is 16 minutes old (`WorkerPresence::FRESH_SECONDS`),
and the settings card stops reporting a worker at the same moment.

## Without a worker (external cron)

An install without the worker exposes a token-guarded endpoint that does the
same work — start due recommendation and profile runs, then advance each
active run of either kind one step:

    POST /maintenance/recommendations/sweep
    Header: X-Maintenance-Token: <MAINTENANCE_TOKEN>

It reuses the same `MAINTENANCE_TOKEN` as the feed-refresh pinger. An empty
token keeps the endpoint closed. Each call advances one step per active run, so
call it on a schedule; a long-running provider call is flushed per step, so a
timed-out request still keeps its progress.

Example GitHub Actions schedule (store the token as the repository secret
`MAINTENANCE_TOKEN`):

    name: for-you-sweep
    on:
      schedule:
        - cron: '*/15 * * * *'
    jobs:
      sweep:
        runs-on: ubuntu-latest
        steps:
          - run: |
              curl -fsS -X POST "https://YOUR_HOST/maintenance/recommendations/sweep" \
                -H "X-Maintenance-Token: ${{ secrets.MAINTENANCE_TOKEN }}"

The response is JSON:

    { "startedRuns": n, "advancedRuns": m, "activeRuns": k,
      "startedProfileRuns": p, "advancedProfileRuns": q, "activeProfileRuns": r }

The sweep is bounded by count, not by time: it starts every due run and
advances each active run of both kinds one step, so a request with many active
accounts makes that many provider calls before it answers.

A host with neither the worker, a drainer nor this cron never builds a profile.
A recommendation run that waits for one (it needs a profile and none is stored)
then stays `pending` until it is stopped.

## The on-demand drainer

Worker-less installs do not depend on the cron cadence for interactive
runs. A `kernel.terminate` listener
(`RecommendationDrainOnTerminateListener`) fires once after every request
and, whenever the database still shows an active recommendation run or an
active profile run, spawns
a short-lived, detached CLI process (`app:recommendations:drain`) that
advances every active run of both kinds at full worker concurrency until
none is left,
then exits. The spawn lives on that one listener, not on any individual call
site — starting or resuming a run, the maintenance tick, the sweep endpoint
and the poll endpoint all get the same respawn net for free if a drainer
died mid-run, none of them has to ask for it. Firing on the terminate event
rather than inline means the fork happens after the response is already on
the wire, so it costs the request nothing. The spawn only happens while
nothing is already driving the runs, at most one spawn is issued per request,
and a global `recommendation-drain` lock guarantees at most one
drainer. A drainer marks a liveness key of its **own** while it sweeps and
clears it again on its way out, so the poll and cron paths resume the moment
it exits instead of waiting out the freshness window.

No console command spawns a drainer. Every way a run comes to need driving
arrives over HTTP, the drain command *is* the drainer, and the worker's
`messenger:consume` is the driver for as long as it lives — so a console
listener could only misfire, which it did: with the worker stopped for the
e2e suites, `app:e2e:purge-users` forked a drainer against the dev database.

The keys are read for two different questions. "Is anybody driving the
runs right now?" counts every driver kind — the persistent worker, a live
drainer, and the cron sweep for as long as one is advancing runs — so the
poll tick reports instead of driving and no second drainer is spawned.
"Does this install run a persistent worker?" counts the worker only; that is
what the settings card's worker hint reads, because neither a drainer nor
the cron sweep itself is a reason to drop the cron entry that starts due
runs. If the host cannot spawn processes (`exec` disabled, no CLI
binary configured), the launch silently no-ops and the cron sweep above
carries the runs exactly as before.

The CLI binary is named by `DRAIN_PHP_CLI_BINARY`; a web SAPI must not run
`bin/console` with its own binary (on Strato the web SAPI is `cgi-fcgi`
with a 240 s execution cap, while `/opt/RZphp85/bin/php-cli` is unbounded).
Empty is fine wherever PHP already runs as `cli` or a real worker exists.

## One call for everything

To drive both jobs from a single cron line, ping the combined endpoint instead
of the two separate ones:

    POST /maintenance/tick
    Header: X-Maintenance-Token: <MAINTENANCE_TOKEN>

It refreshes all due feeds, then runs every maintenance sweep in its fixed order
(recommendations first: it starts due recommendation and profile runs and advances
each active run one step; EPUB exports last, since a waiting book takes what is left of the
tick) and returns one report per step. A sweep
whose feature nobody uses does not run; its report keeps its counts at zero:

    { "refresh": { "status": "completed", ... },
      "recommendations": { "startedRuns": n, "advancedRuns": m, "activeRuns": k,
        "startedProfileRuns": p, "advancedProfileRuns": q, "activeProfileRuns": r },
      "digests": { ... }, "imageVerification": { ... }, "linkCards": { ... },
      "transcripts": { ... }, "profileImages": { ... }, "hiddenProfiles": { ... },
      "savedSearchMemberships": { ... }, "privateFeedSync": { ... }, "notificationPoll": { ... },
      "trending": { "windowsRebuilt": w, "storiesBuilt": s, "daysTicked": t },
      "digestImages": { ... }, "epubExports": { "steps": n, "finished": m },
      "logShipping": { "shipped": a, "failed": b } }

One refresh pass takes up to 50 due feeds. While more stay due, the tick runs
further passes until half of `MAINTENANCE_TICK_SECONDS` is spent, so a window of
80 s or more lets an install catch up after its cron was away. The `refresh`
report then adds the passes up.

In `trending`, `windowsRebuilt` counts full window builds and `daysTicked` the
readers whose day list a tick extended with new entries (#2906).

It always answers `200` when the tick ran; read each step's own status in the
body. The granular `/maintenance/refresh` and `/maintenance/recommendations/sweep`
routes stay available for a caller that wants one job only.

Every step shares one database connection, so if the feed refresh aborts (its
report shows `"status": "aborted"`), every sweep is skipped for that tick — each
report keeps its counts at zero and adds a `"skipped"` reason — and the call
still returns `200`; the next tick tries the sweeps again.

Example cron line — pick the interval to suit the install. It sets how often
due feeds are picked up, and it is the pace a recommendation run advances at
on a host that cannot spawn a drainer; the refresh half only touches feeds
that are already due, so a short interval is cheap:

    */5 * * * * curl -fsS -X POST "https://YOUR_HOST/maintenance/tick" -H "X-Maintenance-Token: $MAINTENANCE_TOKEN"
