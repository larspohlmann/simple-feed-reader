# Follow Story From Article Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A bell in the related articles header follows or unfollows the article's Trending story.

**Architecture:** The two `story-related` routes gain `story: {id, followed} | null`. The frontend's `RelatedArticles` holds it, and a small component in the section header toggles it through the existing `TrendingFollowAction`.

**Tech Stack:** Symfony 8.1 / DBAL (MySQL and SQLite), Angular 20 signals, Jest, Playwright.

**Spec:** [2026-12-15-2975-follow-story-from-article-design.md](../specs/2026-12-15-2975-follow-story-from-article-design.md)

## Global Constraints

- No migration, no new dependency, no new translation key, no edits to `tests/PhpStan`.
- SQL works on MySQL and SQLite.
- CLAUDE.md's naming, comment and one-role-per-folder rules apply; default to no comment.
- Commits: `type(#2975): lower-case summary`, no attribution lines.
- Per task run only the covering tests plus `composer cs`/`composer stan` or ESLint/Prettier/Stylelint on changed files; foreground only.

## Review Focus

- An entry in two stories where the older-joined one is followed: the answer is the newer story with `followed: false` (Task 1).
- Another reader follows their own story with the same entry: this reader sees `followed: false` (Task 1).
- The article changes while the old one's answer is pending or shown: the old story never stays on the new article (Task 2).
- The follow state changes elsewhere (sidebar unfollow): the bell follows the store, not the stale response (Task 2).
- A follow click on a collapsed section leaves it collapsed, and on an expanded one expanded (Task 2).

---

### Task 1: The related response names its story

**Files:**
- Create: `backend/src/Service/Curation/Trending/Model/RelatedStoryModel.php`
- Modify: `backend/src/Service/Curation/Trending/Model/RelatedStoryEntriesModel.php`, `backend/src/Service/Curation/Trending/RelatedStoryEntries.php`, `backend/src/Repository/RelatedStoryEntryListRepository.php`, `backend/src/Http/RelatedStoryPage.php`
- Test: `backend/tests/Repository/RelatedStoryEntryListRepositoryTest.php`, `backend/tests/Service/Curation/Trending/RelatedStoryEntriesTest.php`, `backend/tests/Controller/Api/RelatedStoryEntriesControllerTest.php`

**Interfaces:**
- Produces: `final readonly class RelatedStoryModel { public function __construct(public int $storyId, public bool $followed) }`
- Produces: `RelatedStoryEntryListRepository::findLatestJoinedStory(int $userId, array $storyIds): ?RelatedStoryModel` (`@param list<int> $storyIds`)
- Produces: `RelatedStoryEntriesModel::$story` (`?RelatedStoryModel`, third constructor parameter, null in `none()`)
- Produces, on the wire: `"story": {"id": 12, "followed": false}` or `"story": null`, beside `memberCount`

- [ ] **Step 1: Write the failing repository tests.** Use `TrendingFixtures::join($story, $joinedAt, …)` to set `last_joined_at` apart (read it first), `follow()` for follows.
  - `testFindLatestJoinedStoryPicksTheNewestJoin`: two stories, the lower id joined last; asserts `storyId` is that one, in both orders of the id list.
  - `testFindLatestJoinedStoryPrefersTheHigherIdOnATie`.
  - `testFindLatestJoinedStorySaysWhetherThisReaderFollowsIt`: only the older-joined story followed gives `followed === false`; the newest followed gives `true`; a follow row of another user on the same story gives `false`.
  - `testFindLatestJoinedStoryFindsNoneWithoutStories`: `[]` gives null.
- [ ] **Step 2: Write the failing service and controller tests.** In the service test's two none-cases assert `null` for `$result->story`. In the controller test:
  - `testItNamesTheStoryAndWhetherTheReaderFollowsIt`: `self::assertSame(['id' => $story->requireId(), 'followed' => false], $page['story'])`, then after `$this->fixtures->follow($reader, $story, '2031-05-14 09:30:00')` the same request gives `'followed' => true`.
  - In `testItListsTheStoriesOfALink` assert `story` the same way; in the Trending-off and unknown-entry tests assert `self::assertNull($page['story'])`.
- [ ] **Step 3: Run them, expect FAIL.** `cd backend && php bin/phpunit --filter 'RelatedStoryEntr'`
- [ ] **Step 4: Implement.** One statement: `trending_story story LEFT JOIN trending_story_follow follow ON follow.story_id = story.id AND follow.user_id = :user WHERE story.user_id = :user AND story.id IN (:storyIds) ORDER BY story.last_joined_at DESC, story.id DESC LIMIT 1`. `[]` returns null before any query. `RelatedStoryPage::from()` maps the model to `['id' => …, 'followed' => …]`; update its `@return` shape.
- [ ] **Step 5: Run the same filter, expect PASS; `composer cs`, `composer stan`, `composer md` clean.**
- [ ] **Step 6: Commit** `feat(#2975): name the story in the related articles answer`

### Task 2: The bell in the section header

**Files:**
- Create: `frontend/src/app/reader/article/related-articles/related-story-follow.component.ts`, `.html`, `.spec.ts` (and `.scss` only if a rule is needed)
- Modify: `frontend/src/app/reader/article/related-articles/related-articles.models.ts`, `related-articles.ts`, `related-articles.component.{ts,html,scss}`, `frontend/src/testing/related-articles-testing.ts`, `frontend/e2e/related-articles.spec.ts`, `docs/design-language.md` (one line, where list actions or the article footer are described)
- Test: `related-articles.spec.ts`, `related-articles.component.spec.ts`, and every spec that builds a `RelatedArticlesPage`

**Interfaces:**
- Consumes: the wire field `story: {id, followed} | null` of Task 1; `StoryRef` (`trending.models.ts`); `TrendingFollowAction.toggle(story)`; `FollowedStoriesStore.isFollowed(story)`
- Produces: `RelatedArticlesPage.story: StoryRef | null`; `RelatedArticles.story: Signal<StoryRef | null>`; `RelatedStoryFollowComponent`, selector `app-related-story-follow`, `story = input.required<StoryRef>()`, providing its own `TrendingFollowAction`

- [ ] **Step 1: Write the failing `RelatedArticles` tests.**
  - `names the story from the count, before the section opens`: a count answer with `story: { id: 12, followed: false }` gives `related.story()` equal to it.
  - `forgets the story when the target changes`: with `NEVER` for the second target, `related.story()` is null right after `show(ENTRY_8)`.
  - `takes the story from the page when it opens without a count` (the `takeReturn` path).
- [ ] **Step 2: Write the failing component tests** for `RelatedStoryFollowComponent`, with `FollowedStoriesStore` real or stubbed by a signal:
  - unfollowed: text `Follow story`, `aria-label` `Follow story`, icon `notification_add`; followed: `Unfollow story`, icon `notifications_active`.
  - the store turning to unfollowed (a sidebar unfollow) changes the label though the input still says `followed: true`.
  - a click calls `toggle` once with the story.
  And in `related-articles.component.spec.ts`: the bell renders collapsed and expanded, is absent when `story()` is null or the section is not shown, and a click on it leaves `related.expanded()` as it was.
- [ ] **Step 3: Run, expect FAIL.** `cd frontend && ./node_modules/.bin/jest src/app/reader/article/related-articles`
- [ ] **Step 4: Implement.** The button is `<button type="button" appListAction class="mobile-icon-only">` with `<app-icon>` and `<span class="txt">`, `[attr.aria-label]` the label and `[attr.title]` the matching `reader.actionHint.*`. No `aria-pressed`: the label already changes. The section header becomes a flex row (`align-items: center; gap: var(--space-4); flex-wrap: wrap`) holding the unchanged `h2` and, after it, the bell; the bell is a sibling of the `h2`, never inside it or the toggle button.
- [ ] **Step 5: Extend `e2e/related-articles.spec.ts`:** its stubbed answers carry `story`, and one test stubs the follow PUT and the followed list, clicks the bell, and expects `Unfollow story`; at a 390px viewport the label is hidden, the button's accessible name stays, and its box is at least 44px by 44px.
- [ ] **Step 6: Run the related-articles, link-reader and reader-view specs, expect PASS;** ESLint, Prettier and Stylelint on the changed files, and `npx tsc` for app, spec and e2e as `npm run check` runs them.
- [ ] **Step 7: Commit** `feat(#2975): follow the story from the related articles header`
