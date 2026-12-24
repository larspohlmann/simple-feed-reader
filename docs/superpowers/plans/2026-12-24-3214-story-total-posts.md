# Story Total Posts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every Trending story header names the story's total number of posts at the start of its date line.

**Architecture:** The story card (`StoryFaceModel` → `StoryCardJson`) gains `memberCount`. The Trending list fills it from the existing grouped `countMembersByStory()`, once per load; the story's page from the count it already has. `app-story-dates` shows it, so every header gets it.

**Tech Stack:** Symfony 8.1, Doctrine ORM, MySQL and SQLite, Angular 22 signals, Transloco, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-24-3214-story-total-posts-design.md`

## Global Constraints

- The number equals the top-level `memberCount` of the story's page for the same reader; that field stays.
- One count query per Trending load, none per story. `GET /api/trending/unread` does not change.
- Date line: `24 posts · created yesterday · last article 35 min. ago`, all in the line's existing muted style.
- Copy, One / Other: en `{{count}} post` / `{{count}} posts`; de `{{count}} Beitrag` / `{{count}} Beiträge`;
  fr `{{count}} article` / `{{count}} articles`; es `{{count}} entrada` / `{{count}} entradas`.
- The top line (icon, unread number) and "Last 24 h: …" do not change.
- CLAUDE.md applies: Clean Code, no needless comments, no Claude attribution. Per task run only the named tests, plus
  `composer cs` and `composer stan` for PHP. Foreground commands only. Jest runs in the Docker `frontend` container.

## Review Focus

- A story with members older than the window: the total counts them, though the card does not list them (Task 1).
- A muted member: left out of the total (Task 1).
- A response without `memberCount` (older server, stored page): no "undefined posts", no leading separator (Task 2).
- A story with one post: the singular (Task 2).
- The longest wording at 360 px: the line wraps inside the column, nothing overflows (Task 3).

---

### Task 1: The story card carries its total

**Files:**
- Modify in `backend/src/Service/Curation/Trending/`: `Model/RankedStoryModel.php`, `Model/StoryFaceModel.php`,
  `Model/TrendingStoryCardModel.php`, `Model/TrendingStoryEntriesModel.php`, `Pass/StoryCardSource.php`,
  `TrendingStories.php`
- Modify: `backend/src/Http/StoryCardJson.php`, and the array shapes in `Http/TrendingJson.php` and
  `Http/TrendingStoryPage.php`
- Test in `backend/tests/`: `Http/StoryCardJsonTest.php`, `Http/TrendingJsonTest.php`,
  `Service/Curation/Trending/Model/TrendingStoryCardModelTest.php`,
  `Service/Curation/Trending/Pass/StoryCardSourceTest.php`, `Service/Curation/Trending/TrendingStoriesTest.php`,
  `Service/Curation/Trending/TrendingInclusionTest.php` (constructor only),
  `Controller/Api/TrendingStoryEntriesControllerTest.php`

**Interfaces:**
- Consumes: `TrendingStoryEntryListRepository::countMembersByStory(int $userId, array $storyIds): array` (story id =>
  count; a story with no visible member has no key).
- Produces: `memberCount: int` in each story of `GET /api/trending` and in `story` of the story's page, after
  `shareCount`.

- [ ] **Step 1: Write the failing tests**
  - `StoryCardJsonTest`: pass `24` as the new fourth argument of `StoryFaceModel`; expect `'memberCount' => 24` after
    `'shareCount'`.
  - `TrendingStoryCardModelTest::testFaceCarriesHeadingSourcesFollowAndLifespan`: chain `->withMemberCount(24)`;
    `self::assertSame(24, $face->memberCount);`
  - `TrendingJsonTest::testAStoryCarriesItsArticlesLeadFirst`: rank the story `->withMemberCount(24)`;
    `self::assertSame(24, $story['memberCount']);`
  - `StoryCardSourceTest`: pass the counts as the last argument. In the first test `[6 => 9]`, and change the story
    assertion to `self::assertEquals($wider->withMemberCount(9), $cards[0]->story);`. In
    `testACardCarriesItsStoryTitle` pass `[]` and assert `0` for `$cards[0]->story->memberCount`.
  - `TrendingStoryEntriesControllerTest::testThePageOfATitledStoryCarriesItsCard`: expect
    `'memberCount' => $this->page($story)['memberCount']` after `'shareCount'`.
  - `TrendingStoriesTest`, two new tests:

```php
public function testACardCountsEveryMemberOfItsStoryNotOnlyTheWindows(): void
{
    $this->olderMemberOfAShownDayStory();

    $card = $this->storiesFor(TrendingWindow::Day)[0];

    self::assertCount(2, self::otherRowsOf($card));
    self::assertSame(6, $card->story->memberCount);
}

public function testACardLeavesAMutedMemberOutOfItsCount(): void
{
    $older = $this->olderMemberOfAShownDayStory();
    $this->muteEntry($this->reader, $older, $this->persistMutedTerm($this->reader, MutedTermKind::Words, 'older'));

    self::assertSame(5, $this->storiesFor(TrendingWindow::Day)[0]->story->memberCount);
}
```

- [ ] **Step 2: Run them and see them fail**

Run from `backend/`: `php bin/phpunit --filter 'StoryCardJsonTest|TrendingJsonTest|TrendingStoryCardModelTest|StoryCardSourceTest|TrendingStoriesTest|TrendingInclusionTest|TrendingStoryEntriesControllerTest'`
Expected: errors on `withMemberCount()` and failures on the missing `memberCount`.

- [ ] **Step 3: Implement**
  - `RankedStoryModel`: last promoted property `public int $memberCount = 0`, and
    `#[\NoDiscard] public function withMemberCount(int $memberCount): self`, built like `headed()`.
  - `StoryFaceModel`: `public int $memberCount` between `$sources` and `$followed`; both `face()` methods pass theirs.
  - `StoryCardSource`: last constructor argument `private array $memberCountsByStory`
    (`@param array<int, int>`); `buildCards()` applies `withMemberCount($this->memberCountsByStory[…] ?? 0)` beside
    `headed(…)`. Its class docblock says "five lookups": make it "The lookups one reader's cards are cut from."
  - `TrendingStories`: last constructor argument `private TrendingStoryEntryListRepository $storyEntries` (the name
    `TrendingStoryUnread` uses); `loadCardSource()` passes `countMembersByStory($userId, $storyIds)`.
    `countDayStories()` does not count members.
  - `StoryCardJson`: `'memberCount' => $face->memberCount` after `'shareCount'`; add it to the three array shapes.
  - The two tests that construct `TrendingStories` fetch the repository from the container, as they do the others.

- [ ] **Step 4: Run the tests of Step 2, then `composer cs`, `composer stan` and `composer md`**

Expected: all pass.

- [ ] **Step 5: Check the query's cost on both engines**
  - MySQL: `composer perf -- --force` (without `--force` it skips, as no repository file changes). Expected:
    `CurationListScenarioTest::testTrendingStories` passes. A finding on `countMembersByStory` is reported, not
    allow-listed.
  - SQLite: run `EXPLAIN QUERY PLAN` on the SQL `countMembersByStory()` emits for 15 stories. Expected: no full
    `SCAN` of `entry` or `trending_story_entry`. Quote the plan in the report.

- [ ] **Step 6: Commit** as `feat(#3214): a story card carries the story's total number of posts`

---

### Task 2: The date line starts with the total

**Files:**
- Modify in `frontend/src/app/reader/trending/`: `trending.models.ts`, `story-dates/story-dates.component.ts`,
  `story-dates/story-dates.component.html`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`, `frontend/src/testing/entry-testing.ts`
- Modify the stubbed stories in `frontend/e2e/`: `classic-theme.spec.ts`, `notification-row-mobile.spec.ts`,
  `trending-smoke.spec.ts`, `trending-story-title.spec.ts`, `trending-story-airy-section-front.spec.ts`
- Test: `story-dates/story-dates.component.spec.ts`, `story-title/story-title.component.spec.ts`

**Interfaces:**
- Consumes: `memberCount` on the wire (Task 1); `pluralKey(base: string, count: number): string` from
  `core/i18n/plural-key`.
- Produces: `StoryCard.memberCount: number`; the span `.total`; keys `reader.storyPostsOne` and
  `reader.storyPostsOther`.

- [ ] **Step 1: Write the failing tests**

In `story-dates.component.spec.ts`, `mount(createdAt, lastAddedAt, memberCount?: number)` puts `memberCount` on the
story. The existing tests keep passing none, which covers a response without the field. Add:

```ts
const textOf = (element: HTMLElement) => element.textContent!.replace(/\s+/g, ' ').trim();

it('starts with the number of posts in the story', () => {
  expect(textOf(mount(twoDaysAgo, threeHoursAgo, 24))).toMatch(
    /^24 posts · created .+ ago · last article .+ ago$/,
  );
});

it('counts a single post in the singular', () => {
  expect(textOf(mount(twoDaysAgo, twoDaysAgo, 1))).toMatch(/^1 post · created .+ ago$/);
});

it.each([undefined, 0])('names no total for %s', (memberCount) => {
  const element = mount(twoDaysAgo, twoDaysAgo, memberCount);

  expect(element.querySelector('.total')).toBeNull();
  expect(element.querySelector('.separator')).toBeNull();
});
```

In `story-title.component.spec.ts`: a story with `memberCount: 24` shows `24 posts` in `app-story-dates .total`, and
its `.lead .unread` still shows the unread number alone.

- [ ] **Step 2: Run them and see them fail**

Run from the repo root: `docker compose exec -T frontend npx jest story-dates story-title`
Expected: the new tests fail, `.total` is missing.

- [ ] **Step 3: Implement**
  - `StoryCard`: `memberCount: number` after `shareCount`, commented `/** Every post of the story, read or not, whatever the window. */`
  - `StoryDatesComponent`: widen the input's `Pick` with `'memberCount'`.
  - Template: before `.created`, inside `@if (story().memberCount; as count)`, a `<span class="total">` with the
    plural, then the same `&ngsp;<span class="separator" aria-hidden="true">·</span>&ngsp;` the line already uses. No
    new style.
  - Dictionaries: both keys next to `storyCreated`, with the copy from Global Constraints.
  - `aStoryCard()` gets `memberCount: 2`; each e2e story stub gets a `memberCount` no smaller than its articles.

- [ ] **Step 4: Run the tests of Step 2 plus `i18n-dictionaries`, `story-layer`, `open-story`, and type-check**

Run: `docker compose exec -T frontend npx jest story-dates story-title i18n-dictionaries story-layer open-story`, then
the `tsc` scripts of `npm run check` (app, spec, e2e). Expected: all pass.

- [ ] **Step 5: Commit** as `feat(#3214): a story's date line starts with its number of posts`

---

### Task 3: The real render

**Files:**
- Test: `frontend/e2e/trending-story-airy-section-front.spec.ts`

**Interfaces:**
- Consumes: `.total` and the stubs of Task 2.

- [ ] **Step 1: Extend the `narrow phone` test**

Give the stubs a three-digit `memberCount` and open the page with `lang: 'es'` as the test already does. Assert that
the box of `app-story-dates` lies inside the card's column with the test's existing ±0.5 px comparison, and that
`app-story-dates` has `scrollWidth <= clientWidth`.

- [ ] **Step 2: Run the spec** the way `npm run e2e` does, limited to this file. It needs the Docker stack of this
  checkout. Expected: PASS.

- [ ] **Step 3: Commit** as `test(#3214): the date line stays in its column on a narrow phone`

- [ ] **Step 4: Screenshots for Lars** (the controller, not a subagent)

The real app at `localhost:4200`, stubbed or seeded data: the airy magazine, the boxed magazine and the list layout of
Trending, and a story's own page, each at desktop and phone width; one phone shot in German. Send them and wait for his
go before the PR.

---

After Task 3: the whole-branch review, `/simplify`, then the full gate set once, as CLAUDE.md "Gate cadence" says.
