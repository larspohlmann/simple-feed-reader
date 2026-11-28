# Icon-lead: trimmed text in `box()` rows, and a guard for lost `alone()` slots

Issues: #2612 (classic tag pills ride high), #2614 (the scanner can't tell an `alone()` slot that lost its race).

## Intent

**#2612.** A `box()` row pads its text line evenly. The rows that pass a text selector are:

- tag pills
- tag-picker rows
- organise and bulk-tag rows
- the listen row
- warning boxes

 The text's cap middle does not sit at its line box's middle, so the text sits off-centre. The glyph follows the cap middle, so it sits off-centre with the text.

On develop, measured from text cap middle to pill centre on a tag pill across the 90–150% text steps:

| Theme | Offset |
|---|---|
| Classic | −0.45 to −1.22px |
| Graphite | +0.24 to −0.55px |

The fix should centre the text on any font, in both themes, with no measured constants.

**#2614.** `e2e/icon-lead-slots.spec.ts` decides a slot is `alone` from its `::before` being `content: none`. Suppose an `alone()` rule lost to the strut rule. The slot would then look like a healthy strut slot, and in a row without text nothing would fail. The scanner must know which slots are meant to be alone, and check them.

## Approaches (picked: C)

- **A. Retune classic's ascent/descent** in `scripts/fonts/build-newsreader.py`.
  - Works in every browser.
  - Classic only, since graphite is the system font.
  - Moves classic text everywhere, including rows not on icon-lead.
- **B. A per-theme metric token, with `box()` padding top and bottom unevenly.**
  - Works in every browser.
  - Graphite's value would only be right for the platform's system font it was measured on.
- **C. `text-box: trim-both cap alphabetic` on the row's text, with the trimmed half-leading added back to the block padding.**
  - The browser trims to the real cap height, so this is exact for any font.
  - The row's height stays the same.
  - Browsers without support (Firefox, at last check) keep today's behaviour behind `@supports`.

Lars picked C.

A spike in Playwright Chromium on a tag pill, across all seven steps:

| | Text vs pill centre | Pill height |
|---|---|---|
| Classic | −0.04 to −0.15px | unchanged within 0.06px |
| Graphite | ≤0.01px | unchanged within 0.06px |

## Design

### `box()` (`src/app/theme/_icon-lead.scss`)

When `$text` is given, emit an `@supports (text-box: trim-both cap alphabetic)` block:

- **On the text:** `text-box: trim-both cap alphabetic`.
- **On the row:** block padding becomes `$block + (1lh - 1cap) / 2`, where `$block` is today's inset or `clearance()`. The trim removes `(1lh - 1cap) / 2` from each end of the text, so the outer height is unchanged. That also holds for wrapped multi-line text, because only the first line's top and the last line's bottom are trimmed.

Rows where `$text` is `null` are untouched: buttons, menu items, pill toggles, the header tag glyph, category chips and glyph-only admin rows. The inline padding (`--icon-lead-space`) is unchanged.

### `alone()` marker

- **The mixin.** `alone()` sets `--icon-lead-alone: 1` on its slot. It is registered in `register` as a non-inherited `<integer>` with initial value 0, so a glyph inside does not inherit it.
- **The scanner** (`findLeadSlots` in `e2e/support/first-line.ts`) reads the marker from the slot's computed style. A slot whose marker is `1` must report `::before` `content: none` and `align-self: center`.
- **Slots without the marker** are checked as strut slots, as today. A slot whose strut was removed by something other than `alone()` therefore still fails on its cap height.

### Tests

- **`theme/icon-lead.spec.ts`** (compiled CSS):
  - the `@supports` block, with its `text-box` and block padding, is emitted for a `box()` that has text
  - no such block is emitted for one without text
  - `alone()` emits the marker
- **e2e, centring.** A tag pill's text cap middle sits within 0.25px of the pill's centre, in both themes at 100% and 150%. It goes next to the existing icon-lead e2e specs.
- **e2e, the guard proves itself.** A temporary override that makes one `alone()` slot keep its strut fails `icon-lead-slots.spec.ts`. That failure is quoted in the PR, then the override is removed.

### Docs

`docs/design-language.md`, "Icons beside text": one paragraph on the trim, and the marker replacing the documented ordering rule as the guard.

## Non-goals

- **`fixed-row()` and `first-line()` rows.** The same trim could centre them, but #2612 names `box()`. This is a possible follow-up.
- **Chromium's paint rounding.** The glyph's box sits on the text's cap middle within 0.15px at every step.
  - Chromium draws text on baselines snapped to whole CSS pixels, and that includes the glyph, which is text too. The letters and the glyph snap from their own boxes, so at some steps they round apart by up to about 1px.
  - WebKit keeps them together within 0.45px.
  - Layout can't remove this, and the trim neither causes nor fixes it.
- **Firefox.** No fallback beyond today's behaviour.

## Sign-off

Every classic and graphite `box()` row with text moves by up to about 1.2px. Lars signs off on before-and-after renders in both themes, at 100% and 150%, of:

- tag pills
- the tag picker
- an organise row
- the listen row
- a warning box

## Left to the builder

- Where the e2e centring assertion lives.
- The exact marker type, as long as it is not inherited.
