# Icon-lead trim and alone() guard Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Centre the text of every `box()` row that has text on its row (#2612), and make the slot scanner know which slots are meant to be `alone()` (#2614).

**Architecture:** When `$text` is given, `box()` trims the text to cap and alphabetic and pads the row `var(--icon-lead-space)` all round, which keeps its height. The module drops its `!important`s and sets each slot declaration once. `alone()` sets a non-inherited registered marker, `--icon-lead-alone: 1`, and the e2e scanner reads that marker instead of inferring `alone` from `content: none`.

**Tech Stack:** Sass (`frontend/src/app/theme/_icon-lead.scss`), Jest compiled-CSS spec, Playwright e2e.

**Spec:** `docs/superpowers/specs/2026-11-28-icon-lead-trim-and-alone-guard-design.md`

## Global Constraints

- **Simplicity rule (Lars): no rule may exist only to undo or out-rank another rule of the module.** No `@supports`, no `!important`, no declaration set twice for one selector.
- Trim value: exactly `text-box: trim-both cap alphabetic`, unconditional. Chrome 133+, Safari 18.2+ and Firefox 154+ support it.
- A `box()` with `$text`: `padding: var(--icon-lead-space)`. With `$slot-size` as well: `padding: max(var(--icon-lead-space), calc(<inset> + (<slot-size> - 1cap) / 2)) var(--icon-lead-space)`.
- A `box()` with `$text: null` keeps its padding exactly as today, `<block> var(--icon-lead-space)`.
- Slot `margin-inline-end` is declared once: `lead-gap($gap)` with a `$gap`, otherwise `0`.
- Marker: `--icon-lead-alone`, registered `syntax: '<integer>'`, `inherits: false`, `initial-value: 0`, set to `1` by `alone()`.
- Paint rounding of glyph against text in Chromium is out of scope (Lars: "don't fix it").
- Hex colours, ad-hoc px and inline styles are forbidden by Stylelint. Comments follow CLAUDE.md: none unless a reader would get the code wrong, one line. Update the module's existing comments that mention `!important` or order.
- Jest runs only in the Docker `frontend` container: `docker compose exec -T frontend npx jest <path>`. Playwright runs from `frontend/` against the Docker stack (`npx playwright test <spec>`). Check that the stack belongs to this worktree first (preflight), and otherwise run against the worktree dev server, as earlier icon-lead e2e work did.

## Review Focus

1. **A consumer rule that sets `padding` on a `box()` row with text.** It would undo the trim's compensation. Check all six text rows (`entry-pills`, `tag-picker`, `bulk-tag-dialog`, `organise-feed-row`, `listen-row`, `warning-box`), and dropping the `!important`s, every slot's `::before`/`block-size`. No changed row may change outer height by more than 0.1px (task 3 measures this).
2. **Wrapped multi-line text** (warning box, organise row names). Only the first line's top and the last line's bottom are trimmed, so the height is unchanged. The task 3 warning-box height check pins this.
3. **The listen row with `$slot-size`.** Its block padding is measured against the trimmed text. The task 1 compiled-CSS test pins the exact expression.
4. **A glyph inside an `alone()` slot.** It must not inherit the marker, or nested slots would be misread. Pinned by `inherits: false` in task 1, and by task 2 checking only slots whose own computed marker is 1.
5. **A slot whose strut is dropped by something other than `alone()`.** It must still fail as a strut slot. Task 2 proves this by breaking a rule.

---

### Task 1: `box()` trim and `alone()` marker in the Sass module

**Files:**
- Modify: `frontend/src/app/theme/_icon-lead.scss` (`register`, `box`, `alone`)
- Test: `frontend/src/app/theme/icon-lead.spec.ts`

**Interfaces:**
- Produces: the compiled CSS shape that tasks 2 and 3 rely on, `<row> { padding: var(--icon-lead-space) }` and `<row> <text> { text-box: trim-both cap alphabetic }` for a `box()` with text, and `--icon-lead-alone: 1` on every `alone()` slot.

- [ ] **Step 1: Write the failing tests.** In `icon-lead.spec.ts`:
  - Extend the registration `it.each` (or add a sibling test) so `--icon-lead-alone` is checked for `syntax: "<integer>"`, `inherits: false` and `initial-value: 0`.
  - `.note` → `padding: 'var(--icon-lead-space)'` and `.note > .text` → `'text-box': 'trim-both cap alphabetic'`; likewise `.flush` and `.pill`.
  - `.tall` → `padding` equal to the exact string Sass emits for `max(var(--icon-lead-space), calc(var(--space-2) + (var(--icon-lg) - 1cap) / 2)) var(--icon-lead-space)`.
  - `.alone` (text null) keeps `padding: 'var(--space-1) var(--icon-lead-space)'`, and no rule in the compiled CSS carries `text-box` for it.
  - `expect(css).not.toContain('!important')`.
  - Each slot selector declares `margin-inline-end` once: in `.pill > .glyph` it is the `lead-gap`; in `.note > .glyph` it is `0`; the raw CSS has exactly one `margin-inline-end` across `.pill > .glyph` rules. Use the existing `countGaps`-style regex.
  - `.alone > .glyph.only` → `'--icon-lead-alone': '1'`, and its `::before` is `content: 'none'`.
  - Update the existing assertions that expect `'"" !important'`, `'var(--icon-lead-cap) !important'`, `'none !important'`, and today's `.note`/`.flush`/`.tall` padding, to the new values.

- [ ] **Step 2: Run and see them fail.** `docker compose exec -T frontend npx jest src/app/theme/icon-lead.spec.ts`. Expected: the new and changed tests FAIL, the rest pass.

- [ ] **Step 3: Implement.**
  - In `register`, add `@property --icon-lead-alone { syntax: '<integer>'; inherits: false; initial-value: 0; }`.
  - In `box()`: with `$text`, emit the padding from Global Constraints and `#{$text} { text-box: trim-both cap alphabetic; }`; without `$text`, keep today's padding. `clearance()` stays (used by `reader-panel`).
  - Drop every `!important` in the module, and the comment on the strut that justifies them.
  - Fold `-gap-slots`'s `margin-inline-end` into `-first-line-slots` so each slot rule sets it once. `fixed-row-slots` uses both mixins, so keep its output identical.
  - In `alone()`, add `--icon-lead-alone: 1;` and drop the `!important`.
  - Grep every consumer of `box()` with text for a `padding` or `padding-block` declared on the same row, and every `::before`/`block-size` on a slot selector; report any found (expected: none, `vote-pill`'s `.pill > .arrow { block-size: auto }` is a deliberate opt-out of a first-line slot and stays).

- [ ] **Step 4: Run and see them pass.** The same command. Expected: all tests PASS.

- [ ] **Step 5: Lint.** Run `docker compose exec -T frontend npx stylelint src/app/theme/_icon-lead.scss` and `npx prettier --check` on both files. Expected: clean.

- [ ] **Step 6: Commit.** `git commit -m "feat(#2612): trim box() text to its cap, drop the strut's !important, and mark alone() slots"`.

### Task 2: The scanner reads the marker (#2614)

**Files:**
- Modify: `frontend/e2e/support/first-line.ts` (`SlotReport`, `readSlots`)
- Modify: `frontend/e2e/icon-lead-slots.spec.ts` (the loop body)

**Interfaces:**
- Consumes: `--icon-lead-alone` from task 1.
- Produces: `SlotReport.alone` is `true` exactly when the slot's own computed `--icon-lead-alone` is `1`. A new field, `strutContent: string`, holds the `::before` computed `content`.

- [ ] **Step 1: Change the report.** In `readSlots`, set `alone: style.getPropertyValue('--icon-lead-alone').trim() === '1'` and add `strutContent: strut.content`. Update the `SlotReport` docblock: `alone` now means "marked by `alone()`".

- [ ] **Step 2: Change the assertions.**
  - For an alone slot, assert `strutContent` is `'none'` (message: `${slot.selector} alone drops its strut`) and keep `alignSelf === 'center'`.
  - For a non-alone slot, keep today's checks unchanged. A strut dropped by any other rule then fails on `strutBlockSize` against the cap, because a `content: none` `::before` reports `auto`, parsed as 0.

- [ ] **Step 3: Run it green.** `npx playwright test e2e/icon-lead-slots.spec.ts --trace off`. Expected: all 10 tests PASS.

- [ ] **Step 4: Prove the guard by breaking it.** Do this twice, temporarily. Never commit the breakages.
  - (a) In `button.component.scss`, move the `alone()` include above the `box()` include, so the strut rule wins by order and the alone slot keeps its `::before`. Run the spec. Expected: FAIL on `… alone drops its strut` for `button … app-icon.alone`, on a surface that renders an alone button (organise or the list). If no surface in SURFACES renders an alone slot, add one to `expected` (an icon-only button, e.g. organise's header action) so the break is visible. Quote the failure line.
  - (b) Drop `--icon-lead-alone: 1` from `alone()`. Expected: FAIL on that slot's strut against the cap, since it is checked as a strut slot. Quote the failure.
  - Restore both, rerun, and see it green. Both quoted FAIL lines go into the task report, for the PR.

- [ ] **Step 5: Lint.** Run `npx eslint` and `npx prettier --check` on both files, plus `npx tsc -p e2e/tsconfig.json --noEmit` (or the project's e2e tsconfig). Expected: clean.

- [ ] **Step 6: Commit.** `git commit -m "test(#2614): find alone() slots by their marker and check each drops its strut"`.

### Task 3: e2e centring of box() text, and docs (#2612)

**Files:**
- Modify: `frontend/e2e/icon-lead-first-line.spec.ts`, or a new `frontend/e2e/icon-lead-box-centring.spec.ts`. New is preferred if the first-line spec's `Case` shape does not fit.
- Modify: `docs/design-language.md`, the icon-lead section around lines 153–200

**Interfaces:**
- Consumes: `test`, `settle`, `Setup`, `MAGAZINE`, `stubTaggedMagazine` and `firstTextRect` from `e2e/support/first-line.ts` and `e2e/support/icon-rows.ts`.

- [ ] **Step 1: Write the test.** For `theme` in `['graphite', 'classic']` × `step` in `[100, 150]`:
  - Open the magazine (`MAGAZINE`, desktop) and take the first `app-entry-pills a.pill:has(app-tag-glyph)`.
  - Measure the `.name` text's cap middle in the page. The baseline comes from a zero-size inline-block marker prepended to `.name`, then removed. The cap height comes from the `--icon-lead-cap` registered property on the pill (already `1cap` in px). The cap middle is `baseline - cap / 2`.
  - Assert `|capMiddle - (pill.top + pill.height / 2)| <= 0.25`, with a label naming theme and step.
  - Add a height pin: `pill.height` equals, within 0.1px, the height of the same pill after injecting `text-box: none` on `.name` and today's `padding-block` (the inset) on the pill. Do the same for the warning box on a paywalled article, reusing `PAYWALLED_BODY` and `openArticle` from the first-line spec setup. That pins Review Focus 1 and 2.

- [ ] **Step 2: See it fail on develop's CSS.** Temporarily revert task 1's `box()` hunk. Run it. Expected: FAIL in classic (offset about −0.45 to −1.2px, per the spec). Quote the line. Restore.

- [ ] **Step 3: Run it green.** Expected: PASS for all four theme × step cases and both height pins.

- [ ] **Step 4: Docs.** In `docs/design-language.md`'s icon-lead section:
  - Add one paragraph: a `box()` row with text trims that text to cap and alphabetic and pads the lead space all round, so the text centres on the row in any font and the height is unchanged.
  - Remove the `!important` and include-order sentences (added in #2563). Say that `alone()` marks its slot with `--icon-lead-alone` and `e2e/icon-lead-slots.spec.ts` checks every marked slot drops its strut and every other slot keeps it.
  - Keep it short.

- [ ] **Step 5: Lint and commit.** Run `npx eslint` and `npx prettier --check` on the spec. `git commit -m "test(#2612): pin box() text to its row's centre, and document the trim"`.

### Task 4: One trim rule for every icon-lead text (supersedes Task 1's `box()` padding)

Spec section: "Unified: every icon-lead text is trimmed". Lars: "go ahead, unify the rules".

**Files:**
- Modify: `frontend/src/app/theme/_icon-lead.scss`, `frontend/src/app/theme/icon-lead.spec.ts`
- Modify: consumer `.scss` files only where a trimmed text clips vertically (`overflow: hidden` → `overflow-x: clip`) or sets its own `margin-block` that the rule would fight
- Modify: `frontend/e2e/icon-lead-slots.spec.ts` / `e2e/support/first-line.ts` (guard), `frontend/e2e/icon-lead-box-centring.spec.ts` (height pin's untrimmed arm), `docs/design-language.md`

**Interfaces:**
- Produces: one private mixin that emits, on a `$text` selector, `text-box: trim-both cap alphabetic` and a `margin-block` (default `calc((1lh - 1cap) / 2)`; `fixed-row-slots` passes `space($height)`). `box()`, `first-line()`/`-first-line-slots` and `fixed-row-slots` use it whenever `$text` is not null. `box()` padding returns to `#{$block} var(--icon-lead-space)` (`$block` = inset, or `clearance()` with `$slot-size`); `-box-padding` is deleted.

- [ ] **Step 1: Compiled-CSS tests first** (`icon-lead.spec.ts`): `.row > .text`, `.note > .text`, `.pill > .text`, `.fixed > .text` carry the trim and their margin (`calc((1lh - 1cap) / 2)`, or `calc((var(--sidebar-row-h) - 1cap) / 2)` for `.fixed`); `.note`/`.flush`/`.tall` padding back to the original `<block> var(--icon-lead-space)` strings; `.bare` and `.alone` (no text) emit no `text-box`; still no `!important`, and no selector declares `margin-block` twice. Run, see them fail.
- [ ] **Step 2: Implement** the mixin and the three call sites; delete `-box-padding`. Run, see them pass.
- [ ] **Step 3: Consumer audit.** For every `first-line`/`box`/`fixed-row` text selector in `src` (about 30 rows): (a) any `overflow: hidden` on the text itself → `overflow-x: clip`; (b) any own `margin-block`/`margin-top`/`margin-bottom` on the text that the rule now competes with → resolve so one declaration wins by design, not by order, and list each in the report; (c) any line clamp on a trimmed text → stop and report it (do not work around). Grep, fix, list every row touched.
- [ ] **Step 4: Guard everywhere.** Move the "trimmed text ⇒ `overflow-y: visible`" check into the slot scanner so it runs on every `icon-lead-slots` surface (keep the box-centring one or delete it as duplicate — one place). Prove it by breaking one first-line text (e.g. entry-like `.count { overflow: hidden }`), quote the FAIL, restore.
- [ ] **Step 5: Centring for a first-line row.** In `icon-lead-box-centring.spec.ts` (rename if the name no longer fits), add the like row: the thumb's glyph box centre equals the star's glyph box centre within 0.1px, both themes, 100% and 150%; and the like row's height equals its untrimmed height (`text-box: none; margin-block: 0` injected) within 0.1px. Update the existing height pin's untrimmed arm to `text-box: none; margin-block: 0` (padding is no longer touched). See the new case fail on the Task 3 head first (revert the module hunk temporarily), quote it, restore.
- [ ] **Step 6: Whole e2e set for the module:** `icon-lead-slots`, `icon-lead-first-line`, `icon-lead-box-centring`, `sidebar-lead-space`, `icons-follow-text-size`; jest `src/app/theme`; stylelint/prettier/eslint/tsc. Fix what the rule legitimately moved (a cap-middle expectation that assumed the untrimmed box) and report each.
- [ ] **Step 7: Docs.** `docs/design-language.md` icon-lead section: one rule for every text beside an icon (trim + half-leading margin), `box()` padding is the inset again; remove the paragraph that said `box()` pads the lead space all round.
- [ ] **Step 8: Commit** `feat(#2612): trim every icon-lead text and give its half-leading back as margin`.

### After the tasks (controller, not a task)

- Real-render sign-off: before and after crops at 100% and 150% in both themes of tag pills (tag, label, saved search), the tag picker, an organise row, the listen row, a warning box, the like/action row, the sidebar, a list action and a settings group head, sent to Lars.
- Then `/simplify` and the pre-PR gate run: frontend only (`npm run check` in the container, `npm run build`), plus the three icon-lead e2e specs.
