# Search a selection from the selection overlay — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Selecting 1–10 words in an article offers a search for them in the existing selection overlay: one word as a whole-word search, 2–10 words as a phrase.

**Architecture:** A pure helper turns the selected text into a search term or null. `ArticleSelection` carries that term next to the quote and keeps the overlay alive when either exists. A small root service owns the `q` navigation the reader shell already does. A search started from the overlay leaves `fromEntry`/`fromLink` in the URL, so closing it reopens the article. `SelectionActionsComponent` gains a leading search button (option A).

**Tech Stack:** Angular 20 standalone components and signals, Jest (in the Docker `frontend` container), Transloco.

**Spec:** `docs/superpowers/specs/2026-12-19-3064-search-selection-design.md`

## Global Constraints

- Frontend only. No backend, API or dependency change.
- `SEARCH_MAX_WORDS = 10`. One word → term `word ` (one trailing space = whole word). 2–10 words → `"w1 w2 …"` (phrase).
- A term must pass `isSearchableTerm` (`MIN_SEARCH_LENGTH` = 3 trimmed characters), or there is no search.
- Quoting is unchanged: `QUOTE_MIN_WORDS = 3`.
- Layout A: search icon button first, a divider, then quote buttons and share. With 1–2 words: the search button plus the visible label `Search for <term>`. Over 10 words, or without a search term: exactly today's bar, word count included.
- The label and the button's `aria-label`/`title` use the new key `reader.share.searchFor`: en `Search for {{term}}`, de `Nach {{term}} suchen`, fr `Rechercher {{term}}`, es `Buscar {{term}}`. `{{term}}` is the term trimmed: `only` or `"only need"`.
- No hex, no ad-hoc `px` in `.scss`: use tokens (`--space-*`, `--tap-target`, `--text-primary`).
- Commit format: `type(#3064): lower-case summary`. No Claude attribution.
- Run Jest only inside the container: `docker compose exec -T frontend npx jest <path>` (from the repo root).

## Review Focus

1. **Punctuation at the selection's edges.** The selection widens to whole words, but `try.` and `(Hint:` keep their punctuation. Expected: the term is `try ` and `Hint `, with no stray `.`, `(` or `:`. Pinned in Task 1.
2. **Quote marks inside the selection** (`“seven” combinations`). Expected: no `"` or `“”„` inside the term, which would break the phrase quoting. Pinned in Task 1.
3. **A selection that crosses paragraphs.** The text carries `\n`. Expected: a phrase with single spaces. Pinned in Task 1.
4. **On a phone, the tap that collapses the selection.** The press collapses the selection before the click. Expected: the search still runs with the remembered term, and a 1–2 word bar stays for that click. Pinned in Task 4.
5. **Closing the search after opening a result.** Expected: back to the original article, not the result and not the bare list. Pinned in Task 3.
6. **A short single word** (`EU`, `36`). Expected: no overlay at all. Pinned in Tasks 1 and 2.

---

### Task 1: The search term for a selection

**Files:**
- Create: `frontend/src/app/reader/article/selection-share/selection-search.ts`
- Test: `frontend/src/app/reader/article/selection-share/selection-search.spec.ts`

**Interfaces:**
- Consumes: `wordsOf(text)` from `./selection-text`; `isSearchableTerm(term)` from `../../query/search-term`.
- Produces: `export const SEARCH_MAX_WORDS = 10;` and `export function searchTermFor(text: string): string | null`.

- [ ] **Step 1: Write the failing tests** in `describe('searchTermFor')`:
  - `searchTermFor('only')` → `'only '`
  - `searchTermFor('only need')` → `'"only need"'`
  - `searchTermFor('one two three four five six seven eight nine ten')` → the quoted ten words
  - eleven words → `null`
  - `searchTermFor('EU')` → `null`; `searchTermFor('36')` → `null`
  - `searchTermFor('try.')` → `'try '`; `searchTermFor('(Hint:')` → `'Hint '`
  - `searchTermFor('to try,')` → `'"to try"'` (edge punctuation of the whole selection goes; inner punctuation stays, as in `'"Here’s one"'` for `Here’s one`)
  - `searchTermFor('“seven” combinations')` → `'"seven combinations"'`
  - `searchTermFor('seven\ncombinations')` → `'"seven combinations"'`
  - `searchTermFor('')` and `searchTermFor('…')` → `null`

- [ ] **Step 2: Run to see them fail**
  Run: `docker compose exec -T frontend npx jest src/app/reader/article/selection-share/selection-search.spec.ts`
  Expected: FAIL, because the module is not found.

- [ ] **Step 3: Implement `searchTermFor`.** Remove the double-quote characters `"“”„`. Trim anything that is not `\p{L}\p{N}` from the start and end of the whole text (Unicode regex). Split with `wordsOf`. Return null for 0 or more than `SEARCH_MAX_WORDS` words. Build `word ` for one word and `"…"` (words joined by single spaces) for more. Return null unless `isSearchableTerm`.

- [ ] **Step 4: Run to see them pass** (same command). Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add frontend/src/app/reader/article/selection-share/selection-search*.ts
  git commit -m "feat(#3064): a selection of up to ten words reads as a search term"
  ```

### Task 2: `ArticleSelection` carries the search term

**Files:**
- Modify: `frontend/src/app/reader/article/selection-share/article-selection.service.ts`
- Test: `frontend/src/app/reader/article/selection-share/article-selection.service.spec.ts`

**Interfaces:**
- Consumes: `searchTermFor` (Task 1).
- Produces on `ArticleSelection`: `readonly searchTerm: Signal<string | null>` (live and covered-gated, like `quote`) and `readonly rememberedSearchTerm: Signal<string | null>` (outlives a collapse, like `remembered`). `range` is non-null whenever `quote` or `searchTerm` is.

- [ ] **Step 1: Adjust and add tests.**
  - Rename `ignores fewer than three words` to `offers no quote but a search for fewer than three words`: selecting `two words` gives `quote()` null, `searchTerm()` `'"two words"'` and a non-null `range()`.
  - `offers three selected words…` also expects `searchTerm()` to be the quoted three words.
  - `offers nothing for a single short word`: selecting `EU` gives `quote()`, `searchTerm()` and `range()` all null.
  - `offers a quote but no search for eleven words`: `searchTerm()` is null and `quote()` is set.
  - `remembers the search term after the selection collapses`, mirroring the remembered-quote test.
  - `forgets the quote when another key opens` also expects `rememberedSearchTerm()` null.
  - `offers no quote from a covered article` also expects `searchTerm()` null.

- [ ] **Step 2: Run to see them fail.**
  Run: `docker compose exec -T frontend npx jest src/app/reader/article/selection-share/article-selection.service.spec.ts`
  Expected: the new and changed assertions FAIL.

- [ ] **Step 3: Implement.** `LiveSelection` becomes `{ quote: SelectedQuote | null; searchTerm: string | null; range: Range }`, live when either is non-null. `read()` sets a kept search term next to `keptQuote`, under the same condition. `sameSelection` also compares `searchTerm`. `forget()` clears both. `quoteIn` keeps its 3-word floor. Compute the selected text once and pass it to both the quote and `searchTermFor`.

- [ ] **Step 4: Run to see them pass** (same command). Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add frontend/src/app/reader/article/selection-share/article-selection.service*.ts
  git commit -m "feat(#3064): the article selection carries a search term next to the quote"
  ```

### Task 3: The search navigation, with a way back to the article

**Files:**
- Create: `frontend/src/app/reader/query/search-navigation.service.ts`
- Test: `frontend/src/app/reader/query/search-navigation.service.spec.ts`
- Modify: `frontend/src/app/reader/query/selection-params.ts` (add `'fromEntry'` and `'fromLink'` to `SELECTION_PARAM_NAMES`)
- Modify: `frontend/src/app/reader/query/selection-params.spec.ts` (if it pins the list of names)
- Modify: `frontend/src/app/reader/shell/reader-shell.component.ts:382-387` (`onSearch` delegates)

**Interfaces:**
- Produces: `@Injectable({ providedIn: 'root' }) export class SearchNavigation` with:
  - `search(term: string): void` is the box's search, as `onSearch` does today, plus the way back. A non-empty term
    navigates `['/']` with `{ q: term, ...entryChangeParams(null) }`, merged, so `fromEntry`/`fromLink` stay. An empty
    term that has a `fromEntry` or `fromLink` in the current URL navigates with `{ q: null, entry: fromEntry, link:
    fromLink, fromEntry: null, fromLink: null }`, merged. Without them it behaves as today: `{ q: null, entry: null,
    link: null }`.
  - `searchFromArticle(term: string): void` reads the current `entry` and `link` params (the root
    `ActivatedRoute` snapshot's `queryParamMap`), then navigates `['/']` with `{ q: term, entry: null, link: null,
    fromEntry: <entry>, fromLink: <link> }`, merged.
- The article's scroll spot comes back through the existing `ArticleScrollRestore` / `ListScrollMemory.readArticle`
  when the article reopens. This task proves that with a test and adds code only if the test fails.

- [ ] **Step 1: Write the failing tests** with a spied `Router.navigate` and a stubbed root query param map:
  - `searchFromArticle('only ')` on `?subscription=5&entry=12-title` navigates with `q: 'only '`, `entry: null`,
    `link: null`, `fromEntry: '12-title'`, `fromLink: null`, and `queryParamsHandling: 'merge'`.
  - `searchFromArticle('"a b"')` on `?link=https%3A%2F%2Fex.test%2Fa` carries `fromLink: 'https://ex.test/a'`.
  - `search('other ')` on `?q=only%20&fromEntry=12-title` sets `q: 'other '` and leaves `fromEntry` alone (it is not
    in the params passed).
  - `search('')` on `?q=only%20&fromEntry=12-title` navigates with `q: null`, `entry: '12-title'`, `link: null`,
    `fromEntry: null`, `fromLink: null`.
  - `search('')` on `?q=only%20&fromEntry=12-title&entry=99-result` (a result is open) still goes back to `entry: '12-title'`.
  - `search('')` without `fromEntry`/`fromLink` navigates `{ q: null, entry: null, link: null }`, as today.
  - In `selection-params.spec.ts`: `selectionQueryParams({ view: 'all' })` nulls `fromEntry` and `fromLink`.
  - In `article-scroll-restore.service.spec.ts`, if not covered yet: a page reopened under a key with a saved top
    arms a restore to that top.
- [ ] **Step 2: Run to see them fail.**
  Run: `docker compose exec -T frontend npx jest src/app/reader/query/ src/app/reader/article/reading/`
  Expected: the new tests FAIL.
- [ ] **Step 3: Implement** the service, the two param names and the shell's delegation. Then
  check whether the scroll-restore test passes against unchanged code. If it does not, make
  `ArticleScrollRestore` arm on every open of a page with a saved top, not only on a resume-reload.
- [ ] **Step 4: Run to see them pass.**
  Run: `docker compose exec -T frontend npx jest src/app/reader/query/ src/app/reader/article/reading/ src/app/reader/shell/reader-shell.component.spec.ts`
  Expected: PASS. The shell's existing `onSearch` tests (around lines 3130–3145) are unchanged.
- [ ] **Step 5: Commit**
  ```bash
  git add frontend/src/app/reader/query frontend/src/app/reader/shell/reader-shell.component.ts frontend/src/app/reader/article/reading
  git commit -m "feat(#3064): a search started from an article leads back to it when it closes"
  ```

### Task 4: The search button in the bar and the bubble (option A)

**Files:**
- Modify: `frontend/src/app/reader/article/selection-share/selection-actions.component.{ts,html,scss}`
- Modify: `frontend/src/app/reader/article/selection-share/selection-share.component.{ts,html}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (add `reader.share.searchFor` next to `selectedWords`)
- Test: `frontend/src/app/reader/article/selection-share/selection-share.component.spec.ts`

**Interfaces:**
- Consumes: `ArticleSelection.searchTerm` / `rememberedSearchTerm` (Task 2); `SearchNavigation.searchFromArticle` (Task 3).
- `SelectionActionsComponent` gets new inputs `searchTerm = input<string | null>(null)` and `quotable = input(true)`. With a term it renders first a search `appIconButton` (`<app-icon name="search">`, `md` on a coarse pointer and `sm` otherwise, the same as the share glyph). Its `aria-label`/`title` is `reader.share.searchFor` with `{ term: searchTerm().trim() }`. When `quotable`, a `.divider` follows, then the networks and share as today. When not `quotable`, a `.search-label` span with the same text follows, with no networks and no share. A click calls `SearchNavigation.searchFromArticle(term)` and, on a coarse pointer, `selection.releasePageSelection()`.
- `SelectionShareComponent`: `barQuote` becomes `barSelection: Signal<{ quote: SelectedQuote | null; searchTerm: string | null } | null>`. It takes the live pair, or the remembered pair while `pressing`, or null when both are null. The bubble's origin requires a quote or a search term. The template passes `[searchTerm]` and `[quotable]="quote !== null"`. The `.count` span is projected only when there is no search term.
- SCSS: `.divider` is an empty span with `border-inline-start: 1px solid color-mix(in srgb, var(--text-primary) 20%, transparent)`, `align-self: stretch` and block margin `var(--space-2)`. In `:host(.touch)` with a divider present, `.actions` spreads with `justify-content: space-between`. `.search-label` uses `font-size: var(--fs-sm)`, `color: var(--text-primary)` and `margin-inline-end: auto`.

- [ ] **Step 1: Write the failing tests** in `selection-share.component.spec.ts`. Extend the `selection` double with `searchTerm` and `rememberedSearchTerm` signals and a `SearchNavigation` double (`{ searchFromArticle: jest.fn() }`). Then:
  - coarse, 4 words: there is a search button labelled `Search for "a b c d"` first in the toolbar, then a divider, the network buttons and share; there is no `.count`.
  - coarse, 1 word (`quote` null, `searchTerm` `'only '`): there is a search button and the text `Search for only`; there are no network buttons and no share button.
  - coarse, 11 words (`searchTerm` null): `.count` shows `11 words selected`; there is no search button. This is the old test `docks with the word count…`, now with 11 words.
  - coarse, a search click calls `searchFromArticle('only ')` and `releasePageSelection()` once.
  - coarse, `stays while a press…` for a 1-word selection: after the press collapses the live signals, the bar stays and the search click uses `rememberedSearchTerm`.
  - fine pointer, 1 word: the bubble opens with the search button and label. A click calls `searchFromArticle` and does not call `releasePageSelection`.
  - fine pointer, `shows nothing without a quote` becomes `shows nothing without a quote or a search term`.
- [ ] **Step 2: Run to see them fail.**
  Run: `docker compose exec -T frontend npx jest src/app/reader/article/selection-share/`
  Expected: the new tests FAIL.
- [ ] **Step 3: Implement** the inputs, the template, the SCSS and the four i18n entries as listed under Interfaces.
- [ ] **Step 4: Run to see them pass** (same command). Expected: PASS, all suites in the folder.
- [ ] **Step 5: Look at it on the real page.** Also: select words halfway down an article, search, close the search, and check that the same article is back at the same spot, on the phone and on desktop. At 390 × 844 and 360 × 740 with touch emulation, and on desktop, select 1, 4 and 11 words in an article on `localhost:4200`. Screenshot each. Check that nothing overflows the bar with all three networks connected, and that the layout matches sheet A. Send the screenshots to Lars.
- [ ] **Step 6: Commit**
  ```bash
  git add frontend/src/app/reader/article/selection-share frontend/public/i18n
  git commit -m "feat(#3064): the selection overlay offers a search for one to ten words"
  ```

### Before the PR (once, after the final review and /simplify)

Frontend only, so: `docker compose exec -T frontend npm run check` (alone) and `npm run build`.
