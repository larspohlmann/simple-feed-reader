# Shared page article skeleton Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A page sent from outside the app (bookmarklet, share target, `?open=`) waits on the article page's loading placeholder instead of All items, and the real page takes over that layer in place.

**Architecture:** `ShareRequest` and `UrlOpener` say when a page is on its way; `ArticleLayers` turns that into a `pending` layer (depth 0, key `0`) whenever the chain builds none. A new `PendingReaderComponent` renders `app-article-page` over a `PendingPageSource` that never settles, so the existing `article-placeholder` shows. The shell renders the pending layer like any other, without the enter slide.

**Tech Stack:** Angular 20 standalone components and signals, Jest (run in the Docker `frontend` container).

**Spec:** `docs/superpowers/specs/2026-12-19-share-article-skeleton-design.md`

## Global Constraints

- Issue #3079, branch `feature/3079-share-article-skeleton`; commits `type(#3079): lower-case summary`, no Claude attribution.
- Every Jest run goes through `docker compose exec -T frontend npx jest <path>` from the repo root, never natively.
- Component styles in a sibling `.scss`; no hex colours, no ad-hoc `px` outside `src/app/theme/` and `src/styles/`.
- No new dependency, no new i18n string.
- Per task: only the specs covering the touched code. The full gate set (`npm run check`, `npm run build`) runs once before the PR.
- Default to no comment (CLAUDE.md); a comment only for an invariant the code cannot express.

## Review Focus

1. `?open=` resolves to an entry the list hasn't loaded yet: the chain names `entry=…` but builds no layer until the list has it. Expected: the skeleton holds until the entry layer arrives, not All items in between. Pinned in Task 2.
2. That entry is unavailable (`entryUnavailable$` at depth 0) while the skeleton holds. Expected: the skeleton leaves and does not hang forever. Pinned in Task 2.
3. A share that carries text with no address. Expected: the toast, and no skeleton left behind. Pinned in Task 1.
4. `?open=` with an empty value. Expected: no skeleton. Pinned in Task 1.
5. Split view. Expected: the skeleton fills the reader pane, the list column stays. Pinned in Task 4.

---

### Task 1: Share and open requests say when a page is on its way

**Files:**
- Modify: `frontend/src/app/reader/shell/share-request.service.ts`
- Modify: `frontend/src/app/reader/shell/url-opener.service.ts`
- Test: `frontend/src/app/reader/shell/share-request.service.spec.ts`, `frontend/src/app/reader/shell/url-opener.service.spec.ts`

**Interfaces:**
- Produces: `ShareRequest.pending: Signal<boolean>`; `UrlOpener.requesting: Signal<boolean>`; `UrlOpener.dropRequest(): void`.

- [ ] **Step 1: Write the failing tests** (in each spec's existing style: `visit(…)` the address, then read the signal)

```ts
// share-request.service.spec.ts
it('is pending while the share is in the address and while its dialog is open', async () => {
  await visit(SHARED_TEXT);          // dialog opens, share_* already dropped from the address
  expect(share.pending()).toBe(true);
  closeDialogWith(undefined);         // Cancel
  expect(share.pending()).toBe(false);
});
it('is no longer pending once a choice hands over to the address', async () => {
  await visit(SHARED_TEXT);
  closeDialogWith('open');
  expect(share.pending()).toBe(false);
});
it('is not pending after a share without an address', async () => {
  await visit('/?share_text=no%20address%20here');
  expect(share.pending()).toBe(false);
});
it('is not pending while nothing is shared', async () => {
  await visit('/');
  expect(share.pending()).toBe(false);
});

// url-opener.service.spec.ts
it('is requesting while the address names a page to open', async () => {
  await visit('/?open=https%3A%2F%2Fnews.test%2Fa');   // api answer held back
  expect(opener.requesting()).toBe(true);
});
it('is not requesting for an empty open', async () => {
  await visit('/?open=');
  expect(opener.requesting()).toBe(false);
});
it('drops the request from the address and stops its fetch', async () => {
  await visit('/?open=https%3A%2F%2Fnews.test%2Fa');
  opener.dropRequest();
  // address has no `open`; the held-back api answer, released now, writes no `link`/`entry`
});
```

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/shell/share-request.service.spec.ts src/app/reader/shell/url-opener.service.spec.ts`
Expected: FAIL. `pending`, `requesting` and `dropRequest` don't exist yet.

- [ ] **Step 3: Implement**

`ShareRequest`: a private `asking = signal(false)`, set true before `dialog.open` and false in `closed`. `readonly pending = computed(() => !isEmpty(this.sharedFields()) || this.asking())`.
`UrlOpener`: `readonly requesting = computed(() => !!this.requestedUrl())`; `dropRequest(): void` → `this.replaceAddress({ open: null })`.

- [ ] **Step 4: Run them to see them pass** (same command; Expected: PASS)

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/reader/shell/share-request.service* frontend/src/app/reader/shell/url-opener.service*
git commit -m "feat(#3079): share and open requests say when a page is on its way"
```

### Task 2: `ArticleLayers` holds a pending layer until the first page arrives

**Files:**
- Modify: `frontend/src/app/reader/shell/article-layers.service.ts`
- Test: `frontend/src/app/reader/shell/article-layers.service.spec.ts`

**Interfaces:**
- Consumes: `ShareRequest.pending`, `UrlOpener.requesting`, `UrlOpener.dropRequest()` (Task 1).
- Produces:
  - `type PendingLayer = LayerBase & { readonly kind: 'pending' }`, now part of `ArticleLayer`.
  - `LayerBase.entersStill: boolean`, true on the pending layer and on any layer that takes over its key.
  - `ArticleLayers.currentPending: Signal<PendingLayer | undefined>`.
  - `back(layer)` with a pending layer calls `UrlOpener.dropRequest()`.

- [ ] **Step 1: Write the failing tests.** The spec's `TestBed` gains `{ provide: ShareRequest, useValue: { pending: sharing } }` and `{ provide: UrlOpener, useValue: { requesting, dropRequest } }`, with `sharing` and `requesting` as `WritableSignal<boolean>` starting false.

```ts
it('shows a pending layer while a share is pending and nothing is open', () => {
  sharing.set(true);
  expect(layers.layers()).toEqual([
    { kind: 'pending', depth: 0, key: '0', returnsTo: 'list', entersStill: true },
  ]);
  expect(layers.currentPending()?.kind).toBe('pending');
});
it('shows a pending layer while a page is requested', () => {
  requesting.set(true);
  expect(keys()).toEqual(['0']);
});
it('hands the pending key to the link page, which enters still', () => {
  requesting.set(true);
  layers.layers();
  requesting.set(false);
  chain.set([linkAlone(LINK)]);
  expect(layers.layers()).toEqual([expect.objectContaining({ kind: 'link', key: '0', entersStill: true })]);
});
it('holds the pending layer while the chain names an entry the list has not loaded', () => {
  requesting.set(true);
  layers.layers();
  requesting.set(false);
  chain.set([{ entry: '9-unloaded', link: null }]);
  expect(layers.layers()[0]?.kind).toBe('pending');
  loaded.set([anEntry({ id: 9, title: 'unloaded' })]);
  expect(layers.layers()).toEqual([expect.objectContaining({ kind: 'entry', key: '0', entersStill: true })]);
});
it('drops the held pending layer when that entry is unavailable', () => {
  requesting.set(true);
  layers.layers();
  requesting.set(false);
  chain.set([{ entry: '9-unloaded', link: null }]);
  unavailable.next({ id: 9, problem: aProblem() });
  expect(layers.layers()).toEqual([]);
});
it('leaves the pending layer once nothing is on its way', () => {
  sharing.set(true);
  layers.layers();
  sharing.set(false);
  expect(layers.layers()).toEqual([]);
});
it('opens an article without the still entry when nothing was pending', () => {
  chain.set([linkAlone(LINK)]);
  expect(layers.layers()[0]?.entersStill).toBe(false);
});
it('shows no pending layer over an open article', () => {
  chain.set([at(FIRST)]);
  requesting.set(true);
  expect(layers.layers().map((layer) => layer.kind)).toEqual(['entry']);
});
it('drops the request when back is pressed on the pending layer', () => {
  requesting.set(true);
  layers.back(layers.layers()[0]);
  expect(dropRequest).toHaveBeenCalled();
  expect(closeEntry).not.toHaveBeenCalled();
});
```

Every existing test keeps passing; existing `toEqual` layer literals gain `entersStill: false`.

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/shell/article-layers.service.spec.ts`
Expected: FAIL. There's no `pending` kind yet.

- [ ] **Step 3: Implement.** The decision the tests don't spell out:
  - `buildStack()` returns `[pendingLayer]` when the chain builds no layer and either a page is on its way (`share.pending() || opener.requesting()`) or a pending layer is held.
  - A pending layer is held while the chain's first stop names a page (`entry` or `link` non-null) and the previous `layers` value was pending.
  - Keep that hold in a `signal<boolean>`: set it in the `layers` linkedSignal computation, and clear it in `leaveUnavailable` when the unavailable id is the chain's first stop at depth 0, before the existing early return.
  - `entersStill` comes from `withoutLateLayers`' neighbour: a layer whose key was shown before keeps that previous layer's `entersStill`; a new layer gets `kind === 'pending'`.
  - `currentEntry`, `currentLink` and `currentPending` each narrow by `kind`.

- [ ] **Step 4: Run them to see them pass** (same command; Expected: PASS)

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/reader/shell/article-layers.service*
git commit -m "feat(#3079): a pending article layer holds the place of a page on its way"
```

### Task 3: `PendingReaderComponent` draws the article placeholder

**Files:**
- Create: `frontend/src/app/reader/article/pending-reader/pending-page-source.service.ts`
- Create: `frontend/src/app/reader/article/pending-reader/pending-reader.component.ts`, `.html`, `.scss` (empty file only if the build needs it; otherwise omit `styleUrl`)
- Test: `frontend/src/app/reader/article/pending-reader/pending-reader.component.spec.ts`

**Interfaces:**
- Produces:
  - `@Injectable() class PendingPageSource implements ArticlePageSource`: every signal constant (`loading` true, `title`/`nameplate`/`shareTitle`/`summaryText` `''`, `key` `'pending'`, `titleHidden` false, `canRefresh`/`socialPost` false, the rest null or `[]`); `dropLead()` and `reload()` do nothing.
  - `selector: 'app-pending-reader'`, inputs `fullscreen = input(false)` and `returnsTo = input.required<ArticleReturn>()`, output `back = output<void>()`.
  - Providers: `PendingPageSource` and `provideArticlePage({ source: PendingPageSource, autoplayRegion: noAutoplayRegion })`.
  - Template: `<app-article-page [fullscreen]="fullscreen()" [backLabel]="backLabelKeys[returnsTo()] | transloco" (back)="back.emit()" />`, with `ARTICLE_BACK_LABEL_KEYS` as `LinkReaderComponent` uses it.

- [ ] **Step 1: Write the failing test** (host setup as in `link-reader.component.spec.ts` / `testing/article-page-testing.ts`)

```ts
it('draws the article placeholder and keeps it', async () => {
  const fixture = await render({ returnsTo: 'list' });
  expect(fixture.nativeElement.querySelector('.article-placeholder')).not.toBeNull();
  await fixture.whenStable();
  expect(fixture.nativeElement.querySelector('.article-placeholder')).not.toBeNull();
  expect(fixture.nativeElement.querySelector('article').getAttribute('aria-busy')).toBe('true');
});
it('emits back from the page bar', async () => {
  const fixture = await render({ returnsTo: 'list' });
  const back = jest.fn();
  fixture.componentInstance.back.subscribe(back);
  clickBack(fixture);
  expect(back).toHaveBeenCalled();
});
```

- [ ] **Step 2: Run it to see it fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/article/pending-reader`
Expected: FAIL. The component doesn't exist yet.

- [ ] **Step 3: Implement** the source and the component to the interfaces above.

- [ ] **Step 4: Run it to see it pass** (same command; Expected: PASS)

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/reader/article/pending-reader
git commit -m "feat(#3079): a pending reader draws the article page still loading"
```

### Task 4: The shell renders the pending layer

**Files:**
- Modify: `frontend/src/app/reader/shell/reader-shell.component.html`, `reader-shell.component.ts` (import `PendingReaderComponent`), `reader-shell.component.scss`
- Test: `frontend/src/app/reader/shell/reader-shell.component.spec.ts`

**Interfaces:**
- Consumes: `ArticleLayers.layers()` with `kind: 'pending'` and `entersStill`, `currentPending` (Task 2); `app-pending-reader` (Task 3).

- [ ] **Step 1: Write the failing tests** (in the spec's existing integration style; `overlays(fixture)` exists)

```ts
it('shows the article placeholder, not the list, behind the share dialog', async () => {
  await visitShell('/?share_url=https%3A%2F%2Fnews.test%2Fa');
  const overlay = overlays(fixture)[0];
  expect(overlay.querySelector('app-pending-reader .article-placeholder')).not.toBeNull();
  expect(overlay.classList).toContain('enters-still');
});
it('lets the link page take over the pending overlay without a new one', async () => {
  await visitShell('/?open=https%3A%2F%2Fnews.test%2Fa');
  const overlay = overlays(fixture)[0];
  answerOpenUrl({ entryId: null, link: aLink() });
  await fixture.whenStable();
  expect(overlays(fixture)[0]).toBe(overlay);
  expect(overlay.querySelector('app-link-reader')).not.toBeNull();
  expect(overlay.classList).toContain('enters-still');
});
it('puts the pending page in the reader pane in split view', async () => {
  await visitSplitShell('/?open=https%3A%2F%2Fnews.test%2Fa');
  expect(host.querySelector('section.reader app-pending-reader')).not.toBeNull();
  expect(host.querySelector('section.list app-entry-list')).not.toBeNull();
});
```

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/shell/reader-shell.component.spec.ts -t "pending|placeholder|take over"`
Expected: FAIL.

- [ ] **Step 3: Implement**
  - Add a `#pendingPane` template (`app-pending-reader`; `back` goes to `articleLayers.back(layer)`).
  - The overlay `@for` picks the pane by `layer.kind` and sets `[class.enters-still]="layer.entersStill"`.
  - Split view: `@else if (articleLayers.currentPending(); as layer)` before the "select an article" placeholder.
  - SCSS: `.article-overlay.enters-still { animation: none; }`. Check the narrow-breakpoint overlay rule (`@media (width < bp.$bp-lg) .article-overlay`) is covered too.

- [ ] **Step 4: Run them to see them pass** (same command, then the whole shell spec; Expected: PASS)

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/reader/shell/reader-shell.component.*
git commit -m "feat(#3079): the shell shows the pending page over the list"
```

### Task 5: Live check

- [ ] Sign in on `https://localhost:4200` (see the live-check memory). Open `/?share_url=<an article url>`. All items must not show at any point. Check it at the wide size and in phone portrait, in split view, then with "Read the page", Cancel, and "Find its feeds".
- [ ] Take a screenshot of each state for the PR.

---

## Rework (after /simplify, chosen by Lars): "entered still" moves from the model to the element

### Task 6: `appEntersStill` replaces the `entersStill` model state

**Why:** whether an overlay entered without its slide-in is a one-time fact about a DOM element. Carrying it as layer state cost `entersStill` on every layer, `keepingEntersStill`, a history-dependent `currentLink` (`ShownStop`, `buildCurrentLink`), and two binding/rule pairs.

**Files:**
- Create: `frontend/src/app/reader/shell/enters-still.directive.ts` and `.spec.ts`
- Modify: `frontend/src/app/reader/shell/article-layers.service.ts` and `.spec.ts`, `reader-shell.component.html`, `.ts` and `.scss`, `reader-shell.component.spec.ts`

**Interfaces:**
- Produces:
  - `@Directive({ selector: '[appEntersStill]' }) class EntersStillDirective`
  - Input `appEntersStill = input(false)`. It is read once, at the host's creation (`ngOnInit`). Its host class `enters-still` is set from that first value and never changes afterwards, whatever the input does next.
- Removes:
  - `LayerBase.entersStill` and `keepingEntersStill`
  - `ShownStop` and `buildCurrentLink`
  - The linkedSignal form of `currentLink`, which becomes a `computed` over `currentStop()` like `currentEntry`
  - Both `[class.enters-still]` bindings
- Keeps: the pending hold (`StackSource`, `firstPageAwaited`, `unavailableFirstStop`, `buildShownLayers` minus the `entersStill` carry). That hold is a separate need.

- [ ] **Step 1: Write the failing tests**

```ts
// enters-still.directive.spec.ts — host template: <div [appEntersStill]="still()"></div>
it('marks a host created still', () => { /* still true at creation → host has class enters-still */ });
it('leaves a host created moving unmarked', () => { /* false → no class */ });
it('keeps the mark it was created with when the input changes', () => {
  /* true → set false, detectChanges → class still there; and false → true → still no class */
});
```

Shell spec. Keep the existing #3079 tests' assertions. They are the contract, and must still pass against the new markup:
- The pending overlay has `enters-still`.
- The link page takes over the same element, which keeps it.
- In split view, a link taking over the pending page keeps `.link-overlay.enters-still`.
- A later link with nothing pending has no `enters-still`.
- On narrow, the article swapping in for its link page keeps it.

Add one new split-view test: after `?open=`, `section.reader .link-overlay app-pending-reader` exists. The pending page now lives in the link overlay, and the answer then swaps that same `.link-overlay` element (`toBe`) to `app-link-reader`.

Article-layers spec: drop `entersStill` from every literal, and delete the tests that only pinned its carry. The hold, back and pending tests stay.

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/shell/enters-still.directive.spec.ts src/app/reader/shell/reader-shell.component.spec.ts -t "3079|enters"`.
Expected: the directive spec fails, because the directive doesn't exist yet. The new split test fails because the pending page is not inside `.link-overlay`.

- [ ] **Step 3: Implement**
  - Directive as above.
  - Full-page `@for` overlay: `[appEntersStill]="layer.kind === 'pending'"`.
  - Split view: replace the `@else if (currentPending)` branch and the `@if (currentLink)` block with one block, `@if (articleLayers.currentLink() ?? articleLayers.currentPending(); as layer)`. Inside it, `<div class="link-overlay" [appEntersStill]="layer.kind === 'pending'">` picks `pendingPane` or `linkPane` by kind. `@if` keeps its view while the value stays truthy, so the element survives pending → link.
  - The reader pane's `@if (currentEntry) … @else placeholder` goes back to its pre-branch form.
  - SCSS: one rule, `.article-overlay.enters-still, .link-overlay.enters-still { animation: none; }`.
  - Inline arrow predicates replace `isEntryLayer`/`isLinkLayer`/`isPendingLayer` wherever TS 5.9 infers them; keep a named guard only where inference fails.

- [ ] **Step 4: Run them to see them pass.** Run the directive spec, the article-layers spec and the whole shell spec. Then run tsc (app and spec), eslint, stylelint and `ng build --configuration development`.

- [ ] **Step 5: Commit** `refactor(#3079): the overlay element remembers it entered still, not the layer`

### Task 7: Small cleanups from /simplify

- Shell spec: the new #3079 describe reuses the file's existing helpers instead of its own copies. That means `overlays(fixture)` (~1275), `openWide` (~5926) and `openLink` (~5932). Hoist them to the shared scope where needed.
- Cut the comments CLAUDE.md's default-no-comment rule deletes:
  - the class docs on `PendingPageSource` and `PendingReaderComponent` that restate their names
  - any `entersStill` or `currentLink` doc left after Task 6
  - Keep the `leavePending` one-navigation comment.
- Commit `refactor(#3079): the pending specs reuse the shell's helpers`.
