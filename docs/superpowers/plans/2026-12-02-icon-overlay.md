# Grouped Icon Overlay Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The tag/label/category icon picker shrinks to two rows (17 icons), and a "More icons" link under it opens an overlay with all 462 icons in 16 named, searchable groups.

**Architecture:** The groups are data (`ICON_GROUPS`) next to `TAG_ICONS` in `shared/icon-choices.ts`. A new shared `IconOverlayComponent` on `<app-overlay-panel>` is opened with CDK `Dialog` by `IconPickerComponent` and closes with the chosen name. The picker shows an overlay pick that is not in `TAG_ICONS` as an extra tile.

**Tech Stack:** Angular 20 standalone components and signals, `@angular/cdk/dialog`, Transloco (en, de, fr, es), Jest in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-02-icon-overlay-design.md` (#2708)

## Global Constraints

- `TAG_ICONS` is exactly, in order: `label`, `tag`, `bookmark`, `folder`, `flag`, `star`, `favorite`, `rss_feed`, `newspaper`, `podcasts`, `movie`, `code`, `science`, `work`, `sports_soccer`, `restaurant`, `flight`. The picker grid always shows 18 tiles ("no icon" plus 17).
- The overlay holds exactly the 462 icons of the spec's "The 16 groups" section, in that group order and icon order.
- Every icon name matches `/^[a-z0-9_]+$/`; no name appears in two groups.
- No hex colours, ad-hoc `px` spacing or media-query literals in `.scss` (Stylelint); styles in a sibling `.scss`, never inline.
- Every new translation key exists in `public/i18n/{en,de,fr,es}.json` (`i18n-dictionaries.spec.ts` fails otherwise).
- Commits: `feat(#2708): lower-case summary`. No attribution lines.
- Per task: only the Jest specs named in the task, run in the container. No `npm run check`, no full suite (that runs once before the PR).
- Foreground commands only; no background shells, no `sleep`/`until` loops.

## Review Focus

1. A search typed with capitals or surrounding spaces (`" Sport "`) still matches `sport…` names — Task 2 test `matches case-insensitively and ignores outer spaces`.
2. A search that matches nothing shows one "no match" line and no empty group headings — Task 2 test `hides groups without a match and shows the empty line`.
3. Closing the overlay with Escape, the backdrop or Cancel leaves the tag's icon unchanged — Task 3 test `keeps the value when the overlay closes without a pick`.
4. An icon that is already in `TAG_ICONS` never gets a second, extra tile — Task 3 test `adds no extra tile for a curated icon`.
5. Picking "no icon" after an overlay pick brings the 17th curated icon back — Task 3 test `restores the last curated icon once the value is cleared`.
6. A tag saved earlier with one of the 94 dropped icons (`pets`) still shows its icon selected in the form — Task 3 test `shows an overlay pick in the first slot`, run with `pets`.

---

### Task 1: Icon groups data, group names, and the 17-icon picker list

**Files:**
- Modify: `frontend/src/app/shared/icon-choices.ts` (append after `TAG_ICONS`)
- Modify: `frontend/src/app/shared/icon-choices.spec.ts`
- Modify: `frontend/public/i18n/en.json`, `de.json`, `fr.json`, `es.json` (inside `"iconPicker"`)

**Interfaces:**
- Produces: `export interface IconGroup { readonly key: IconGroupKey; readonly icons: readonly string[] }`, `export type IconGroupKey = 'general' | 'reading' | 'media' | 'tech' | 'energy' | 'work' | 'society' | 'health' | 'food' | 'sport' | 'travel' | 'nature' | 'home' | 'messages' | 'moods' | 'time'`, `export const ICON_GROUPS: readonly IconGroup[]`. Heading key: `iconPicker.groups.<key>`.

- [ ] **Step 1: Write the failing tests** in `icon-choices.spec.ts`

```ts
describe('icon groups', () => {
  const names = ICON_GROUPS.flatMap((group) => group.icons);

  it('holds the 462 agreed icons in 16 groups', () => {
    expect(ICON_GROUPS).toHaveLength(16);
    expect(names).toHaveLength(462);
  });

  it('starts with the general group and ends with time and alerts', () => {
    expect(ICON_GROUPS[0].icons.slice(0, 3)).toEqual(['label', 'tag', 'bookmark']);
    expect(ICON_GROUPS.at(-1)?.icons.at(-1)).toBe('skull');
  });

  it('every icon is a Material Symbol name the backend accepts', () => {
    for (const name of names) expect(name).toMatch(/^[a-z0-9_]+$/);
  });

  it('lists no icon twice', () => {
    expect(new Set(names).size).toBe(names.length);
  });

  it('includes every curated picker icon', () => {
    expect(TAG_ICONS.filter((name) => !names.includes(name))).toEqual([]);
  });
});

describe('picker icons', () => {
  it('are the 17 agreed icons, in order', () => {
    expect(TAG_ICONS).toEqual([
      'label', 'tag', 'bookmark', 'folder', 'flag', 'star', 'favorite', 'rss_feed',
      'newspaper', 'podcasts', 'movie', 'code', 'science', 'work', 'sports_soccer',
      'restaurant', 'flight',
    ]);
  });
});
```

- [ ] **Step 2: Run to verify it fails**

Run (repo root): `docker compose exec -T frontend npm test -- src/app/shared/icon-choices.spec.ts`
Expected: FAIL, `ICON_GROUPS` is not exported.

- [ ] **Step 3: Cut `TAG_ICONS` to the 17** of the Global Constraints, dropping its theme comments, and rewrite its header comment to say it is the picker's two-row shortlist and the overlay (`ICON_GROUPS`) holds the rest. Then add `ICON_GROUPS` with the 16 groups from the spec's "The 16 groups" section, same order, icons copied verbatim. Keys in spec order: general, reading, media, tech, energy, work, society, health, food, sport, travel, nature, home, messages, moods, time.

- [ ] **Step 4: Add the 16 headings** under `iconPicker.groups` in all four dictionaries. English values are the spec's group names verbatim (`"general": "Labels & general"`, … `"time": "Time & alerts"`); write de/fr/es in the app's existing tone (German uses `Symbol` for icon, as `iconPicker.choose` does).

- [ ] **Step 5: Run to verify it passes**

Run: `docker compose exec -T frontend npm test -- src/app/shared/icon-choices.spec.ts src/app/core/i18n/i18n-dictionaries.spec.ts`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add frontend/src/app/shared/icon-choices.ts frontend/src/app/shared/icon-choices.spec.ts frontend/public/i18n
git commit -m "feat(#2708): the overlay's 462 icons in 16 groups"
```

### Task 2: The icon overlay

**Files:**
- Create: `frontend/src/app/shared/icon-overlay/icon-group-filter.ts` + `icon-group-filter.spec.ts`
- Create: `frontend/src/app/shared/icon-overlay/icon-overlay.component.ts`, `.html`, `.scss`, `.spec.ts`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`iconPicker`)
- Modify: `docs/design-language.md` (the `--panel-w` paragraph listing the 760px exceptions)

**Interfaces:**
- Consumes: `ICON_GROUPS`, `IconGroup` (Task 1).
- Produces: `export function filterIconGroups(groups: readonly IconGroup[], query: string): IconGroup[]`; `export interface IconOverlayData { readonly current: string }`; `IconOverlayComponent`, selector `app-icon-overlay`, opened as `dialog.open<string>(IconOverlayComponent, { data, panelClass: 'app-dialog' })`, closing with the chosen name or `undefined`.

- [ ] **Step 1: Write the failing filter tests** (`icon-group-filter.spec.ts`), over a two-group fixture `[{ key: 'sport', icons: ['sports_soccer', 'trophy'] }, { key: 'food', icons: ['coffee', 'cake'] }]`:
  - `returns every group unchanged for an empty or blank query` — `''` and `'   '` give the fixture back.
  - `matches case-insensitively and ignores outer spaces` — `' Sport '` gives `[{ key: 'sport', icons: ['sports_soccer'] }]`.
  - `needs every word of the query in the name` — `'sports cake'` gives `[]`; `'spo soc'` gives the sport group with `['sports_soccer']`.
  - `drops groups left without icons` — `'coffee'` gives only the food group with `['coffee']`.

- [ ] **Step 2: Run to verify it fails**

Run: `docker compose exec -T frontend npm test -- src/app/shared/icon-overlay`
Expected: FAIL, module not found.

- [ ] **Step 3: Implement `filterIconGroups`.** Lowercase and trim the query, split on whitespace; a name matches when it contains every part.

- [ ] **Step 4: Write the failing component tests** (`icon-overlay.component.spec.ts`), with `DIALOG_DATA` `{ current: 'trophy' }`, a `DialogRef` stub `{ close: jest.fn() }` and `provideTranslocoTesting()`:
  - `renders a heading per group and a named tile per icon` — 16 `h3` headings; 462 `.tile` buttons; a tile's `.name` text equals its `aria-label`.
  - `marks the current icon` — exactly one `.tile.on`, `aria-label` `trophy`, `aria-pressed="true"`.
  - `closes with the picked icon` — clicking the `coffee` tile calls `close('coffee')`.
  - `closes without a value on cancel` — the footer Cancel button calls `close()` with no argument.
  - `hides groups without a match and shows the empty line` — typing `zzz` into `input[type=search]` (dispatch `input`) leaves no `h3`, no `.tile`, and shows `.empty` with the `iconPicker.noMatch` text.
  - `filters the tiles as you type` — typing `trophy` leaves one `.tile`.

- [ ] **Step 5: Implement the component.**
  - Template: `<app-overlay-panel cdkTrapFocus fillOnMobile [heading]="'iconPicker.moreTitle' | transloco">`; `[subheader]` holds one `input type="search"` with placeholder `iconPicker.search` and `aria-label` the same key; body is `@for` group → `<section>` with `<h3>` (`'iconPicker.groups.' + key`) and a `.grid` of `<button type="button" class="tile">` holding `<app-icon [name]="name" size="lg" />` and `<span class="name">{{ name }}</span>`; empty state `<p class="empty">`; footer `<app-button footer (click)="close()">{{ 'dialog.cancel' | transloco }}</app-button>`.
  - State: `query = signal('')`, `groups = computed(() => filterIconGroups(ICON_GROUPS, this.query()))`.
  - Methods: `pick(name: string): void` closes with `name`; `close(): void` closes with nothing.
  - SCSS: `:host { display: contents; --panel-w: 760px; }`; grid `repeat(auto-fill, minmax(…, 1fr))` with a size token as the minimum; tile uses `glass-rim.filled(var(--surface-1), var(--border), control)` like the picker's `.opt`, and `.on` copies the picker's `.opt.on` (accent rim, `--accent-soft` fill, accent glyph); `.name` in the mono font token at the smallest text size, `overflow-wrap: anywhere`, centred, `--text-muted`; headings follow the app's small uppercase section-label style.
  - i18n under `iconPicker`: `more` ("More icons"), `moreTitle` ("All icons"), `search` ("Search icons"), `noMatch` ("No icon name matches this search."), in all four languages.
  - `docs/design-language.md`: add the icon overlay as the fifth 760px panel, with `fillOnMobile` because it holds 462 tiles.

- [ ] **Step 6: Run to verify it passes**

Run: `docker compose exec -T frontend npm test -- src/app/shared/icon-overlay src/app/core/i18n/i18n-dictionaries.spec.ts`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add frontend/src/app/shared/icon-overlay frontend/public/i18n docs/design-language.md
git commit -m "feat(#2708): a searchable overlay with every grouped icon"
```

### Task 3: Open the overlay from the picker

**Files:**
- Modify: `frontend/src/app/shared/icon-picker/icon-picker.component.ts`, `.scss`
- Modify: `frontend/src/app/shared/icon-picker/icon-picker.component.spec.ts`

**Interfaces:**
- Consumes: `IconOverlayComponent`, `IconOverlayData` (Task 2); `TAG_ICONS`.
- Produces: on `IconPickerComponent`, `openOverlay(): void`, `protected readonly extraIcon: Signal<string | null>` and `protected readonly shownIcons: Signal<readonly string[]>`.

- [ ] **Step 1: Write the failing tests** in `icon-picker.component.spec.ts`. Provide `{ provide: Dialog, useValue: { open: jest.fn(() => ({ closed: closed$ })) } }` where `closed$` is a `Subject<string | undefined>` per test.
  - `opens the overlay with the current icon` — inline mode, click `.more`; `open` was called with `IconOverlayComponent` and `expect.objectContaining({ data: { current: 'science' } })`.
  - `sets the icon picked in the overlay` — emit `'trophy'` on `closed$`; `value()` is `'trophy'`.
  - `keeps the value when the overlay closes without a pick` — emit `undefined`; `value()` stays `'science'`.
  - `shows an overlay pick in the first slot` — `it.each(['trophy', 'pets'])`: set `value`; the second `.opt` (after "no icon") has that `aria-label` and class `on`; the grid has 18 options; `flight` is not among them.
  - `adds no extra tile for a curated icon` — with `value` `'science'`, the grid has 18 options, the last `flight`.
  - `restores the last curated icon once the value is cleared` — with `value` `'trophy'`, click the "no icon" option; 18 options, the last `flight`, none `trophy`.
  - `closes the popover when it opens the overlay` — popover mode, open the trigger, click `.more`; `.grid` is gone.

- [ ] **Step 2: Run to verify it fails**

Run: `docker compose exec -T frontend npm test -- src/app/shared/icon-picker`
Expected: FAIL, no `.more` link, no extra tile.

- [ ] **Step 3: Implement.**
  - `extraIcon = computed(() => …)`: the value when it is non-empty and not in `TAG_ICONS`, else `null`. `shownIcons = computed(() => …)`: `TAG_ICONS` when `extraIcon()` is null, else `[extraIcon, ...TAG_ICONS.slice(0, -1)]`; the grid loops over `shownIcons()` instead of `icons`.
  - Below the grid, inside the same `@if (expanded())` block so it shows in both modes: `<button type="button" class="more" (click)="openOverlay()">{{ 'iconPicker.more' | transloco }}</button>`.
  - `openOverlay()`: close the popover, then `dialog.open<string>(IconOverlayComponent, { data: { current: this.value() }, panelClass: 'app-dialog' })`; on `closed`, set the value when a name came back.
  - Wrap the grid and the link in one element so the popover frame (`.pop`) holds both; keep the inline grid's 216px cap on the grid only, so the link never scrolls away.
  - `.more`: a text-link button in the accent colour, no rim, using spacing tokens, aligned to the start.

- [ ] **Step 4: Run to verify it passes**

Run: `docker compose exec -T frontend npm test -- src/app/shared/icon-picker src/app/reader/labels/edit-label-dialog.component.spec.ts src/app/reader/feeds/manage/tag-form-dialog.component.spec.ts`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/shared/icon-picker
git commit -m "feat(#2708): the icon picker opens the grouped overlay"
```

### Task 4b: A second row of colours

**Files:**
- Modify: `frontend/src/app/shared/icon-choices.ts` (`TAG_COLORS`), `icon-choices.spec.ts`
- Modify: `frontend/src/app/shared/color-field/color-field.component.html`, `.scss`, `.spec.ts`

- [ ] **Step 1: Failing tests.** `icon-choices.spec.ts`: `TAG_COLORS` equals the existing 10 followed by, in order, `'#2f6b4f', '#34507a', '#7d8a3a', '#b5952a', '#9e3550', '#5d5fb3', '#7a5a44', '#d4762c', '#3a8fc9', '#c2577f'`, and has no duplicates. `color-field.component.spec.ts`: the swatches sit inside one `.presets` element, and the picker and clear button are outside it.
- [ ] **Step 2: Implement.** Append the 10 colours with a name comment each, like the first 10. Wrap the swatch loop in `<div class="presets">`: flex, wrap, `gap: var(--space-2)`, `max-width: calc(var(--space-5) * 10 + var(--space-2) * 9)` so it breaks after 10 swatches. `.swatches` becomes the column holding `.presets` and the picker/clear line.
- [ ] **Step 3:** Run `npm test -- src/app/shared/icon-choices.spec.ts src/app/shared/color-field`, stylelint, prettier; commit `feat(#2708): a second row of tag colours`.

### Task 4: Real-render check

No code unless the check finds a fault.

- [ ] **Step 0:** In the tag form at desktop width, measure the picker grid: "no icon" plus 17 icons fill exactly two rows. If they do not, report the per-row count to Lars instead of changing the list.
- [ ] **Step 1:** On http://localhost:4200 open the tag form (Manage feeds → edit a tag), click "More icons". Screenshot desktop (1280 wide) and phone (390×844). Confirm: search on top stays put while the body scrolls, 16 headings, names under glyphs, the current icon highlighted, Escape closes only the overlay and the tag form stays open.
- [ ] **Step 2:** Pick `trophy`, confirm the extra tile appears first in the form's grid, save, and confirm the sidebar tag shows the trophy.
- [ ] **Step 3:** Repeat "More icons" once in the label form and once in the admin category form.
- [ ] **Step 4:** Send the screenshots to Lars and wait for his go before the PR.
