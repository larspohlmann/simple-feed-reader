# Back to the article a search started from — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The list of a search started from an article shows a back arrow to that article.

**Architecture:** The return address is already in the URL (`fromEntry`/`fromLink`). `SearchNavigation` keeps sole
knowledge of it, `ReaderRouteState` exposes it as a signal, the reader shell renders the arrow in the list header's leading slot.

**Tech Stack:** Angular 22 (signals, standalone), Transloco, Jest.

**Spec:** `docs/superpowers/specs/2026-12-21-3132-search-back-to-article-design.md`

## Global Constraints

- Label key `reader.backToArticle`, as `aria-label` and `title`; no new i18n keys.
- Same markup as `.story-back` in `story-layer.component.html`: `appIconButton`, `<app-icon name="arrow_back" size="md" />`.
- No arrow on a typed search, a saved search, the notification list or the story layer.
- No comments unless the code would be misread without them.

**Changed after Task 1:** the arrow stands in the title's glyph slot (`titleLead`), not in the header's leading slot; the spec has the final shape.

## Review Focus

- A search started from a link page (`fromLink` only): the arrow shows and reopens the link page.
- `fromEntry` left in a URL without a search: no arrow.
- The sidebar is hidden while the arrow shows: both buttons are in the header, the show-sidebar button first.
- A result is open over the search (`entry` set): the arrow stays in the list, and pressing it opens the first article, not the result.

---

### Task 1: The back arrow on a search started from an article

**Files:**
- Modify: `frontend/src/app/reader/query/search-navigation.service.ts`
- Modify: `frontend/src/app/reader/shell/reader-route-state.service.ts`
- Modify: `frontend/src/app/reader/shell/reader-shell.component.ts`, `reader-shell.component.html`
- Test: `search-navigation.service.spec.ts`, `reader-route-state.service.spec.ts`, `reader-shell.component.spec.ts` beside them

**Interfaces:**
- Consumes: `closingParams()` in `SearchNavigation`, `queryParameters` and `inSearch` in `ReaderRouteState`.
- Produces: `export function namesArticleToReturnTo(params: ParamMap): boolean`; `SearchNavigation.close(): void`;
  `ReaderRouteState.searchedFromArticle: Signal<boolean>`.

- [ ] **Step 1: Write the failing tests**

`search-navigation.service.spec.ts`: `close()` on `{ q: 'only ', fromEntry: '12-title', entry: '99-result' }` navigates with
`{ q: null, entry: '12-title', link: null, fromEntry: null, fromLink: null }`.

`reader-route-state.service.spec.ts`: `searchedFromArticle()` is `true` for `{ q: 'only ', fromEntry: '12-title' }` and for
`{ q: 'only ', fromLink: 'https://ex.test/a' }`; `false` for `{ q: 'only ' }` and for `{ fromEntry: '12-title' }`.

`reader-shell.component.spec.ts`, on `.list-header [aria-label="Back to article"]`:
- shown for `{ q: 'angular', fromEntry: '12-title' }`, and a click navigates to the parameters of the `close()` test;
- absent for `{ q: 'angular' }`;
- with the sidebar hidden, `Show sidebar` comes before `Back to article` in the header.

- [ ] **Step 2: Run them to see them fail**

Run Jest on the three specs. Expected: FAIL, `close`/`searchedFromArticle` do not exist and the button is null.

- [ ] **Step 3: Implement**

- `namesArticleToReturnTo` is true when `fromEntry` or `fromLink` is present; `closingParams()` uses it too.
- `close()` navigates with `closingParams()`; `search('')` calls `close()`.
- `searchedFromArticle` = `inSearch()` and `namesArticleToReturnTo(queryParameters())`.
- Shell template `#listLeading`: outlet of `sidebarShow`, then `@if` the arrow (class `search-back`) calling
  `searchNavigation.close()`. Pass it as `[headerLeading]` of the route's `app-entry-list` only.

- [ ] **Step 4: Run the three specs again**

Expected: PASS.

- [ ] **Step 5: Lint the changed files and commit**

ESLint, Prettier and `tsc` on the changed files: clean.
`git commit -m "feat(#3132): a search started from an article shows the way back to it"`
