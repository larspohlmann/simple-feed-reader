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
  - Chrome 133+, Safari 18.2+ and Firefox 154+ all support it, so no `@supports` and no fallback.

Lars picked C.

A spike in Playwright Chromium on a tag pill, across all seven steps:

| | Text vs pill centre | Pill height |
|---|---|---|
| Classic | −0.04 to −0.15px | unchanged within 0.06px |
| Graphite | ≤0.01px | unchanged within 0.06px |

## Design

Simplicity rule (Lars): no rule may exist only to undo or out-rank another rule of the module.

### `box()` (`src/app/theme/_icon-lead.scss`)

When `$text` is given:

- **On the text:** `text-box: trim-both cap alphabetic`. The text's edges are now its cap top and its baseline.
- **On the row:** `padding: var(--icon-lead-space)` all round. The lead space is already `inset + (1lh - 1cap) / 2`, the distance from the edge to the cap. Before the trim that is the inline padding only, so the row's height is unchanged, one line or wrapped (only the first line's top and the last line's bottom are trimmed).
- **With `$slot-size`** (the listen row), the block padding is `max(var(--icon-lead-space), inset + ($slot-size - 1cap) / 2)`. This is today's `clearance()` measured against the trimmed text, so it is the same length.

Rows where `$text` is `null` keep today's padding: buttons, menu items, pill toggles, the header tag glyph, category chips and glyph-only admin rows. `clearance()` stays for `reader-panel`, which is no `box()`.

The trim says where the text sits in the row; the strut still says where the glyph sits against the text. They set different things, so neither overrides the other.

### Unified: every icon-lead text is trimmed (supersedes the `box()` padding above)

Lars, on the real render: a like count's thumb sat 1px above the star, bookmark and check beside it, and jumped as the sidebar width moved the row. That is the same off-centre text as #2612, in a `first-line()` row; it was identical on Strato. Ruling: "unify the rules".

- **One rule for every text the module names**, in `box()`, `first-line()` and `fixed-row()`: `text-box: trim-both cap alphabetic`, and a block margin that puts back exactly what the trim removed, measured in the text's own font.
  - `box()` and `first-line()`: `margin-block: calc((1lh - 1cap) / 2)`. Every row keeps its height, wrapped text included, and the text's cap centres where its line box centred.
  - `fixed-row()`: the text's margin was `(height - 1lh) / 2`; trimmed it is `(height - 1cap) / 2`, which is `space($height)`, one declaration.
- **`box()` goes back to today's padding**, `<block> var(--icon-lead-space)` with `clearance()` for a tall slot; the three-way padding of the first cut is deleted.
- **A row whose text is bare** (`$text: null`) is unchanged: the trim needs an element.
- **A trimmed text clips inline only.** Its ink rises above and falls below its box, so `overflow: hidden` on it cuts ascenders and descenders; use `overflow-x: clip`. A text that must clamp lines is reported to Lars, not worked around.
- **Measured on a like row** (classic, 100%, 2× density, shifted through eighths of a pixel): today the thumb paints 1px above the star at 7 of 8 offsets; trimmed, 0px at all 8.

### No `!important` race

- **Today.** The strut's `content` and `block-size` are `!important` (#2563), so `alone()` has to be `!important` too and wins only by coming later. No consumer sets a slot's `::before` or `block-size` (`vote-pill` uses `::after` on purpose), so the `!important`s guard against nothing.
- **Change.** Drop all three `!important`s. `alone()` still wins by order, as today. The guard against a lost strut or a lost `alone()` is the slot scanner (below), not specificity.

### One `margin-inline-end`

Today `first-line` sets the slot's `margin-inline-end: 0` and `$gap` overrides it with `lead-gap($gap)`. Set it once: `lead-gap($gap)` with a `$gap`, otherwise `0`.

### `alone()` marker

- **The mixin.** `alone()` sets `--icon-lead-alone: 1` on its slot. It is registered in `register` as a non-inherited `<integer>` with initial value 0, so a slot inside an alone slot (list actions use descendant selectors) does not inherit it.
- **The scanner** (`findLeadSlots` in `e2e/support/first-line.ts`) reads the marker from the slot's computed style. A slot whose marker is `1` must report `::before` `content: none` and `align-self: center`.
- **Slots without the marker** are checked as strut slots, as today. A strut dropped by anything other than `alone()` therefore fails on its cap height.

### Tests

- **`theme/icon-lead.spec.ts`** (compiled CSS):
  - a `box()` with text pads `var(--icon-lead-space)` all round and trims its text
  - one without text keeps today's padding and trims nothing
  - no `!important` remains in the module's output
  - `alone()` emits the marker
- **e2e, centring.** A tag pill's text cap middle sits within 0.25px of the pill's centre, in both themes at 100% and 150%. It goes next to the existing icon-lead e2e specs.
- **e2e, the guard proves itself.** A temporary override that makes one `alone()` slot keep its strut fails `icon-lead-slots.spec.ts`. That failure is quoted in the PR, then the override is removed.

### Docs

`docs/design-language.md`, the icon-lead section: one paragraph on the trim; the `!important` sentences go, and the marker and scanner replace them as the guard.

## Non-goals

- **Chromium's paint rounding.** The glyph's box sits on the text's cap middle within 0.15px at every step.
  - Chromium draws text on baselines snapped to whole CSS pixels, and that includes the glyph, which is text too. The letters and the glyph snap from their own boxes, so at some steps they round apart by up to about 1px.
  - WebKit keeps them together within 0.45px.
  - Layout can't remove this, and the trim neither causes nor fixes it.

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
