# Related Articles from an Article's Stories — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** In every article view (reader view and link reader), a collapsed "Related articles · N" section lists every other article of all the reader's Trending stories that contain the article, newest first, as magazine blocks; a meta-line link expands it and scrolls to it; back (swipe or arrow) steps back through a chain of related jumps.

**Architecture:** A new backend list (`RelatedStoryEntryListRepository`, `RelatedStoryEntries`, `RelatedStoryEntriesController`) answers `GET /api/entries/{id}/story-related` and `GET /api/entries/story-related?url=` with an entries page plus `memberCount`, reusing the story list's projection, collapse and cursor. The frontend holds one `RelatedArticles` state per article view, renders the section with the existing magazine planner and `app-magazine-block`, and adds a meta-line link component.

**Tech Stack:** Symfony 8.1 / Doctrine ORM (DQL), PHPUnit; Angular 20 standalone components with signals, Transloco, Jest.

**Spec:** `docs/superpowers/specs/2026-12-13-2919-story-related-articles-design.md`

**Deviation from the spec, on purpose:** the spec names the query `?relatedTo=` on the entry list endpoint. The story list itself lives on its own route (`/api/entries/trending-stories/{id}`), so this list follows that pattern with its own routes; the response is the same entries-page shape the spec asks for.

## Global Constraints

- Hidden stories count: no `trending_story_hide` filter anywhere in this feature.
- An article in several stories lists the members of **all** of them, each row once.
- All members, newest first (`EntryListSort::PublishedDate`, the story list's default ordering), keyset-paged with the usual `EntryPageParameters` (`limit`, `cursor`); never capped.
- Excluded rows: the article itself and its copies (same id, URL hash, canonical item or cross-post hash); for a link, entries whose own URL hash is the link's and members whose stored shared link is the link.
- Scope as the story list: stories belong to the current reader (`trending_story.user_id`); only feeds the reader subscribes to, muted entries out, thread roots only, duplicates collapsed (`DuplicateCollapseDql`).
- Section after categories and before comments; collapsed on every article, never remembered; no section and no link while loading, on error, or when `memberCount` is 0.
- Opening or expanding the section marks nothing read.
- Copy: `reader.relatedArticles` — en "Related articles", de "Verwandte Artikel", fr "Articles liés", es "Artículos relacionados". "Load more" reuses `reader.loadMore`.
- Both DB engines: membership lookups use the existing `trending_story_entry` indexes (`entry_id`, `shared_link_id`) and the entry URL-hash index; no migration.
- iOS: bearer auth, JSON in/out, no browser-only input; the link route takes a plain `url` query parameter, no signature (it reads only the reader's own stories and fetches nothing).
- House rules from CLAUDE.md apply: `final readonly`, verb-first names, queries only in `src/Repository`, thin controller, `Response::HTTP_*`, styles in sibling `.scss`, no hex/px literals.
- Gate cadence: per task, the tests covering touched code plus `composer cs`/`composer stan` on changed files, or the relevant Jest spec in the container. No full legs per task. Foreground commands only, no background shells or polling loops.

## Review Focus

1. **An article in two stories that share members:** each shared member is listed and counted once. Test in Task 1 (`testAMemberOfTwoStoriesListsOnce`).
2. **A copy of the article being read** (same URL in another feed, a cross-post) must not show up as "related". Test in Task 1 (`testTheArticlesOwnCopiesAreExcluded`).
3. **Another reader's story containing the same entry** must not leak in. Test in Task 1 (`testAnotherReadersStoryIsIgnored`).
4. **Navigating from one article to another** (tapping a related card) must drop the old list and collapse the section before the new one lands; a late response for the old article must not overwrite the new one. Test in Task 3 (`it ignores a response for an article that is no longer open`).
5. **A link with no story, an unparsable URL, or a deleted entry id** answers an empty page with `memberCount: 0`, never an error. Test in Task 2 (`testAnUnknownEntryAnswersAnEmptyPage`, `testAnUnparsableUrlAnswersAnEmptyPage`).

---

### Task 1: Repository — the related members of a set of stories

**Files:**
- Create: `backend/src/Repository/RelatedStoryListQuery.php`
- Create: `backend/src/Repository/RelatedStoryExclusion.php`
- Create: `backend/src/Repository/RelatedStoryEntryListRepository.php`
- Test: `backend/tests/Repository/RelatedStoryEntryListRepositoryTest.php`

**Interfaces:**
- Produces:
  - `final readonly class RelatedStoryExclusion { __construct(public ?int $entryId, public ?string $urlHash, public ?int $itemId, public ?string $crossPostHash, public ?int $sharedLinkId) }` with named constructors `static forEntry(int $entryId, ?string $urlHash, ?int $itemId, ?string $crossPostHash): self` (sharedLinkId null) and `static forLink(string $urlHash, ?int $sharedLinkId): self` (entry fields null).
  - `final readonly class RelatedStoryListQuery { __construct(public int $userId, /** @var non-empty-list<int> */ public array $storyIds, public RelatedStoryExclusion $exclusion, public EntryListPage $page = new EntryListPage()) }`
  - `RelatedStoryEntryListRepository` (extends `ServiceEntityRepository<Entry>`, same constructor collaborators as `TrendingStoryEntryListRepository`):
    - `findStoryIdsOfEntry(int $userId, int $entryId): list<int>` — stories of this reader with a `trending_story_entry` row for the entry.
    - `findStoryIdsOfLink(int $userId, string $urlHash): list<int>` — stories of this reader with a member whose `shared_link.url_hash` is `$urlHash` or whose entry's `url_hash` is `$urlHash`.
    - `readEntryExclusion(int $entryId): RelatedStoryExclusion` — the entry's URL hash, canonical item id and cross-post hash; an unknown id gives `forEntry($entryId, null, null, null)`.
    - `readLinkExclusion(string $urlHash): RelatedStoryExclusion` — with the `shared_link` id of that hash, or null.
    - `listMembers(RelatedStoryListQuery $query): list<EntryListRow>`
    - `countMembers(RelatedStoryListQuery $query): int`

- [ ] **Step 1: Write the failing tests** in `RelatedStoryEntryListRepositoryTest` (use `TrendingFixtures`, as `TrendingStoryEntryListRepositoryTest` does):
  - `testFindStoryIdsOfEntryReadsEveryStoryOfTheReader`: an entry in stories A and B of the reader → `[A, B]` in any order (`assertEqualsCanonicalizing`).
  - `testAnotherReadersStoryIsIgnored`: the same entry in another user's story (`storyOf($other, …)`) → that id is absent from `findStoryIdsOfEntry`.
  - `testFindStoryIdsOfLinkMatchesASharedLinkAndAnArticleUrl`: story A has a post made with `postSharing($feed, 'Post', …, 'https://news.example/a')`; story B has `article($feed, 'Article', …, 'https://news.example/a')`; `findStoryIdsOfLink($user, $normalizer->hash('https://news.example/a'))` → `[A, B]`.
  - `testListMembersIsTheUnionNewestFirst`: stories A {`One` 08:00, `Two` 09:00} and B {`Three` 10:00}, excluding nothing → titles `['Three', 'Two', 'One']`.
  - `testAMemberOfTwoStoriesListsOnce`: `Shared` in both A and B → listed once; `countMembers` counts it once.
  - `testTheArticlesOwnCopiesAreExcluded`: reading entry `Read` (URL `https://news.example/read`); the story also holds `Read` and a copy in another feed with the same URL, plus `Other` → `listMembers` gives `['Other']`, `countMembers` gives 1.
  - `testALinksPostsAndArticleAreExcluded`: with `readLinkExclusion(hash of the link)`, the post sharing the link and the article at that URL are absent; a third member stays.
  - `testListMembersPagesWithTheCursor`: limit 2 over three members → first page two newest and a cursor; second page the oldest (build the next `EntryListPage` as `TrendingStoryEntryListRepository` callers do).

- [ ] **Step 2: Run them to see them fail**

Run: `php bin/phpunit tests/Repository/RelatedStoryEntryListRepositoryTest.php`
Expected: FAIL, class `RelatedStoryEntryListRepository` not found.

- [ ] **Step 3: Implement the three classes.** `listMembers` and `countMembers` follow `TrendingStoryEntryListRepository::listMembers` and `countMembersAndUnread` (projection, `ThreadRootDql::restrict`, `DuplicateCollapseDql::apply` through `CollapseScope::fromScope`, cursor, `MutedEntryDql`). Membership, applied on the primary alias **and** inside the collapse scope as that repository's `applyMembership` does:
  `EXISTS (SELECT 1 FROM TrendingStoryEntry m WHERE m.entry = <alias> AND m.story IN (:stories) AND (m.link IS NULL OR m.link <> :excludedLink))`. Bind `:excludedLink` only when `sharedLinkId` is set, and drop that clause otherwise. The exclusion adds `<alias>.id <> :excludedEntry`, `(<alias>.location.urlHash IS NULL OR <alias>.location.urlHash <> :excludedUrl)`, and the same pattern for `IDENTITY(<alias>.canonicalItem)` and the item's `crossPostHash`, each only when its value is set. If the shared parts of `TrendingStoryEntryListRepository` would be a third copy, extract them; two copies may stay.

- [ ] **Step 4: Run the tests to see them pass**

Run: `php bin/phpunit tests/Repository/RelatedStoryEntryListRepositoryTest.php`
Expected: PASS. Then `composer cs` and `vendor/bin/phpstan analyse` on the four files: clean.

- [ ] **Step 5: Commit**

```bash
git add backend/src/Repository/RelatedStory*.php backend/tests/Repository/RelatedStoryEntryListRepositoryTest.php
git commit -m "feat(#2919): list the members of every story an article or link belongs to"
```

### Task 2: Service, controller and response

**Files:**
- Create: `backend/src/Service/Curation/Trending/RelatedStoryEntries.php`
- Create: `backend/src/Service/Curation/Trending/Model/RelatedStoryEntriesModel.php`
- Create: `backend/src/Dto/Entry/RelatedLinkParameters.php`
- Create: `backend/src/Http/RelatedStoryPage.php`
- Create: `backend/src/Controller/Api/RelatedStoryEntriesController.php`
- Test: `backend/tests/Service/Curation/Trending/RelatedStoryEntriesTest.php`, `backend/tests/Controller/Api/RelatedStoryEntriesControllerTest.php`

**Interfaces:**
- Consumes: Task 1's repository, `RelatedStoryListQuery`, `RelatedStoryExclusion`; `UrlNormalizer::hash(?string): ?string`; `EntryListRowEnricher::enrichContent`; `EntryPage::from($rows, $limit, EntryListSort::PublishedDate)`.
- Produces:
  - `final readonly class RelatedStoryEntriesModel { __construct(/** @var list<EntryListRow> */ public array $rows, public int $memberCount) }`, with `static none(): self` (no rows, 0) and `#[\NoDiscard] withRows(array $rows): self`.
  - `RelatedStoryEntries::listForEntry(int $userId, int $entryId, EntryListPage $page): RelatedStoryEntriesModel` and `listForLink(int $userId, string $url, EntryListPage $page): RelatedStoryEntriesModel`. No stories, or a URL that does not hash, gives `none()` without a member query.
  - `RelatedLinkParameters { public string $url }` with `#[Assert\NotBlank]`.
  - `RelatedStoryPage::from(RelatedStoryEntriesModel $result, int $limit): array{entries: list<array<string, mixed>>, nextCursor: string|null, memberCount: int}`.
  - Routes, on a controller with prefix `/api/entries`: `GET /{id}/story-related` (`api_entries_story_related`, `id` `\d+`) and `GET /story-related` (`api_entries_story_related_link`, `#[MapQueryString] RelatedLinkParameters` plus `EntryPageParameters`). JSON: `{ entries, nextCursor, memberCount }`.

- [ ] **Step 1: Write the failing tests.**
  - Service unit test (doubles via the repository's methods are not possible on a final class; use the kernel test case like other `tests/Service/Curation/Trending` tests): `testAnEntryInNoStoryGivesNone` asserts `memberCount` 0 and `rows` `[]`.
  - Controller tests, set up like `TrendingStoryEntriesControllerTest`:
    - `testItListsTheOtherArticlesOfTheEntrysStoriesNewestFirst`: GET `/api/entries/{id}/story-related` → `HTTP_OK`, titles newest first without the entry itself, `memberCount` equal to the title count.
    - `testAHiddenStoryStillCounts`: `$this->fixtures->hide($reader, $story)` → the same titles.
    - `testItListsTheStoriesOfALink`: GET `/api/entries/story-related?url=https://news.example/a` for a link a member post shares → that story's other members.
    - `testAnUnknownEntryAnswersAnEmptyPage`: id `999999` → `HTTP_OK`, `entries` `[]`, `nextCursor` null, `memberCount` 0.
    - `testAnUnparsableUrlAnswersAnEmptyPage`: `?url=not-a-url` → `HTTP_OK`, `memberCount` 0.
    - `testABlankUrlIsUnprocessable`: `?url=` → `Response::HTTP_UNPROCESSABLE_ENTITY`.
    - `testItRequiresAuthentication`: no sign-in → `Response::HTTP_UNAUTHORIZED`.

- [ ] **Step 2: Run them to see them fail**

Run: `php bin/phpunit tests/Controller/Api/RelatedStoryEntriesControllerTest.php tests/Service/Curation/Trending/RelatedStoryEntriesTest.php`
Expected: FAIL, route not found / class not found.

- [ ] **Step 3: Implement.** The controller stays thin, like `TrendingStoryEntriesController::one`: build the `EntryListPage` with `$page->toListPage()`, call the service, enrich the rows (`$result->withRows($this->enricher->enrichContent($result->rows, $userId))`), return `new JsonResponse($this->relatedPage->from(...))`.

- [ ] **Step 4: Run the tests to see them pass**

Run: the same command. Expected: PASS. Then `composer cs`, `vendor/bin/phpstan analyse` on the changed files, and `composer md` on them: clean.

- [ ] **Step 5: Commit**

```bash
git add backend/src backend/tests
git commit -m "feat(#2919): serve an entry's and a link's related story articles"
```

### Task 3: Frontend API and per-article state

**Files:**
- Modify: `frontend/src/app/reader/reader-api.ts` (add one method)
- Create: `frontend/src/app/reader/article/related-articles/related-articles.models.ts`
- Create: `frontend/src/app/reader/article/related-articles/related-articles.ts`
- Test: `frontend/src/app/reader/article/related-articles/related-articles.spec.ts`, plus a case in `reader-api.spec.ts`

**Interfaces:**
- Consumes: Task 2's routes and JSON.
- Produces:
  - `type RelatedTarget = { kind: 'entry'; id: number } | { kind: 'link'; url: string }`
  - `interface RelatedArticlesPage { entries: EntryDto[]; nextCursor: string | null; memberCount: number }`
  - `ReaderApi.relatedArticles(target: RelatedTarget, cursor?: string | null): Observable<RelatedArticlesPage>`: GET `${base}/api/entries/{id}/story-related` or `${base}/api/entries/story-related` with `url`, with `limit` = the list's `PAGE_SIZE` and `cursor` when given.
  - `@Injectable() class RelatedArticles` (provided per article-view component), with signals `items: Signal<EntryDto[]>`, `memberCount: Signal<number>`, `hasMore: Signal<boolean>`, `loadingMore: Signal<boolean>`, `expanded: Signal<boolean>`, `shown: Signal<boolean>` (`memberCount() > 0`), and methods `show(target: RelatedTarget | null): void`, `loadMore(): void`, `expand(): void`, `toggle(): void`.

- [ ] **Step 1: Write the failing Jest tests** in `related-articles.spec.ts` (stub `ReaderApi` with `of`/`Subject`):
  - `it lists the first page and its count`: `show({kind:'entry', id: 7})` → `items()` are the stubbed entries, `memberCount()` 3, `shown()` true, `expanded()` false.
  - `it appends the next page on loadMore`: `relatedArticles` called with the first page's `nextCursor`; items appended; `hasMore()` false after a null cursor.
  - `it collapses and clears when the target changes`: expand, then `show({kind:'entry', id: 8})` → `expanded()` false and `items()` `[]` until the new page lands.
  - `it ignores a response for an article that is no longer open`: first call's `Subject` emits after `show` for id 8 → the items stay those of id 8.
  - `it shows nothing after an error`: the API errors → `shown()` false, no throw.
  - `it shows nothing for a null target`: `show(null)` → no API call, `shown()` false.
  - In `reader-api.spec.ts`: `relatedArticles` hits `/api/entries/7/story-related?limit=…` and `/api/entries/story-related?url=…&limit=…`.

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/article/related-articles src/app/reader/reader-api.spec.ts`
Expected: FAIL, module not found.

- [ ] **Step 3: Implement.** Use a `Subject<RelatedTarget | null>` with `switchMap` (cancels a stale request), errors caught into an empty state. `toggle`/`expand` only flip `expanded`. Nothing marks entries read. (`rxResource` is not used anywhere in the tree; stay with signals + RxJS as the rest of `reader/` does.)

- [ ] **Step 4: Run the tests to see them pass.** Same command, expected PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/reader/reader-api.ts frontend/src/app/reader/reader-api.spec.ts frontend/src/app/reader/article/related-articles
git commit -m "feat(#2919): load an article's related story articles"
```

### Task 4: The section, the meta link, and wiring into both article views

**Files:**
- Create: `frontend/src/app/reader/article/related-articles/related-articles.component.{ts,html,scss}`
- Create: `frontend/src/app/reader/article/related-articles/related-articles-link.component.{ts,html,scss}`
- Modify: `frontend/src/app/reader/article/reader-view/reader-view.component.{ts,html}`
- Modify: `frontend/src/app/reader/article/link-reader/link-reader.component.{ts,html}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`reader.relatedArticles`)
- Test: `related-articles.component.spec.ts`, `related-articles-link.component.spec.ts`, cases in `reader-view.component.spec.ts` and `link-reader.component.spec.ts`

**Interfaces:**
- Consumes: Task 3's `RelatedArticles` (injected; each article view lists it in its `providers`), `planMagazine` (`reader/list/magazine/magazine-planner.ts`), `MagazineBlockComponent`, `ArticlePageComponent.scrollToElement(HTMLElement)`.
- Produces:
  - `app-related-articles`: no inputs; reads `RelatedArticles`; exposes `readonly element: ElementRef<HTMLElement>` (host) for scrolling. Renders nothing unless `shown()`. Header: a `<button type="button" class="related-toggle" [attr.aria-expanded]="expanded()">` reading `{{ 'reader.relatedArticles' | transloco }} · {{ memberCount() }}` with a chevron icon. Body, only while expanded: `blocks = computed(() => planMagazine({ items: items(), grouping: true, complete: !hasMore() }))`, each in `<app-magazine-block [block]="block" />`; then, while `hasMore()`, a button reading `common.loading` / `reader.loadMore` as the entry list's foot does, calling `loadMore()`.
  - `app-related-articles-link`: output `jump: void`. Renders, only while `shown()`, `· <a class="related-link" href="#related">{{ 'reader.relatedArticles' | transloco }} ({{ memberCount() }})</a>`, styled like `.discussion-link`. Its click calls `preventDefault()`, `related.expand()`, then emits `jump`.
  - Reader view: `RelatedArticles` in `providers`; an effect calls `related.show({ kind: 'entry', id })` when the open entry's id changes. `<app-related-articles-link pageMetaTail (jump)="scrollToRelated()" />` after the discussion link; `<app-related-articles />` in the `footer` slot between the categories and `<app-entry-comments>`. `scrollToRelated()` calls `this.page()?.scrollToElement(<section host element>)`.
  - Link reader: the same, with `show({ kind: 'link', url })` from `LinkArticleSource.url()` (null → `show(null)`); it gains a `pageMetaTail` link and an `appArticlePageSlot="footer"` template holding the section.

- [ ] **Step 1: Write the failing Jest tests.**
  - `related-articles.component.spec.ts`: hidden when `memberCount` 0; collapsed shows the header `Related articles · 3` with `aria-expanded="false"` and no `app-magazine-block`; clicking the header renders one `app-magazine-block` per planned block and `aria-expanded="true"`; with `hasMore` a "Load more" button calls `loadMore`.
  - `related-articles-link.component.spec.ts`: hidden at 0; shows `Related articles (3)`; a click expands the state and emits `jump` once.
  - `reader-view.component.spec.ts`: opening entry 7 calls `show({kind:'entry', id: 7})`; the section sits after `.categories` and before `app-entry-comments` (DOM order); clicking the link calls `scrollToElement` with the section's element.
  - `link-reader.component.spec.ts`: an open link card calls `show({kind:'link', url})`; the section renders in the footer.

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/article/related-articles src/app/reader/article/reader-view src/app/reader/article/link-reader`
Expected: FAIL.

- [ ] **Step 3: Implement.** Styles: spacing tokens only (see `docs/design-language.md`); the blocks need the same vertical rhythm `.magazine-slot` gives them in `entry-list.component.scss`. Copy it by token, not by importing the list's stylesheet. Section top border and header type follow the comments section's header (`entry-comments.component.scss`), so both footers read as siblings.

- [ ] **Step 4: Run the tests to see them pass.** Same command, expected PASS.

- [ ] **Step 5: Live check on a real render.** With the Docker stack up, open an article that belongs to a story at `https://localhost:4200` in the built-in browser, desktop and phone (375×812). Then a link card whose article is in a story. Screenshot: collapsed, expanded, after "Load more", and after tapping the top link (the section header sits at the top of the pane). Show Lars the screenshots and wait for his go before the PR.

- [ ] **Step 6: Commit**

```bash
git add frontend/src/app/reader/article frontend/public/i18n
git commit -m "feat(#2919): show an article's related story articles in a collapsed magazine section"
```

### Task 5: Stepping back through a chain of related articles

**Files:**
- Create: `frontend/src/app/reader/article/related-articles/related-trail.ts`
- Create: `frontend/src/app/reader/article/related-articles/related-entry-actions.ts`
- Modify: `frontend/src/app/reader/article/related-articles/related-articles.component.ts` (providers)
- Modify: `frontend/src/app/reader/shell/reader-shell.component.{ts,html}` (provide the trail; the two `(back)` bindings)
- Test: `related-trail.spec.ts`, `related-entry-actions.spec.ts`, a case in `reader-shell.component.spec.ts`

**Interfaces:**
- Consumes: `EntryStateActions` (the shell's `EntryActionHandler`, whose `open` merges `entryChangeParams(...)` into the route), `ReaderRouteState` (current `entry` and `link` params), Task 4's section.
- Produces:
  - `@Injectable() class RelatedTrail` (provided in `ReaderShellComponent`'s `providers`, never root): `record(): void` pushes the current route's `{ entry: string | null; link: string | null }` (the raw query-param values) and remembers the route it expects next; `stepBack(): boolean` pops and navigates to the popped params (`queryParamsHandling: 'merge'`), returning false with nothing to pop; `depth: Signal<number>`. An effect clears the trail whenever the route's `entry`/`link` change to anything other than the expected next route or a popped one.
  - `@Injectable() class RelatedEntryActions extends EntryActionHandler`, provided by `RelatedArticlesComponent` (`{ provide: EntryActionHandler, useClass: RelatedEntryActions }`, the way `EntryDuplicatesComponent` provides its own): `open(entry)` calls `trail.record()` then the shell handler's `open(entry)`; every other action delegates unchanged to the shell's handler (inject it with `{ skipSelf: true }`).
  - Shell bindings: reader view `(back)="trail.stepBack() || entryActions.closeEntry()"`, link reader `(back)="trail.stepBack() || linkNavigation.close()"`. The back swipe and the full-screen back arrow both end in that `back` output already (`ArticleGestures.leave()` / `slideBack()`), so neither needs its own change.

- [ ] **Step 1: Write the failing Jest tests.**
  - `related-trail.spec.ts`: from `entry=A`, `record()` then the route moving to `entry=B` → `depth()` 1; `record()` and `entry=C` → 2; `stepBack()` returns true and navigates to `entry=B` with `link` null, then to `entry=A`; a third `stepBack()` returns false and does not navigate. From `entry=A&link=L` (link reader), `record()` then `entry=B` → `stepBack()` navigates to `entry=A&link=L`. Moving to `entry=X` by anything but the recorded jump (simulate a list click) → `depth()` 0. Closing to the list (`entry` null) → `depth()` 0.
  - `related-entry-actions.spec.ts`: `open(entry)` calls `record()` before the shell handler's `open`; `favorite(entry)` delegates and records nothing.
  - `reader-shell.component.spec.ts`: with a recorded trail, the reader view's `back` navigates to the previous entry and does not call `closeEntry`; with an empty trail, it calls `closeEntry`; the sidebar-show button opens the sidebar and leaves `depth()` unchanged.

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/article/related-articles src/app/reader/shell/reader-shell.component.spec.ts`
Expected: FAIL.

- [ ] **Step 3: Implement** per the Interfaces block.

- [ ] **Step 4: Run the tests to see them pass.** Same command, expected PASS.

- [ ] **Step 5: Live check**, as Task 4's Step 5: on phone (375×812) jump A → B → C through related cards, then back-swipe three times (C, B, A, then the list); repeat with the back arrow; repeat starting from a link card's article; tap a sidebar button mid-chain and confirm it opens the sidebar. Screenshots go to Lars with Task 4's.

- [ ] **Step 6: Commit**

```bash
git add frontend/src/app/reader/article/related-articles frontend/src/app/reader/shell
git commit -m "feat(#2919): step back through a chain of related articles"
```

### Task 6: Pre-PR gates (once)

- [ ] After the final whole-branch review and `/simplify`, run the full set once, concurrently, foreground: `composer cs`, `composer stan`, `composer md`, `composer tramp`, `php bin/phpunit`, `docker compose exec php composer test:parallel`, `composer infection:diff`, `composer perf` (a new query, so it runs), PhpStorm lint on the changed PHP, and then, not alongside the test legs, `docker compose exec -T frontend npm run check` and `npm run build`. Expected: all green, `infection:diff` at or above `minMsi`.
