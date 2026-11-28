# Icon-lead trim and alone() guard Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Centre the text of every `box()` row that has text on its row (#2612), and make the slot scanner know which slots are meant to be `alone()` (#2614).

**Architecture:** `box()` gains an `@supports (text-box: trim-both cap alphabetic)` block when `$text` is given. It trims the text to cap and alphabetic, and adds the trimmed half-leading back to the row's block padding. `alone()` sets a non-inherited registered marker, `--icon-lead-alone: 1`. The e2e scanner reads that marker instead of inferring `alone` from `content: none`.

**Tech Stack:** Sass (`frontend/src/app/theme/_icon-lead.scss`), Jest compiled-CSS spec, Playwright e2e.

**Spec:** `docs/superpowers/specs/2026-11-28-icon-lead-trim-and-alone-guard-design.md`

## Global Constraints

- Trim value: exactly `text-box: trim-both cap alphabetic`. The `@supports` condition is exactly `(text-box: trim-both cap alphabetic)`.
- Inside `@supports`, the row's block padding is `calc(<block> + (1lh - 1cap) / 2)`. `<block>` is today's inset, or `clearance($inset, $slot-size)` when `$slot-size` is given. Inline padding stays `var(--icon-lead-space)`.
- Rows with `$text: null` emit nothing new. That covers buttons, menu items, pill toggles, the header glyph, category chips and admin rows.
- Marker: `--icon-lead-alone`, registered `syntax: '<integer>'`, `inherits: false`, `initial-value: 0`, set to `1` by `alone()`.
- No Firefox fallback beyond today's behaviour.
- Paint rounding of glyph against text in Chromium is out of scope (Lars: "don't fix it").
- Hex colours, ad-hoc px and inline styles are forbidden by Stylelint. Comments follow CLAUDE.md: none unless a reader would get the code wrong, one line.
- Jest runs only in the Docker `frontend` container: `docker compose exec -T frontend npx jest <path>`. Playwright runs from `frontend/` against the Docker stack (`npx playwright test <spec>`). Check that the stack belongs to this worktree first (preflight), and otherwise run against the worktree dev server, as earlier icon-lead e2e work did.

## Review Focus

1. **A consumer rule after `@include icon-lead.box(...)` that sets `padding`.** Sass emits the nested `@supports` rule after the parent, so it overrides a later consumer `padding`, or is overridden by an unlayered one in another sheet. No changed row may change outer height by more than 0.1px (task 3 measures this).
2. **Wrapped multi-line text** (warning box, organise row names). Only the first line's top and the last line's bottom are trimmed, so the height is unchanged. The task 3 warning-box height check pins this.
3. **The listen row with `$slot-size`.** The trim adds to `clearance()`, not to the inset. The task 1 compiled-CSS test pins the exact expression.
4. **A glyph inside an `alone()` slot.** It must not inherit the marker, or nested slots would be misread. Pinned by `inherits: false` in task 1, and by task 2 checking only slots whose own computed marker is 1.
5. **A slot whose strut is dropped by something other than `alone()`.** It must still fail as a strut slot. Task 2 proves this by breaking a rule.

---

### Task 1: `box()` trim and `alone()` marker in the Sass module

**Files:**
- Modify: `frontend/src/app/theme/_icon-lead.scss` (`register`, `box`, `alone`)
- Test: `frontend/src/app/theme/icon-lead.spec.ts`

**Interfaces:**
- Produces: the compiled CSS shape that tasks 2 and 3 rely on, an `@supports (text-box: trim-both cap alphabetic)` block holding `<row> { padding-block: … }` and `<row> <text> { text-box: trim-both cap alphabetic }`, and `--icon-lead-alone: 1` on every `alone()` slot.

- [ ] **Step 1: Write the failing tests.** In `icon-lead.spec.ts`:
  - Extend the registration `it.each` (or add a sibling test) so `--icon-lead-alone` is checked for `syntax: "<integer>"`, `inherits: false` and `initial-value: 0`.
  - Add tests that read the `@supports` block from `css`. A helper can extract the `@supports (text-box: trim-both cap alphabetic) { … }` body for a selector, or the spec can compile a second probe; `rulesBySelector` strips no `@supports`, so check what it returns first.
    - `.note` → `padding-block: calc(var(--space-3) + (1lh - 1cap) / 2)`, and `.note > .text` → `text-box: trim-both cap alphabetic`
    - `.flush` → `calc(0px + (1lh - 1cap) / 2)`
    - `.tall` → `calc(max(var(--space-2), var(--space-2) + (var(--icon-lg) - 1lh) / 2) + (1lh - 1cap) / 2)`, the exact string being whatever Sass emits for the `clearance()` plus half-leading
    - `.alone` (text null) → no `@supports` rule for `.alone` at all
  - `.alone > .glyph.only` → `'--icon-lead-alone': '1'`.
  - Today's outer `padding` assertions stay unchanged, since the fallback is untouched.

- [ ] **Step 2: Run and see them fail.** `docker compose exec -T frontend npx jest src/app/theme/icon-lead.spec.ts`. Expected: the new tests FAIL (no `@supports` and no marker), the old ones pass.

- [ ] **Step 3: Implement.**
  - In `register`, add `@property --icon-lead-alone { syntax: '<integer>'; inherits: false; initial-value: 0; }`. A private `register-integer` mixin is fine if it reads better; `register-length` keeps its name.
  - In `box()`, after `padding`, when `$text` is set: `@supports (text-box: trim-both cap alphabetic) { padding-block: calc(#{$block} + (1lh - 1cap) / 2); #{$text} { text-box: trim-both cap alphabetic; } }`.
  - In `alone()`, add `--icon-lead-alone: 1;` to the slot rule.
  - Replace the comment on the strut's `::before` ("alone() overrides it by coming later") only if it is now wrong. The ordering is still how the override works, so it most likely stays.

- [ ] **Step 4: Run and see them pass.** The same command. Expected: all tests PASS.

- [ ] **Step 5: Lint.** Run `docker compose exec -T frontend npx stylelint src/app/theme/_icon-lead.scss` and `npx prettier --check` on both files. Expected: clean.

- [ ] **Step 6: Commit.** `git commit -m "feat(#2612): trim box() text to cap and alphabetic, and mark alone() slots"`. The marker is #2614's, but it ships with the module change; the message may name both issues.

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
  - (a) In `button.component.scss`, move the `alone()` include above the `box()` include, or otherwise make the strut rule win, so the alone slot keeps its `::before`. Run the spec. Expected: FAIL on `… alone drops its strut` for `button … app-icon.alone`, on a surface that renders an alone button (organise or the list). If no surface in SURFACES renders an alone slot, add one to `expected` (an icon-only button, e.g. organise's header action) so the break is visible. Quote the failure line.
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
  - Add a height pin: `pill.height` equals the same pill's height with `text-box: none !important` injected on `.name` and `padding-block` reset by removing the trim (simplest: measure, then inject `@supports` neutralising CSS and measure again), within 0.1px. Do the same for the warning box on a paywalled article, reusing `PAYWALLED_BODY` and `openArticle` from the first-line spec setup. That pins Review Focus 1 and 2.

- [ ] **Step 2: See it fail on develop's CSS.** Temporarily revert task 1's `box()` hunk, or inject `text-box: none !important` on `.name` plus the old `padding-block`. Run it. Expected: FAIL in classic (offset about −0.45 to −1.2px, per the spec). Quote the line. Restore.

- [ ] **Step 3: Run it green.** Expected: PASS for all four theme × step cases and both height pins.

- [ ] **Step 4: Docs.** In `docs/design-language.md`'s icon-lead section:
  - Add one paragraph: a `box()` row with text trims that text to cap and alphabetic behind `@supports`, and adds the half-leading back to its block padding, so the text centres on the row in any font and the height is unchanged; Firefox keeps the untrimmed line.
  - Update the sentence about `e2e/icon-lead-slots.spec.ts` to say that `alone()` slots are found by `--icon-lead-alone` and must drop their strut.
  - Keep it short.

- [ ] **Step 5: Lint and commit.** Run `npx eslint` and `npx prettier --check` on the spec. `git commit -m "test(#2612): pin box() text to its row's centre, and document the trim"`.

### After the tasks (controller, not a task)

- Real-render sign-off: before and after crops at 100% and 150% in both themes of tag pills, the tag picker, an organise row, the listen row and a warning box, sent to Lars.
- Then `/simplify` and the pre-PR gate run: frontend only (`npm run check` in the container, `npm run build`), plus the three icon-lead e2e specs.
