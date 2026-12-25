# Posts on a Trending card Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Trending card's dropdown also lists the window's posts that link no article, and its button counts everything in it: "2 more in the past 24h".

**Architecture:** One extra repository read finds the placed posts without an article; their rows load beside the articles' rows, and `StoryCardSource` hands each card its posts. The web client holds them in the row cache like the story's articles and renders them as mini cards in `StorySourcesComponent`.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine DBAL; Angular 22 signals, Transloco, Jest.

**Spec:** [docs/superpowers/specs/2026-12-25-3237-story-card-posts-design.md](../specs/2026-12-25-3237-story-card-posts-design.md)

## Global Constraints

- `outletCount`, `shareCount`, `memberCount`, the story order and `countDayStories()` do not change.
- The API change is additive: `posts`, a list of entry list rows, newest first, `[]` when there are none.
- Each post once: timeline copies and cross-posts are one row, and a copy of a post already among an article's shares is left out.
- A story with no visible article row gets no card, whatever posts it has.
- Three posts show at first; the "+N more" pill (`reader.alsoMore`) shows the rest.
- Every UI string exists in de, en, fr and es, with the spec's exact wording; French *vous*, Spanish *tú*.
- The list layout's footer (`also-foot.ts`) is not touched.
- CLAUDE.md applies: no abbreviations, no comment that restates code, PHPMD-clean `src` files, no hex colours or ad-hoc `px` in `.scss`.
- Per task run only the targeted tests plus cs/stan or lint on the changed files. Foreground commands only.
- Work only in this worktree. Backend tests run natively on SQLite; every Jest run goes through the worktree's own container, `docker exec sfr-3237-frontend npx jest <path>`, never natively and never through the shared `frontend` service, which serves another checkout.
- Commits: `type(#3237): lower-case summary`, no attribution lines.

## Review Focus

- A post seen in several timelines (Home, Discover, For you), or cross-posted to a second network: listed and counted once. Task 1.
- A muted post: absent from the dropdown and from the button's count. Task 1.
- A post opened from the dropdown: the story loses its unread mark without a reload, and the open post is found in the list. Task 2.
- A post with a picture and no text: its mini card still has a title line. Task 3.
- A story with posts and no other article: the button shows, and its dropdown has no empty article part. Task 3.

---

### Task 1: The API lists a story's posts without an article

**Files:**
- Modify: `backend/src/Repository/TrendingStoryEntryListRepository.php`, `backend/src/Repository/EntryListRow.php`
- Modify: `backend/src/Service/Curation/Trending/TrendingStories.php`
- Modify: `backend/src/Service/Curation/Trending/Pass/StoryCardSource.php`
- Modify: `backend/src/Service/Curation/Trending/Model/TrendingStoryCardModel.php`
- Modify: `backend/src/Http/TrendingJson.php`
- Test: `backend/tests/Repository/TrendingStoryEntryListRepositoryTest.php`, `backend/tests/Service/Curation/Trending/TrendingStoriesTest.php`, `backend/tests/Service/Curation/Trending/Pass/StoryCardSourceTest.php`, `backend/tests/Http/TrendingJsonTest.php`
- Modify: `backend/tests/Performance/Scenario/CurationListScenarioTest.php` only if the new statement needs a pin

**Interfaces:**
- Produces: `TrendingStoryEntryListRepository::findPostIdsWithoutArticleByStory(TrendingWindow $window, array $storyIds): array` — `array<int, list<int>>`, entry ids by story id, no key for a story with none, `[]` without a query for no stories.
- Produces: `TrendingStoryCardModel::$posts` (`list<EntryListRow>`, default `[]`) and `#[\NoDiscard] withPosts(array $posts): self`.
- Produces: JSON `stories[].posts`.

- [ ] **Step 1: Write the failing repository test** `testFindsThePlacedPostsThatShareNoArticleByStory`

One day story with an outlet entry, a post with an article site, a post without one, a self-reply to that post, and a post without one placed in the week only.

```php
self::assertSame([$storyId => [$plainPost->requireId()]], $this->storyEntries->findPostIdsWithoutArticleByStory(TrendingWindow::Day, [$storyId]));
self::assertSame([], $this->storyEntries->findPostIdsWithoutArticleByStory(TrendingWindow::Day, []));
```

- [ ] **Step 2: Write the failing service tests** in `TrendingStoriesTest`, on `forReader()`

```php
testACardListsThePostsThatLinkNoArticleNewestFirst
    self::assertSame([$newer->requireId(), $older->requireId()], self::idsOf($stories[0]->posts));
    self::assertSame(2, $stories[0]->story->outletCount);
testAPostCopiedIntoSeveralTimelinesIsListedOnce          // same url hash in three feeds
    self::assertCount(1, $stories[0]->posts);
testACrossPostIsListedOnce                               // two canonical items, one cross_post_hash
    self::assertCount(1, $stories[0]->posts);
testACopyOfAPostThatSharesAnArticleIsNoPostOfItsOwn      // same post, one copy with an article site, one without
    self::assertSame([], $stories[0]->posts);          // data provider: the plain copy older, and the plain copy newer
testACrossPostWithoutACardLeavesTheSharesAsTheyAre       // item A posted earlier without a card; item B, its cross-post, has a plain copy (lower id) and a copy sharing the article
    self::assertCount(1, $stories[0]->articles->lead->shares);
    self::assertSame([], $stories[0]->posts);
testAMutedPostIsNotListed
    self::assertSame([], $stories[0]->posts);
testAStoryWithOnlyPostsLeftHasNoCard                     // every article row muted, one plain post visible
    self::assertSame([], $stories);
```

The existing assertion "a post without a story card is no source" stays green.

- [ ] **Step 3: Write the failing JSON test** `testAStoryListsItsPostsWithoutAnArticle` in `TrendingJsonTest`: `posts` holds the post's list row (`id`), and is `[]` for a card without posts.

- [ ] **Step 4: Run them to see them fail**

Run from `backend/`: `php bin/phpunit --filter 'TrendingStoryRepositoryTest|TrendingStoriesTest|StoryCardSourceTest|TrendingJsonTest'`
Expected: FAIL, e.g. undefined method `findPostIdsWithoutArticleByStory` and undefined property `posts`.

- [ ] **Step 5: Implement the repository read** beside `shownEntriesByStory()`, with the same joins it needs: placed in the window (`TrendingPlacementSql`), root only (`ThreadRootSql`), `shown_feed.network IS NOT NULL AND shown.article_site IS NULL`. `shownEntriesByStory()` itself stays article-only, because `countDayStories()` reads it.

- [ ] **Step 6: Implement the card's posts**

- `TrendingStories` loads article ids and post ids in two `rowsByIdsForUser()` calls and enriches both in one `enrichContent()` call. Loaded together, the list keeps one row per cross-posted item, and a plain copy could displace a post that shares an article.
- `EntryListRow::collectCopyKeys(): list<string>`: the row's non-null url hash, canonical item id and cross-post hash, each prefixed by its kind; two rows sharing one are copies.
- `StoryCardSource` takes `array $postIdsByStory` (`array<int, list<int>>`) after `$entryIdsByStory`. It builds a card from the article rows as today, then `withPosts()`: newest first, leaving out a row that shares a copy key with one of the card's article rows or with a post already taken; sorted by `getEffectiveDate()`, then id.

- [ ] **Step 7: Map `posts` in `TrendingJson::story()`** with `EntryJson::listRow()`, and add it to the return shape.

- [ ] **Step 8: Run the tests of Step 4 again.** Expected: PASS. Then `composer cs`, `composer stan`, and `vendor/bin/phpmd` with the repository's ruleset on the changed `src` files. Expected: clean.

- [ ] **Step 9: Commit** `feat(#3237): list a story's posts that link no article`

### Task 2: The web client holds a story's posts like its articles

**Files:**
- Modify: `frontend/src/app/reader/trending/trending.models.ts`, `frontend/src/app/reader/trending/story.ts`
- Modify: `frontend/src/app/reader/state/list-item.ts`, `frontend/src/app/reader/state/held-item.ts`, `frontend/src/app/reader/state/entries.store.ts`, `frontend/src/app/offline/sync/offline-sync.service.ts` (the import, if renamed)
- Modify: `frontend/src/testing/entry-testing.ts` (`aStory()` gets `posts: []`), and the story literals in `frontend/e2e/*.spec.ts` that must type-check
- Test: `state/list-item.spec.ts`, `state/entries.store.spec.ts`, `trending/story.spec.ts`

**Interfaces:**
- Consumes: JSON `stories[].posts` from Task 1.
- Produces: `TrendingStoryDto.posts: EntryDto[]`.
- Produces: `entriesOf(item: ListItem): EntryDto[]` in `list-item.ts`, replacing `articlesOf`: a story's articles, then its posts; an entry alone.

- [ ] **Step 1: Write the failing tests**

```ts
// list-item.spec.ts
it("lists a story's posts after its articles", () => expect(entriesOf(story).map(({ id }) => id)).toEqual([1, 2, 7]));
// story.spec.ts
it('is viewed once a post of it was opened here', () =>
  expect(isStoryViewed(aStory({ posts: [anEntry({ isViewed: true })] }))).toBe(true));
// entries.store.spec.ts, beside the "firstStory" cases
it("finds a story's post among the list's entries")          // store.entry(7) is the post
it("shows a change of a story's post on the story")          // markViewed on 7 -> firstStory().posts[0].isViewed is true
it("loads the reader's states for a story's posts too")      // the state request names id 7
```

- [ ] **Step 2: Run them to see them fail**

Run: `docker exec sfr-3237-frontend npx jest src/app/reader/state src/app/reader/trending`
Expected: FAIL, `entriesOf` is not exported and `posts` is unknown.

- [ ] **Step 3: Implement.** `heldStory()` holds each post through `heldRow()` as it does an article, and adds the posts' ids to `ids`; `isStoryViewed()` reads the posts too; every caller of `articlesOf` uses `entriesOf`.

- [ ] **Step 4: Run the tests of Step 2 again,** then `./node_modules/.bin/tsc --noEmit` for the app, spec and e2e configs `npm run check` names, and ESLint and Prettier on the changed files. Expected: PASS, clean.

- [ ] **Step 5: Commit** `feat(#3237): hold a story's posts with its articles`

### Task 3: The dropdown shows the posts and names its window

**Files:**
- Modify: `frontend/src/app/reader/list/magazine/story-sources/story-sources.component.{ts,html,scss}` and its spec
- Create: `frontend/src/app/reader/trending/shown-trending-window.ts` and its spec
- Modify: `frontend/src/app/reader/trending/story-title/story-title.component.ts`
- Modify: `frontend/public/i18n/{de,en,fr,es}.json`, `frontend/src/app/core/i18n/i18n-dictionaries.spec.ts`
- Modify: `docs/design-language.md` only where it describes this dropdown

**Interfaces:**
- Consumes: `TrendingStoryDto.posts` from Task 2.
- Produces: `injectShownTrendingWindow(): Signal<TrendingWindow | null>` — the window of the Trending list on screen from the optional `ListContext`, null elsewhere; `StoryTitleComponent.countsWindow` uses it too.

- [ ] **Step 1: Write the failing specs** in `story-sources.component.spec.ts`; `mount()` gains a `window` argument that provides a `ListContext` with that Trending selection, `'day'` by default

```ts
it('counts the other articles and the posts on the toggle')            // 2 articles + 1 post: '3 more in the past 24h'
it('counts a single one in the singular')                              // '1 more in the past 24h'
it('names the week on the week tab')                                   // '3 more in the past 7 days'
it('shows the toggle for a story with posts and no other article')     // one .mini, no article .mini before the heading
it("lists the posts under their own heading after the articles")       // '.posts-heading' text 'Posts'; the post's .mini follows it
it('shows no posts heading for a story without posts')
it('names a post by its poster, with the network logo in its byline')  // '.feed' 'Hauck & Bauer', app-network-logo present
it('opens a post, and not the card it sits on')                        // open called with the post
it('gives a post without text a title line')                           // '.title' text is not empty
it('shows three posts first and the rest on "+2 more"')                // 5 posts: 3 minis, then 5, the pill gone
it('counts every post on the toggle, the folded ones too')             // 5 posts: '5 more in the past 24h'
```

The existing cases that expect "2 more" and "1 more" keep passing.

- [ ] **Step 2: Run them to see them fail**

Run: `docker exec sfr-3237-frontend npx jest src/app/reader/list/magazine/story-sources src/app/reader/trending src/app/core/i18n`
Expected: FAIL on the new cases.

- [ ] **Step 3: Add the strings,** replacing `reader.moreArticles` and `reader.moreArticlesOne`; read through `pluralKey('reader.storyMore.' + window, count)`, the window falling back to `DEFAULT_TRENDING_WINDOW`

| key | en | de | fr | es |
|---|---|---|---|---|
| `reader.storyMore.dayOne` | {{count}} more in the past 24h | {{count}} weiterer in den letzten 24 Std. | {{count}} autre au cours des dernières 24 h | {{count}} más en las últimas 24 h |
| `reader.storyMore.dayOther` | {{count}} more in the past 24h | {{count}} weitere in den letzten 24 Std. | {{count}} autres au cours des dernières 24 h | {{count}} más en las últimas 24 h |
| `reader.storyMore.weekOne` | {{count}} more in the past 7 days | {{count}} weiterer in den letzten 7 Tagen | {{count}} autre au cours des 7 derniers jours | {{count}} más en los últimos 7 días |
| `reader.storyMore.weekOther` | {{count}} more in the past 7 days | {{count}} weitere in den letzten 7 Tagen | {{count}} autres au cours des 7 derniers jours | {{count}} más en los últimos 7 días |
| `reader.storyPostsHeading` | Posts | Beiträge | Publications | Publicaciones |

- [ ] **Step 4: Implement the dropdown.** One `ng-template` renders a mini card for an article and for a post. A post's byline shows `NetworkLogoComponent` for `entryNetwork()` and the poster's avatar (`poster.imageUrl`, else `feedAvatarUrl()`), as `StorySharersComponent` does. The heading is a small muted line in the dropdown's own type size, from existing tokens. `SHOWN_POSTS = 3`; the pill is `appPill="compact" tone="plain"` with `reader.alsoMore`, and stops its click and keys from reaching the card.

- [ ] **Step 5: Run the specs of Step 2 again,** then ESLint, Stylelint, Prettier and `tsc` on the changed files. Expected: PASS, clean.

- [ ] **Step 6: Commit** `feat(#3237): show a story's posts in its card's dropdown`

## After the tasks

1. Whole-branch review, then `/simplify`.
2. Real render, light and dark, desktop and phone width: a story with articles and posts, one with more than three posts, one with posts only. Screenshots to Lars; his go comes before the PR.
3. The pre-PR gate set from CLAUDE.md once, `composer perf` included because a query is new; then the PR into `develop` with `Closes #3237`.
