# Summary link in the article action row Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the summary card's dashed "Summarize this article" strip with a "✦ Summary" link in the article's action row (and on its own row in the link reader), leaving the summary card otherwise unchanged.

**Architecture:** A page-scoped `ArticleSummaryActions` service (provided by `provideArticlePage`) owns "can a summary be written", "show the link" and `generate()`. A new `app-summary-link` component and the existing `app-article-summary` card both inject it. The card drops its idle strip and expands itself when a stream it watched finishes.

**Tech Stack:** Angular 20 (standalone, signals), Transloco, Jest in Docker, Playwright.

**Spec:** docs/superpowers/specs/2026-12-13-2894-summary-link-in-action-row-design.md

## Global Constraints

- The link shows only when the strip showed before: summaries available, online, a target, ≥ 200 words of `summaryText()`, no saved summary, no stream state for the article's key. Hidden in every other state.
- Link look (option B): `auto_awesome` icon + label "Summary", accent colour, no model name, no border/background; a plain text button.
- Entry view: the link sits in the same row as `app-entry-actions`, after its last icon; that row keeps its divider (`border-bottom: 1px solid var(--border)`) and spacing.
- Link reader: the link sits on its own row under the byline, with the same divider and spacing as the entry view's action row.
- The card is unchanged otherwise; a summary started from the link must finish expanded.
- `app-entry-actions` is not modified (it also serves the list and magazine).
- Translations in en/de/fr/es; tokens only in `.scss` (no hex, no px spacing); styles in sibling `.scss`.
- Jest only in Docker: `docker compose exec -T frontend npx jest <paths>`.

## Review Focus

1. A tap on the link, then leaving the article before the stream ends: on return the card shows the saved (or still-writing) summary and the link stays hidden.
2. Summaries switched off with a saved summary: no link, the saved card shows without Regenerate.
3. Offline: no link.
4. A summary started from the link that fails: the failure banner with Retry shows in the card, and the link stays hidden.
5. The link reader with an article under 200 words: no link and no empty divider row.

---

### Task 1: Shared summary actions service, the link, and the card without its strip

**Files:**
- Create: `frontend/src/app/reader/article/summary/article-summary-actions.ts`
- Create: `frontend/src/app/reader/article/summary/summary-link.component.ts`, `.html`, `.scss`, `.spec.ts`
- Modify: `frontend/src/app/reader/article/summary/article-summary.component.ts`, `.html`, `.scss`, `.spec.ts`
- Modify: `frontend/src/app/reader/article/article-page/provide-article-page.ts` (+ its spec if it lists providers)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`

**Interfaces:**
- Produces: `@Injectable() export class ArticleSummaryActions { readonly canGenerate: Signal<boolean>; readonly linkShown: Signal<boolean>; generate(): void; }`, provided in `provideArticlePage`. Move `canGenerate`, `MINIMUM_WORDS`, `keeperFor` and the `streams.generate(...)` call from the card into it. `linkShown` = `canGenerate() && source.savedSummary() === null && streams.state(key) === null` (key from `summaryStreamKey(source.summaryTarget())`).
- Produces: `<app-summary-link />` (selector `app-summary-link`), renders nothing unless `linkShown()`; a `<button type="button" class="summary-link">` with `<app-icon name="auto_awesome" size="sm">` and `{{ 'reader.summary.link' | transloco }}`; click → `actions.generate()`.
- New i18n key `reader.summary.link`: en "Summary", de "Zusammenfassung", fr "Résumé", es "Resumen". Remove `reader.summary.summarize` if nothing else uses it.

- [ ] **Step 1: Write the failing specs**

In `summary-link.component.spec.ts` (stub `ARTICLE_PAGE_SOURCE`, `SummaryStreams` with a fake `state`/`generate`, `SummaryAvailabilityService`, offline as the card spec does):
- `it('offers the link when a summary can be written and none exists')` → button text contains "Summary", no model name in it.
- `it('writes a summary on a tap')` → `generate` called once with the source's target and text.
- `it('hides the link with a saved summary')`, `it('hides the link while a summary is being written')`, `it('hides the link after a failed write')`, `it('hides the link offline')`, `it('hides the link with summaries switched off')`, `it('hides the link under 200 words')` → no `.summary-link` element.

In `article-summary.component.spec.ts`: replace every use of the `.strip` button with a direct `actions.generate()` call (inject `ArticleSummaryActions` from the fixture), delete the strip-only tests ('offers the summary on a strip naming the model'), and add:
- `it('shows nothing before a summary exists')` → the card renders no element.
- `it('opens a summary written from the link expanded')` → `actions.generate()`, stream emits deltas then `done` → `.card` without `.collapsed`, text shown.

- [ ] **Step 2: Run them to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/article/summary`
Expected: FAIL (no `ArticleSummaryActions`, no `app-summary-link`).

- [ ] **Step 3: Implement**

`ArticleSummaryActions` as above. In the card: inject it, use `actions.canGenerate` for Retry/Regenerate, drop the `idle` view kind and its template branch and the `.strip`/`.label` styles; `generate()` becomes `this.expanded.set(true); this.actions.generate();`. In `announceWhenWritten`'s effect, when a watched stream turns `done`, also `this.expanded.set(true)`. Add `ArticleSummaryActions` to `provideArticlePage`. Link styles: inline-flex, gap `var(--space-1)`, no border/background/padding, `color: var(--accent)`, `font-size: var(--fs-sm)`, cursor pointer — matching the action row's icon buttons' height.

- [ ] **Step 4: Run them to verify they pass**

Run: `docker compose exec -T frontend npx jest src/app/reader/article`
Expected: PASS.

- [ ] **Step 5: Commit**

`git commit -m "feat(#2894): a summary link shared with the card instead of its strip"`

### Task 2: Place the link in the entry view's action row and the link reader, e2e and screenshots

**Files:**
- Modify: `frontend/src/app/reader/article/reader-view/reader-view.component.html`, `.scss`, `.spec.ts`
- Modify: `frontend/src/app/reader/article/link-reader/link-reader.component.html`, `.scss`, `.spec.ts`
- Modify: `frontend/e2e/article-summary.spec.ts`
- Modify: `docs/design-language.md` only if it lists the strip

**Interfaces:**
- Consumes: `<app-summary-link />` and `ArticleSummaryActions` from Task 1.

- [ ] **Step 1: Write the failing specs**

- `reader-view.component.spec.ts`: `it('puts the summary link in the action row after the entry actions')` → `.actions app-entry-actions` is followed by `.actions app-summary-link` (same parent element).
- `link-reader.component.spec.ts`: `it('puts the summary link on its own row under the byline')` → `app-summary-link` is inside the projected `[pageHead]` content.
- `e2e/article-summary.spec.ts`: the flow taps `getByRole('button', { name: 'Summary', exact: true })` in the article's action row instead of "Summarize this article"; asserts the link is gone once the card shows.

- [ ] **Step 2: Run them to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/article/reader-view src/app/reader/article/link-reader`
Expected: FAIL.

- [ ] **Step 3: Implement**

Entry view: wrap `app-entry-actions` and `<app-summary-link />` in `<div class="actions">`; move the current `.actions` rules (flex, gap `var(--space-4)`, padding, `border-bottom`, margin) onto the wrapper with `align-items: center`, and give `app-entry-actions` inside it `display: flex; gap: var(--space-4)` so its icons keep their spacing. Link reader: in a `<div pageHead>` (or `ng-container pageHead`) put `<div class="summary-row"><app-summary-link /></div>`; `.summary-row` carries the same padding/divider/margin as the entry `.actions`, and has `:empty { display: none }` — or render the row only when `actions.linkShown()` — so no empty divider shows (Review Focus 5).

- [ ] **Step 4: Run them to verify they pass**

Run: `docker compose exec -T frontend npx jest src/app/reader/article` then `docker compose exec -T frontend npx ng build`; then `cd frontend && npm run e2e -- article-summary`.
Expected: PASS; build succeeds.

- [ ] **Step 5: Screenshots**

Real render against http://localhost:4200 with stubbed API routes (reuse the e2e stubs): entry view desktop 1440×900 and phone 390×760 at 2×, states idle (link in row) and done (card, no link); link reader idle at desktop. Save under the SDD workspace `shots/`.

- [ ] **Step 6: Commit**

`git commit -m "feat(#2894): the summary link in the article action row and under the link reader byline"`
