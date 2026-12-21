# Magazine Backdrop Card Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Some magazine entries fill a whole card with their image, with source line, headline, tags and actions laid over it, readable on any image.

**Architecture:** A new block kind `backdrop` with its own component, beside the eleven existing ones. The planner lays a page out exactly as today, then turns some of its `hero` slots into `backdrop` by seeded chance; templates and the demotion ladder do not know the kind. Readability is a CSS gradient in a fixed ink colour per theme, attached to the text block.

**Tech Stack:** Angular 22 signals, SCSS (container query, `color-mix`), Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-21-3148-magazine-backdrop-card-design.md`

## Global Constraints

- Frontend only. No API or database change, no setting, no new dependency, no image sampling, no `backdrop-filter`, no JavaScript measuring.
- Card ratio: 4:5 while the card is narrower than 480px, 3:2 from 480px up, by container query. The ratio is a minimum: a long headline or large text grows the card, never clips.
- Ink: 82% opaque at the text block's top edge, 97% at the card's foot, fading to 0 over 7rem above the text. Classic `rgb(30 25 21)`, Graphite `rgb(21 28 27)`, the same in light and dark.
- Text contrast at least 4.5:1 over a pure white image.
- No summary on the card. Existing blocks do not change their look.
- Entry conditions: known image width ≥ 800px; not portrait by `portraitCoverRatio`; width / height ≤ 2; headline of 1–90 characters; not a social or community post or a Short; no story, sharers, thread or duplicates.
- **The conditions may read only fields that arrive with the list row.** `score`, `social`, `likeCount`, `labels` and `savedSearches` arrive later (`state/entry-state.ts`); reading one would change a card's shape under the reader.
- Styles in a sibling `.scss`, tokens only, no hex outside the theme. No comments unless a reader would get the code wrong without them. No Claude attribution. Commits: `type(#3148): lower-case summary`.
- Per task run only the tests named in it plus ESLint, Prettier and Stylelint on changed files, in the foreground. Jest runs in the container from the repo root: `docker compose exec -T frontend npx jest <path>`. Never stop, restart or recreate a container.

## Review Focus

- A long headline at 150% text size: the card grows and nothing is cut off (Task 3).
- Likes, scores and labels arriving after the list: the card keeps its kind (Task 2).
- A failed image, then the component reused for another entry: the text stands on ink, and the next image shows (Task 1).
- A tag whose own colour is dark: its glyph is still visible on the ink (Task 1).
- Lowest brightness step in light and in dark: contrast still holds (Task 3).

---

### Task 1: The backdrop block

**Files:**
- Create: `frontend/src/app/reader/list/magazine/blocks/entry-backdrop/entry-backdrop.component.{ts,html,scss,spec.ts}`
- Create: `frontend/src/app/reader/list/rendition-sizes.spec.ts`
- Modify: `frontend/src/app/reader/list/rendition-sizes.ts`, `reader/list/preview-image.ts`, `reader/list/magazine/magazine-block.ts`, `magazine-block.component.{ts,html}`, `theme/tokens.scss`, `theme/_breakpoints.scss`, `shared/tag-glyph/tag-glyph.component.ts` and its spec (all under `frontend/src/app/`)

**Interfaces:**
- Consumes: `EntryImageBlockBase` (`entry`, `tags`, `image`, `showImage`, `imgError`, `headline`, `isPost`), `RenditionsDirective`.
- Produces: `'backdrop'` in `ENTRY_KINDS` and `EntryKind`, not in `TemplateKind` or `ShareKind`; `BLOCK_HEIGHT.backdrop = 457`; `coverAspectRatio(entry: EntryDto): number | null` exported from `preview-image.ts`; `backdropSizes(ratio: number): string` in `rendition-sizes.ts`; selector `app-entry-backdrop`, card class `.backdrop`, tokens `--photo-ink`, `--glyph-tint`.

- [ ] **Step 1: Failing tests**

`rendition-sizes.spec.ts`: the crop follows the card's height, so the value is the uncropped picture's drawn width.

```ts
it.each([
  [1, '(max-width: 728px) calc((100vw - 24px) * 1.25), 680px'],
  [1.6, '(max-width: 728px) calc((100vw - 24px) * 2), 726px'],
  [2, '(max-width: 728px) calc((100vw - 24px) * 2.5), 907px'],
])('sizes a %s:1 picture by the width it is drawn at', (ratio, sizes) => {
  expect(backdropSizes(ratio)).toBe(sizes);
});
```

`entry-backdrop.component.spec.ts`, mounted like `entry-wide.component.spec.ts`:
- shows `img.img` and the headline, and does not contain the summary;
- after an `error` event on the image: no `img.img`, the headline is still there, `.backdrop` has class `imageless`; after `setInput('entry', another)` the image shows and `imageless` is gone;
- a failing `srcset` first falls back to `src` and keeps the image (as `renditions.fallBackToSrc()` does in the other blocks);
- a click on `article` opens the entry; the four action buttons are in `app-entry-meta`, and clicking one does not open the entry;
- compiled SCSS (`sass-testing.ts`): `.backdrop` has `overflow: clip`, and the file contains no `backdrop-filter`.

`tag-glyph.component.spec.ts`: with `color` `#123456` the icon's inline colour is `var(--glyph-tint, #123456)`; the existing uncoloured expectation becomes `var(--glyph-tint, var(--text-muted))`; the dot's background likewise.

`magazine-block.component.spec.ts` needs no new test: its `it.each(ENTRY_KINDS)` cases pick the kind up.

- [ ] **Step 2: Run them, expect failures**

`docker compose exec -T frontend npx jest src/app/reader/list/rendition-sizes.spec.ts src/app/reader/list/magazine/blocks/entry-backdrop src/app/shared/tag-glyph src/app/reader/list/magazine/magazine-block.component.spec.ts`

- [ ] **Step 3: Implement**

`backdropSizes`: phone factor `max(1, 1.25 * ratio)` rounded to two decimals without trailing zeros; desktop `max(680, ceil(680 / 1.5 * ratio))`. The component passes `coverAspectRatio(entry) ?? 1.5`.

`TagGlyphComponent.tint()` returns `var(--glyph-tint, <colour>)`, so a surface can override user colours.

Template: the wide block's elements in the same order, the headline as `h3.title`, no dek, `[class.imageless]="!showImage()"` on the article.

Styles, the decisions that are not free:
- `:host` is `display: block; container-type: inline-size`. `$container-backdrop-landscape: 480px` goes into `_breakpoints.scss`; `@container (width >= …)` switches the ratio.
- `.backdrop` is a flex column with the body at its end, `aspect-ratio: 4 / 5`, `position: relative`, `isolation: isolate`, `background: var(--photo-ink)`, and **`overflow: clip`, not `hidden`**: `hidden` makes the automatic minimum height 0, and a long headline would be cut off. `.imageless` sets `aspect-ratio: auto`.
- Radius: `var(--card-radius)` boxed, `var(--radius-lg)` in `:host-context(.airy)`. The hairline is an inset 1px `box-shadow` of 12% white on `::after`, `pointer-events: none`.
- `.img` is absolute, `inset: 0`, 100% × 100%, `object-fit: cover`, `object-position: 50% 25%`, below the scrim.
- `.body` is `position: relative` with `--space-4` padding and `--space-2` gap. Its `::before` is the scrim, `inset: -7rem 0 0`, below the text and above the image, `pointer-events: none`, stops in `color-mix(in srgb, var(--photo-ink) N%, transparent)`: 0% at 0, 7% at 1.2rem, 24% at 2.6rem, 48% at 4.2rem, 69% at 5.6rem, 82% at 7rem, 97% at 100%.
- `.body` re-declares for its children: `--text-primary`, `--text-secondary`, `--text-muted`, `--accent`, `--border-strong` and `--glyph-tint` as `var(--on-media-scrim)`; `--surface-1: transparent` and `--border: rgb(255 255 255 / 16%)`, which make the pill a translucent white one.
- `.title` uses `type.headline(500, 1.3)`, `--fs-xl`, `text-wrap: balance`. Hover (hover-capable pointers only) underlines the title like `magazine-card.card-states`.

Tokens: `--photo-ink` in the plain `:root` block of `tokens.scss` beside `--media-scrim` (Graphite) and in the mode-independent Classic block.

- [ ] **Step 4: Run the Step 2 command plus `npx jest src/app/theme src/app/shared/label-glyph`, expect PASS**; `npx tsc --noEmit -p tsconfig.app.json` clean.

- [ ] **Step 5: Commit** `feat(#3148): add the backdrop magazine block`

### Task 2: The planner deals backdrops

**Files:**
- Create: `frontend/src/app/reader/list/magazine/magazine-backdrop.ts`, `magazine-backdrop.spec.ts`
- Modify: `magazine-planner.ts`, `magazine-planner.spec.ts` (same folder), `frontend/e2e/support/images.ts`

**Interfaces:**
- Consumes: Task 1's `'backdrop'` kind, `BLOCK_HEIGHT.backdrop`, `coverAspectRatio`.
- Produces: `fillsBackdrop(card: BlockCard): boolean`.

- [ ] **Step 1: Failing tests**

`magazine-backdrop.spec.ts`: a base entry (`imageUrl`, 1200 × 800, title `'A headline'`, `story: null`) fills a backdrop. One case each that does not: width 799; width unknown; height unknown; 1200 × 1600; 2100 × 1000; empty headline; 91-character headline (90 does); `titleDerived`; `share: 'link'`; `canonicalItemId: 7`; `community` set; `shortPlayerUrl` set; a thread post; a folded share; a duplicate; a story on the card. A 367px lead image with a 1920px rendition fills it. Late state does not matter: the base entry with `score: 12`, `likeCount: 3`, labels, saved searches and `social` set still does.

`magazine-planner.spec.ts`: change the `big` fixture to 780 × 520, so today's tests keep judging the ladder. Where another fixture is wide enough to qualify and a test names `hero`, allow `backdrop` beside it. Then add, with `photo` = `big` at 1200 × 800, 300 entries over 7 sources, `grouping: true`:

```ts
it('turns about half of the qualifying heroes into backdrops and changes nothing else', () => {
  const plain = kinds(plan(bigs));
  const dealt = kinds(plan(photos));
  const heroes = plain.filter((kind) => kind === 'hero').length;
  const backdrops = dealt.filter((kind) => kind === 'backdrop').length;
  expect(dealt.map((kind) => (kind === 'backdrop' ? 'hero' : kind))).toEqual(plain);
  expect(backdrops / heroes).toBeGreaterThan(0.3);
  expect(backdrops / heroes).toBeLessThan(0.7);
});
it('keeps its backdrops as more entries load', () => { /* the existing prefix-stable shape, with photos */ });
it('never deals a backdrop to an entry that cannot fill one', () => { /* photos with 91-character titles: no 'backdrop' */ });
```

The first test also proves "at most one per page" and the height cap: templates hold at most one hero, and a backdrop (457) is no taller than the hero (463) it replaces. Assert that relation: `expect(BLOCK_HEIGHT.backdrop).toBeLessThanOrEqual(BLOCK_HEIGHT.hero)`.

- [ ] **Step 2: Run, expect failures**: `docker compose exec -T frontend npx jest src/app/reader/list/magazine`

- [ ] **Step 3: Implement**

`fillsBackdrop` in `magazine-backdrop.ts`, constants `MIN_WIDTH = 800`, `WIDEST_RATIO = 2`, `LONGEST_HEADLINE = 90`. In `layOutPage`, after both budget passes, an unpinned `hero` becomes `backdrop` when `seed(page, position + BACKDROP_SALT) < BACKDROP_CHANCE` (salt 307, chance 1 / 2) and the card fills it. Put a one-line comment on the state-field trap in `fillsBackdrop`.

`e2e/support/images.ts`: `withInlineImage` declares 780 × 520, so specs that look for a hero keep getting one.

- [ ] **Step 4: Run the Step 2 command plus `npx jest src/app/reader/shell/reader-shell.component.spec.ts`, expect PASS** (extend that spec's selector list with `app-entry-backdrop`).

- [ ] **Step 5: Commit** `feat(#3148): deal some hero slots as backdrop cards`

### Task 3: Proof in the browser, and docs

**Files:**
- Create: `frontend/e2e/magazine-backdrop.spec.ts`
- Modify: `docs/design-language.md` (§5 table, `sizes` table, "Media scrim", tag glyph's `--glyph-tint`)

**Interfaces:** Consumes selector `app-entry-backdrop`, `.backdrop`, `.body`, `.title`; `sizedSvg`, `stubMePreferences`, `presetLocalStorage`, `signInAsAdmin`.

- [ ] **Step 1: Write the spec.** Stub the list with 40 entries over 5 sources, each with a pure white 1200 × 800 inline SVG, one tag-free source and one tagged. Tests:
- *Contrast:* for Classic and Graphite, light at brightness 0 and -6, dark at 0 and -3, at 390 × 844: hide the body's children with `visibility: hidden`, screenshot the card, read the pixels of the body's rectangle through a canvas in the page, and compare the brightest one with `.title`'s computed colour composited over it. Expect ≥ 4.5 for the title and for the kicker's `.when`.
- *Shape:* at 390px width the card's height / width is 1.25 ± 0.01; at 1280px it is 0.667 ± 0.01.
- *Nothing clipped:* with a 90-character headline of long words, a tag, and `sfr.textSize` 150 at 320px width, the body's top is at or below the card's top, its bottom at or above the card's bottom, and the card is taller than 1.25 × its width.
- *Failed image:* with an image URL answered 404, the headline is visible and the card is shorter than its width.
- *Both styles:* the card's radius is non-zero in boxed and in airy.

- [ ] **Step 2: Run it** (from `frontend/`): `npx playwright test e2e/magazine-backdrop.spec.ts --trace off`. First check how `playwright.config.ts` starts its stack: if running it would recreate a container, report that instead of running it. Then break the scrim (82% → 30%) and quote the contrast test's failure; restore.

- [ ] **Step 3: Run the specs the fixture change touches:** `magazine-airy-style`, `magazine-smoke`, `classic-theme`, `magazine-kicker-one-line`, `magazine-thumb-meta-row`, `related-articles`.

- [ ] **Step 4: Docs.** §5: "twelve single-entry block types", a **Backdrop** row with height, look and conditions, how it is dealt, and why late state fields are off limits; the `sizes` row for `backdropSizes`; `--photo-ink` under "Media scrim".

- [ ] **Step 5: Commit** `test(#3148): prove backdrop contrast and shape in the browser` (docs in the same commit)

### Task 4: Speed, real render, gates (controller)

- [ ] Compare scrolling the same 60 photo entries with `BACKDROP_CHANCE` at 0 (today's list) and at 1 / 2, through a throwaway script outside the repo: CDP trace, 4× CPU throttle, five runs each. Median style + layout + paint time within 10%, no long task added. Restore the constant.
- [ ] Screenshot the real component with real entries: phone and desktop, both themes, light and dark, boxed and airy. Look at each and fix what is wrong.
- [ ] Whole-branch review, then `/simplify`.
- [ ] Gates once: `docker compose exec -T frontend npm run check` alone, then `npm run build`. The backend is untouched, so its gates are skipped.
- [ ] PR to `develop` with `Closes #3148`, screenshots' findings and the measurements; merge when green; verify the issue closed; deploy tag for Strato.
