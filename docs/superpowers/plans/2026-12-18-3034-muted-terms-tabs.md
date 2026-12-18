# Muted terms: kind tabs and sortable terms — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The muted terms page gets one underline tab per kind. Each tab filters the saved terms and holds the add form for its kind, and the terms sort by name or by hidden count.

**Architecture:** Frontend only. `app-segmented-choice` gains a `variant: 'segments' | 'tabs'` input. The page uses it in link mode, so `?kind=` owns the active tab. Filtering, counting and sorting are signals/`computed` over the one `GET /api/me/muted-terms` list. The sort lives in a small pure module with its own spec. The hidden-posts page's back link carries the kind back.

**Tech Stack:** Angular 20 (standalone, signals, OnPush), `@angular/router`, Transloco, Jest (jsdom), Playwright.

**Spec:** `docs/superpowers/specs/2026-12-18-3034-muted-terms-tabs-design.md`. Read it first; this plan does not repeat its decisions.

## Global Constraints

- Worktree: `/Users/lars/Documents/work/eigenes/simple-feed-reader/.claude/worktrees/muted-terms-redesign`, branch `feature/3034-muted-terms-tabs`. Never `cd` into or edit the main checkout.
- **Jest runs in Docker, but the stack's `frontend` container mounts the main checkout.** Run every Jest command through a one-off container that mounts this worktree (from the worktree root):
  `docker compose -f /Users/lars/Documents/work/eigenes/simple-feed-reader/docker-compose.yml --project-directory /Users/lars/Documents/work/eigenes/simple-feed-reader run --rm --no-deps -T -v "$PWD/frontend:/app" frontend node_modules/.bin/jest <path>`
  Below this is written `JEST <path>`. Foreground commands only: no background shells, no `sleep`/`until` loops.
- Per task: run only that task's specs (`JEST <path>`). No `npm run check`, no full suite. Those run once before the PR.
- Every new UI string goes in all four dictionaries: `frontend/public/i18n/{en,de,fr,es}.json`. French uses *vous*, Spanish uses *tú*. Glossary: `docs/superpowers/plans/2026-11-13-2205-french-spanish-translations.md`.
- Styles live in sibling `.scss` files and use tokens only: no hex, no ad-hoc `px`, breakpoints via `@use '…/theme/breakpoints' as bp` and `@media (width <= bp.$bp-md)`.
- No new dependency.
- Commits: `type(#3034): lower-case summary`, with no attribution lines.
- Default to no comment (CLAUDE.md). Delete the comments a change makes stale.

## Review Focus

1. **Mixed case and accents in names.** "apple", "Banana" and "Équipe" sort as a person expects in the UI language, not by code point. Pinned in Task 3 (`sortTerms` collator test).
2. **A term added while sorted by Hidden or Z–A.** It lands where the sort puts it, not appended at the end (the old "appends … oldest first" test goes). Pinned in Task 3.
3. **Removing a tab's last term.** The tab's empty line appears, its count reads 0, the sort bar disappears, and the other tabs are untouched. Pinned in Task 2.
4. **A garbage `?kind=`.** A typed URL like `?kind=foo` shows the Words tab as selected and adds words, never an empty unselected strip. Pinned in Task 2.
5. **A backfill poll that lands while you're on another tab, with a non-default sort.** The poll replaces `terms`; the tab and the sort must survive it. Pinned in Task 3.

---

### Task 1: Tabs look on `app-segmented-choice`

**Files:**
- Modify: `frontend/src/app/shared/segmented-choice/segmented-choice.component.ts`, `.html`, `.scss`
- Test: `frontend/src/app/shared/segmented-choice/segmented-choice.component.spec.ts`
- Modify: `docs/design-language.md` §`<app-segmented-choice>` (input table + one paragraph)

**Interfaces:**
- Produces: `readonly variant = input<'segments' | 'tabs'>('segments')` on `SegmentedChoiceComponent`. The `.seg` element gets class `tabs` when `variant() === 'tabs'`.

- [ ] **Step 1: Write the failing test.** Add `variant` to the spec's `HostComponent` (signal, default `'segments'`, bound as `[variant]`):

```ts
it('draws the tabs look only when asked', () => {
  const fixture = create();
  const group = fixture.nativeElement.querySelector('.seg');
  expect(group.classList.contains('tabs')).toBe(false);

  fixture.componentInstance.variant.set('tabs');
  fixture.detectChanges();
  expect(group.classList.contains('tabs')).toBe(true);
});
```

- [ ] **Step 2: Run it and see it fail.** `JEST src/app/shared/segmented-choice`. Expect FAIL on the new test. The failure also proves the one-off container runs the worktree's code.
- [ ] **Step 3: Implement.** Add the input and `[class.tabs]="variant() === 'tabs'"` on `.seg`. In the `.scss`, a `.seg.tabs` block matching the spec's "Tabs" bullets:
  - No rim: turn the glass-rim ring off for `.tabs`, whether that means not painting `::after` or scoping the `@include` to `:not(.tabs)`, whichever the mixin allows cleanly. No radius, no option fill, no `+ .option` divider. The host spans the full width (`display: flex` on `:host` when tabs; `inline-size: 100%` on `.seg`).
  - A `1px solid var(--border)` bottom hairline on `.seg`. Each option gets `2px solid transparent` bottom with `margin-bottom: -1px`. `.on` gets `border-bottom-color: var(--accent)`, `color: var(--accent)`, weight 600, and no `--accent-soft` fill. `.on .count` is `var(--accent)`.
  - Options size to their labels (`flex: 0 0 auto`), with padding on the `--space-*` scale. `@media (width <= bp.$bp-md)` sets them to `flex: 1 1 0` with tighter inline padding so four fit on a 360px phone. The coarse-pointer `::after` hit area stays.
- [ ] **Step 4: Run it and see it pass.** `JEST src/app/shared/segmented-choice`. Expect all green (12 tests).
- [ ] **Step 5: Document.** Add a `variant` row to the input table (`'segments' | 'tabs'`, default `'segments'`: "`tabs` draws underline tabs that span the host, for a page whose sections the options switch (muted terms, #3034)"). Add a paragraph saying the tabs look takes no rim or fill, marks the selected option with an accent underline and accent text, and that its options share the width below `bp-md`.
- [ ] **Step 6: Commit.** `feat(#3034): underline tabs look for the segmented choice`

### Task 2: Kind tabs on the muted terms page

**Files:**
- Modify: `frontend/src/app/settings/muted-terms/muted-term.ts`
- Modify: `frontend/src/app/settings/muted-terms/muted-terms-section.component.ts`, `.html`, `.scss`
- Test: `frontend/src/app/settings/muted-terms/muted-terms-section.component.spec.ts`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`

**Interfaces:**
- Consumes: Task 1's `variant` input.
- Produces in `muted-term.ts`:
  - `export const MUTED_TERM_KINDS: readonly MutedTermKind[]` (`['words', 'account', 'title', 'category']`, moved from the component's `KIND_CHOICES`)
  - `export function kindFromParam(value: string | null): MutedTermKind`: a known kind passes through, anything else is `'words'`
  - `export function kindQueryParams(kind: MutedTermKind): Params`: `{ kind: null }` for words, `{ kind }` otherwise
- Produces on the component: `protected readonly kind: Signal<MutedTermKind>` (from the route's `queryParamMap` via `toSignal`) and `protected readonly visibleTerms: Signal<MutedTermDto[]>` (this kind's terms, still in server order; Task 3 sorts them).

- [ ] **Step 1: Switch the spec to routed mounting.** `mount(terms, url = '/')` registers `provideRouter([{ path: '', component: MutedTermsSectionComponent }])` and boots through `RouterTestingHarness`, navigating to `url`. Add a helper `openTab(kind)` that navigates to `'/'` (words) or `'/?kind=<kind>'` and detects changes. Rewrite every existing test that clicks `app-segmented-choice button` to use `openTab`. Remove the assertions on `.kind-badge`.
- [ ] **Step 2: Write the failing tests:**

```ts
it('shows one tab per kind with how many terms it holds', () => {
  mount([aTerm(), aTerm({ id: 2, term: 'ai' }), aTerm({ id: 3, kind: 'account', term: 'a@b.c' })]);
  const tabs = [...root().querySelectorAll('app-segmented-choice a')].map((tab) => tab.textContent?.replace(/\s+/g, ' ').trim());
  expect(tabs).toEqual(['Words 2', 'Account 1', 'Title 0', 'Category 0']);
});

it('lists only the active tab's terms, with no kind badge', async () => {
  mount([aTerm(), aTerm({ id: 3, kind: 'account', term: 'a@b.c' })]);
  expect(rows().map((row) => row.textContent)).toEqual([expect.stringContaining('crypto')]);
  await openTab('account');
  expect(rows()).toHaveLength(1);
  expect(rows()[0].textContent).toContain('a@b.c');
  expect(root().querySelector('.kind-badge')).toBeNull();
});

it('reads Words for a kind it does not know', async () => {
  mount([aTerm()], '/?kind=foo');
  expect(root().querySelector('app-segmented-choice a[aria-current="true"]')?.textContent).toContain('Words');
  expect(input().placeholder).toBe('e.g. crypto');
});

it('mutes a term of the active tab's kind and counts it there', async () => {
  mount([], '/?kind=account');
  type('promo@mastodon.social'); submit();
  const request = http.expectOne(URL);
  expect(request.request.body).toEqual({ kind: 'account', term: 'promo@mastodon.social' });
  request.flush({ term: aTerm({ id: 9, kind: 'account', term: 'promo@mastodon.social' }) }, { status: 201, statusText: 'Created' });
  fixture.detectChanges();
  expect(rows()).toHaveLength(1);
  expect(root().querySelector('app-segmented-choice a[aria-current="true"]')?.textContent).toContain('1');
});

it.each([
  ['words', 'No muted words yet.'], ['account', 'No muted accounts yet.'],
  ['title', 'No muted titles yet.'], ['category', 'No muted categories yet.'],
])('says so when the %s tab is empty', async (kind, line) => {
  mount([aTerm({ kind: kind === 'words' ? 'account' : 'words' })], kind === 'words' ? '/' : `/?kind=${kind}`);
  expect(root().querySelector('[data-testid="muted-terms-empty"]')?.textContent?.trim()).toBe(line);
});

it('shows the empty line once a tab's last term is removed, leaving the other tabs alone', () => {
  // mount one words term and one account term, remove the words one (flush 204):
  // the empty line shows, the Words tab reads 0, the Account tab still reads 1
});

it('carries the active tab into the link to every muted post', async () => {
  mount([aTerm()], '/?kind=title');
  expect(root().querySelector('[data-testid="muted-terms-show-all"]')?.getAttribute('href'))
    .toBe('/settings/muted-terms/hidden?kind=title');
});
```

  Keep the existing "links under the list…" test, which pins `/settings/muted-terms/hidden` with no parameter on the Words tab. The show-all link appears when the user has any term at all, not only when the active tab has one (unchanged behaviour).
- [ ] **Step 3: Run them and see them fail.** `JEST src/app/settings/muted-terms/muted-terms-section`.
- [ ] **Step 4: Implement.**
  - In the template, `app-segmented-choice` moves above the form, outside it. Give it `variant="tabs"`, `[options]="kindChoices"`, `[selected]="kind()"`, `[counts]="kindCounts()"`, `[links]="kindLinks"` (a `Record<MutedTermKind, Params>` built once from `kindQueryParams`), with `ariaLabelKey` and `labelPrefix` as today.
  - The form loses the picker. `pickKind()` goes. `addError` is cleared by an `effect` on `kind()`: the old "clears a stale inline error when the kind changes" test now switches with `openTab`.
  - `kindCounts` is a `computed` `Record<MutedTermKind, number>`.
  - The rows iterate `visibleTerms()`. The empty line shows when `loaded()`, `visibleTerms()` is empty and there's no `loadError()`. Its text is `'settings.mutedTerms.emptyKind.' + kind()`. Delete the `.kind-badge` markup and its CSS.
  - The show-all link gets `[queryParams]="kindLinks[kind()]"`.
- [ ] **Step 5: i18n.** Add `settings.mutedTerms.emptyKind.{words,account,title,category}` to all four files. English: "No muted words yet." / "No muted accounts yet." / "No muted titles yet." / "No muted categories yet."; de/fr/es in the tone of the existing `empty` line. Remove `settings.mutedTerms.empty` once nothing reads it (grep first).
- [ ] **Step 6: Run and see them pass.** `JEST src/app/settings/muted-terms`. Expect all green.
- [ ] **Step 7: Commit.** `feat(#3034): muted terms by kind tab, the form inside the tab`

### Task 3: Sort by name or hidden count

**Files:**
- Create: `frontend/src/app/settings/muted-terms/muted-terms-order.ts`
- Test: `frontend/src/app/settings/muted-terms/muted-terms-order.spec.ts`
- Modify: `muted-terms-section.component.ts`, `.html`, `.scss`, `.spec.ts`; `frontend/public/i18n/{en,de,fr,es}.json`

**Interfaces:**
- Consumes: Task 2's `visibleTerms` (it becomes sorted here).
- Produces in `muted-terms-order.ts`:
  - `export type MutedTermsSortKey = 'name' | 'hidden'`
  - `export interface MutedTermsOrder { readonly by: MutedTermsSortKey; readonly descending: boolean }`
  - `export const DEFAULT_ORDER: MutedTermsOrder = { by: 'name', descending: false }`
  - `export function nextOrder(current: MutedTermsOrder, by: MutedTermsSortKey): MutedTermsOrder`: picking the active key flips `descending`. Picking the other key gives its default: name ascending, hidden descending.
  - `export function sortTerms(terms: readonly MutedTermDto[], order: MutedTermsOrder, collator: Intl.Collator): MutedTermDto[]`: name order through the collator. Hidden order uses `mutedCount`, where a backfilling term counts 0, and a tie falls back to ascending name order whatever the direction.

- [ ] **Step 1: Write the failing pure tests** in `muted-terms-order.spec.ts`:

```ts
const collator = new Intl.Collator('en', { sensitivity: 'base', numeric: true });
const term = (name: string, mutedCount = 0, backfilling = false): MutedTermDto =>
  ({ id: mutedCount * 100 + name.length, kind: 'words', term: name, mutedCount, backfilling });
const names = (terms: MutedTermDto[]) => terms.map(({ term }) => term);

it('orders names as a reader would, ignoring case and accents', () => {
  expect(names(sortTerms([term('Équipe'), term('banana'), term('Apple')], DEFAULT_ORDER, collator)))
    .toEqual(['Apple', 'banana', 'Équipe']);
});
it('reverses names when descending', () => { /* Z–A */ });
it('puts the most hidden first, a matching term as 0, ties by name', () => {
  expect(names(sortTerms([term('b', 3), term('a', 3), term('z', 9), term('m', 5, true)], { by: 'hidden', descending: true }, collator)))
    .toEqual(['z', 'a', 'b', 'm']);
});
it('keeps ties in name order when fewest first', () => { /* ascending hidden, ties still A–Z */ });
it('flips the active key and starts the other at its default', () => {
  expect(nextOrder(DEFAULT_ORDER, 'name')).toEqual({ by: 'name', descending: true });
  expect(nextOrder(DEFAULT_ORDER, 'hidden')).toEqual({ by: 'hidden', descending: true });
  expect(nextOrder({ by: 'hidden', descending: true }, 'hidden')).toEqual({ by: 'hidden', descending: false });
  expect(nextOrder({ by: 'hidden', descending: false }, 'name')).toEqual(DEFAULT_ORDER);
});
```

- [ ] **Step 2: Run them and see them fail.** `JEST src/app/settings/muted-terms/muted-terms-order`.
- [ ] **Step 3: Implement `muted-terms-order.ts`** to the signatures above. Run again; expect PASS.
- [ ] **Step 4: Write the failing component tests** in the section spec:
  - `'opens sorted by name, A to Z'`: words `['crypto', 'Ai', 'bitcoin']` render as `['Ai', 'bitcoin', 'crypto']`. The Name chip has `aria-pressed="true"` and reads "Name A–Z".
  - `'sorts by hidden posts, most first, and flips on a second tap'`: tap Hidden, get descending counts, with the chip reading "Hidden ↓" and `aria-label` "Sort by hidden posts, most first". Tap it again for ascending, with "Hidden ↑".
  - `'places a new term where the sort puts it'`: sorted Hidden ↓ with counts 9 and 3, add a term flushed with `mutedCount: 5`, and it renders between them. This replaces the old "appends a new term…" test.
  - `'keeps the tab and the sort through a backfill poll'`: start on `?kind=account` with one backfilling account term and one settled one, sort by Hidden, advance `BACKFILL_POLL_MS`, flush a fresh list. Still the Account tab, still Hidden-sorted rows, chip still pressed.
  - `'keeps the sort across tabs'`: sort Name Z–A on Words, `openTab('account')`, and the account rows are Z–A.
  - `'shows no sort bar for fewer than two terms'`: with one term, `[data-testid="muted-terms-sort"]` is null.
  - `'names the terms in the active language'`: switch `TranslocoService` to `de`, and the collator follows. A sort over `['Zebra', 'Äpfel']` gives `['Äpfel', 'Zebra']`.
- [ ] **Step 5: Run them and see them fail.**
- [ ] **Step 6: Implement on the component.**
  - `protected readonly order = signal<MutedTermsOrder>(DEFAULT_ORDER)`.
  - `private readonly collator = computed(() => new Intl.Collator(this.language.lang(), { sensitivity: 'base', numeric: true }))`, with `LanguageService` from `core` as `muted-posts` injects it.
  - `visibleTerms` becomes `sortTerms(thisKindsTerms, order(), collator())`.
  - `protected pickSort(by: MutedTermsSortKey): void` calls `order.update(current => nextOrder(current, by))`.
  - Template: `data-testid="muted-terms-sort"` bar between the form and the rows, shown when `visibleTerms().length >= 2`. A muted "Sort" label, then two `<button type="button">` chips (`data-testid="muted-terms-sort-name"` / `-hidden`) with `[attr.aria-pressed]` and `[attr.aria-label]`.
  - Visible chip text: the active Name chip reads "Name A–Z"/"Name Z–A", the active Hidden chip "Hidden ↓"/"Hidden ↑", and an inactive chip is the bare word.
  - SCSS: the bar is right-aligned with a top hairline `var(--border)` and padding on the `--space-*` scale. The pressed chip takes the `--accent-soft` fill with `--accent` text, semibold, `--radius-sm`. An idle chip has `--text-secondary` text and no fill. Font `--fs-sm`.
- [ ] **Step 7: i18n** in all four files under `settings.mutedTerms.sort`: `label` "Sort", `name` "Name", `hidden` "Hidden", `nameAscending` "A–Z", `nameDescending` "Z–A", and the four aria strings `byNameAscending` "Sort by name, A to Z", `byNameDescending` "Sort by name, Z to A", `byHiddenDescending` "Sort by hidden posts, most first", `byHiddenAscending` "Sort by hidden posts, fewest first". "Hidden" matches the noun in the existing `hiddenCount` line in each language.
- [ ] **Step 8: Run and see them pass.** `JEST src/app/settings/muted-terms`.
- [ ] **Step 9: Commit.** `feat(#3034): sort muted terms by name or hidden count`

### Task 4: Back to the tab you came from

**Files:**
- Modify: `frontend/src/app/settings/muted-terms/muted-posts.component.ts`, `.html`
- Test: `frontend/src/app/settings/muted-terms/muted-posts.component.spec.ts`
- Modify: `frontend/e2e/muted-terms.spec.ts`

**Interfaces:**
- Consumes: `kindFromParam`, `kindQueryParams` from Task 2.
- Produces: `protected readonly backParams: Signal<Params>`: the term label's kind when the page narrows to a term and the label has landed, otherwise the page's own `?kind=` query param, mapped through `kindQueryParams`.

- [ ] **Step 1: Write the failing tests** (keep `'steps back to the Muted terms section'` as the Words/no-param case):
  - `"steps back to the term's own tab"`: a term page whose response names `mutedTerm: { kind: 'account', … }`. The back link's href is `/settings/muted-terms?kind=account`.
  - `'steps back to the tab that opened every muted post'`: the all-posts page at `?kind=category`, back href `/settings/muted-terms?kind=category`.
  - `'steps back to Words for a words term'`: href `/settings/muted-terms`.
- [ ] **Step 2: Run them and see them fail.** `JEST src/app/settings/muted-terms/muted-posts`.
- [ ] **Step 3: Implement** `backParams` and bind `[queryParams]="backParams()"` on the back link. `returnToSection()` (the gone-term redirect) stays on plain `/settings/muted-terms`.
- [ ] **Step 4: Run and see them pass.**
- [ ] **Step 5: e2e.** Add a test to `frontend/e2e/muted-terms.spec.ts` that owns its data: stub the terms route with one words term and one account term. Open `/settings/muted-terms`, click the Account tab: the URL has `?kind=account` and only the account row shows. Click its hidden count, then the page's Back link, and you land on `?kind=account` with the Account tab current. Existing tests stay green as written: their term is a words term, so its URL has no param. Don't run Playwright in this task: it needs the stack serving this branch, which happens at the real-render step.
- [ ] **Step 6: Commit.** `feat(#3034): muted posts step back to the tab they came from`

---

## After the tasks (controller, not a task)

Whole-branch review, then `/simplify`, then the pre-PR gate run: `npm run check` and `npm run build` for the frontend only (backend untouched), both against the worktree. Then a real-render sign-off: serve the worktree (memory "Live-checking a worktree's frontend": `ng serve --port 4201` with a proxy to `https://localhost:8443`). Screenshot desktop and phone in light and dark, with measured tab underline, chip and spacing values, and the Playwright spec run against it. Lars approves the render before the PR.
