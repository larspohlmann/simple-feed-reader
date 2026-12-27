# Story page shows a rising story — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A rising story's own page shows the flame, "+3 in 2 h", and the time of its posts from the last 2 hours in the flame's colour.

**Architecture:** `NewSourcesModel` (count + since) carries the rise on both the ranked story and the story page, and `StoryCardJson` sends it for both. The frontend's `StoryCard` gains the fields, so the shared header lights up by itself. `OpenStory`, which only a story's list provides with a story, says whether a post is of the rise; the two templates that print a post's time ask it.

**Tech Stack:** Symfony 8.1, DBAL native SQL (MySQL + SQLite), Angular 22 signals, Transloco, Jest, PHPUnit.

**Spec:** docs/superpowers/specs/2026-12-27-3306-story-page-rising-design.md

## Global Constraints

- CLAUDE.md applies in full: naming verbs, no abbreviations, no comment unless a reader would go wrong without it, one line at most.
- Queries live in `src/Repository`; SQL must run on MySQL and SQLite.
- The page counts new sources over the 24 h window's placed members.
- The colour is `--warning`; no new label, no divider.
- Jest only in the container: `docker compose exec -T frontend npm test -- <path>`. Per task: the covering tests, plus cs/stan (backend). No full legs, no infection, no `npm run check`.
- Commits `type(#3306): lower-case summary`, no attribution lines.

## Review Focus

- A source that covered the story days ago and writes again now: the page agrees with the 24 h list (Task 1).
- A muted post or a reply among the new ones: it counts on neither page (Task 1).
- A post without `publishedAt`: `createdAt` decides, as for the time it shows (Task 3).
- A story that is not rising but has posts of the last 2 hours: no time is coloured (Task 3).
- A big picture card in the light theme: the coloured time stays readable on the photo (Task 3).

---

### Task 1: the story page's API sends the rise

**Files:**
- Create: `backend/src/Service/Curation/Trending/Model/NewSourcesModel.php`
- Modify, all in `backend/src`: `Service/Curation/Trending/Model/{RankedStoryModel,StorySourcesModel,TrendingStoryCardModel}.php`, `Repository/{TrendingStoryRepository,TrendingStoryEntryListRepository,TrendingSourcesSql}.php`, `Service/Curation/Trending/TrendingStoryEntries.php`, `Http/{StoryCardJson,TrendingJson,TrendingStoryPage}.php`
- Test: `backend/tests/Service/Curation/Trending/Model/NewSourcesModelTest.php` (takes over `RankedStoryModelTest`'s threshold cases), `tests/Http/{StoryCardJsonTest,TrendingJsonTest}.php`, `tests/Repository/{TrendingStoryEntryListRepositoryTest,MutedEntryTrendingReadsTest,ContinuationTrendingReadsTest}.php`, `tests/Controller/Api/TrendingStoryEntriesControllerTest.php`, and every other caller of the changed constructors

**Interfaces:**
- Produces:
  - `final readonly class NewSourcesModel { __construct(public int $count, public \DateTimeImmutable $since); isRising(): bool }`, rising from `TrendingWindow::RISING_SOURCES` on
  - `RankedStoryModel::__construct(int $storyId, int $outletCount, \DateTimeImmutable $lastSeen, StoryLifespanModel $lifespan, NewSourcesModel $newSources, ?StoryHeadingModel $heading = null, int $memberCount = 0)`; its `isRising()` delegates
  - `StorySourcesModel::__construct(int $outletCount, int $shareCount, NewSourcesModel $newSources)`
  - `TrendingStoryEntryListRepository::countSourcesAndShares(TrendingStoryListQuery $query, \DateTimeImmutable $risingSince): StorySourcesModel`, its new sources from a private `countNewSources()` query
  - `TrendingSourcesSql::newSources(): string` = `sources()` minus `settledSources()`, binding `:risingSince`
  - JSON on both endpoints' story card, after `shareCount`: `rising: bool`, `newSourceCount: int`, `newSourcesSince: string` (ATOM). `TrendingJson` drops its own two keys.

- [ ] **Step 1: Write the failing tests**

`NewSourcesModelTest`: count 2 → `isRising()` false, 3 → true.
`StoryCardJsonTest`: `new NewSourcesModel(3, 2031-05-14 08:00:00)` maps to `'rising' => true, 'newSourceCount' => 3, 'newSourcesSince' => '2031-05-14T08:00:00+00:00'`.
`TrendingStoryEntriesControllerTest` (clock 10:00, so since is 08:00):
- `testThePageOfARisingStoryCountsItsNewSources`: three article sites at 08:00, 08:30, 09:00 → card `rising` true, `newSourceCount` 3, `newSourcesSince` `2031-05-14T08:00:00+00:00`.
- `testAStoryWithoutThreeNewSourcesIsNotRising`: two new sites, one of 07:59 → `rising` false, count 2.
- `testTheStoryPageAndTheTrendingListAgreeOnTheRise`: a source joined with an entry of 2031-05-12 that is **not** placed in the day window, and the same source with a placed entry at 09:00, plus two more new sites → `rising`, `newSourceCount` and `newSourcesSince` equal those of the story in `GET /api/trending?window=day`, and count is 3.
`MutedEntryTrendingReadsTest` and `ContinuationTrendingReadsTest`: a muted member and a reply do not count in `newSources->count`.

- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit --filter 'NewSourcesModelTest|StoryCardJsonTest|TrendingStoryEntriesControllerTest|MutedEntryTrendingReads|ContinuationTrendingReads'`

- [ ] **Step 3: Implement.** `countNewSources()` selects `TrendingSourcesSql::newSources()` over `TrendingSourcesSql::MEMBERS` where the story matches, the member is not muted, is a root, is placed in `TrendingWindow::Day` (`TrendingPlacementSql::buildPlacedCondition(TrendingWindow::Day, 'story_member')`) and has no earlier copy in that window (`noEarlierCopies(TrendingWindow::Day)`): the conditions of `TrendingStoryRepository::visibleStories()`. `TrendingStoryEntries` takes `NaiveUtcClock` and passes `TrendingWindow::risingSince($clock->now())`. `rankedForUser()` builds the model with `$reader->risingSince`.

- [ ] **Step 4: Run all tests covering the changed classes on SQLite, then the two repository tests and the controller test on MySQL** — `docker compose exec -T php php bin/phpunit --filter '…'` — expect PASS. `composer cs`, `composer stan`, `composer md`, `composer tramp` clean.

- [ ] **Step 5: Commit** — `feat(#3306): the story page's api says whether and why a story is rising`

### Task 2: the shared header shows it

**Files:**
- Modify: `frontend/src/app/reader/trending/{trending.models,story}.ts`, `frontend/src/testing/entry-testing.ts`, `frontend/src/app/reader/trending/story-title/story-title.component.ts`, `frontend/src/app/reader/trending/story-headline/story-headline.component.{ts,html}`, `docs/design-language.md` (the rising paragraph near line 561: on the story page too, #3306)
- Test: `trending/story.spec.ts`, `trending/story-title/story-title.component.spec.ts`, `shell/story-layer/story-layer.component.spec.ts`

**Interfaces:**
- Consumes: Task 1's three JSON fields.
- Produces: `StoryCard` with `rising: boolean; newSourceCount: number; newSourcesSince: string` (`TrendingStoryDto` inherits them); `risingSourcesOf(story: StoryCard): number | null`; `export const RISING_ICON = 'local_fire_department'` in `story.ts`, used by the headline; `aStoryCard()` defaults `rising: false, newSourceCount: 0, newSourcesSince: '2026-11-21T08:00:00+00:00'`. `story` inputs typed `StoryCard | TrendingStoryDto` become `StoryCard`.

- [ ] **Step 1: Write the failing test.** In `story-layer.component.spec.ts` replace "wears no flame and names no new sources…" with two: a card with `rising: true, newSourceCount: 3` has `.lead app-icon.rising` reading `local_fire_department` and `.rising .new-sources` reading `+3 in 2 h`, and still no `.window`; a card with `rising: false, newSourceCount: 2` has the `trending_up` glyph and no `.rising`. In `story.spec.ts` drop the case for a card that does not say.
- [ ] **Step 2: Run the three specs, expect FAIL** (types count as failure).
- [ ] **Step 3: Implement**, removing the `'rising' in story` check.
- [ ] **Step 4: Run the three specs, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#3306): a rising story wears its flame and new sources on its own page`

### Task 3: the posts of the 2 hours show their time in the flame's colour

**Files:**
- Modify: `frontend/src/app/reader/state/open-story.ts`, `frontend/src/app/reader/list/entry-row/entry-row.component.{ts,html,scss}`, `frontend/src/app/reader/list/magazine/entry-kicker-line.component.{ts,html,scss}`, `frontend/src/app/reader/list/magazine/blocks/entry-backdrop/entry-backdrop.component.scss`, the theme file(s) that define `--on-photo-accent`, `docs/design-language.md` (the rising paragraph near line 561, and the photo tokens if it lists them)
- Create: `frontend/src/app/reader/trending/rising-post.ts`
- Test: `open-story.spec.ts`, `rising-post.spec.ts`, `entry-row.component.spec.ts`, `entry-kicker-line.component.spec.ts`, `frontend/e2e/magazine-backdrop.spec.ts`

**Interfaces:**
- Consumes: Task 2's `StoryCard.rising` and `newSourcesSince`.
- Produces:
  - `OpenStory.isOfTheRise(entry: Pick<EntryDto, 'publishedAt' | 'createdAt'>): boolean`: the landed card is rising and the entry's `publishedAt ?? createdAt` is at or after its `newSourcesSince`
  - `injectIsRisingPost(entry: Signal<EntryDto>): Signal<boolean>` in `rising-post.ts`, asking the optionally injected `OpenStory`; false without one
  - class `rising` on the time element of both templates (`.when` in the kicker line; the list row wraps its bare time in `<span class="when">`), coloured `var(--warning)`
  - `--on-photo-warning`, defined beside `--on-photo-accent` for every theme and mode that defines that one; the backdrop's `.body` sets `--warning: var(--on-photo-warning)`

- [ ] **Step 1: Write the failing tests**

`open-story.spec.ts`, card rising with `newSourcesSince` 08:00: 08:00 and 09:00 true, 07:59 false, `publishedAt: null` with `createdAt` 08:30 true; `rising: false` → false for 09:00; no landed story → false.
`rising-post.spec.ts`: false without an `OpenStory`; follows the one provided.
`entry-row` and `entry-kicker-line` specs: with an `OpenStory` that says yes, `.when` has the class `rising` and the source and dot do not; with one that says no, and with none, it has not.

- [ ] **Step 2: Run these specs, expect FAIL.**
- [ ] **Step 3: Implement.** No other component changes: every card prints its time through one of the two templates.
- [ ] **Step 4: Run these specs, expect PASS**; ESLint, Prettier and Stylelint on the changed files. Extend the contrast test in `magazine-backdrop.spec.ts` by the tone itself: `--on-photo-warning` over the brightest scrim is at least as readable as the time must be. Do not run it; the e2e run is the controller's.
- [ ] **Step 5: Commit** — `feat(#3306): a rising story's page colours the time of its newest posts`
