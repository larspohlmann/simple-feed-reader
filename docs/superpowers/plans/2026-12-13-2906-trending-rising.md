# Trending rising stories Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Mark a Trending story as rising when 3 of its sources first appeared in the last 2 hours, rank rising stories first, and show a "Rising" label on its card.

**Architecture:** The list query (`TrendingStoryRepository::rankedForUser`) computes a story's new sources with one aggregate (sources minus sources with a member older than the cutoff) and orders rising stories first. `ReaderWindows` supplies the cutoff from the clock, always shows rising stories and relaxes the minimum over the others. `TrendingJson` adds `rising`; the Angular card shows a label.

**Tech Stack:** Symfony 8.1 / PHP 8.5 native SQL (MySQL and SQLite), Angular 20 signals, Transloco.

**Spec:** `docs/superpowers/specs/2026-12-13-2906-trending-rising-design.md`

## Global Constraints

- Rising: at least **3** sources first appear within the last **2 hours** (`TrendingWindow::RISING_SOURCES = 3`, `TrendingWindow::RISING_SECONDS = 2 * self::HOUR`, next to `MULTIPLE_SOURCES`).
- A source's first appearance is the `effective_date` of its earliest counted member, never `joined_at`.
- Sources count exactly as `TrendingSourcesSql::sources()` counts them, over the same members (placed, visible, no earlier copies).
- A member whose `effective_date` equals the cutoff counts as new (old means `< :risingSince`).
- Order: `rising DESC, coverage DESC, sharing_accounts DESC, story.last_seen DESC, story.id DESC`, both windows.
- Rising stories always show; the relaxed minimum is computed over non-rising stories only.
- Rising is computed at read time; no column, no migration.
- API: `rising: bool` on the Trending list story only, not on the story page.
- Label copy: en "Rising", de "Im Aufwind", fr "En hausse", es "En auge"; the label is not `aria-hidden`.
- Both DB engines: the SQL must run on MySQL and SQLite (`CASE`, `COUNT(DISTINCT …)`, `CONCAT` already used in `TrendingSourcesSql`).
- Gate cadence per CLAUDE.md: per task, only the covering tests plus `composer cs`/`composer stan` on changed files (backend) or the relevant spec in the Docker `frontend` container (frontend). Foreground commands only.

## Review Focus

1. Three timeline copies of one post within 2 h are one source, so not rising. Pinned in Task 1.
2. A story whose two old sources post again plus one new source: 1 new source, not rising. Pinned in Task 1.
3. A member exactly at the cutoff counts as new. Pinned in Task 1.
4. A 3-source rising story at the top must not lower the minimum for the rest of the list. Pinned in Task 2.
5. The story page (story layer) never shows the label. Pinned in Task 3.

---

### Task 1: The list query knows rising stories and ranks them first

**Files:**
- Modify: `backend/src/Enum/TrendingWindow.php` (constants)
- Modify: `backend/src/Service/Curation/Trending/Model/ReaderWindowModel.php`
- Modify: `backend/src/Service/Curation/Trending/Model/RankedStoryModel.php`
- Modify: `backend/src/Repository/TrendingSourcesSql.php`
- Modify: `backend/src/Repository/TrendingStoryRepository.php` (`rankedForUser`, `visibleStories`, `visibilityParameters`, `VISIBILITY_TYPES`)
- Modify: `backend/src/Service/Curation/Trending/ReaderWindows.php` (pass the cutoff only; Task 2 changes the rest)
- Modify callers of `new ReaderWindowModel(` in `backend/tests/Repository/MutedEntryTrendingReadsTest.php`, `ContinuationTrendingReadsTest.php`, `TrendingStoryRepositoryTest.php`
- Test: `backend/tests/Repository/TrendingStoryRepositoryTest.php`

**Interfaces:**
- Produces: `ReaderWindowModel::__construct(int $userId, TrendingWindow $window, int $minimumOutlets, ?ShorterWindowStoriesModel $shorterWindowStories, \DateTimeImmutable $risingSince)`. `RankedStoryModel` gains `public bool $rising` as the parameter after `$lifespan` (before the defaulted `$heading`). `TrendingSourcesSql::newSources(): string`, the count of sources with no member older than `:risingSince`. `rankedForUser` binds `risingSince` and selects `new_sources`.
- `ReaderWindows::cut()` builds `risingSince` as `$this->clock->now()->modify(sprintf('-%d seconds', TrendingWindow::RISING_SECONDS))`.

- [ ] **Step 1: Write the failing tests** in `TrendingStoryRepositoryTest`. Give the test reader window a fixed `risingSince` of `2031-05-14 10:00:00` (the fixtures' stories sit around `2031-05-14 08:00–11:00`). Extend the `storyOf` helper only as far as an entry's `effective_date` per member is needed (reuse `TrendingFixtures::entry($feed, $title, $date)`).

```php
public function testThreeSourcesFirstSeenSinceTheCutoffMakeAStoryRising(): void
// members of 3 article sites, effective 10:30 → ranked()[0]->rising === true

public function testAMemberAtTheCutoffIsNew(): void
// 3 sites, one at exactly 10:00:00, two at 10:30 → rising === true

public function testOldSourcesPostingAgainDoNotMakeAStoryRising(): void
// sites a, b with members at 08:00 AND at 10:30, site c at 10:30 → rising === false (1 new source)

public function testTimelineCopiesOfOnePostAreOneNewSource(): void
// one article site at 10:30, one post copied in 3 social feeds sharing another site at 10:30 → rising === false

public function testARisingStoryRanksAboveAWiderOne(): void
// $wide: 5 sites at 08:00; $rising: 3 sites at 10:30 → shownStoryIds() === [$rising, $wide]
```

- [ ] **Step 2: Run them, expect FAIL** (unknown property / constructor arity).
Run: `cd backend && php bin/phpunit --filter 'TrendingStoryRepositoryTest'`

- [ ] **Step 3: Implement.** `newSources()` mirrors `sources()`: the same three distinct counts, each minus its twin whose `CASE` also requires `member_entry.effective_date < :risingSince`. Build both from one private helper over a condition, so `ARTICLE_SITES`/`SHARING_ACCOUNTS` stay the single definition (no copied SQL). In `visibleStories` select `newSources() AS new_sources`; in `rankedForUser` order by `(new_sources >= RISING_SOURCES) DESC` first (bind the constant as a parameter or inline the int via `sprintf('%d')`), map `rising` from the row. Bind `risingSince` as a datetime (`VISIBILITY_TYPES`).

- [ ] **Step 4: Run** the repository tests plus `MutedEntryTrendingReadsTest`, `ContinuationTrendingReadsTest`, `ReaderWindowsTest`: PASS. `composer cs` and `composer stan` on changed files: 0.

- [ ] **Step 5: Commit** `feat(#2906): Trending ranks stories with three new sources in two hours first`

### Task 2: Rising stories always show and leave the minimum alone; the API says so

**Files:**
- Modify: `backend/src/Service/Curation/Trending/ReaderWindows.php` (`shownStories`, `relaxedMinimum`)
- Modify: `backend/src/Service/Curation/Trending/Model/TrendingStoryCardModel.php` (expose rising if the mapper cannot reach `$card->story->rising` directly)
- Modify: `backend/src/Http/TrendingJson.php` (`story()`: `'rising' => bool`, docblock shape)
- Test: `backend/tests/Service/Curation/Trending/ReaderWindowsTest.php`, the existing `TrendingJson`/Trending controller test that asserts a list story's keys (find it with `grep -rn "leadEntryId" backend/tests`)

**Interfaces:**
- Consumes: `RankedStoryModel::$rising`, `ReaderWindowModel::$risingSince` (Task 1).
- Produces: list JSON story key `rising: bool`.

- [ ] **Step 1: Write the failing tests.** The `ReaderWindowsTest` clock is `2031-05-14 12:00:00`, so the cutoff is `10:00:00`; `storyOfSites` needs a per-story entry date parameter.

```php
public function testARisingStoryShowsBelowTheRelaxedMinimum(): void
// 5 stories of (minimum) sites at 09:00 (minimum > 3, as the existing test asserts), plus a rising story of 3 sites at 11:00
// → shownStories() starts with the rising story and holds all six

public function testARisingStoryDoesNotLowerTheMinimumForTheRest(): void
// 5 stories of (minimum) sites at 09:00, a rising story of 3 sites at 11:00, a 3-site story at 09:00
// → loadWindow()->minimumOutlets === minimum; the old 3-site story is not shown
```

And in the Trending list JSON test: `self::assertFalse($story['rising'])` for an old story (and `assertTrue` if the test's fixture can place 3 sites inside the last 2 h of its clock).

- [ ] **Step 2: Run, expect FAIL.**
Run: `cd backend && php bin/phpunit --filter 'ReaderWindowsTest'`

- [ ] **Step 3: Implement.** `relaxedMinimum` slices the top `STORIES_WORTH_SHOWING` of the non-rising stories; `shownStories` keeps a story when it is rising or reaches the minimum. Keep the docblocks true and short.

- [ ] **Step 4: Run** the covering tests: PASS; cs/stan on changed files: 0.

- [ ] **Step 5: Commit** `feat(#2906): rising Trending stories always show and say so`

### Task 3: The card shows "Rising"

**Files:**
- Modify: `frontend/src/app/reader/trending/trending.models.ts` (`TrendingStoryDto.rising: boolean`, one-line doc)
- Modify: `frontend/src/testing/entry-testing.ts` (`aStory` default `rising: false`)
- Modify: `frontend/src/app/reader/trending/story-source-count/story-source-count.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/reader/trending/story-title/story-title.component.{ts,html}` and its spec
- Modify: `frontend/src/app/reader/list/entry-list/entry-list.component.html:186`, `frontend/src/app/reader/list/magazine/magazine-block.component.html` (pass `[rising]="story.rising"`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (key `reader.trendingRising`)

**Interfaces:**
- Consumes: list JSON `rising` (Task 2).
- Produces: `StorySourceCountComponent.rising = input(false)`, `StoryTitleComponent.rising = input(false)`. The story layer (`story-layer.component.html:21`) passes nothing.

- [ ] **Step 1: Write the failing specs** in `story-source-count.component.spec.ts`:

```ts
it('names a rising story after its counts, readable by assistive tech', () => {
  // mount with rising true: last .rising element text 'Rising', no aria-hidden, an upward icon (aria-hidden) before it
});
it('shows no rising label on a story that is not rising', () => {
  // default input → querySelector('.rising') === null
});
```

and in the story-title spec: `rising` passes through to `app-story-source-count`; without it no `.rising` renders (the story-layer case).

- [ ] **Step 2: Run, expect FAIL.**
Run: `docker compose exec -T frontend npx jest src/app/reader/trending/story-source-count src/app/reader/trending/story-title`

- [ ] **Step 3: Implement.** Label after the share count, separated by the existing `·` separator, icon `trending_up` is already the story icon; use `north_east` (or another upward Material symbol already in the icon set; check `IconComponent`'s allowed names). Styles in the sibling `.scss`, tokens per `docs/design-language.md` (read it first): quiet accent colour token, same size as the counts, no pill background. Translations as in Global Constraints.

- [ ] **Step 4: Run** the specs: PASS.

- [ ] **Step 5: Commit** `feat(#2906): a rising Trending story says so on its card`
