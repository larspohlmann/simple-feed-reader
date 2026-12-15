# Related articles as page layers: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Swiping back from a related article uncovers the article it was opened from, not the list.

**Architecture:** `RelatedTrail` holds the whole chain of open stops, the current one last, and changes it only when the route has changed. A shell service, `ArticleLayers`, turns that chain into a flat list of layers, and the full-screen branch of the shell renders them in one `@for`, so a covered article keeps its component and DOM. `PageScrollOwner` already pins and unpins any number of layers, and the shell's CSS already leaves a covered layer unpainted until the one above it moves.

**Tech stack:** Angular 20 signals, existing `appPageLayer` / `PageScrollOwner`, Jest, Playwright.

**Spec:** [issue #2969](https://github.com/larspohlmann/simple-feed-reader/issues/2969)

## Framework check

**Installed:** Angular's `@for` with `track` keeps a layer's component while others come and go, and `animate.leave` already plays the slide-out. Angular Router's `RouteReuseStrategy` does not fit: the articles are query parameters of one route, and it detaches a route's DOM, so nothing would be beneath the swipe. CDK Overlay does not fit: the layers share the document's scroll (#2038).
**Not installed:** nothing applies.

## Global constraints

- Frontend only. No new dependency, no URL or browser-history change.
- The split view renders the current stop only, as today. `RelatedTrail.takeReturn()` stays for it.
- No layer cap. An unmounted article cannot be beneath the swipe, so a cap would bring the bug back for long chains. Task 6 measures a ten-article chain; if the simulator reloads the page or stutters, stop and report.
- `reader-shell.component.ts` stays within ESLint's 300 counted lines.
- Names, comments and SCSS follow `CLAUDE.md`. Commits: `type(#2969): lower-case summary`, no attribution lines.
- Per task: only the specs named, through `docker compose exec -T frontend node_modules/.bin/jest <path>`. The full gate runs once, in Task 6.

## Review focus

1. **Slow network on a related tap:** the article stays on screen until the next one has loaded; the list never shows (Task 4).
2. **The article left was opened by URL or from a related card, so no list holds it:** it stays complete beneath, and back needs no request (Tasks 2 and 4).
3. **A → B → A:** two layers of one article, each with its own place; back goes A, B, A (Task 4).
4. **A video playing in the article left:** it stops, and the space or cinema key does not reach it (Task 5).
5. **Closing the chain another way** (sidebar, search, story link): every layer goes, and the list gets its scroll offset back (Task 4).

---

### Task 1: The trail holds the open chain

**Files:** modify `frontend/src/app/reader/article/related-articles/related-trail.ts` and its spec.

**Interfaces — produces:**
- `export interface TrailStop { readonly entry: string | null; readonly link: string | null }`
- `readonly chain: Signal<readonly TrailStop[]>`: never empty, the current stop last.
- `depth` is `chain().length - 1`. `record()`, `stepBack()`, `takeReturn()` and `returnsTo()` keep their signatures.
- `stepBackFrom(depth: number): boolean`: goes to the stop beneath `depth` and, once the route has changed, cuts the chain there; false at depth 0. `stepBack()` is `stepBackFrom(this.depth())`.
- `closeLinkAt(depth: number): void`: goes to that stop's entry without its link and cuts the chain to it.

- [ ] **Step 1: Failing tests**
  - `'keeps the chain until the route has changed'`: at A, `record()` leaves `chain()` at `[A]`; after `routeTo(B)` it is `[A, B]`; `stepBack()` leaves it there; after `routeTo(A)` it is `[A]`.
  - `'starts a new chain when the route changes any other way'`: `[A, B]`, then `routeTo(X)` gives `[X]`.
  - `'keeps the chain when a link opens or closes over the current article'`: from `[A, B]`, `routeTo(B + link L)` gives `[A, B+L]`, and `routeTo(B)` gives `[A, B]`.
  - `'a jump that keeps the entry layers its link on the current stop'`: at A, `record()`, `routeTo(A + link L)` gives `[A+L]`, not two stops.
  - `'closes the link of a stop below the top'`: from `[A+L, B]`, `closeLinkAt(0)` navigates to `{ entry: 'A', link: null }` and ends at `[A]`.
  - `'steps back from a stop below the top'`: from `[A, B, C]`, `stepBackFrom(1)` navigates to A and ends at `[A]`; `stepBackFrom(0)` is false and navigates nowhere.
  - `'steps back once for a double tap on back'`: from `[A, B, C]`, `stepBack()` twice before the route changes navigates to B both times and ends at `[A, B]`.
- [ ] **Step 2:** Run the spec; the new tests fail.
- [ ] **Step 3:** Replace `stops` with `chain`. `record()` only sets `expected = 'jump'`. `follow(current)` in this order: cuts the chain on an expected return, replaces the top stop when the change keeps its (non-null) entry, appends on a jump, else sets `[current]`.
- [ ] **Step 4:** The spec passes, the existing cases included. Commit.

### Task 2: The store holds every unlisted article of the chain

**Files:** modify `frontend/src/app/reader/state/entries.store.ts`, `frontend/src/app/reader/shell/reader-route-state.service.ts` and both specs.

**Interfaces — consumes:** `RelatedTrail.chain`. **Produces:**
- `EntriesStore.holdUnlisted(entry, adoptState)` adds to the held ones and replaces one with the same id.
- `EntriesStore.releaseUnlistedExcept(ids: ReadonlySet<number>): void`; `releaseUnlisted()` still drops all.
- `EntriesStore.entry(id)` finds any held one.

- [ ] **Step 1: Failing tests**
  - Store: `'holds several unlisted entries, and drops those outside the kept ids'`: hold 7 and 8, `releaseUnlistedExcept(new Set([7]))`, then `entry(7)` is the entry and `entry(8)` is null.
  - Store: `'keeps its unlisted entries when the list reloads'`.
  - Route state: `'asks nothing for the article back returns to'`: open 7 (unlisted), jump to 8, step back; `GET /api/entries/7` went out once.
  - Route state: `'drops the chain once another article opens'`.
- [ ] **Step 2:** Run both specs; the new tests fail.
- [ ] **Step 3:** Hold a list of unlisted items. In `ReaderRouteState`, release all but the chain's entry ids plus the current one. Parse a stop's `entry` with the parser `selectionFromRoute` uses, not a second one.
- [ ] **Step 4:** Both specs pass. Commit.

### Task 3: A link reader owns its link

**Files:** modify `link-article-source.service.ts` and `link-reader.component.ts` (in `reader/article/link-reader/`), `reader/shell/link-reader-navigation.service.ts`, `related-link-navigation.ts`, `reader-route-state.service.ts`, `reader-tab-title.service.ts`, `reader-shell.component.{ts,html}` and their specs. Create `reader/shell/open-link-title.ts`.

**Interfaces — produces:**
- `LinkReaderComponent` inputs: `target: SignedUrl` and `card: LinkCardDto | null`, both required; `covered: boolean`, default false. It provides its own `LinkArticleSource`.
- `LinkArticleSource.show(target: SignedUrl, card: LinkCardDto | null): void`; it no longer injects `ReaderRouteState`.
- `LinkReaderNavigation.openedCard(url: string): LinkCardDto | null` replaces `opened`, and remembers every card opened in this reader.
- `ReaderRouteState.findLinkCard(target: SignedUrl, entry: EntryDto | null): LinkCardDto | null`, with the lookup order `openLinkCard` has now.
- `OpenLinkTitle { readonly title: Signal<string>; show(title: string): void; clear(): void }`, shell-scoped. The uncovered link reader writes it and clears it when destroyed or covered; `ReaderTabTitle` reads it.

- [ ] **Step 1: Failing tests**
  - Link reader: `'two link readers each keep their own page'`: mount two with different targets; each shows its own title and body.
  - Tab title: `'names the tab after the uncovered link only'`.
  - Navigation: `'remembers each opened card by its URL'`.
- [ ] **Step 2:** Run the specs; they fail.
- [ ] **Step 3:** Implement. The same target shown again loads nothing; a changed card for the same target updates the title alone.
- [ ] **Step 4:** All touched specs pass, `reader-shell.component.spec.ts` included. Commit.

### Task 4: The shell stacks the chain's layers

**Files:** create `frontend/src/app/reader/shell/article-layers.service.ts` and its spec; modify `reader-shell.component.{ts,html}` and its spec.

**Interfaces — consumes:** Tasks 1 to 3. **Produces:**

```ts
interface LayerBase {
  /** The stop's place in the chain. */
  readonly depth: number;
  /** `${depth}:entry` or `${depth}:link`; stable while the stop is in the chain. */
  readonly key: string;
  readonly covered: boolean;
  readonly returnsTo: ArticleReturn;
}
export type ArticleLayer =
  | (LayerBase & { readonly kind: 'entry'; readonly entry: EntryDto })
  | (LayerBase & { readonly kind: 'link'; readonly target: SignedUrl; readonly card: LinkCardDto | null });

ArticleLayers.layers: Signal<readonly ArticleLayer[]>;
```

Rules: a stop gives its entry layer, then its link layer. A stop whose entry has not loaded gives no entry layer. A covered entry the list drops keeps its last known version. `covered` is true for every layer but the last. `returnsTo` is `'article'` for a link over its own entry and for any stop above the first, else `'list'`.

- [ ] **Step 1: Failing service tests**, one per rule above, plus `'keeps the left article on top until the next one has loaded'` and `'gives A, B, A three keys'`.
- [ ] **Step 2: Failing shell tests**
  - `'keeps the left article mounted beneath a related one'`: open A, jump to B; two `.article-overlay`, the first `page-pinned`, and A's `app-reader-view` is the same DOM element before and after.
  - `'uncovers that article on back, with nothing fetched'`: after `stepBack()` and the route change, the same element is unpinned, its related section is still expanded, and no request is pending.
  - `'stacks a related article over a link reader'`.
  - `'drops every layer when the chain closes to the list'`.
  - `'a link opened in a related article's body keeps both articles mounted'`.
  - `'back from an article whose next one is still loading leaves that article'`: at A with B's entry unanswered, A's back closes to the list; at `[A, B]` with C unanswered, B's back uncovers A.
  - `'shows the current article alone in the split view'`.
- [ ] **Step 3:** Run; they fail.
- [ ] **Step 4:** Implement the service. Replace the two full-screen `@if` overlays with one `@for (layer of articleLayers.layers(); track layer.key)`. Give `readerPane` and `linkPane` their entry, target, card, `covered` and `returnsTo` through the outlet context; the split branch passes the current stop's. Each layer's `(back)` calls `ArticleLayers.back(layer: ArticleLayer): void`, so back always leaves the layer it was pressed on: a link over its own stop's entry calls `trail.closeLinkAt(depth)`; any other layer calls `trail.stepBackFrom(depth)`, or at depth 0 closes to the list through `entryActions.closeEntry()`. The split branch goes through the same method. `articleFullscreen` reads `layers().length > 0`. Move `openEntryTags` to a per-entry lookup.
- [ ] **Step 5:** Service and shell specs pass. Commit.

### Task 5: A covered article goes quiet

**Files:** modify `frontend/src/app/shared/scroll-host/page-layer.ts`, `reader/media/autoplay/list-autoplay-coordinator.ts`, `reader/article/article-page/article-page.component.ts`, `reader/article/article-content/article-body.service.ts` and their specs.

**Interfaces — produces:**
- `PageLayer.covered: Signal<boolean>`, true from `pinAt` to `unpin`.
- `ListAutoplayCoordinator.stopAll(): void`: pauses the current player and everything played by hand.
- `ArticleBody.quiet(): void`: reloads each `.reader-embed` iframe by inserting it again (`frame.replaceWith(frame)`), which stops any provider's player. Writing `src` back does not stop a hidden lazy frame, and adds a history entry in Chromium.

- [ ] **Step 1: Failing tests**
  - Layer: `covered` follows `pinAt` and `unpin`.
  - Coordinator: `'stops the autoplaying and the hand-played media'`.
  - Article page: `'a covered article stops its media and embeds, and autoplays nothing'` and `'an uncovered one may autoplay again'` (`suspend()` / `resume()`).
  - Body: `'the cinema key leaves a covered article alone'`.
- [ ] **Step 2:** Run; they fail.
- [ ] **Step 3:** Implement with one effect in `ArticlePageComponent` on the optional `PageLayer`. `pause-media.ts` also calls `suspend()` / `resume()`: if it can reach an article's coordinator, its `resume()` must not wake a covered one. The podcast player bar is not article media and keeps playing. Check that a YouTube embed with chapters still seeks after its reload; if not, rebuild its player as a new render does.
- [ ] **Step 4:** Specs pass. Commit.

### Task 6: Real gestures, docs, gate

**Files:** modify `frontend/e2e/related-articles.spec.ts` and `docs/design-language.md` (the "A full-screen article takes the page from the list" paragraph).

- [ ] **Step 1: e2e.** Point `LAYER` at the uncovered overlay, `.article-overlay:not(.page-pinned)`. Add, on the phone viewport:
  - `'the previous article shows beneath the swipe'`: A, expand, open B, `touchDrag` without lifting. A's `h1` is visible, `.list` has `display: none`, and the element at the uncovered left edge belongs to A's overlay. After `liftTouch`, A's scroll offset is within 2px of where it was and its section is still expanded.
  - The same from a link card opened out of the section.
  - `'a slow related article never shows the list'`: hold B's `GET`; A stays visible.
- [ ] **Step 2:** Prove the first test: it fails on `develop`'s shell, with the list beneath. Quote the failure.
- [ ] **Step 3:** Run `npm run e2e -- --trace off` for this spec and `article-slide-out`, `article-page-scroll` and the story specs.
- [ ] **Step 4: iOS simulator**, with real swipes on `localhost:4200`: entry card, link card, back arrow, pull past the end, a three-article chain, then ten articles and all the way back. Look for a flash, a replayed slide-in (#2527, #2788) and a wrong offset (#2074).
- [ ] **Step 5:** Update the design-language paragraph: the stack holds one layer per article of a related chain.
- [ ] **Step 6:** Whole-branch review, `/simplify`, then `npm run check`, `npm run build`, PR with `Closes #2969`.
