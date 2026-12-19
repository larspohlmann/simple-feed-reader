# Airy story header as a section front Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** In the airy magazine, the trending story header (`app-story-title`) drops its card and reads as a centred "section front": an ornament rule with the trending glyph, a larger centred title, centred dates, an italic summary, and counts plus bare Follow/Hide on one centred line.

**Architecture:** CSS only. Every rule is scoped by `:host-context(.rows.magazine.airy)` in the component that owns the element (style encapsulation keeps a parent from reaching a child's markup), the same way the magazine blocks scope their airy rules with `:host-context(.airy)`. `.rows.magazine.airy` and not bare `.airy`: the story page's layer also carries `.airy`, and the story page is out of scope. Boxed and the story page render exactly as today.

**Tech Stack:** Angular 20 standalone components, SCSS, Playwright (computed-style e2e).

**Spec:** GitHub issue #3082 (design approved on live renders, 2026-12-19).

## Global Constraints

- Airy magazine only (`.rows.magazine.airy` ancestor). Boxed magazine, the list layout and the story page (`app-story-layer`) do not change.
- No hex colours, no ad-hoc `px` spacing, no media-query literals in `.scss` (Stylelint). Use tokens: `--airy-rule`, `--space-*`, `--fs-*`, `bp.$bp-sm` from `theme/_breakpoints.scss`.
- Styles stay in each component's sibling `.scss`; no template changes are needed and none should be made.
- Default to no comment; one line where a rule's reason is non-obvious (the divider swap, the `container-type` reset).

## Review Focus

1. A story whose lead block is a compact block (no `.tucked`) in airy: the header still has no card and keeps its bottom hairline.
2. The first story on the list (no divider above it): the ornament rule alone opens it, with no stray top padding.
3. A story with no synopsis: no empty italic row, the foot sits directly under the dates.
4. Phone width (390px): the title stays at today's `--fs-base`, and the counts read as words (`33 sources · 10 shares`), not the narrow numbers.
5. Hover on bare Follow/Hide in airy (pointer devices): the hover fill still shows; at rest no ring or fill.

---

### Task 1: The section front in the airy magazine

**Files:**
- Modify: `frontend/src/app/reader/trending/story-title/story-title.component.scss`
- Modify: `frontend/src/app/reader/trending/story-headline/story-headline.component.scss`
- Modify: `frontend/src/app/reader/trending/story-source-count/story-source-count.component.scss`
- Modify: `frontend/src/app/reader/trending/story-actions/story-actions.component.scss`
- Modify: `frontend/src/app/reader/list/entry-list/entry-list.component.scss` (the block divider rule near `.rows.magazine.airy > .magazine-slot`)
- Create: `frontend/e2e/trending-story-airy-section-front.spec.ts`
- Modify: `docs/design-language.md` (the **Magazine.** paragraph, ~line 545)

**Interfaces:**
- Consumes: the existing `--airy-rule` and `--magazine-gap` custom properties set on `.rows.magazine.airy` (entry-list), `bp.$bp-sm`.
- Produces: nothing other tasks use.

- [ ] **Step 1: Write the failing e2e spec**

Model the stubbing on `e2e/trending-story-title.spec.ts` (Trending list + lead entries stubbed so the spec owns its data) and the style switch on `e2e/magazine-airy-style.spec.ts` (`stubMePreferences(page, () => ({ magazineStyle }))`, theme pinned to light, magazine layout). Two stories, the first with a long synopsis, the second with `synopsis: null`.

```ts
test.describe('trending story header in the airy magazine (#3082)', () => {
  test('draws no card and centres the title', async ({ page }) => {
    // airy, desktop 1280x900
    const title = page.locator('.rows.magazine.airy app-story-title').first();
    expect(await title.evaluate((el) => getComputedStyle(el).borderTopWidth)).toBe('0px');
    expect(await title.evaluate((el) => getComputedStyle(el).backgroundImage)).toBe('none');
    expect(await title.evaluate((el) => getComputedStyle(el).borderBottomStyle)).toBe('solid');
    expect(await title.locator('.title').evaluate((el) => getComputedStyle(el).textAlign)).toBe('center');
  });

  test('the ornament rule replaces the block divider above a story', async ({ page }) => {
    // the slot that holds the second story
    const slot = page.locator('.rows.magazine.airy .row-slot-inner:has(app-story-title)').nth(1);
    expect(await slot.evaluate((el) => getComputedStyle(el).borderTopWidth)).toBe('0px');
  });

  test('Follow and Hide draw no ring or fill at rest', async ({ page }) => {
    const follow = page.locator('.rows.magazine.airy app-story-actions button').first();
    expect(await follow.evaluate((el) => getComputedStyle(el).borderTopWidth)).toBe('0px');
    expect(await follow.evaluate((el) => getComputedStyle(el).backgroundImage)).toBe('none');
  });

  test('the expanded synopsis is left-aligned within a centred measure', async ({ page }) => {
    // click "more" on the first story
    const synopsis = page.locator('.rows.magazine.airy app-story-title .synopsis').first();
    expect(await synopsis.evaluate((el) => getComputedStyle(el).textAlign)).toBe('start');
    expect(await synopsis.evaluate((el) => getComputedStyle(el).fontStyle)).toBe('italic');
    // centred: equal space left and right of the paragraph inside the row (±1px)
  });

  test('a story without a synopsis shows no synopsis row', async ({ page }) => {
    await expect(page.locator('.rows.magazine.airy app-story-title').nth(1).locator('.synopsis-row')).toHaveCount(0);
  });

  test('on a phone the title keeps its size and the counts read as words', async ({ page }) => {
    // 390x844; title font-size equals the boxed one (read --fs-base from :root), `.words` visible
  });

  test('boxed keeps its card', async ({ page }) => {
    // magazineStyle 'boxed'
    const title = page.locator('.rows.magazine app-story-title').first();
    expect(await title.evaluate((el) => getComputedStyle(el).borderTopWidth)).toBe('1px');
  });
});
```

- [ ] **Step 2: Run it to verify it fails**

The Docker `:4200` serves the main checkout, not this worktree. Serve the worktree natively: `./node_modules/.bin/ng serve --port 4201 --proxy-config <scratch json targeting https://localhost:8443, secure false, changeOrigin true>`, and run Playwright with a scratch config that extends `playwright.config.ts` with `baseURL: 'http://localhost:4201'` and no `webServer`.
Run: `./node_modules/.bin/playwright test --config <scratch config> trending-story-airy-section-front`
Expected: FAIL on the airy assertions (`borderTopWidth` is `1px`, `textAlign` is `start`); the boxed and no-synopsis tests pass.

- [ ] **Step 3: `story-title.component.scss`, under `:host-context(.rows.magazine.airy)`**

Host: no rim, fill or radius (`background: none; border: 0; border-radius: 0`), `text-align: center`, `margin-bottom: var(--space-4)`, `padding-bottom: var(--space-4)`, `border-bottom: 1px solid var(--airy-rule)`. `.story-link`: `padding: 0`. `.synopsis-row`: `padding-inline: var(--space-5)`, `justify-content: center`, `font-style: italic`; `.synopsis`: `flex: 0 1 auto`. `.synopsis-row.expanded`: `align-items: center`; its `.synopsis`: `max-width: 58ch; text-align: start; text-wrap: pretty`. `.story-foot`: `display: flex; justify-content: center; gap: var(--space-3); padding: var(--space-2) 0 0`. The existing `.tucked:not(.airy *)` rule is untouched.

- [ ] **Step 4: `story-headline.component.scss`, under `:host-context(.rows.magazine.airy)`**

Host: `flex-direction: column; align-items: center; gap: var(--space-2)`. `.icon`: `align-self: stretch; display: flex; justify-content: center; align-items: center; min-height: 1.5em; font-size: 1.25em`, with the two hairlines as backgrounds:

```scss
background:
  linear-gradient(var(--airy-rule), var(--airy-rule)) left center / calc(50% - 1.5em) 1px no-repeat,
  linear-gradient(var(--airy-rule), var(--airy-rule)) right center / calc(50% - 1.5em) 1px no-repeat;
```

The `icon-lead.first-line` offset must not push the glyph off the rule's centre line: zero its margin here. `.text`: `align-items: center`. `.title`: `font-size: var(--fs-xl); max-width: 36ch; text-wrap: balance`, and back to `var(--fs-base)` at `width <= bp.$bp-sm`.

- [ ] **Step 5: `story-source-count.component.scss`**

Under `:host-context(.rows.magazine.airy)`: `container-type: normal; flex: none` — centred in the full column the words always fit, and an inline-size container has no intrinsic width, so it would collapse to nothing in a centred row.

- [ ] **Step 6: `story-actions.component.scss`**

Under `:host-context(.rows.magazine.airy)`, `.ib.boxed`: `--rim-fill: transparent; border: 0; background: var(--rim-fill)`, keeping today's compact padding. Inside `@media (hover: hover)`, `.ib.boxed:hover:not(:disabled)` sets `--rim-fill: var(--surface-0)` so hover still shows (the scoped reset otherwise outranks the global hover rule in `styles/_icon-button.scss`).

- [ ] **Step 7: `entry-list.component.scss`**

Beside the airy divider rule, a slot whose inner holds a story draws no divider and a short top pad, as the ornament rule takes its place:

```scss
.rows.magazine.airy > .magazine-slot > .row-slot-inner:has(app-story-title) {
  border-top-width: 0;
  padding-top: var(--space-2);
}
```

Check its specificity beats the existing `~ .magazine-slot:not(…) > .row-slot-inner` rule; if not, fold it into that rule as a nested `&:has(app-story-title)`.

- [ ] **Step 8: Run the spec to verify it passes**

Run: same command as Step 2.
Expected: all tests PASS.

- [ ] **Step 9: Lint**

Run: `docker run --rm -v "$PWD":/app -w /app -v simple-feed-reader_frontend-node-modules:/app/node_modules:ro node:22-slim npx stylelint "src/app/reader/**/*.scss"` (or `./node_modules/.bin/stylelint` natively after `npm ci`) and `./node_modules/.bin/prettier --check` on the changed files.
Expected: no findings.

- [ ] **Step 10: design-language.md**

In the **Magazine.** paragraph add one sentence: under airy the trending story header is a section front (no card, glyph on an `--airy-rule` ornament line that replaces the block divider, centred title and dates, italic synopsis, bare Follow/Hide), scoped by `.rows.magazine.airy` so the story page keeps its card (#3082).

- [ ] **Step 11: Commit**

```bash
git add frontend/src/app/reader frontend/e2e/trending-story-airy-section-front.spec.ts docs/design-language.md
git commit -m "feat(#3082): the airy magazine's trending story header is a borderless section front"
```

- [ ] **Step 12: Real-render sign-off**

On `:4201`, airy and dark (the account's `magazineStyle` stubbed or forced client-side; no account setting changes), screenshot at 1400×1000 (a story's top, a story-to-story transition, an expanded synopsis) and at 390×844, and send them to Lars. No PR before his go.
