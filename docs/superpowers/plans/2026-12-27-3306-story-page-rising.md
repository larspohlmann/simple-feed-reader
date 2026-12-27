# Story page shows a rising story — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A rising story's own page shows the flame, "+3 in 2 h", and a divider around the posts of the last 2 hours.

**Architecture:** `NewSourcesModel` (count + since) carries the rise on both the ranked story and the story page, and `StoryCardJson` sends it for both. The frontend's `StoryCard` gains the fields, so the shared header lights up by itself. The entry list's visit split becomes a split at up to two leading stretches.

**Tech Stack:** Symfony 8.1, DBAL native SQL (MySQL + SQLite), Angular 22 signals, Transloco, Jest, PHPUnit.

**Spec:** docs/superpowers/specs/2026-12-27-3306-story-page-rising-design.md

## Global Constraints

- CLAUDE.md applies in full: naming verbs, no abbreviations, no comment unless a reader would go wrong without it, one line at most.
- Queries live in `src/Repository`; SQL must run on MySQL and SQLite.
- The page counts new sources over the 24 h window's placed members.
- Labels: en `Last 2 hours`, de `Letzte 2 Stunden`, fr `2 dernières heures`, es `Últimas 2 horas`; tail `reader.earlierPosts`.
- Jest only in the container: `docker compose exec -T frontend npm test -- <path>`. Per task: the covering tests, plus cs/stan (backend). No full legs, no infection, no `npm run check`.
- Commits `type(#3306): lower-case summary`, no attribution lines.

## Review Focus

- A source that covered the story days ago and writes again now: the page agrees with the 24 h list (Task 1).
- A muted post or a reply among the new ones: it counts on neither page (Task 1).
- A post without `publishedAt`: `createdAt` decides its side of the divider (Task 3).
- The last visit falls within the 2 hours: no post under two dividers, none lost (Task 3).
- "Mark above as read" empties a group: no divider without rows below it, no single divider left (Task 3).

---

### Task 1: the story page's API sends the rise

**Files:**
- Create: `backend/src/Service/Curation/Trending/Model/NewSourcesModel.php`
- Modify, all in `backend/src`: `Service/Curation/Trending/Model/{RankedStoryModel,StorySourcesModel,TrendingStoryCardModel}.php`, `Repository/{TrendingStoryRepository,TrendingStoryEntryListRepository,TrendingSourcesSql}.php`, `Service/Curation/Trending/TrendingStoryEntries.php`, `Http/{StoryCardJson,TrendingJson,TrendingStoryPage}.php`, `Enum/TrendingWindow.php` (its comment on `RISING_SECONDS` also names `reader.lastTwoHours`)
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

### Task 3: the last 2 hours get a divider

**Files:**
- Modify: `frontend/src/app/reader/state/open-story.ts`, `frontend/src/app/reader/list/entry-list/{hidden-overlay,list-segments,list-content}.ts`, `entry-list.component.{ts,html}`, `frontend/src/app/reader/list/list-divider/list-divider.component.{ts,html,scss}`, `frontend/src/app/reader/shell/story-layer/story-layer.component.{ts,html}`, `frontend/src/app/reader/list/magazine/magazine-planner.ts` (shares the entry-time helper), `frontend/public/i18n/{en,de,fr,es}.json` (`reader.lastTwoHours`, beside `earlierPosts`), `docs/design-language.md`
- Test: the sibling specs of each

**Interfaces:**
- Consumes: Task 2's `StoryCard` fields and `RISING_ICON`.
- Produces:
  - `publicationTime(entry: Pick<EntryDto, 'publishedAt' | 'createdAt'>): number` (ms, `publishedAt ?? createdAt`), in one place, used by the planner and `OpenStory`
  - `OpenStory.risingEntryIds: Signal<ReadonlySet<number>>` (`equal: sameMembers`): the loaded rows at or after the card's `newSourcesSince`; empty unless the card is rising
  - `EntryListComponent.risingEntryIds = input<ReadonlySet<number>>(new Set())`; `ListContentOptions` and `SegmentMarks` gain `risingEntryIds`
  - `RISE_BLOCK` (kind `since-rise`, label `reader.lastTwoHours`, icon `RISING_ICON`), `BEFORE_RISE_BLOCK` (kind `before-rise`, label `reader.earlierPosts`); `type StoryMarkerBlock = VisitBlock | RiseBlock`; `isStoryMarker()` replaces `isVisitBlock()`; `partsStory(markers)` replaces `marksVisit()`: at least two story markers are left
  - `ListDividerComponent.icon = input<string | null>(null)`

The split (replaces `splitAtVisitEnd`), newest first only:

```
stretches = [{ids: risingEntryIds, above: RISE_BLOCK, below: BEFORE_RISE_BLOCK},
             {ids: newSinceVisitIds, above: SINCE_VISIT_BLOCK, below: BEFORE_VISIT_BLOCK}]
each stretch's end = where its leading rows end; drop one whose end is 0 or the segment's length
order by end; of two with the same end keep the rise
segment k runs from the previous end to end k under its `above`; the tail stands under the last stretch's `below`
```

- [ ] **Step 1: Write the failing tests**

`list-segments.spec.ts`, rows 1–5:
- rising {1,2} → `[[1,2],[3,4,5]]`, `[RISE_BLOCK, BEFORE_RISE_BLOCK]`
- rising {1}, visit {1,2,3} → `[[1],[2,3],[4,5]]`, `[RISE_BLOCK, SINCE_VISIT_BLOCK, BEFORE_VISIT_BLOCK]`
- visit {1}, rising {1,2,3} → `[[1],[2,3],[4,5]]`, `[SINCE_VISIT_BLOCK, RISE_BLOCK, BEFORE_RISE_BLOCK]`
- both {1,2} → `[RISE_BLOCK, BEFORE_RISE_BLOCK]`
- rising all five, visit {1} → only the visit pair; rising all, no visit → one segment, no divider
- rising {1,2}, oldest first → one segment
- `segmentsWithout` on the three-segment case: hiding {1} keeps the other two dividers; hiding {1,2,3} leaves `[null]`

`hidden-overlay.spec.ts`: the same two hiding cases over blocks.
`open-story.spec.ts` with `newSourcesSince` 08:00: rows published 08:00 and 09:00 in, 07:59 out; a row with `publishedAt: null, createdAt: 08:30` in; empty when `rising` is false.
`list-divider.component.spec.ts`: with an icon it draws an `aria-hidden` filled `app-icon` and the separator's `aria-label` stays the label; without one, none.
`entry-list.component.spec.ts`: both layouts draw "Last 2 hours" above the first row and "Earlier posts" where they end.
`story-layer.component.spec.ts`: the list gets `OpenStory.risingEntryIds`.

- [ ] **Step 2: Run these specs, expect FAIL.**
- [ ] **Step 3: Implement.** The icon is `size="text"`, filled, `color: var(--warning)`, inside the label with `--space-1` between them.
- [ ] **Step 4: Run these specs, expect PASS**; ESLint, Prettier and Stylelint on the changed files.
- [ ] **Step 5: Commit** — `feat(#3306): a divider marks a rising story's last 2 hours`
