# #2906 step 5: incremental Trending builds

## Intent

Lars wants two things: **stories that appear near-real-time**, and **less load on Strato**. Strato fetches feeds every
5 minutes (cron on ganesh POSTs the maintenance tick), so "near-real-time" means a story shows within the tick that
fetched its articles. Today the 24 h list rebuilds at most every 10 minutes, the 7-day list hourly, and every build redoes
the whole window.

Chosen approach (Lars: "1, go ahead"): store each entry's headline analysis once; on every tick link only the newly
arrived entries and add them to the stored stories; keep the full rebuild as a rarer correction pass.

## What a build costs today

Measured on the Strato copy (user 4, prod env, Docker): week window 23,811 entries, peak ~156 MB.

| Phase | Week | Day (4.2k entries, stale copy) |
|---|---|---|
| load window rows | 2–3 s | 0.15 s |
| analyse headlines (`HeadlineWindow::add`) | ~12 s | ~2.4 s |
| link (`StoryLinks::between`) | ~25 s | ~0.9 s |
| group + profile merges | ~1 s | <0.1 s |
| match to stored stories | 1.5–3 s | <0.1 s |

Per user and hour today: 6 day builds (~5 s on Strato) + 1 week build (~46 s) ≈ 76 s of CPU.

## How the pipeline constrains the design

(From a read of the code; file refs in `backend/src`.)

- **Per-entry analysis is user-independent.** Canonical words, stems, German compound parts, the seed drop, the
  headline/body split and part-only stems depend only on the entry's texts and language (`HeadlineWindow::add`,
  `EntryStemIdsModel`), plus global services (`WordEquivalents`, `StopWordStems`, `GermanCompoundSplitter`). One stored
  analysis per entry can serve every user. Stem ids are run-local integers, so the store keeps stem **strings**.
- **Everything that weighs a stem is window-wide and per user:** rarity from df and N, window filler, per-feed filler,
  compound registration, each entry's total weight. A tick therefore still builds the window's `HeadlineWindow`, from
  stored analyses instead of from text; window statistics stay exact.
- **Linking new entries is already a per-entry operation.** `HeadlineLinks` asks each entry for
  `sharedWeightsWithEarlier`, holders with a lower entry id. Newly created entries have the highest ids, so asking only
  the new entries gives exactly their links to the whole window. `SharedUrlLinks` keys (url, item, cross-post) are
  per entry.
- **Grouping is greedy and order-dependent** (`StoryGroups`: strongest link first, an entry joins a group linked to half
  of its 8 newest members, groups merge when half the sample pairs link; then `ProfileMerges` to a fixpoint; the week adds
  `StorySagas`). A new entry can in principle reshape old groups. A tick does not try to reproduce that: it only **adds**
  (join, new story, bridge-merge) using the same tests, and the full rebuild corrects any drift.
- **Stories are shared by both windows;** placement rows decide what each window shows. Only the week build merges,
  claims and prunes today (`StoryMatching::reshape`).

## Design

### 1. Stored entry analyses (shared by all users)

- New table `trending_entry_analysis`: `entry_id` (PK, FK → entry ON DELETE CASCADE), `input_hash` (the analysis
  inputs: entry title, `title_derived`, the summary slice, effective language, the first card's title, description slice,
  language and site name, and an analysis version), `payload` (the per-entry analysis: headline and body stems as strings with whole-word/part
  flags, part-only stems, compound splits, the shared-article language), `analysed_at`. Migration for MySQL and SQLite.
- `TrendingGrouping::collect` reads the window rows as today (they carry the inputs), computes `input_hash`, loads the
  stored analyses for the window in one query, reuses a matching one and analyses (and upserts) the rest. A card refresh,
  a language change or a new card changes the hash and re-analyses the entry; nothing else needs invalidating.
- `HeadlineWindow` gains a way to add an entry from a stored analysis that produces the same internal state as analysing
  its text (stem ids assigned in the same id order, compound registration replayed). A test pins "stored equals fresh"
  over a fixture window.
- **Analysis version.** The analysis also depends on code and data (`WordEquivalents`, `StopWordStems`, the German
  lexicon and splitter, `CardLanguage`). A version constant is part of `input_hash`. It changes only when a change to
  that analysis code alters its output; an ordinary deploy keeps every stored analysis (Lars: "only code changes which
  touch the trending logic should trigger a fresh analysis"). A golden test pins the analysis of a fixture set of
  entries: when such a change alters the output, the test fails and its message says to bump the version; changes that
  leave the output alone need no bump.
- Every build, full or incremental, uses the store: the full week build loses most of its ~12 s analysis.

### 2. The incremental tick (day window)

Runs per active Trending reader when the day window has news since its last build (full or incremental), under the same
per-user lock, writing in one transaction:

1. Load the day window from rows + stored analyses (as above) into a `TrendingRun`.
2. **New entries** = window entries with `created_at` after the last day build's `built_at`, plus entries whose stored
   analysis was (re)written since then (a late link card, a changed title or language). A re-analysed entry is linked
   to the entries with lower ids, as `HeadlineLinks` does; its links to higher-id older entries wait for the full
   rebuild.
3. Links of each new entry: `sharedWeightsWithEarlier` + shared keys, with the same admission rules as `HeadlineLinks`
   and `SharedUrlLinks` (14.0 shared weight, 0.30 share of the lighter, gap, different feeds).
4. Take the stored stories placed in the day window (members, newest-8 samples) and, strongest link first like
   `StoryGroups`:
   - a new entry **joins** a stored story when it links to half of that story's 8 newest placed members;
   - two stored stories **merge** when a new entry joins both and half of their sample pairs link (the `StoryGroups`
     merge test; sample pairs are scored on demand from the run). The merge goes through the existing
     `TrendingStoryHistoryRepository::merge` (follows, hides, joins and placements move to the survivor; the survivor is
     due for a new LLM title, as in week merges). Survivor = the older story, as week merges keep the stored id;
   - a new entry linked to an unplaced window entry or to another new entry **starts a story** once the pair (or group)
     spans 2 feeds, the same threshold as today; the group grows with further joins in the same tick.
5. Write: merges first, then member rows and day placements for joins; new stories with a fallback title
   (`FallbackTitles`, same rules as the day policy); delete day placements whose entry has left the window. `joined_at` = the tick's time; created dates
   keep following members' joins.
6. The week placement of a story the tick touched is left alone; the week window catches up at its next full build.

No profile merges, sagas, claims or splits in a tick: those stay in the full rebuilds. Bridge merges are the tick's
only reshaping, because merging stories that belong together matters most (#2906's priority).

### 3. Schedule

| | Today | New |
|---|---|---|
| Day incremental tick | – | every worker/maintenance tick with news (5 min) |
| Day full rebuild | every 10 min | hourly |
| Week full rebuild | hourly | every 3 h |

- The snapshot row keeps the full build; the tick records its own `built_at`/duration separately (a second row kind or
  columns) so the tick's short duration does not lower the estimate that gates full builds in the maintenance tick.
- **What clients see.** `builtAt` on the Trending page and `nextBuildDueAt` on followed stories follow the day window's
  latest update, tick or full, so clients refetch on the tick's rhythm (~5 min) and the near-real-time stories reach
  them. The fields and their meaning ("when the list last changed", "when it may change next") stay; no API shape changes.
- The full rebuild runs exactly as today (plus the stored analyses) and may move entries the ticks placed: that is the
  correction, and story ids carry over through `StoryMatching` as today.
- Expected load per user and hour: 12 ticks × ~1 s + 1 day full (~3 s) + ⅓ week full (~30 s) ≈ 25 s, about a third
  of today, to be confirmed by measurement.

## Goals, non-goals, anti-goals

- **Goal:** a new story or a new member shows in the 24 h list within the tick that fetched it.
- **Goal:** Strato spends clearly less on Trending per hour than today (target ≤ half), with peak memory no higher.
- **Non-goal:** incremental week builds. The week list shows older sagas; stories reach it through the day list (D41)
  and the 3-hourly rebuild.
- **Non-goal:** reproducing the full rebuild's exact grouping in a tick.
- **Non-goal:** entries that enter a reader's window without being new (subscribing to or re-including a feed): they
  arrive at the next full rebuild.
- **Anti-goal:** stories that flicker between tick and full rebuild (an entry shown in one story, then another, then
  back). Measured in the lab replay below; if the full rebuild moves more than a few percent of tick placements, the tick
  rules are wrong.
- **Anti-goal:** a store that drifts from the text: the input hash makes a stale analysis impossible to reuse.

## Acceptance

- Lab replay on the Strato copy: a full day build at T, then ticks every 5 minutes over the next 3 hours (entries cut
  by `created_at`), then a full build at T+3 h. Report: entries placed by ticks that the full build places in the same
  story (target ≥ 95 %), stories the full build merges or splits that the ticks did not, tick duration and peak memory.
- "Stored equals fresh": a window built from stored analyses yields identical links and groups to one built from text.
- Both engines: the migration and the store queries run on MySQL and SQLite; `composer perf` covers the new queries.

## Framework check

**Installed:** Symfony Lock (the existing per-user `trending-build-{user}` lock), Scheduler (`#[AsPeriodicTask]` worker
task) and the maintenance tick already schedule builds; Doctrine migrations for the table. `symfony/cache` was
considered for the analyses: it does not fit, because the analyses are shared by all users and must be read for a whole
window in one query and deleted with their entry; a filesystem pool on Strato's NFS would mean ~24k reads per week
build.

**Not installed:** Nothing applies: an external index (Meilisearch is already in the stack for search, Redis is not on
Strato) would add a dependency on every install for state that one table holds.

## Decisions made after the builder check (Claude's calls)

- **Ticks merge bridged stories** (Lars: "merging stories is important"). Irreversible like week merges; the lab saw
  0–5 bridging merges an hour, so the forced LLM re-title stays rare.
- **Ticks write member rows**, not only placements: counts, titles and follow notifications read members. The full day
  build keeps its attach semantics (it never removes member rows); an entry a tick joined that the day rebuild places
  elsewhere stays a member of both until the week build claims it, the same state day attach already produces today. The
  lab replay scores placements, which is what the reader sees.
- **Re-analysed entries count as new** for the tick (late link cards are common).
- **A versioned analysis** with a golden test, bumped only when the analysis output changes, rather than a
  truncate-on-deploy step that is easy to forget.
- **Clients follow the tick:** `builtAt` and `nextBuildDueAt` track the latest day update.
- **Story matching ranks by Jaccard first** (`shared / (|group| + |story| - shared)`), then overlap, then the older
  id, in both attach and reshape. A tick's small side story lying wholly inside a big story's group overlapped it 1.0
  and took the group from the big story at the next full build (lab replay: Serbia, Fahrplanwechsel). Jaccard keeps
  #2128's intent: a story that only touches a group at the threshold still loses to one the group contains.
  It replaces #2128's larger-story tie-break: a story matching the group exactly now beats a larger one.

## Left to the builder

- The payload format (JSON vs serialized), as long as both engines store it and "stored equals fresh" holds.
- How the tick's last-run time is stored (snapshot row kind or columns).
- Where the tick lives: a new service next to `TrendingSnapshotBuilder`, called from `TrendingRebuild` for the day
  window when the full build is not due.
