# Article placeholders and fade-in Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An article page shows pulse placeholders under its title and byline until the first screen is settled, then fades all of it in at once.

**Architecture:** A per-page `ArticleSettle` object owns a `settled` signal: it unsettles when the source starts loading and settles once loading ended, the body (if any) was decorated, and every image on the first screen of the content region loaded or failed — or 1.5 s after loading ended. The page wraps everything below the meta line (except the footer) in a content region stacked in one grid cell with the placeholders; the region is laid out but `opacity: 0` until settled, so decoration and image measuring work while it is hidden.

**Tech Stack:** Angular 20 standalone components and signals, SCSS, Jest (jsdom) in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-18-3029-article-placeholders-design.md`

## Global Constraints

- Fade: 150 ms, `ease-out`, content in and placeholders out together.
- Cap: 1500 ms after `source.loading()` turns false.
- "First screen": an image whose `getBoundingClientRect().top` is below `window.innerHeight` (it intersects the viewport from the top).
- Placeholders use `theme/_loading-pulse.scss` (`block` + `keyframes`); no hex, no ad-hoc `px` (Stylelint); component styles in the sibling `.scss`.
- Under `prefers-reduced-motion: reduce`: no fade transition (the pulse mixin already stills itself).
- Placeholders are `aria-hidden="true"`; `<article>` carries `aria-busy="true"` while `!settled() || busy()`.
- `<app-loading-overlay>` shows for `busy()` only, no longer for `source.loading()`.
- Applies to both article views; both render `<app-article-page>`, so no per-view change.
- Commits: `type(#3029): lower-case summary`, no attribution lines.
- Tests only in the container: `docker compose exec -T frontend npx jest <path>`. No `npm run check` per task.

## Review Focus

1. A refetch (refresh/retry) while settled: placeholders must come back, and a `decorated` from the body rendered before the refetch must not settle the new load. → Task 1 test "ignores a decoration from before the reload".
2. A failure with no body (`body()` null): must settle on loading end, never wait for a `decorated` that will not come. → Task 1 test "settles a page without a body once loading ends".
3. An image that never fires load or error (hung proxy): the cap settles it. → Task 1 test "settles at the cap whatever is still loading".
4. A long article whose images sit far down: only first-screen images are waited for. → Task 1 test "does not wait for an image below the first screen".
5. The Reader/Original swap re-decorates without loading: a settled page must stay settled (no placeholder flash). → Task 1 test "stays settled when the body re-decorates without a load".

---

### Task 1: `ArticleSettle` — when the first screen is settled

**Files:**
- Create: `frontend/src/app/reader/article/article-page/article-settle.ts`
- Test: `frontend/src/app/reader/article/article-page/article-settle.spec.ts`

**Interfaces:**
- Produces:
  - `export const SETTLE_CAP_MS = 1500;`
  - `export class ArticleSettle` constructed in an injection context:
    `constructor(parts: { loading: Signal<boolean>; expectsBody: Signal<boolean>; region: Signal<HTMLElement | undefined> })`
  - `readonly settled: Signal<boolean>` — false from construction while loading; true once settled.
  - `markDecorated(): void` — the page calls it from its `(decorated)` handler.
- Behaviour: an `effect` on `loading()` starts a new generation each time loading turns true (`settled` false) and each time it turns false (arm the cap timer, and if `!expectsBody()` go straight to the image wait). `markDecorated()` while waiting starts the image wait; while not waiting (already settled, or loading) it does nothing. The image wait collects `region()`'s `img` elements whose `getBoundingClientRect().top < window.innerHeight` and that are not `complete`, and resolves when each has fired `load` or `error` (`{ once: true }`). Any step finishing for a generation that is no longer current does nothing. `DestroyRef.onDestroy` clears the timer. The cap and image wait both end in one `settle(generation)`.
- Construction while `loading()` is already false and `!expectsBody()` settles (images permitting) — a page that mounts with its body cached behaves like a finished load.

- [ ] **Step 1: Write the failing tests** in `article-settle.spec.ts`, building the object inside `TestBed.runInInjectionContext`, `loading`/`expectsBody` as `signal`s, `region` a `signal` holding a `div` appended to `document.body`, `jest.useFakeTimers()`, `TestBed.tick()` after signal changes. Images: `complete` and `getBoundingClientRect` set with `Object.defineProperty`/`jest.spyOn` per image.
  - `is not settled while loading` — loading true → `settled()` false.
  - `settles a page without a body once loading ends` — expectsBody false, loading true → false; `settled()` true after a microtask flush.
  - `waits for the decoration of a body` — expectsBody true, loading → false: `settled()` false; `markDecorated()` → true.
  - `waits for an incomplete image on the first screen` — region holds an img with `complete` false, rect top 100, `innerHeight` 800: after `markDecorated()` still false; `img.dispatchEvent(new Event('load'))` → true. Same with `'error'` in a second test `settles on a failed first-screen image`.
  - `does not wait for an image below the first screen` — rect top 900, innerHeight 800, `complete` false → true after `markDecorated()`.
  - `settles at the cap whatever is still loading` — expectsBody true, no `markDecorated()`: `jest.advanceTimersByTime(1499)` false, `advanceTimersByTime(1)` true.
  - `goes back to placeholders when a reload starts` — settled, then loading true → `settled()` false.
  - `ignores a decoration from before the reload` — loading false, loading true, `markDecorated()` → false; and the cap armed by the first load does not settle the second load early (advance 1500 ms while loading is true → still false).
  - `stays settled when the body re-decorates without a load` — settled, `markDecorated()` again with an incomplete first-screen img in region → still true.

- [ ] **Step 2: Run them to verify they fail**
  Run: `docker compose exec -T frontend npx jest src/app/reader/article/article-page/article-settle.spec.ts`
  Expected: FAIL, cannot find module `./article-settle`.

- [ ] **Step 3: Implement `ArticleSettle`** as described in Interfaces; `settled` a private `signal(false)` exposed `asReadonly()`.

- [ ] **Step 4: Run them to verify they pass** (same command). Expected: all pass.

- [ ] **Step 5: Commit**
```bash
git add frontend/src/app/reader/article/article-page/article-settle.ts frontend/src/app/reader/article/article-page/article-settle.spec.ts
git commit -m "feat(#3029): tell when an article's first screen is settled"
```

### Task 2: Placeholders and the fade on the article page

**Files:**
- Modify: `frontend/src/app/reader/article/article-page/article-page.component.ts`
- Modify: `frontend/src/app/reader/article/article-page/article-page.component.html:48-174`
- Modify: `frontend/src/app/reader/article/article-page/article-page.component.scss`
- Modify: `frontend/src/app/reader/article/article-page/article-page.component.spec.ts`
- Modify: `docs/design-language.md` (`<app-spinner>` and `<app-skeleton>` sections, ~lines 1716–1790)

**Interfaces:**
- Consumes: `ArticleSettle`, `settled`, `markDecorated()` from Task 1.
- Produces: template classes `.article-stage` (grid cell holder), `.article-placeholder` (the placeholders), `.article-placeholder-lead`, `.article-placeholder-line`, `.article-region` (content), and `.settled` on `.article-stage`.

- [ ] **Step 1: Write the failing tests** in `article-page.component.spec.ts`, alongside `holds the gated parts back while loading, but not the footer` (which must keep passing):
  - `shows placeholders and hides the region while loading` — `stub.loading.set(true)`: `.article-placeholder` present with `aria-hidden="true"`; `.article-stage` lacks `settled`; `app-loading-overlay` lacks `shown`.
  - `fades the content in once the body is decorated` — default stub (not loading, body set): after `await fixture.whenStable()` plus a flushed microtask, `.article-stage` has `settled`; `article` has no `aria-busy`.
  - `draws a lead block while loading when the lead is known` — loading with `stub.lead.set({ url: 'https://news.test/l.jpg', width: 400, height: 200, … })` (fill the rest of `HeroImageDto` as the stub requires): `.article-placeholder-lead` present with `style.aspectRatio` `400 / 200`; without a lead, absent.
  - `keeps the overlay for a busy page` — host with `[busy]="true"`: `app-loading-overlay` has `shown`; `aria-busy` `true`.
  - Keep: the title (`h1.title`) and `.byline-probe` render while loading; `.head-probe`, the summary and the TOC sit inside `.article-region`; `.footer-probe` sits outside it.

- [ ] **Step 2: Run to verify they fail**
  Run: `docker compose exec -T frontend npx jest src/app/reader/article/article-page/article-page.component.spec.ts`
  Expected: the new tests FAIL (no `.article-placeholder`).

- [ ] **Step 3: Wire the page**
  - Component: `protected readonly settle = new ArticleSettle({ loading: this.source.loading, expectsBody: computed(() => this.body() !== null), region: computed(() => this.region()?.nativeElement) })` with `private readonly region = viewChild<ElementRef<HTMLElement>>('region')`; `onDecorated` calls `this.settle.markDecorated()` after its current work.
  - Template: after the `.meta` paragraph, a `<div class="article-stage" [class.settled]="settle.settled()">` holding (1) `<div class="article-placeholder" aria-hidden="true">` with the lead block when `source.lead()` (inline `[style.aspect-ratio]` from `width / height`, falling back to `16 / 9` when either is missing) and 8 `.article-placeholder-line` divs, and (2) `<div class="article-region" #region>` holding `pageHead`, summary, TOC and the existing `@if (!source.loading())` block unchanged. `footer` stays after the stage. `aria-busy` becomes `!settle.settled() || busy()`; the overlay's `[shown]` becomes `busy()`, its comment updated to say it covers a busy page.
  - SCSS: `.article-stage { display: grid; }` with both children in `grid-area: 1 / 1`; `.article-region { opacity: 0; }`; `.settled .article-region { opacity: 1; transition: opacity 150ms ease-out; }`; `.article-placeholder { pointer-events: none; transition: opacity 150ms ease-out; }`; `.settled .article-placeholder { opacity: 0; position: absolute; inset-inline: 0; }` (so it no longer sets the cell's height while it fades — give `.article-stage` `position: relative`); lead block full width, `border-radius: var(--radius)`, spaced from the lines by the page's paragraph spacing token; lines `height: 1em`, gaps from `--space-*` tokens, the last line `width: 60%`; `@include loading-pulse.block` on the lead and lines and `@include loading-pulse.keyframes` once; transitions `none` under `prefers-reduced-motion: reduce`. After the fade, the placeholder stays in the DOM, invisible and inert.

- [ ] **Step 4: Run to verify they pass** (same command). Expected: the whole file passes.

- [ ] **Step 5: Update the design language**: `<app-spinner>` "Used for" adds that an article page shows pulse placeholders, not the spinner (#3029); `<app-skeleton>`'s "Not for" says an article load is the exception — its shape (title, lead image, text) is known, so `<app-article-page>` draws its own pulse placeholders and fades the first screen in once settled (#3029). Name the article page as the pulse's third user.

- [ ] **Step 6: Commit**
```bash
git add frontend/src/app/reader/article/article-page docs/design-language.md
git commit -m "feat(#3029): placeholders until the article's first screen settles, then fade it in"
```
