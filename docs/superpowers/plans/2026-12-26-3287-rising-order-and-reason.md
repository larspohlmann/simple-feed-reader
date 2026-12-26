# Trending order and rising reason Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Trending shows its stories in the server's order, a rising story's card names the new sources that made it one, and long story headlines and the biggest card titles shrink to fit three lines.

**Architecture:** `planMagazine` gets a `ranked` input that switches off its two reorders; `ListContent` sets it for Trending. The ranking query already computes the new sources: the count replaces the stored `rising` flag in `RankedStoryModel`, goes out as `newSourceCount`, and `StorySourceCountComponent` shows it on rising stories.

**Tech Stack:** Symfony/DBAL, PHPUnit, Angular 22 signals, Transloco, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-26-3287-rising-order-and-reason-design.md`

## Global Constraints

- No new dependency, no migration, no change to `RISING_SOURCES`, `RISING_SECONDS`, source counting or the ranking.
- Only Trending is `ranked`. For you, Related articles and every feed list plan exactly as before.
- "+N in 2 h" shows on rising stories only, coloured `var(--warning)`.
- Every story's counts and buttons share one line, also once a follow adds the envelope.
- MariaDB rejects an aggregate's alias in an ORDER BY expression: keep ordering in the outer query over `visible`.
- Default to no comment. Names reveal intent; no truncated words. HTTP statuses, tokens and spacing by constant.
- Commits: `type(#3287): lower-case summary`, no Claude attribution.
- Per task run only the named tests plus cs/stan or lint on the changed files. Jest runs in the container: `docker compose exec -T frontend npx jest <paths>`. Never stop, restart or recreate a container.

## Review Focus

- The top story has no picture at all: it stays first, in a text block (Task 1).
- The third story has the only large picture: it stays third (Task 1).
- A story with exactly 2 new sources: no flame, no "+2 in 2 h" (Tasks 2 and 3).
- A rising story is followed on a phone, so the envelope joins the row: still one line, no jump (Task 3).
- The text size, the window or a late web font changes the line count: the headline is judged again and settles (Task 4).
- The longest wording (es, three-digit counts, rising) on a 360 px phone stays inside the column (Task 3).

---

### Task 1: The magazine keeps a ranked order

**Files:**
- Modify: `frontend/src/app/reader/list/magazine/magazine-planner.ts`, `magazine-planner.spec.ts`
- Modify: `frontend/src/app/reader/list/entry-list/list-content.ts`
- Test: `frontend/src/app/reader/list/entry-list/entry-list.component.spec.ts`
- Modify: `docs/design-language.md` (Magazine paragraph)

**Interfaces:**
- Produces: `MagazinePlanInput.ranked?: boolean`, documented "The order is the list's ranking: no entry moves ahead of another." Absent means false.

- [ ] **Step 1: Write the failing planner tests** in a `describe('a ranked list (#3287)')`, using the spec's entry helpers. "Order" is the lead entry ids of the blocks, in block order.
  - `opens on its first entry although only a later one has a large picture`: entry 1 has a 240 px picture, entries 2 to 6 have 1024 px ones; order is `[1, 2, 3, 4, 5, 6]`, and entry 1's block is not `hero`, `wide` or `split`.
  - `opens on its first entry without any picture`: same with no picture on entry 1.
  - `never lets the tallest slot reach ahead`: for 15 entries where only every third has a large picture, order equals the input order.
  - `still opens on a picture when it is not ranked`: the first case without `ranked` starts with 2.
- [ ] **Step 2: Write the failing wiring test** in `entry-list.component.spec.ts`: on a Trending selection in the magazine layout, a first story whose lead has a 240 px picture renders its title above that of a second story with a 1024 px picture.
- [ ] **Step 3: Run them, see them fail**

  Run: `docker compose exec -T frontend npx jest src/app/reader/list/magazine/magazine-planner.spec.ts src/app/reader/list/entry-list/entry-list.component.spec.ts`
  Expected: FAIL, the second entry comes first.
- [ ] **Step 4: Implement.** `startPass` skips `leadWithImage` for a ranked list. `PlanPass` carries `ranked`; `assign` skips the reach-ahead and still settles every slot for the entry it has. Pass it through `PageLayout` or an argument, whichever adds fewer parameters. `ListContent.blocks` sets `ranked: trendingWindowOf(selection) !== null`.
- [ ] **Step 5: Run the tests again.** Expected: PASS, every existing planner test unchanged.
- [ ] **Step 6: Document** in one sentence: Trending is planned `ranked`, so a small picture gets a smaller block and never costs a story its place.
- [ ] **Step 7: Commit** `fix(#3287): the magazine keeps trending's order`

### Task 2: The API sends the new sources

**Files:**
- Modify: `backend/src/Repository/TrendingStoryRepository.php`, `backend/src/Service/Curation/Trending/Model/RankedStoryModel.php`, `backend/src/Service/Curation/Trending/ReaderWindows.php`, `backend/src/Http/TrendingJson.php`
- Test: `backend/tests/Repository/TrendingStoryRepositoryTest.php`, `backend/tests/Http/TrendingJsonTest.php`, `backend/tests/Controller/Api/TrendingControllerTest.php`, and the tests that read `->rising`
- Create: `backend/tests/Service/Curation/Trending/Model/RankedStoryModelTest.php`

**Interfaces:**
- Produces: `RankedStoryModel::$newSourceCount` (`int`, default 0, in place of `$rising`) and `RankedStoryModel::isRising(): bool`, true from `TrendingWindow::RISING_SOURCES` on. JSON: `newSourceCount: int` beside `rising: bool`.

- [ ] **Step 1: Write the failing tests**
  - Model: `isRising()` is false at 2, true at 3.
  - Repository: the story of `testThreeSourcesFirstSeenSinceTheCutoffMakeAStoryRising` has `newSourceCount` 3; an old story with old sources posting again has 0; two new sources beside old ones give 2 and are not rising.
  - `TrendingJsonTest`: 4 new sources give `rising` true and `newSourceCount` 4; 2 give false and 2.
  - Controller: the day page's story has an int `newSourceCount`.
- [ ] **Step 2: Run them, see them fail**

  Run (from `backend/`): `php bin/phpunit tests/Repository/TrendingStoryRepositoryTest.php tests/Http/TrendingJsonTest.php tests/Controller/Api/TrendingControllerTest.php tests/Service/Curation/Trending`
- [ ] **Step 3: Implement.** The outer query selects `(coverage + sharing_accounts - settled_sources) AS new_sources` and orders by that expression `>= RISING_SOURCES` first, then as today. Every `->rising` becomes `->isRising()`.
- [ ] **Step 4: Run the tests on SQLite (step 2's command) and on MySQL** (`docker compose exec php php bin/phpunit tests/Repository/TrendingStoryRepositoryTest.php`). Expected: PASS.
- [ ] **Step 5: Run the same statement read-only on MariaDB** (controller only, Strato SELECT): it answers without error 1247.
- [ ] **Step 6: Commit** `feat(#3287): trending sends each story's new sources`

### Task 3: The card says why

**Files:**
- Modify: `frontend/src/app/reader/trending/trending.models.ts`, `story.ts`, `story.spec.ts`, `frontend/src/testing/entry-testing.ts`
- Modify: `frontend/src/app/reader/trending/story-source-count/*`, `story-title/story-title.component.{ts,html,spec.ts}`
- Modify: `frontend/src/app/reader/list/magazine/magazine-block.component.html`, `list/entry-list/entry-list.component.html`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`, `docs/design-language.md`, `docs/features.md`
- Test: `frontend/e2e/trending-story-airy-section-front.spec.ts`; the fixtures of `trending-story-title.spec.ts`, `trending-smoke.spec.ts` and `notification-row-mobile.spec.ts` gain the field where they build a story

**Interfaces:**
- Consumes: `newSourceCount: number` on `TrendingStoryDto`.
- Produces:

```ts
// story.ts: the new sources that make a story rising, null when it is not
export function risingSourcesOf(story: TrendingStoryDto): number | null;
// StoryTitleComponent: replaces `rising`; the flame shows when it is not null
readonly risingSources = input<number | null>(null);
// StorySourceCountComponent: replaces `shortWindow`
export type CountsForm = 'long' | 'short-window' | 'numbers' | 'bare-numbers';
readonly form = input<CountsForm>('long');
readonly risingSources = input<number | null>(null);
measureLine(): Record<CountsForm, number>;
```

- Translation keys: `reader.trendingNewSources` (short) and `reader.trendingNewSourcesFull`, texts from the spec's table.

- [ ] **Step 1: Write the failing unit tests**
  - `risingSourcesOf`: 4 for a rising story with 4, null for one that is not rising with 2.
  - Source count: with `risingSources` 4 the parts read `7 sources`, `+4 in 2 h`, `2 shares` in that order; the new part has title and clipped text `4 new sources in the last 2 hours`, and its short text is `aria-hidden`; with null there is no such part; with no shares it is the last part.
  - Story title: `risingSources` 4 shows the flame and the part, null shows neither.
  - Fitting (extend `mountOnLine`): every story, rising or not, takes the first of `long`, `short-window`, `numbers`, `bare-numbers` that fits beside the buttons shown, else `bare-numbers`. Cover room for each form, a follow that moves the row on by one form, and an unfollow that moves it back.
- [ ] **Step 2: Run them, see them fail**

  Run: `docker compose exec -T frontend npx jest src/app/reader/trending src/app/reader/list/magazine/magazine-block.component.spec.ts`
- [ ] **Step 3: Implement.** The part is a `.count.rising` with `color: var(--warning)`. The narrow container query goes, as every row is fitted by measuring. What a form hides keeps a measurable box, as the labels do; `.number` therefore no longer uses `display: none`.
- [ ] **Step 4: Run the tests again.** Expected: PASS.
- [ ] **Step 5: Extend the Playwright spec** in the 390 px phone block: a rising story with 7 sources, 4 new, 3 shares keeps counts and buttons on one line before and after a follow at 100 % and 120 % text size, and its `+4 in 2 h` has the computed colour of the flame. The widest counts in Spanish, rising with 123, stay inside the column at 360 px.
- [ ] **Step 6: Document** the part, its colour and the `numbers` step in `design-language.md` beside the #3279 text, and the reason in `features.md` where Trending is described.
- [ ] **Step 7: Commit** `feat(#3287): a rising story names its new sources`

### Task 4: A long headline shrinks to three lines

**Files:**
- Create: `frontend/src/app/reader/trending/story-headline/title-step.ts`, `title-step.spec.ts`, `story-headline.component.spec.ts`
- Modify: `frontend/src/app/theme/_type-scale.scss`, `story-headline.component.{ts,html,scss}`, `docs/design-language.md` (type table, Magazine paragraph)
- Test: `frontend/e2e/trending-story-airy-section-front.spec.ts`

**Interfaces:**
- Produces:

```ts
// title-step.ts
export type TitleStep = 0 | 1 | 2 | 3;
export const TITLE_LINES = 3;
/** The first step whose title fits TITLE_LINES, else the smallest. */
export function pickTitleStep(countLines: (step: TitleStep) => number): TitleStep;
```

- `--fs-title: 22px` and `--fs-title-sm: 20px` in the type scale, so they follow the text size like every other step.
- `.title` carries `step-1`, `step-2` or `step-3`, none at step 0. Only the `front` mixin gives the classes a size, so the list layout is untouched.

- [ ] **Step 1: Write the failing unit tests**
  - `pickTitleStep`: lines `[3, 3, 3, 3]` give 0, `[4, 3, 3, 3]` give 1, `[5, 4, 3, 3]` give 2, `[5, 4, 4, 3]` and `[6, 5, 5, 4]` give 3; it does not count step 1 when step 0 fits.
  - Component, with stubbed line heights: a title of 4 lines at step 0 and 3 at step 1 gets `step-1`; a new short title on the same component goes back to no class; a hidden headline (`clientWidth` 0) keeps its step; a second resize callback with the same size changes nothing.
- [ ] **Step 2: Run them, see them fail.** `docker compose exec -T frontend npx jest src/app/reader/trending/story-headline`
- [ ] **Step 3: Implement.** Judge after render when the title changes and through `observeResize` on the title. Counting puts the step's class on the element, divides the title's content height by its computed line height and rounds; the class left on the element is the picked step's. The callback must settle: judging an unchanged title in an unchanged column always picks the same step.
- [ ] **Step 4: Run the tests again.** Expected: PASS.
- [ ] **Step 5: Extend the Playwright spec**, airy at 390 px and 120 % text size:
  - `Russia strikes Kyiv after Christmas ceasefire ends, cutting water and power` takes at most 3 lines and is smaller than a short title (`Fire in Brazil`) on the same page, which keeps today's size;
  - the existing size test (#3093) keeps its short title and its expectations;
  - a 190-character title sits at `var(--fs-title-sm)`, is not cut off, and does not overflow its column;
  - in the list layout the long title has the short one's size.
- [ ] **Step 6: Document** the tokens and the four steps in `design-language.md`.
- [ ] **Step 7: Commit** `feat(#3287): a long story headline shrinks to three lines`

### Task 5: The biggest card titles shrink too

**Files:**
- Create: `frontend/src/app/shared/fit-title/fit-title.directive.ts` and its spec; move `title-step.ts` and its spec there
- Modify: `frontend/src/app/theme/_type.scss` (a mixin that turns a list of sizes into the step classes)
- Modify: `frontend/src/app/reader/trending/story-headline/*` (uses the directive, keeps its sizes and behaviour)
- Modify: `entry-hero`, `entry-backdrop` (`frontend/src/app/reader/list/magazine/blocks/`) and `frontend/src/app/reader/link-card/link-cover.component.*`, with their specs
- Modify: `docs/design-language.md`; Test: a new `frontend/e2e/magazine-title-fit.spec.ts`

**Interfaces:**
- Consumes: Task 4's measuring code and triggers (title, card width, font, theme).
- Produces:

```ts
// On the title element; wears `step-1` … `step-n` like Task 4's headline.
@Directive({ selector: '[appFitTitle]' })
export class FitTitleDirective {
  /** How many smaller sizes the title has: 2 on a card, 3 on the story headline. */
  readonly appFitTitle = input.required<number>();
}
export function pickTitleStep(smallerSizes: number, countLines: (step: number) => number): number;
```

- The directive has to know when the title's text changes, as the text is content, and which element's width stands for the card. Both are the implementer's choice, stated in the report.

- [ ] **Step 1: Write the failing tests.** `pickTitleStep` with 2 smaller sizes: `[3, …]` gives 0, `[4, 3]` 1, `[5, 4, 3]` and `[6, 5, 4]` 2; Task 4's rows keep their results with 3. Directive: Task 4's component rows (picked step, new text, hidden, `normal` line height, repeat callback, wider card, font, theme, cleanup) move here. Each of the three blocks' title has the directive with 2.
- [ ] **Step 2: Write the failing Playwright spec** on a stubbed list, not Trending, at 390 px and 120 % text size: on a hero, a backdrop and a link cover, `Pakistan shuts Al Jazeera's Islamabad bureau after taking issue with separatist attack coverage` is smaller than today and takes fewer lines than at `var(--fs-xl)`; `Fire in Brazil` keeps `var(--fs-xl)`; nothing is cut off; a split or thumb card's title does not change.
- [ ] **Step 3: Run them, see them fail. Step 4: Implement. Step 5: Run them and Task 4's Playwright tests again.** Expected: PASS.
- [ ] **Step 6: Measure** a list of 100 hero-heavy entries before and after on the dev build: time in layout while it first renders and per page appended. Report both.
- [ ] **Step 7: Document** the directive, the three blocks and their sizes in `design-language.md`.
- [ ] **Step 8: Commit** `feat(#3287): the biggest card titles shrink to three lines`

### Task 6: Real render and gates

- [ ] **Step 1:** Render the real page with stubbed data: airy and boxed magazine and the list layout, phone (390 px) and desktop, light and dark, rising story first with a 240 px picture. Measure the text contrast of `--warning` at `--fs-xs` on each background and report any value below 4.5:1. Send the screenshots to Lars and wait for his go.
- [ ] **Step 2:** Final whole-branch review, then `/simplify`.
- [ ] **Step 3:** The pre-PR gate set of `CLAUDE.md`, both sides, once. Commit the coverage map last. Open the PR with `Closes #3287`; do not merge.
