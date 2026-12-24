# Label lists take the unread switch and Mark all read — Implementation Plan (#3228)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The lists under Labels offer the shared All posts / Unread switch and Mark all read, and their sidebar counters count unread posts.

**Architecture:** Saved searches are the model: the filter travels as `unread=1` beside the view, and marking works by entry state, not by a feed's watermark, because a label spans feeds. On the client `labeled` becomes a `FilteredList`; the header, the shared switch and the question before marking follow from the selection vocabulary.

**Tech Stack:** Symfony 8.1, Doctrine, MySQL 8.4 and SQLite; Angular 22, Jest, Playwright.

**Spec:** the issue #3228, decided by Lars on 2026-12-24 ("Same as other lists", "Also the counter in the sidebar").

## Framework check

**Installed:** `MapQueryString`, `MapRequestPayload` and the project's own `EntryReadMarker`, `ListPreferences` and selection tables; using these, all wired for saved searches.
**Not installed:** nothing applies; this adds one filter and one route to existing mechanisms.

## Global Constraints

- One switch for every list (`UnreadFilterService`), none of its own for labels.
- Favorites, Kept, Shared, Liked and Viewed keep having neither control.
- Numbers follow the other lists: the sidebar rows under Labels show unread posts (nothing at 0, as a feed's row), the heading shows unread posts with the switch on and all posts otherwise (`bySwitch`). The label folders under Favorites and Kept, the delete question and a rule's own count keep counting all posts.
- An unread number is the number of rows the unread list shows: same scope, copies once.
- Marking takes no label off and touches only the caller's own rows. Another user's label id is a 404.
- Muted posts, thread follow-ups and posts of feeds no longer followed are in neither the list nor the marking.
- Both engines: judge the query cost on MySQL and SQLite with 5,000 posts under one label.
- Bearer token, JSON in, `application/problem+json` out (docs/architecture.md §6).

## Review Focus

- A post read while "Unread" is on: it behaves as in the other unread lists (stays until the list reloads), and the next page neither skips nor repeats a post, although the order is by label date.
- Two copies of an article, one read: read state spreads to copies, so the folder shows the article in both lists or in neither.
- A cross-post group whose first member is read: as in the other lists, the unread list does not lift another member (`withoutReadFilter()`).
- New posts that arrive between loading the list and Mark all read stay unread (`until`).
- Reading, unreading, marking above or all read, labelling and taking a label off each move the unread counters at once, without a reload of all tallies per click, and a later answer from the server agrees.
- Taking a label off while "Unread" is on, and marking all read in the folder of a label a rule sets.

---

### Task 1: The server lists and marks a label's unread posts

**Files:** `Repository/{EntryQuery,EntryScopePredicates,EntryListRepository,LabelRepository}.php`, `Http/LabelJson.php`, `Service/Library/Label/Model/*`, `Enum/EntryView.php`, `Controller/Api/EntryController.php`, a repository method for the unread ids, `Service/Library/Reading/LabelMarkReadService.php`, a controller and request DTO beside the saved-search ones, tests, a scenario in `tests/Performance/Scenario`

**Interfaces — Produces:**
- `GET /api/entries?view=labeled[&label=<id>]&unread=1`: that list without the read posts. `unread` stays without effect on the views that ignore it today.
- `GET /api/labels`: each label gains `unreadCount`, the top level `unreadLabeledCount`; the present fields stay. Both from the one walk the other counts take (`LabelRepository::countFolderArticles()`), if the plan stays good.
- `POST /api/entries/labeled/mark-read` and `POST /api/entries/labeled/{id}/mark-read`, body `{"until": <instant>}`, 204. The unread posts of that list with `effectiveDate <= until`, marked through `EntryReadMarker::markListedEntriesRead()`; `ListCacheEffect` as the saved-search routes.

- [ ] Failing controller tests: the filter for all labels and for one; paging with it; both routes, a foreign label (404), `until`, muted, follow-up and unfollowed posts left alone, copies marked too, other lists see the posts read, labels still on; `ListCacheWriteEffectsTest`; the cases of the Review Focus.
- [ ] Implement; `withoutReadFilter()` drops the new filter as well.
- [ ] Failing tests for the counts: each equals the rows of its unread list over data with copies, cross-posts, muted, follow-up and unfollowed posts, watermark-read posts and a post with two labels.
- [ ] Measure list, marking and `GET /api/labels` with 5,000 labelled posts on both engines, before and after; plans in the report. If `GET /api/labels` grows by more than a third, report the numbers and the cheapest alternative instead of deciding alone.
- [ ] Covering tests on both engines, cs, stan, md, `composer perf`. Commit `feat(#3228): a label's list filters and marks read`

### Task 2: The controls in the app

**Files:** `reader/query/{query,selection-params,entry-query,mark-read-target}.ts`, `reader/shell/mark-read-actions.service.ts`, `reader/reader-api.ts`, whatever a changed `Selection` type makes the compiler ask for, specs, `frontend/e2e/`, `reader/labels/{labels.models,labels.store}.ts`, `reader/shell/{list-heading.service,entry-state-actions.service}.ts`, `reader/shell/sidebar/sidebar-collection.component.ts`, `docs/features.md`

**Interfaces — Consumes:** Task 1's routes and counts. **Produces:** `labeled: FilteredList & { label?: number }`; `MarkReadTarget` gains `{ scope: 'labeled'; label?: number }`.

- [ ] Failing specs: the header of Labels and of one label shows the switch and Mark all read, that of Favorites and Kept does not; the shared switch applies on opening a label and flipping it there applies elsewhere; the request carries `unread`; marking calls the right route, asks first when the setting is on, and updates the sidebar's unread counts; the empty unread folder says what the other empty unread lists say; an address or link without a filter keeps working.
- [ ] Failing specs for the counters: sidebar and heading as in the constraints; read, unread, mark above, mark all, label on and off, and a rolled-back change each move them, following `SavedSearchesStore.markEntryRead()`.
- [ ] Implement, without a special case for labels where the tables already decide.
- [ ] One e2e spec on stubbed routes, desktop and phone: open a label, switch to Unread, mark all read.
- [ ] Specs, lint, typecheck, `ng build`. Commit `feat(#3228): label lists have the unread switch and Mark all read`
