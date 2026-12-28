# Find Feeds From an Article Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An article from a site outside the reader's feeds has a "Find feeds" button in its header that opens feed discovery for it.

**Architecture:** One small button component calls the shell's `RefreshActions.discoverFeeds(url)`. The link reader always shows it; the entry view shows it for an article with an `articleSite` or one in "Saved articles". Frontend only.

**Tech Stack:** Angular 22 signals, Transloco, Jest (Docker), Playwright.

**Spec:** [2026-12-28-3310-find-feeds-from-article-design.md](../specs/2026-12-28-3310-find-feeds-from-article-design.md)

## Global Constraints

- No backend change, no new dependency, no new endpoint.
- Icon `rss_feed`; texts en "Find feeds", de "Feeds finden", fr "Trouver des flux", es "Buscar feeds", key `reader.findFeeds`.
- No hex colours, `px` spacing or media-query literals in component SCSS; default to no comment.
- Jest runs in the Docker `frontend` container. Commits: `type(#3310): lower-case summary`, no attribution.

## Review Focus

- The linked page could not be loaded: the button is there and names the address (Task 1).
- The reader is offline: the button is disabled (Task 1).
- An aggregator article: discovery gets the article's address, not the aggregator's (Task 2).
- An article of a site's own feed, or a post saved from a social network: no button (Task 2).
- A 375px phone with every entry button present: one row, nothing cut (Task 2).

---

### Task 1: The button, on linked pages

**Files:**
- Create: `frontend/src/app/reader/article/find-feeds/find-feeds-button.component.{ts,html,spec.ts}`
- Modify: `frontend/src/app/reader/article/link-reader/link-reader.component.{ts,html}`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: also `link-reader.component.spec.ts`

**Interfaces:**
- Consumes: `RefreshActions.discoverFeeds(url: string): void` (`reader/shell/refresh-actions.service.ts`, provided by the shell)
- Produces: `FindFeedsButtonComponent`, selector `app-find-feeds-button`, `readonly url = input.required<string>()`

- [ ] **Step 1: Failing button spec.** `RefreshActions` is a `{ discoverFeeds: jest.fn() }` double.
  - `looks for feeds of the address it is given`: one click, `discoverFeeds` called once with `'https://blog.test/post?id=7'`.
  - `is off without a connection`: with `provideConnectivityForTest(signal(true))`, `button.disabled` is `true`.
- [ ] **Step 2: Failing link reader specs.**
  - `finds feeds for the linked page`: before any reply, the click calls `discoverFeeds` with `FIRST_LINK.url`.
  - `still finds feeds when the page could not be loaded`: the same after `reply(fixture, linkedPageFailure)`.
- [ ] **Step 3: Run, expect FAIL.** `docker compose exec -T frontend npx jest find-feeds link-reader`
- [ ] **Step 4: Implement.** The button is `appListAction`, `class="mobile-icon-only"`, `appNeedsServer`, `aria-label`, `<app-icon name="rss_feed" size="sm" />` and `.txt`, as Refresh in `article-page.component.html`. The link reader renders it with `pageBarFlags` before its marks, with `[url]="target().url"`.
- [ ] **Step 5: Run again, expect PASS; ESLint, Prettier and tsc clean on the changed files.**
- [ ] **Step 6: Commit** `feat(#3310): find feeds for a linked page from its header`

### Task 2: Aggregator and saved articles, and the phone bar

**Files:**
- Modify: `frontend/src/app/reader/article/reader-view/reader-view.component.{ts,html}`, `frontend/src/app/reader/article/article-page/article-page.component.{ts,html,scss}`
- Test: `reader-view.component.spec.ts`, `frontend/e2e/article-bar-label-mobile.spec.ts`

**Interfaces:**
- Consumes: Task 1's component; `ArticleSource.articleSite`; `SubscriptionRows.find(id)`; `isSavedArticlesFeed(subscription)`
- Produces: `ReaderViewComponent.feedSearchUrl: Signal<string | null>`; `ArticlePageComponent.shareInCornerOnPhone = input(false)`

- [ ] **Step 1: Failing entry view specs**, in a `finding feeds (#3310)` block.
  - `looks on the site an aggregator's article lives on`: `seedSite` with `https://blog.test/post`, click, `discoverFeeds` called with that URL.
  - `looks on the site of a saved article`: subscription with `sourceFormat: 'saved'`, `social: null`; called with `entry.url`.
  - `is absent on an article of its site's own feed`, `is absent on a post saved from a network` (`sourceFormat: 'saved'`, `social: { network: 'bluesky', kind: 'saved', accountId: null }`), `is absent on a saved article without an address`.
- [ ] **Step 2: Failing e2e**: the bar test gains an aggregator case (`articleSite` in the entry's detail). Visible bar buttons at 375px are six, 44px each, right edge ≤ 375, the last four `Find feeds, Labels, Keep, Favorite`; the corner Share disc is visible.
- [ ] **Step 3: Run Jest, expect FAIL.** `docker compose exec -T frontend npx jest reader-view.component`
- [ ] **Step 4: Implement.** `feedSearchUrl` is the article site's `url`, else `entry().url` when its subscription is the saved-articles feed, else null. The button comes first among the `pageBarFlags`. `[shareInCornerOnPhone]="feedSearchUrl() !== null"` puts a class on the bar's `app-share-button`, hidden at `width <= bp.$bp-sm`.
- [ ] **Step 5: Run Jest and `npx playwright test article-bar-label-mobile` (from `frontend/`), expect PASS; linters clean.**
- [ ] **Step 6: Commit** `feat(#3310): find feeds from aggregator and saved articles`

### Task 3: The article bar's form follows its pane

**Files:**
- Modify: `frontend/src/styles/_list-action.scss`, `frontend/src/app/theme/_breakpoints.scss`, `article-page.component.{ts,html,scss}`, the bar buttons' templates (`article-page`, `reader-view`, `link-reader`, `find-feeds`, `share-button`), `docs/design-language.md` (the #1127 paragraph)
- Test: `frontend/e2e/article-bar-label-mobile.spec.ts`, `reader-view.component.spec.ts`

**Interfaces:**
- Consumes: the `article-page` inline-size container on the article page's host
- Produces: `$container-article-bar-compact: 52rem`; `ArticlePageComponent.shareInCornerWhenNarrow` replaces `shareInCornerOnPhone`

- [ ] **Step 1: Failing e2e**, on the aggregator article with all buttons: at 768x1024 every visible bar button is 44px square, on one row, and its right edge lies within the pane; at 1280x800 the labels show on one line. At 768px a kept entry of an own feed passes the same check.
- [ ] **Step 2: Failing Jest**: the bar's `app-share-button` carries the narrow class on an aggregator's article and not on an own feed's.
- [ ] **Step 3: Run both, expect FAIL.**
- [ ] **Step 4: Implement.** One `@container article-page (width <= #{bp.$container-article-bar-compact})` rule in `_list-action.scss` gives every `.list-action` in the article bar the icon-only form, as `list-header` does; the bar's buttons drop `mobile-icon-only`, which stays for the follow-story bell alone. The bar's tight gap uses the same condition. Share leaves the bar at `article-page (width <= #{bp.$container-article-bar-seven-icons})`, 26rem. Icon-only buttons need a tooltip on a desktop pointer: `[attr.title]` with the `aria-label` text on each bar button.
- [ ] **Step 5: In the e2e, move the click that opens the article out of `expectUncutBar`** (review finding on Task 2).
- [ ] **Step 6: Run both, expect PASS; linters clean.**
- [ ] **Step 7: Commit** `fix(#3310): the article bar shows icons by its pane's width, not the window's`

### Task 4: Live check and gates

- [ ] **Step 1:** On `localhost:4200`: a linked page, a Bubbles article and a saved one, at desktop width and 375px, light and dark. Closing the dialog keeps the article and its position; browser back after subscribing returns to it. Subscribe only through a stubbed answer.
- [ ] **Step 2:** `/simplify`, then once: `docker compose exec -T frontend npm run check`, `npm run build`. Backend gates do not apply.
- [ ] **Step 3:** Open the PR against `develop` with `Closes #3310`.
