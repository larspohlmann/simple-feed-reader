# Design language

One vocabulary for the SPA: a token set, a small catalog of shared components, and
the conventions that keep new surfaces consistent with the ones already shipped.
Introduced by #126, which found the same list row implemented four different ways
and seven breakpoints where three were meant.

Everything here is enforced mechanically where it can be (Stylelint, via
`npm run check`) and written down where it cannot be. If a rule below looks
arbitrary, it is almost certainly recorded in [§6 Deliberate exceptions](#6-deliberate-exceptions)
or in a comment at the definition site — read that before changing it.

---

## 1. Tokens

All tokens are CSS custom properties declared in
`frontend/src/app/theme/tokens.scss`. Colour tokens are mode-dependent and come
from a theme's palette (`theme/themes/_graphite.scss`, `_classic.scss`);
everything below is mode-invariant and the same in every theme, except the
type tokens that [Themes](#themes) lists.

### Spacing

`--space-0` is a real half-step for tight gaps, not a stray. Anything off this
scale fails Stylelint outside `theme/` and `styles/`.

| Token | Value | For |
|---|---|---|
| `--space-0` | `2px` | hairline gaps — rail row gaps, icon-grid padding |
| `--space-1` | `4px` | label-to-control, icon-to-label |
| `--space-2` | `8px` | compact row padding-y, footer button gap |
| `--space-3` | `12px` | control padding-x, comfortable row padding-y |
| `--space-4` | `16px` | comfortable row padding-x, field bottom margin, `--bar-gap` |
| `--space-5` | `24px` | panel head/body/footer padding |
| `--space-6` | `32px` | section separation |
| `--space-7` | `48px` | page-level blocks |

### Radii

| Token | Value | For |
|---|---|---|
| `--radius-sm` | `4px` | an element nested inside an already-rounded container |
| `--radius` | `8px` | controls — buttons, inputs, selects, row hit areas |
| `--radius-lg` | `12px` | a large surface that carries content: card, dialog, panel |
| `--radius-pill` | `999px` | the shared pill ([`[appPill]`](#apppill)), and marks that are round: dots, discs, tracks, knobs |

The `lg` step is not invented. The magazine hero, the magazine source group, the
discover panel and the auth card each arrived at 12px independently.

### Structural sizing

| Token | Value | For |
|---|---|---|
| `--control-h` | `40px` | the height of a button, input or select |
| `--bar-h` | `56px` | **fallback** for the floating app bar's height; also the wide list toolbar band's height (#1749) |
| `--tap-target` | `44px` | the documented minimum touch target |
| `--corner-button-size` | `36px` | the disc of every button in the corner cluster (below); on a coarse pointer the hit area stays `--tap-target` (#1912) |
| `--focus-ring` | `1px solid` accent at 60%; `none` on a coarse pointer | the `outline` of every `:focus-visible` rule (#1723) |
| `--list-bar-h` | `0px` | the entry list's own bar; overwritten on its host once measured |
| `--reader-bar-h` | `0px` | the article's toolbar; overwritten on the reader view's host once measured |
| `--bar-gap` | `var(--space-4)` | breathing room between a floating bar and the content under it |
| `--magazine-measure` | `680px` | the magazine column's content measure. A token rather than a literal in `entry-list` because `<app-feed-intro>` needs the same width, and it cannot inherit it: the list's `.rows.magazine > *` rule carries the list's encapsulation attribute, while the block is created by the reader shell |
| `--reading-measure` | `720px` | the article column at the standard Article width |
| `--reading-measure-wide` | `960px` | the article column at wide, selected by `app-article-layer[data-reading-width]` |
| `--reading-picture-measure` | `1024px` | the widest a stretched body picture (`img.reader-fill`) grows at full; centred |
| `--footer-chip-name-max` | `24ch` | the feed name in an "Also in" / "Also covered by" footer chip, which ellipsises past it; the chip's `title` carries the full name (#2017) |
| `--mini-card-thumb-w` | `104px` | the picture width of a "more sources" mini card, at a 104 / 68 aspect ratio (#2055) |
| `--feed-logo-max-h` | `28px` | the ceiling for a feed's own logo in `<app-feed-intro>`; sized as a wordmark beside one line of text, not as a hero — a channel `<image>` is a brand logo on only about half the feeds that carry one, and the rest ship a favicon, a generic RSS glyph or an article photo |

**Article width** (Settings → Appearance, per account) has three steps, set on
`<app-article-layer data-reading-width>` so the sheet behind the article follows the
column: standard caps the column at `--reading-measure` (720px), wide at
`--reading-measure-wide` (960px), and full fills the reader pane and keeps its side
padding. At full, 16:9 media (embeds and the prose video) stop growing
where the whole frame fits the visible pane height and are centred, the lead image
never upscales past its own width, body pictures stop at 1024px, centred, and the cinema toggle is hidden, as every video is
already at cinema size.

**`--bar-h` is a fallback, not the height.** `ReaderShellComponent` measures the
real app bar at runtime and writes it to `--app-bar-h`. Every consumer must read
it as:

```scss
top: calc(var(--app-bar-h, var(--bar-h)) + var(--list-bar-h) + var(--bar-gap));
```

`--list-bar-h` is declared at `:root` with a `0px` default rather than written as
a `var()` fallback at each use site, so the `calc()` above reads as arithmetic.

### Sidebar geometry (#1749)

The grouped-card sidebar's own measures. The fixed ones sit on `:root`, not in the sidebar's stylesheet, because the CDK drag preview leaves the sidebar for `<body>` and still reads them; `--sidebar-label-x` is set inside the sidebar, where a row's font applies.

| Token | Value | For |
|---|---|---|
| `--sidebar-nav-w` | `316px` | the desktop card column; the column adds an 8px gutter each side (332px), `--space-3` each side (340px) under the airy style |
| `--sidebar-drawer-nav-w` | `336px` | the phone sheet's card column; with its 12/12/12/10 padding and right border the sheet is 359px, inside a 390pt iPhone |
| `--sidebar-row-h` | `36px` | a row straight on a card: a view or view head, a root tag |
| `--sidebar-sub-row-h` | `32px` | a section head, a row in a section (feeds, saved searches, a network's feeds), a child tag, a group's own feeds |
| `--sidebar-leaf-row-h` | `30px` | a child tag's feeds, inside its box; the "Show more" under saved searches, followed stories and a Favorites, Kept or Labels block (`<app-sidebar-show-more>`) |
| `--sidebar-slot` | `28px` | the ⋯ and chevron columns |
| `--sidebar-frame-h` | `36px` | the foot's stepper and segmented frames |
| `--sidebar-card-pad` | `calc(var(--space-1) + var(--space-0))` | a card's padding, a group's bottom padding, the inner box's right and bottom margin |
| `--sidebar-label-x` | `row.label-x($height, $lead)`: `height − 1cap + lead`, lead space + lead + gap | where a parent row's label starts, so a run stepped in under it starts there; registered, so it computes in that row's font. Set on the sidebar (a top-level row), a child tag's box and a network's rows |
| `--sidebar-handle-w` | `40px` | organise mode's drag handle column |
| `--drawer-shadow` | `6px 0 24px rgb(0 0 0 / 18%)` | the phone sheet's cast |
| `--drawer-scrim` | `rgb(0 0 0 / 32%)` light, `55%` dark | the backdrop behind the phone sheet |
| `--hidden-favicon-opacity` | `0.35` light, `0.55` dark | a hidden feed's greyed favicon |

Every row height is `--tap-target` on a coarse pointer. A row's left inset and its icon-to-name gap are both its lead space, `(row height − 1cap) / 2` on that row (`icon-lead.fixed-row` with `$gap`, #2558), and a section head takes its height through the same `row-box()` as a row, so a 36px row's lead sits a little further in than a 32px row's. Every gap after the name (count, ⋯, '+', bell) keeps the row's own gap, `--space-3` (`--space-3` + `--space-0` on a coarse pointer), so the right-hand columns do not move. In a network head with a fine pointer, the '+' and bell overlap by `--space-1` and the bell sits `--space-1` from the count, which leaves the name room beside a four-digit count.

### Icon sizes

Eight steps. The same tag glyph runs from a 12px pill to a 20px sidebar lead, and the sidebar's 28px buttons, its segmented controls and a child tag's lead carry an 18px glyph (#1749).

| Token | Value | Named size |
|---|---|---|
| `--icon-xs` | `12px` | `xs` |
| `--icon-sm` | `16px` | `sm` |
| `--icon-dense` | `18px` | `dense` |
| `--icon-md` | `20px` | `md` (default) |
| `--icon-lg` | `24px` | `lg` |
| `--icon-xl` | `32px` | `xl` (the big player's skip glyphs) |
| `--icon-2xl` | `36px` | `2xl` (the big player's play glyph) |
| `--icon-3xl` | `48px` | `3xl` (the glyph over an answer that fills its surface, as in `<app-no-feed-answer>`) |
| — | `0.85em` | `text` |

Never write these directly in a component if an `<app-icon>` / `<app-tag-glyph>`
`size` input will do: `ICON_SIZE_TOKEN` in `shared/icon/icon.component.ts` maps
the named size onto the token, so no consumer writes a px.

**`text` is not a step on the scale.** It means "match the text you sit in", and
it is the right choice for any icon inline in a line of copy — the open-in-new
after a link, the glyph inside a tag pill. Such an icon has to agree with the
surrounding type, not with the scale, and it must keep agreeing when that type
changes. Snapping these to the nearest step is what made both of them look
oversized during #126: the open-in-new went 14px → 16px next to 13px text, and
the pill glyph held at 12px while `--fs-xs` pulled the pill's own text to 11px.

It resolves to **`0.85em`, not `1em`**, and that is deliberate. A Material
Symbol fills its em box; the lowercase text beside it reaches barely half of it.
Matching the two font sizes numerically still leaves the glyph looking about
twice the weight of the letters, so matching what the eye sees means going
under. Note this makes inline icons smaller than they were before #126 — the
open-in-new was 14px on 13px text on `develop`, i.e. already above `1em`.

The rule: **an icon inside a run of text uses `text`; a standalone icon — a
button's glyph, a list row's lead, a rail item — uses a step on the scale.**

#### Icon lead

An icon in front of text that can wrap hangs on the text's first line: its centre sits on the first
line's cap middle, one line or five (#2558). `theme/_icon-lead.scss` is the one place:

- `first-line($slot, $text)` on the row: the slot and the named text share a baseline, and the slot's
  baseline is the bottom of a zero-width `1cap` strut centred in it, so the glyph centres on the cap
  middle whatever the engine rounds. The row's other items centre on it;
  one that should not (a column that stays at the top) says `align-self: start`. The slot gives up its
  own end margin. The slot must share a flex line with its text, in a row direction. Bare text (a
  chip's label, an `<app-button>`'s projected text), a form field and a text the trim cannot serve have
  no selector: `$text: null` lines the whole row up on the baseline instead. The trim cannot serve a
  text whose first or last line is clamped (the trim cuts the clamped line's ink), a flex or grid box
  (the trim does not reach into it, but the margin still applies), or one whose first or last line is
  set in a different font from the text element (the margin is measured in the element's font, the trim
  in the line's, so the row's height moves).
- **Every named text is trimmed** to its cap and baseline (`text-box: trim-both cap alphabetic`) and gets
  what the trim took back as block margin, `(1lh - 1cap) / 2`, measured in its own font (#2612): its cap
  centres where its line box did, and the row keeps its height. The text must be a block the trim reaches
  (not a flex or grid box; space its children with margins), and it clips only inline
  (`overflow-x: clip`): `overflow: hidden` would cut the ascenders and descenders that leave the cap box.
  A text that sets its own block margin would undo the half-leading.
- `box($inset, $slot, $text)`: a boxed note or the shared pill, whose block padding is `$inset` (a bare `0` is
  fine); its side padding and icon gap are one lead space, `lead-space($inset)` = `$inset + (1lh - 1cap) / 2`,
  declared on the row as `--icon-lead-space`. With `$gap:` when items follow the text: only the icon gets
  the lead space (`lead-gap($gap)` is its end margin), the rest stay `$gap` apart.
- An icon taller than the line keeps its clearance: `box` takes its size as `$slot-size:`, and a row outside
  it pads with `clearance($inset, $size)`; one line is then the icon plus the inset twice.
- `fixed-row($height, $slot, $text)`: a row or chip whose height is set, not grown by its text (a
  sidebar row, a min-height chip); side padding and gap are `space($height)` = `($height - 1cap) / 2`
  (`fixed-lead-space($height)` declares it alone), and the trimmed text's block margin is `space($height)`,
  so its cap centres in the row. A `first-line()` row at least `$height` tall (a head beside taller
  buttons) passes `$height` as its third argument for the same margin. `$gap:` as for `box`. The sidebar's `label-x`
  derives where a row's label starts from the same `space()`.
- `centred-line`: a row with a min-height that wraps keeps its single line centred in it.
- `alone($slot)`: a glyph with no text beside it (an icon-only button) takes its own box back, centred,
  with no lead space after it, and marks its slot `--icon-lead-alone: 1`. In an `<app-button>` or a pill
  it carries `class="alone"`. Include it after the row's mixin, with a selector at least as specific.
- A slot has no height in the line. One that paints a box of its own (a logo, a chip, a wrapper holding a
  glyph and its badge) publishes that box's height as `--icon-lead-self` on itself (`self-sized($size)` for a
  host sized by it, `padded-slot($size, $padding)` for a chip round a glyph): the slot keeps the box
  and cancels it with a negative block margin. The property is registered and not inherited, so a wrapper
  sets it beside its glyph's; a consumer that resizes such a host sets the property, not `width`/`height`.
  The vote pill's arrows are the exception: a hit area that sizes the pill keeps `block-size: auto`.
- A slot's host spaces its own children with margins, not `gap`: the cap strut is a flex item too.
- Recorded example: the comment byline's actions would make the row taller than its first line, so they
  hold `block-size: 1lh` and the baseline group and the centred items stay on one line.
- A menu's own items (a title, a note, a quote hint, a rule) start on the rows' icon edge: the menu declares
  `--icon-lead-space` where the row font applies (`menu-items.menu-lead-space`) and they read it.
- A trailing icon (a chevron after a label) is not a lead: it keeps the row's gap token. In an
  `<app-button>` it carries `class="trailing"`.
- The **row carries the first line's** `font-size`, `font-family` and `line-height`, and restates them on
  any child that sets its own: `1lh` and `1cap` are measured on the row. That is the known cost: the row's
  other children inherit the first line's font and restate their own `line-height`.
- The cap reaches the slot as `--icon-lead-cap`, a registered `<length>` (`icon-lead.register` in
  `styles.scss`, each through `register-length($name, $inherits)`); unregistered, the slot's own font would
  resolve `1cap`. A slot projected from outside needs `::ng-deep`.

`e2e/icon-lead-first-line.spec.ts` pins it: icon centre within 0.5px of the first line's cap middle, and
a painted glyph inside its control. `e2e/icon-lead-slots.spec.ts` finds every slot by its strut rule, on a
fine and a coarse pointer: a slot marked `--icon-lead-alone` must drop its strut, every other keeps its cap
strut, each surface names the slots it must show, and every trimmed text must be a block (not a flex or
grid box) with `overflow-y: visible`. `e2e/icon-lead-text-trim.spec.ts` pins a trimmed text's cap on its
row's centre or level with its neighbour (a tag pill, the like row against the star, a discover head
against its buttons), the row's height at its untrimmed one, and a long name still truncating.
`e2e/sidebar-lead-space.spec.ts` pins the sidebar's lead spaces and its exclusion markers.

Not part of it: the feed-intro logo, favicons inside a run of text, the story-sources thumbnail tile, the
error banner and the article byline favicon.

### Row density

Two named pairs. Every list, rail and picker row derives its padding from one of
them — that is what keeps the picker and the reader's lists from drifting apart
again.

| Token | Value | |
|---|---|---|
| `--row-pad-y` | `var(--space-2)` | **compact** |
| `--row-pad-x` | `var(--space-3)` | |
| `--row-pad-comfy-y` | `var(--space-3)` | **comfortable** |
| `--row-pad-comfy-x` | `var(--space-4)` | |

**Compact** — navigation rails, row menus, sidebar entries:
surfaces where scanning many items at once matters more than breathing room.
In use by `discover/category-rail`, the `reader/sidebar` row menu,
`admin/admin-catalog`. The sidebar's rows
themselves are fixed heights since #1749 (see §3 *Sidebar cards*).

**Comfortable** — the primary content lists a reader actually reads, and the
settings/admin rows that carry a control per line. In use by
`reader/entry-row`, `settings/organise-feed-row`, `admin/admin-users`. The reader's
entry list is the standard the picker was measured against in #126, so it is the
one that must never get tighter.

### Type

| Token | Value | For |
|---|---|---|
| `--font-text` | `'Inrond Soft', system-ui, -apple-system, 'Segoe UI', roboto, sans-serif` | the app's one family; theme-owned, classic sets its own (see [Themes](#themes)) |
| `--fs-xs` | `11px` | badges, counts |
| `--fs-sm` | `13px` | secondary text, dense rows, `size="sm"` buttons |
| `--fs-dense` | `14px` | the sidebar's nested rows and its row menu (#1749) |
| `--fs-base` | `15px` | UI chrome — the `body` size |
| `--fs-read` | `16px` | **article body** |
| `--fs-lg` | `18px` | panel and section headings |
| `--fs-title-sm` | `20px` | the smallest step of a long title on a trending story header, hero, backdrop or link cover (`[appFitTitle]`, #3287) |
| `--fs-title` | `22px` | the step above it (#3287) |
| `--fs-xl` | `24px` | page titles |
| `--fs-2xl` | `28px` | the trending story header, a step above every article title (#3093) until a long title steps it down (#3287) |
| `--lh-tight` | `1.25` | headings |
| `--lh-normal` | `1.5` | body copy |

A component never names a family: `src/styles/_base.scss` sets `font-family: var(--font-text)` on `body` and everything inherits it.
The `--fs-*` values live in `theme/_type-scale.scss`; `text-scaled` containers multiply them (see *Text-size control*).

**`--fs-read` is deliberately a step above `--fs-base`.** Long-form reading wants
more than UI chrome does. Article headings size in `em` against it, so changing
this one value rescales the whole article.

**`overflow-wrap: anywhere` is set on `body` and inherited everywhere**
(`src/styles/_base.scss`). Feed text is arbitrary — a title can be an
80-character compound noun, a summary a base64 id — and at the CSS default such
a token may not break at all, so it paints straight out of its card and off the
screen (#292). Do not repeat the declaration in a component; two components had
already patched themselves that way and every other block had not, which is how
the bug survived. A surface that must hold one line says so with
`white-space: nowrap` (the magazine kicker line, the sidebar rows), and the
inherited rule is inert there.

### Themes

Two themes, named in `theme/themes/registry.ts`: `graphite` (the default) and `classic` (warm paper, set in
Literata). The account's preference `theme` carries the name; `sfr.themeName` caches it per device so the
first frame is painted before the account answers; `<html>` carries it as `data-theme-name`, absent for
graphite. `data-theme` and `sfr.theme` keep meaning the mode (light / dark), so a theme is a palette per mode:
`:root[data-theme-name='classic'][data-theme='light']` and `…='dark'`, and the brightness steps repeat under
the same selector.

**A theme lives in `src/app/theme/**`, `src/styles/**`, the inline script in `index.html` and the theme-name
service, and nowhere else.** No component, template or service branches on a theme's name, and no rule uses
`!important` to win against one. A surface that differs per theme reads a token.

Classic sets eight type tokens in `:root[data-theme-name='classic']` (`theme/tokens.scss`). A consumer reads
`var(--token, literal)` with the literal graphite renders today, so graphite defines none of them and the
fallback is the only value it ever sees. A new consumer keeps that shape; a token a theme sets is declared in
no other block. A sidebar count needs no token: Literata's default figures are lining, and graphite's
`tabular-nums` turns on the face's `tnum`, so the counts align in both themes.

| Token | Classic | Fallback | For |
|---|---|---|---|
| `--title-weight` | `600` | the weight `type.headline()` is given | entry and article titles, the Trending story headline and the comments heading (`theme/_type.scss:4`) |
| `--title-tracking` | `0.004em` | `normal` | the same mixin (`theme/_type.scss:6`) |
| `--title-lh` | `1.34` | the line height `type.headline()` is given | the same mixin (`theme/_type.scss:5`) and the Trending story headline (`story-headline.component.scss:11`) |
| `--summary-lh` | `1.55` | the line height `type.summary()` is given, `1.5` or `1.4` per surface | a summary line, through `type.summary()` (`theme/_type.scss:10`): the row's snippet (`reader/list/entry-row/entry-row.component.scss`), the dek of a magazine card (`_magazine-card.scss`), the hero, split and thumb (`entry-hero`, `entry-split`, `entry-thumb` component styles) |
| `--text-tracking` | `0.014em` | `normal` | the body text's letter spacing (`styles/_base.scss:4`); a pill does not take it |
| `--read-heading-weight` | `650` | `650` | the article's headings (`article-content.component.scss:30`) |
| `--app-name-weight` | `700` | `700` | the app name in the header (`reader/shell/header/reader-header.component.scss:84`) |
| `--app-name-size` | `1.2em` | `1em` | the same (`reader-header.component.scss:83`) |

Classic's `--font-text` is `'Literata Classic', georgia, serif`. The family is Literata, self-hosted
(OFL-1.1, `public/fonts/OFL.txt`) in six woff2 files in `public/fonts/`: Latin, Latin Extended and Vietnamese, roman
and italic, declared in `theme/_fonts.scss`. Safari supports neither `size-adjust` nor the `*-override`
descriptors, so the size and the line metrics are corrected in the files, not in CSS. The files are requested
only when classic is on: nothing else names the family, and the inline script preloads the Latin roman file
for a cached classic. No request goes to another origin.

Graphite's `--font-text` is `'Inrond Soft'` over the system stack: Inrond 1.0 (Inter 4.1 with a roundness
axis) frozen at ROND 50, self-hosted (OFL-1.1, `public/fonts/OFL-inrond.txt`) as the release's own six subset
files, copied unchanged, and declared in `theme/_fonts.scss`. The inline script preloads its Latin roman file
whenever classic is not cached. The size and alignment notes below were measured against the system face and
predate it (#2719).

- **Size.** Classic's text has an x-height of 0.5em (7.5px on a 15px line; the italic's is about 0.514em),
  flat across Literata's optical sizes: `X_HEIGHT_TARGET = 0.5`, `ASCENT = 0.974`, `DESCENT = 0.23`.
- **Descenders.** Literata's g, j, p, q and y reach about 0.227em below the baseline, more than a line height
  under about 1.2 leaves below it. A one-line box that ellipsises therefore clips sideways only
  (`overflow: clip visible`, as the list header's title does), so the tail is never cut;
  `e2e/classic-theme.spec.ts` checks the room under that title.
- **Reference platform.** Apple's system face (macOS, iOS). Another platform's system face sits elsewhere
  against Literata, and the alignment below is measured on Apple's only.
- **Bound.** An icon in front of text sits with its centre on the first line's cap middle (see Icon
  lead), in both themes; the same goes for the tag pill, the vote pill, Reply, "Add comment" and a sidebar
  row. Literata's x-height centre sits within 0.1px of graphite's against the icon in Chromium and WebKit
  (`measure-metrics.mjs`); the icon is seated on the text's baseline, so the face's line metrics set it.
- **Rebuilding.** `frontend/scripts/fonts/README.md` holds the constants, the build command and the
  measuring script; the files are rebuilt, never edited.
- **URLs are relative.** `_fonts.scss` and the preload say `fonts/…`, not `/fonts/…`, because the `strato`
  build runs under the base `/reader/`. One wildcard per family, `fonts/literata-classic-*.woff2` and
  `fonts/inrond-soft-*.woff2`, under `externalDependencies` in `angular.json` keeps the bundler off them, so a
  new file under either name needs no edit there.

### Breakpoints

Three steps only. The seven values that existed before (560/720/800/820/899/900/960)
were drift, not intent.

| Variable | Value | Meaning |
|---|---|---|
| `bp.$bp-sm` | `560px` | phone |
| `bp.$bp-md` | `720px` | small tablet, phone landscape |
| `bp.$bp-lg` | `900px` | desktop layout switch |

**These are SCSS variables, not custom properties, and that is not an oversight.**
`@media` cannot read custom properties: `@media (width <= var(--bp-md))` is not
an error, it simply never matches — the media query is silently dead and the
mobile layout never appears. So the breakpoints live in a SCSS partial and are
resolved at build time.

Usage — `@use` the partial with the relative path from the stylesheet:

```scss
@use '../../theme/breakpoints' as bp;

@media (width <= bp.$bp-md) {
  :host { display: none; }
}
```

Stylelint's `media-feature-name-unit-allowed-list: { "width": [] }` forbids any
unit inside a `width` media feature, so a literal `@media (width <= 720px)` is a
lint failure. The variable is the only way through.

`@container` queries take their thresholds from `_breakpoints.scss` too:
Stylelint's media-feature rules do not walk `@container`, so a literal there
lints clean but is exactly the drift the rule exists to prevent.

**The list header's compact form is container-driven (#1127).** `.list-header` is
the `list-header` inline-size container; its compact form keys to
`bp.$container-list-header-compact`, so a narrow split column gets the same icon
form as a phone. A rule for a list-header action goes in that `@container`, not
in a viewport `@media`. Every `appListAction` switches form together — all
labelled in the wide form, all icon-only in the compact form, no per-action
short label or opt-out (the global rule lives in
`frontend/src/styles/_list-action.scss`). The article bar follows the same rule
(#3310): every `appListAction` in it goes icon-only when the `article-page`
container is at or below `bp.$container-article-bar-compact`, and carries a
`title` beside its `aria-label`, since a desktop pane can be that narrow too. Where
Find feeds joins an entry's bar, Share leaves the bar at or below
`bp.$container-article-bar-seven-icons`, while the corner's Share disc stays. Only the
article footer's follow-story bell (`app-related-story-follow`) keeps a per-action
`mobile-icon-only` modifier and a viewport `@media`. Dart
Sass does not resolve a variable inside an `@container` prelude — interpolate
it: `@container list-header (width <= #{bp.$container-list-header-compact})`. A
bare `bp.$…` compiles to an invalid condition that silently never matches
(#1132). Stylelint's local/no-bare-variable-in-container-prelude rejects the
bare form.

**The reader drawer's 720px boundary is class-driven, not media-driven.**
`LayoutService.NARROW_QUERY` is its single declaration; the shell binds
`.is-narrow` from that signal and `reader-shell.component.scss` keys the drawer
rules to the class. Do not add a `bp.$bp-md` media block for the drawer — that
would restore the two-sources drift #185 removed. `bp.$bp-*` remains correct
for purely presentational media queries that have no TS twin.

### Utility classes

Global, non-token CSS declared in `frontend/src/app/theme/_utilities.scss`
(`@use`d once from `src/styles.scss`, so it applies everywhere) rather than in
any one component's stylesheet.

| Class | For |
|---|---|
| `.sr-only` | Visually hides an element while keeping it in the accessibility tree — for a label assistive tech must expose that has no visible slot of its own (e.g. the saved-search row's whole-word marker: `<span class="sr-only">Whole words</span>` beside its `aria-hidden` short badge). `aria-label`/`title` on a plain element are not a substitute: ARIA forbids naming a `role=generic` node, so most screen readers ignore both attributes on a bare `<span>`/`<div>`. |

### Media scrim

`--media-scrim` / `--on-media-scrim` (`theme/tokens.scss`) are the background and text colour of a label laid over a picture, whose colours are the picture's, not the theme's: the Short badge and the reader's play glyph.

`--photo-ink` / `--on-photo-ink` are the ink and the text colour of a magazine card whose picture fills it (Backdrop and Link cover, §5). The ink is a neutral near-black in every theme (#3174, #3180): a tinted one shows as a colour cast over the picture, and pure black hides too much of it. `--on-photo-ink` follows the theme at every brightness step (#3184, #3186): `--text-primary` in dark, the page background `--surface-0` in light, whose own text is near-black. It keeps 4.5:1 over a pure white picture at the default brightness and above; dimming eases it, like the text on the page (`e2e/magazine-backdrop.spec.ts`). `--on-photo-accent` and `--on-photo-focus-ring` are its accent tint and focus ring; the ring is `none` on a coarse pointer too. `--on-photo-warning` is the amber of a rising post's time there (#3306): it keeps the lightness of `--on-photo-ink` and takes only chroma and hue of its own, so it stays about as readable as the text at every step.

`--lightbox-scrim` (`rgb(0 0 0 / 92%)`) is the image lightbox's backdrop: near-black in every theme, with the page faintly visible behind it.

### Lightbox (#2710)

`ImageLightbox` (`shared/lightbox/`) opens PhotoSwipe over the app. It opens from a body picture marked `.lightbox-picture` (zoom-in cursor), the lead image, and an article-view post's media; every picture of the surface is one gallery.

Its look is global, in `styles/_lightbox.scss` (PhotoSwipe's own stylesheet is `@use`d from `styles.scss`), because PhotoSwipe builds its DOM outside any component. Everything hangs on the `.app-lightbox` main class and uses tokens only.

| Part | Rule |
|---|---|
| Backdrop | `--pswp-bg: var(--lightbox-scrim)`, fully opaque (`bgOpacity: 1`) |
| Arrows | Round `--tap-target` buttons on `--media-scrim`, `--on-media-scrim` glyph, on the edges at the viewport's vertical middle, which is also every picture's, on touch screens too (PhotoSwipe hides them there). Hidden on a single picture and on the first/last (no loop) |
| Close, zoom | Top right, `--tap-target` square; zoom shows only when the picture can zoom and swaps to zoom-out while zoomed in |
| Position | Top left, `--fs-sm`, "2 / 5" visible and "Picture 2 of 5" as the accessible label of a `role="status"` element; absent on a single picture |
| Caption | Centred under the picture, at most `60rem` wide and never closer than `--space-4` to either viewport edge, `--on-media-scrim` text, at most seven whole lines and a fifth of the viewport, then it scrolls; it never covers the picture. `paddingFn` reserves the slide's caption height, measured off-screen, below the picture and above it, so every picture is centred at the same height and neither it nor the arrows jump between slides (#2993). Zoomed past fit, or empty, it is hidden (`.hidden`) |

Labels come from the `lightbox.*` translation keys.

### Brightness steps (#832)

`<html>` carries `data-brightness` next to `data-theme`: dark spans `-3`…`3`
(0 today), light spans `-6`…`0` (0 the brightest — light panels start at full
brightness, so light only dims). Step 0 is the active theme's palette
(`themes/_graphite.scss`, `_classic.scss`) verbatim; every other step is derived at build time by
`theme/_brightness.scss` and emitted as its own `:root[data-theme][data-brightness]`
block, repeated under `[data-theme-name='classic']` for classic. A step is a lightness dial over three planes, each moving in OKLCH with
hue and chroma kept: **surfaces** (canvas, panels, borders, soft status
backgrounds) scale multiplicatively, fast when dimming and gently when
brightening; **colours** (accent, status hues, on-accent, and the network brand
marks `--brand-bluesky`/`--brand-mastodon`, #2569) scale at a gentler
rate so they stay themselves and only soften; **text** interpolates toward an
extreme, black when dimming and white when brightening (light reaches black
at `-3`, halfway down, or its text reads lighter as the surface sinks, #2565;
dark stays short of black so text holds up as the surface sinks, and reaches
white at `+3`). Contrast eases as you
dim instead of being pinned. `--media-brightness` is per mode (#1691): light
has none at and above the default and `0.92…0.52` (8 % per step) when dimming;
dark rests at `0.85` at every step and dims 20 % per step to `0.25`, or a white
picture outshines the dimmed text. One guarded rule in `styles/_base.scss`
applies it as a `filter` to `img`, `video` and `iframe`, and squared to `audio`,
whose light native chrome must recede harder than a photo. Dimming steps scale
`--on-media-scrim` by the same factor, so a label over a picture (Open in reader,
the Short badge) dims with it (#2622). Dimming steps also
emit `--user-colour-brightness` (8 % per step, both themes) for any element
carrying `.user-colour` (an inline colour the palette cannot reach, e.g. a tag
glyph). To retune, edit the rate constants and `$ranges`
(the Sass mirror of `brightness.ts`) in `_brightness.scss`; never hand-tune a
step block. Each step also emits `--rim-light`, white scaled like a surface, so
the [glass rim](#glass-rim-1402) highlight dims with the panels.

### Glass rim (#1402)

Every full border — all four sides — is a Liquid Glass rim: a 1px border
painted as a 135° gradient over its base colour, brightest at the top-left
corner, a fainter glint at the bottom-right, a hair darker at the other two.
Single-side dividers stay flat.

**Tune it in one place: `theme/_glass-rim.scss`.** Its knobs — `$strength`,
`$control-boost`, `$faint-ratio`, the per-mode `$modes` amounts and the gradient
geometry (`$angle`, `$base-from`, `$shade-at`, `$base-to`) — derive every token
at build time; `tokens.scss` only calls `glass-rim.tokens(light)`,
`glass-rim.tokens(dark)` and `glass-rim.gradients()`. Never hand-edit one of
the tokens below.

| Token | Derivation |
|---|---|
| `--rim-light` | the highlight colour: white at step 0; each brightness step scales it like a surface, so the highlight dims with the panels (in light it equals `--surface-1` at every step) |
| `--rim-glint` | the mode's glint × `$strength`, mixed toward `--rim-light` at the top-left |
| `--rim-glint-faint` | `--rim-glint` × `$faint-ratio`, toward `--rim-light` at the bottom-right |
| `--rim-shade` | the mode's shade × `$strength`, toward black at the middle stop |
| `--rim-control-*` | each of the three amounts × `$control-boost` |
| `--rim-gradient`, `--rim-control-gradient` | the painted gradient of each tier, built from the amounts above and `--rim-base` |

Each amount is rounded to one decimal and mixed with `color-mix(in oklab, …)`
from the element's own border colour, so the brightness steps carry over.

**The gradient is declared once.** `glass-rim.gradients()` emits a single
`:where(*) { --rim-gradient: …; --rim-control-gradient: … }` rule (zero
specificity, from `tokens.scss`), so every element resolves `var(--rim-base)`
against its own value; `filled` and `ring` only paint
`var(--rim[-control]-gradient)`. A copy of the gradient at every site blew the
component-style budget. Never declare the gradient in a component — set
`--rim-base` and let the global rule resolve it.

**Two tiers.** `surface` (the default): magazine cards, source groups, settings
cards and panels, popovers and menus, dialogs (shadow unchanged), toasts, article
boxes, tiles, list containers. `control`: bordered buttons, inputs, selects and
textareas, the search field, icon buttons and glyph boxes, pills, badges,
unread dots, segmented frames — a small element shows the same
shift over a few pixels, so it carries `$control-boost` times the amount. When
in doubt, an element at or below control height is a `control`.

**The gel is not a rim.** A round, accent-filled primary button — the audio
players' play/pause — takes `glossy.gel` (`theme/_glossy.scss`, #1845) instead:
no border, lit from straight above with a soft top highlight and shaded inside at
the bottom. A 135° rim on a circle read as a lopsided outline (#1843).

**Two mixins.**

| Mixin | For | Where in the rule |
|---|---|---|
| `glass-rim.filled($fill, $base: var(--border), $tier: surface)` | an element with a solid fill: the fill rides the padding box, the rim the border box beneath it | first |
| `glass-rim.ring($base: var(--border), $tier: surface)` | a see-through element: an `::after` paints the rim, clipped by `background-clip: border-area` — a mask only where that is missing, as iOS WebKit drops masks while scrolling (#2638) | last (it nests `&::after`) |

`ring` sets `position: relative` and owns `::after`, so its host must not be
`overflow: hidden` (the ring sits in the border area and would be clipped) or
need an `::after` of its own. A clipped see-through element takes `filled` with
the fill of the surface it sits on (organise's `.seg`, add-feed's
`.preview-rows`), and so does an `<input>`, which renders no `::after` (the
colour field's `.picker`, the global field rule). `<app-segmented-choice>` sits on
varying surfaces, so it dropped its clip and rounds its end buttons instead; it also drops the
host border, so the rim paints over the fill and no gap opens at fractional zoom (#2985). An
element with a translucent fill or border (the loading card's fill, the toast's
40%-accent border) rings too: under `filled` the rim layer would show through a
translucent fill.

**States set the variables, never the properties.** Hover, focus, error and
selected states write `--rim-base` (the border colour) or `--rim-fill` (the
fill). A `background` on a `filled` element replaces the rim and leaves a
transparent border; a `border-color` paints it flat. A component tunes a
field's (input, select, textarea) resting border through `--field-rim-base`,
never `--rim-base`: the global field rule maps it, so `:focus` and
`[aria-invalid]` still win. A component never sets a select's `background` or
`padding`: the global rule draws its token-coloured chevron as `glass-rim.layers`
overlays inset by `--select-inset`, so it tunes that and `--field-rim-base`.

**Stays flat:** single-side dividers; solid-filled buttons —
`<app-button>`'s `primary`, `danger` and `ghost`, add-feed's `.subscribe`
(their own `background` and `border-color` replace the rim); a pill whose tone
draws no rim ([`[appPill]`](#apppill)); the sidebar dropzone's dashed hint and the
tag picker's dashed suggestion pills;
the colour field's `.swatch` and the about chart's `.chart-marker` (2px rings).

**Magazine.** Blocks and source groups share `magazine-card.chrome`
(`reader/list/magazine/_magazine-card.scss`). Airy stays borderless:
`--card-border-width: 0` drops the border and `--card-bg: none` invalidates the
cards' whole background, rim included — `transparent` would let the rim fill
the card. With no card rim left, airy's hero, wide, split and thumb images
carry the boxed card's rim themselves (`magazine-card.image-rim`).
The trending story header is a section front in both magazines, in the list and
on the story page (`story-card.front`, #3082, #3094, #3096): the glyph centred on
a hairline, a centred `--fs-2xl` title (midway to `--fs-xl` on a phone, still
above the hero) and dates, a synopsis centred like the story page's when
expanded (#3106), and the counts and actions on one centred line. A title that
would take more than three lines steps down to `--fs-xl`, to `--fs-title` and at
last to `--fs-title-sm`, where it wraps on, uncut ([`[appFitTitle]`](#appfittitle-sharedfit-title-3287)). A rising
story wears a filled `--warning` flame in place of its glyph, in every
layout and on the story's own page (#3306), with "Rising" as its tooltip (#3279),
and says why right after its sources: "+4 in 2 h" in the flame's `--warning`,
the sources first seen in the last 2 hours, its tooltip the full sentence (#3287). On the story's own page every
post from those 2 hours shows its time in `--warning` too, in the list row and on every magazine card
(`injectIsRisingPost`, #3306), judged by the effective date the count uses, not the published one; source,
separator and unread dot keep their colours. In every layout the counts and the
actions share one line, also once a follow adds the envelope: where they do not fit,
"Last 24 h:" shortens to "24h" (#3279), and where that is not enough, sources and
shares keep only glyph and number, and at last "24h" goes too (#3287). "+4 in 2 h"
always keeps its words. In the list layout on a narrow phone a followed
rising story with three-digit counts still wraps. Trending is
planned with `keepsOrder` (#3287), so a small picture gets a smaller block and never costs a
story its place. Airy
(`front('.airy')`) draws no card: an `--airy-rule` line takes the block
divider's place, the synopsis is italic, Hide, Follow and the digest envelope
are bare, and a `--surface-0` band crosses the sheet between two stories
(#3091). Boxed
(`front(':not(.airy)')`) keeps a card in `--card-bg` with tighter title tracking;
in the list it is the head of its first article card: `magazine-block` sets
`--card-radius-top: 0` and `--card-lead` on that card, so its top edge is the
hairline and a text-first block (`magazine-card.padding`) opens with
`--card-lead` more. Hero and wide start with their image and take no lead.
Every chrome block takes its states from `magazine-card.card-states`: the
hover rim, the title's hover underline and a
post's `.title.post`. The underline is `magazine-card.opener-hover`, on quote's
pull quote instead of a title, and compact includes it beside its hover background;
it marks what a click on the card opens, so it stays off while the pointer is on a
link or button inside the card (#3272). Every block and the list row open their entry through `[appOpensEntry]`
(`reader/list/opens-entry.directive.ts`).
Every list title, thread reply and quoted post renders its words through `<app-social-text>`
(`reader/social-text/`): a hashtag or mention reads `--text-muted`, so the sentence leads.

**Admin.** Stylesheets under `app/admin/` and `app/settings/admin/` keep their
flat borders; shared components rendered there carry the rim.

**Enforced** by `theme/glass-rim-coverage.spec.ts` (Jest, part of
`npm run check`): it fails, naming `file:line [selector]`, on any
`border: <n>px solid …` outside admin. Each exception is listed in its `EXEMPT`
array with a reason.

### Motion (#2927)

Motion that brings something to rest runs on one spring, `spring(380, 26)`
(stiffness 380, damping 26, mass 1: about 6 % overshoot), sampled into a CSS
`linear()` curve:

| Token | Value |
|---|---|
| `--spring` | the `linear()` curve |
| `--spring-duration` | `0.53s`, the time the spring takes to settle |

Use them together: `transform var(--spring-duration) var(--spring)`.

A panel sliding in across the screen (the article, story and linked-article overlays, and the
narrow sidebar drawer as it opens) takes the firmer `--spring-panel` / `--spring-panel-duration`
instead: `spring(700, 40)`, 2.7 % overshoot, settled in `0.32s` (#2963, #2966). The 6 % of
`--spring` carries a full screen width about 23px too far on a phone.

- **Springs:** entrances and settles: panels sliding in (article, story, linked
  article, action sheet, big player, the narrow sidebar drawer as it opens), the corner
  buttons appearing, the toggle knob, the disclosure chevron, the stepper fill, a dropped
  drag row, the pull-to-refresh rows and tray returning to rest or settling open (#2938).
- **A gap closing glides on the glide spring (#2948, #2966).** A row leaving a saved view fades
  out (`row-leave`, opacity only), then `closeLeavingGaps()` collapses its slot in one
  layout (`.collapsed`) and glides the rows below up from where they were on the firmer
  `--spring-glide` (`spring(1400, 60)`, 1.5 %, `0.24s`): one transform, no per-frame
  layout. Never animate the slot's height or the magazine's gap; that relayouts the whole list each frame and stalls between the
  collapse and the spring (the #2941 settle did both).
- **A hidden Trending story can be taken back (#3192).** `<app-hidden-story-placeholder>` ("Story hidden", Undo)
  gets a slot of its own before the leaving card's, stays 6 seconds, then leaves by the same
  fade and glide. Each hidden story has its own; a list reload drops them. It wears the toast's
  accent rim over `--accent-soft`, so it reads as a notice and not as content; in airy it lies on
  the `--surface-0` band between two stories, `--space-3` clear of both edges.
- **The loading overlay's card grows in on the spring (#2943),** from `scale(0.2)`,
  overshooting before it settles, and shrinks back on a plain ease as its veil fades out.
  The card centres in the visible stretch between the consumer's chrome, not in the host:
  a host over a page that scrolls runs the page's length, so a sticky `.stage` holds the
  card, clear of `--loading-overlay-top` and `--loading-overlay-bottom` (#2963). A list
  insets it at `list-chrome.$header-edge`, the header's current lower edge, not
  `$header-clear`, which reserves the tallest header and left the card low on a scrolled phone.
- **A smooth jump runs into the spring as one motion (#2932, #2935, #2970):** back to top, the new posts pill (#3328), a
  contents or related-articles jump in an article, a category jump on Discover. `SpringJump`
  (`shared/scroll-host/spring-jump.service.ts`, provided by the component that jumps) drives the
  scroll itself, 0.3 to 0.6s by distance, and arrives at the speed `--spring-impulse` launches
  with; the content then dips by `--space-5`, the way it was travelling, and returns to where it
  began. A short jump arrives slower and dips less. Never pair the spring with the browser's
  native smooth scroll: that brakes to a stop, so the dip reads as a kick. Wheel, pointer or key
  input stops the jump.
- **Does not spring:** exits (a leaving panel or row must not bounce itself, and the
  list's close animations are timed against each other), motion that follows
  the scroll (`--bar-slide`), progress bars, colour and background fades, and
  loops (spinner, pulses, marquee).

**Edge strips.** A panel springing in from a screen edge overshoots past its
rest and opens a gap at that edge. `spring.edge-strip-right($colour)` or `edge-strip-bottom($colour)`
(`theme/_spring.scss`; `spring.strip-left($colour)` returns the value, for a panel that keeps a shadow of its own, as the drawer does) fills it with a `box-shadow` in the colour the panel
shows at that edge. A shadow adds no layout or scroll height, and stays
off-screen while the panel rests. A panel on a sheet (`list-chrome.sheet-column`)
shows the sheet at its edge only while the sheet fills its column, so it takes
`spring.sheet-edge-strip($sheet, $measure, $width)`
instead: the article layer measures against `app-article-page` (an inline-size
container), the airy story layer against `--list-column-width`.

Under `prefers-reduced-motion` the panels and corner buttons keep their
`animation: none`.

---

## 2. Component catalog

All live in `frontend/src/app/shared/` and are standalone, `OnPush`, and use
signal `input()`s. `app-entry-meta` and `app-entry-actions` are the exceptions:
they live in `frontend/src/app/reader/` instead, because they know `EntryDto`
and the reader's i18n keys, and neither sets `OnPush`.

### `<app-icon>`

A Material Symbol at a named size.

| Input | Type | Default |
|---|---|---|
| `name` | `string` (required) | — |
| `size` | `'text' \| 'xs' \| 'sm' \| 'md' \| 'lg'` | `'md'` |

```html
<app-icon name="delete" size="sm" />
```

The size lands on the host's `font-size`, not on an inner span, so the two
consumers with a genuinely fluid pixel box — `app-favicon` and `app-user-avatar`
— can override it with a template style binding (which outranks a host binding).

**Not for:** a tag's or category's glyph — that is `<app-tag-glyph>`, which also
owns the colour fallback and the square footprint.

### `<app-masked-logo>`

An SVG file drawn as a coloured mask, sized `--icon-sm`, hidden from assistive
technology: the label beside it carries the meaning.

| Input | Type | Default |
|---|---|---|
| `src` | `string` (required) | — |
| `color` | `string` | `var(--text-primary)` |

```html
<app-masked-logo src="share-targets/bluesky.svg" color="#1185fe" />
```

**Not for:** a connected social network's mark, which is `<app-network-logo>`
with its inline path and brand token.

### `<app-label-glyph>`

A label's glyph (#2646). Unstyled (no colour) it is a plain `<app-icon>` that inherits
the colour of the row it sits in, never `<app-tag-glyph>`'s colour dot or muted
default. With a colour it is `<app-tag-glyph>`.

| Input | Type | Default |
|---|---|---|
| `icon` | `string \| null` | `null` (→ the `label` glyph) |
| `color` | `string \| null` | `null` (→ inherits the row's colour) |
| `size` | `IconSize` | `'md'` |

```html
<app-label-glyph [icon]="label.icon" [color]="label.color" />
```

**Not for:** a tag or catalog category — that is `<app-tag-glyph>`.

### `<app-tag-glyph>`

The one way to render a tag or catalog category. With an icon it renders the
glyph tinted; without one it falls back to a colour dot, so an icon-less tag is
still identifiable at a glance.

| Input | Type | Default |
|---|---|---|
| `name` | `string \| null` | `null` |
| `color` | `string \| null` | `null` (→ `var(--text-muted)`) |
| `size` | `'text' \| 'xs' \| 'sm' \| 'md' \| 'lg'` | `'md'` |

```html
<app-tag-glyph [name]="node.tag.icon" [color]="node.tag.color" size="md" />
```

The host is a square of the named size whichever branch renders, because a dot is
far smaller than a glyph and lists mix the two freely. Owning the footprint here
is what lets every consumer drop the fixed-width slot it used to need to keep tag
names on one left edge. Callers highlighting a selected row pass the highlight
colour in `color` (`'currentColor'`, say) — both branches honour it.

A surface that sets `--glyph-tint` overrides `color` for every glyph and dot on it: the Backdrop card (§5) does, as a
tag's own colour is unreadable over a picture.

**Not for:** a surface that wants the dot **and** the glyph side by side. That is
a different design, and no surface here asks for it — every caller takes the
either/or.

### `<app-field>`

Form field layout: label, optional required marker, the projected control, an
optional hint and an optional error.

| Input | Type | Default |
|---|---|---|
| `label` | `string` (required) | — |
| `error` | `string \| null` | `null` |
| `hint` | `string \| null` | `null` |
| `info` | `string \| null` | `null` — an already-translated explanation; renders an `<app-info-tip>` in the label row (#372) |
| `required` | `boolean` | `false` |

```html
<app-field [label]="'dialog.tagForm.name' | transloco">
  <input id="tag-name" formControlName="name" maxlength="100" cdkFocusInitial />
</app-field>
```

**Deliberately not a `ControlValueAccessor`.** The native control stays in the
consumer's template with its own `formControlName`, so `type`, `autocomplete`,
`inputmode` and the rest need no re-exposure as inputs. This component owns only
what was being retyped: the label, the rhythm and the error slot. The projected
control is styled globally by `styles/_controls.scss`, because
`ViewEncapsulation` does not reach projected content.

**Not for:** a dense data grid whose controls have no visible label. The stacked
label would triple the row height — see `admin-catalog` in
[§6](#6-deliberate-exceptions).

### `<app-password-input>`

Wraps a password control and adds a button that reveals the secret while the
user types. Takes no inputs — wrap the existing `<input type="password">`.

```html
<app-field [label]="'auth.password' | transloco">
  <app-password-input>
    <input type="password" formControlName="password" autocomplete="current-password" />
  </app-password-input>
</app-field>
```

**Projects the control, like `<app-field>` — never owns it.** The input keeps
its own `formControlName` or `[value]` binding, its `autocomplete`, `name` and
`data-testid`; the component reaches the projected input once and only ever
flips its `type`. That is deliberate: the auth forms recover browser autofill by
reading `input[formControlName]` straight from the DOM (`auth/autofill.ts`), so
the `formControlName` must stay on the real `<input>`. The projected input's
right padding (room for the button) and width live in `styles/_controls.scss`
for the same reason `<app-field>`'s do. Works uniformly for the reactive-form
fields and the signal-driven settings secrets (AI key, proxy password); the
proxy field carries its width class on the wrapper so the inner input can fill
it.

**Not for:** a field with no secret to hide — a plain `<input>` in `<app-field>`
needs no reveal button.

### `<app-color-field>`

Colour chooser: two rows of 10 presets at the form width (`.presets`), and on
their own line (`.tools`) a native picker for anything else and an optional
clear button for "no colour". The presets come from
`shared/icon-choices.ts`, which stays the single place the palette is defined.

| Input / output | Type | Default |
|---|---|---|
| `value` | `string \| null` | `null` |
| `valueChange` | `output<string \| null>` | — |
| `clearable` | `boolean` | `true` |

The clear button's label is projected as content.

```html
<app-color-field [value]="color()" (valueChange)="color.set($event)">
  {{ 'dialog.tagForm.none' | transloco }}
</app-color-field>
```

Not a `ControlValueAccessor` either: both consumers drive it from a signal, and
`value`/`valueChange` keeps it usable with either. Pass `[clearable]="false"`
where the value is mandatory (a catalog category always has a colour).

**Not for:** a bare `<input type="color">` that needs no presets — that is a
native control and takes the global styling in `styles/_controls.scss`.

### `<app-icon-picker>`

A selector over the curated Material Symbols in `shared/icon-choices.ts` — the
same set the reader's tag form, label form and admin catalog all offer, so they
are picked from one palette. The grid is a two-row shortlist (`TAG_ICONS`, 17
icons plus "no icon"); a "More icons" link opens the grouped, searchable icon
overlay (`shared/icon-overlay`, all 462 icons in `ICON_GROUPS`). A value not in
`TAG_ICONS` takes the first slot after "no icon" and the last curated icon drops
out, so the grid keeps 18 tiles.

| Input | Type | Default |
|---|---|---|
| `value` | `model<string>` (two-way) | `''` — the empty string is "no icon" |
| `color` | `string \| null` | `null` — tints the trigger glyph |
| `inline` | `boolean` (attribute) | `false` |

**Two framings of one grid, chosen with `inline`:**

- *popover* (default) — a compact trigger that sits between other controls in a
  dense row. No consumer uses it today.
- *inline* — the grid takes a permanent place and selection costs one click.
  Used by the tag form, the label form and the admin category form.

```html
<!-- popover -->
<app-icon-picker [(value)]="row.icon" [color]="row.color" />

<!-- inline -->
<app-icon-picker inline [value]="icon() ?? ''" (valueChange)="icon.set($event || null)" />
```

Escape dismisses an open popover and is swallowed, so it does not also reach the
CDK dialog listening on `body` and close the whole form. Inline mode never opens,
so Escape passes through untouched and still belongs to the dialog.

**Not for:** picking an arbitrary Material Symbol. The set is curated on purpose.

### `<app-overlay-panel>`

The frame every interrupt surface renders inside: a centred card, capped at 90dvh
with its body scrolling, at every width. Owns the heading, the scrolling body and
the footer row, so a dialog's own stylesheet carries only what is specific to it.

A dialog stays a card on a phone too — a short confirm has no business opening as
a mostly-empty full page. There it sits below centre, the free height split 2:1
above and below it (`styles.scss`, #1996), so its buttons fall within thumb reach;
a card tall enough to fill the screen is unaffected. The one exception is a route-level picker that *is* the
page rather than a modal over it (discover): it passes `fillOnMobile` to keep the
full-screen phone layout.

| Input | Type | Default |
|---|---|---|
| `heading` | `string` (required) | — |
| `headingLevel` | `1 \| 2` | `2` |
| `fillOnMobile` | `boolean` | `false` |

Content slots: default content becomes the scrolling body; `[headerActions]`
lands beside the heading; `[subheader]` lands between the heading and the body,
outside the scroller, for controls that steer the body (the social import
dialog's tabs and filters) and so must never scroll away or swallow a tap mid-fling;
`[footer]` lands at the end of the footer row; `[footerStart]` lands at its start,
stacked in a column (secondary links, a destructive action). The subheader, the
footer's start area and the footer itself each hide when empty.

```html
<app-overlay-panel [heading]="data.title" cdkTrapFocus>
  <p class="msg">{{ data.message }}</p>

  <app-button footer (click)="ref.close('cancelled')">{{ 'dialog.cancel' | transloco }}</app-button>
  <app-button footer focusInitial variant="danger" (click)="ref.close('confirmed')">
    {{ data.confirmLabel }}
  </app-button>
</app-overlay-panel>
```

`heading`, not `title`: an input called `title` on a component host collides with
the native attribute and renders a stray browser tooltip over every dialog.

`headingLevel` is an outline decision, not a typographic one — both render at
`--fs-lg`. A dialog opens over a page that already has an `h1`, so `2` is right
for every one of them. A panel that *is* the page (discover, a route rather than
an overlay) passes `1`.

Width and max-height are per-consumer and come from `--panel-w` / `--panel-max-h`
set on the consumer's host — not from inputs, so they stay in the stylesheet with
the rest of the sizing. In use: 400px (confirm), 440px (edit subscription), 460px
(tag form, and the component default), 520px (add feed, rule), 760px (feed directory
scope, OPML import, icon overlay), 1040px (discover).

Two further knobs exist, and both are **opt-in and useless apart** (#561):
`--panel-h` gives the panel a definite height, and `--panel-body-container: size`
makes its body a size container. Set them only when a descendant must size itself
against the body — the price is a panel that is always that tall, empty space
included, so no content-sized dialog should ever set them. Discover sets both, so
its category rail can cap itself with `100cqh`; see "Sticky and scroll" for why a
percentage cannot do that job.

`--panel-head-divider` and `--panel-footer-divider` draw a rule under the heading and above
the footer, for a dialog whose head and footer are bars of their own (the rule dialog, #3219).

The add-feed dialog is the wide variant: `--panel-w: 520px`, sized so a preview
row's 88×66 thumbnail and four-line snippet sit comfortably. It sets
`fillOnMobile`, so on a phone it becomes the full screen rather than a 92vw card
— a card would squeeze the row's title to ~125px. This was the first non-default
`--panel-w`; keep new panels on the 460px default unless their content needs the
room, and record the exception here. The social import dialog (#1611) is the
second: 520px for an avatar, a name and a state label per row, and `fillOnMobile`
because a follow list runs to thousands of rows and its footer must stay in reach.
The feed directory scope dialog (#2176) is the third: 760px so its two checklists,
countries and languages, sit side by side as in the agreed mockup; below `bp.$bp-md`
they stack and the panel stays a card. The OPML import dialog (#2531) is the fourth:
760px for a checkbox, a title, a host and a tag picker per row, and `fillOnMobile`
because a file runs to hundreds of rows. The icon overlay (#2708) is the fifth:
760px so the tiles run seven or eight to a row, and `fillOnMobile` because it holds 462 tiles.
The rule dialog (#3219) is the sixth: 520px for a select and a term side by side, and
`fillOnMobile` because it carries a feed list between its other parts.

**Not for:** a non-modal popover or dropdown menu. The panel declares
`role="dialog" aria-modal="true"`.

### `<app-confirm-dialog>` (via `ConfirmService.ask()` / `confirmThen()`)

The app's one confirmation prompt: a title, a message and a Cancel/confirm pair,
built on `<app-overlay-panel>`. Every destructive action that isn't a delete-tag-
from-a-row-menu case routes through this rather than growing its own dialog.

| `ConfirmData` field | Type | Default |
|---|---|---|
| `title` | `string` (required) | — |
| `message` | `string` (required) | — |
| `confirmLabel` | `string` (required) | — |
| `danger` | `boolean` | `false` — weights the confirm button `danger` instead of `primary` |
| `requireText` | `string` | `undefined` — see below |
| `offerDontAskAgain` | `boolean` | `false` — adds a "Don't ask again" checkbox; the dialog then closes `ConfirmOutcome` (`cancelled`, `confirmed`, `confirmedForGood`). Use `ConfirmService.askOrStopAsking()` |

```ts
this.confirm.confirmThen(
  { title, message, confirmLabel, danger: true, requireText: user.email },
  () => this.remove(),
);
```

`requireText` gates the confirm button behind a typed match: the dialog renders a
text field under the message, and the button stays disabled until the field's
value equals `requireText` exactly (case-sensitive, no prefix match). Use it for
a deletion that takes content with it and cannot be undone — account deletion,
not a single tag. A click is cheap; typing the thing you are about to lose is
not. `focusInitial` moves from the confirm button to this field when it is
present, because a disabled button cannot hold initial focus — without the move,
the dialog opens with focus on nothing.

**Not for:** confirmations that leave the door open to undo, or where the cost of
a wrong click is low (reordering, unpinning). Those take a plain `ConfirmData`
with no `requireText` and keep the one-click confirm.

### `<app-button>`

The app's one ordinary button: a label, optionally a leading icon, one of five
weights.

| Input | Type | Default |
|---|---|---|
| `type` | `'button' \| 'submit'` | `'button'` |
| `variant` | `'default' \| 'primary' \| 'accent-outline' \| 'danger' \| 'danger-outline' \| 'ghost'` | `'default'` |
| `size` | `'sm' \| 'md'` | `'md'` |
| `loading` | `boolean` | `false` — swaps the label for a spinner and disables |
| `disabled` | `boolean` | `false` — renders off in every variant: no fill, a faint outline, muted text; `loading` keeps the variant |
| `block` | `boolean` (attribute) | `false` — stretch to the container's width |
| `focusInitial` | `boolean` (attribute) | `false` |
| `ariaLabel` | `string` | unset — the real `<button>`'s accessible name, for a label hidden on narrow screens |
| `ariaExpanded` | `boolean \| null` | `null` — set on a button that shows or hides a region |
| `ariaDescribedBy` | `string \| null` | `null` — ids of the text that says more than the label does |

| Variant | Weight | Use for |
|---|---|---|
| `default` | bordered, surface fill | the ordinary action |
| `primary` | accent fill | the one action the surface exists for |
| `accent-outline` | accent border, accent text | live, but not that one action — a secondary action on a card whose save bar already owns `primary` |
| `danger` | filled danger | **confirming** a destructive action |
| `danger-outline` | danger border, danger text | **initiating** a destructive action |
| `ghost` | no chrome at rest | the quiet way out — Cancel, Skip |

`size="sm"` is for dense rows (a settings list, an admin table) where a 40px
control would set the row height instead of the content; its height comes from
padding, so the label and any leading icon still decide it.

Bind `(click)` on `<app-button>` as usual: while `disabled` or `loading`, the
component swallows clicks on its host before any consumer listener sees them,
so the handler need not check the state again (#1610).

`focusInitial` puts `cdkFocusInitial` on the real `<button>`. The CDK's focus
trap calls `focus()` on the element carrying that attribute, and this component's
host is not focusable — put the attribute on the host and the dialog opens with
nothing focused.

`block` is opt-in. It used to be unconditional, which is why no surface outside
the auth forms could adopt this component.

#### Two rules that were decided the hard way

**1. `<app-button>` is for ordinary action buttons, and nothing else.** It is
*not* for icon-only affordances that carry their own interaction semantics.
These deliberately stay out and own their markup and styles:

- the sidebar's `.dots` row-menu triggers
- the entry row's read toggle
- the view-controls segmented control
- the sidebar's brightness stepper (`<app-brightness-control>`)
- `<app-stepper-bar>`, the dial the brightness control and the Your stream precision share
- `<app-to-top-button>`
- `<app-icon-picker>`'s trigger

Forcing those through `<app-button>` would turn it into a grab bag: each needs a
different hit area, a different pressed/active state, or an `aria-*` contract
this component does not model.

**2. Destructive weight is a two-step scale.** Filled `danger` *confirms* a
destructive action — it is the moment of destruction and should carry the weight
of one. `danger-outline` only *initiates* one: the Delete sitting on every row of
a list, which opens a confirmation rather than destroying anything itself.
Flattening the two would make every Delete in a list shout as loudly as the
confirmation. One recorded exception: Delete on the EPUB exports page removes
at once, without a question, as a book can be exported again (#3236).

### `<app-error-banner>`

The app's one error banner: a message in a `role="alert"` region, and an
optional single action button — retry a failed load, dismiss a failed row
action, or neither for a plain inline failure message.

| Input / output | Type | Default |
|---|---|---|
| `message` | `string` (required) | — |
| `actionLabel` | `string \| null` | `null` — omits the button |
| `action` | `output<void>` | — |
| `actionDisabled` | `boolean` | `false` — greys the action out (Retry while offline) |
| `secondaryActionLabel` | `string \| null` | `null` — omits the second button, rendered before the first |
| `secondaryAction` | `output<void>` | — |

```html
@if (error()) {
  <app-error-banner
    [message]="error()!.detail || error()!.title"
    [actionLabel]="'admin.retry' | transloco"
    (action)="load()"
  />
}
```

`actionLabel` takes an already-translated string, not an i18n key — the
component lives in `shared/` and must not hardcode a feature's translation
keys (`admin.retry` / `admin.dismiss` today). Extracted in #180 when the
markup and styles behind three admin screens' error banners had drifted into
byte-identical copies.

Its layout is the shared notification row (below).

**Not for:** a toast or a non-blocking notification — this is a static block
that occupies layout where it renders, not an overlay.

---

### The notification row (`theme/_notice-row.scss`)

Every notification that puts controls beside a message lays them out with these
three mixins: `row` on the surface, `message` on the text, `controls` around the
buttons and links. The message keeps at least `20ch`; the controls never shrink,
and wrap onto their own line, aligned right, where both don't fit (#2865, #2981).
A new notification uses them too, and joins
`e2e/notification-row-mobile.spec.ts`. Each surface keeps its own colours and
padding.

**Text in a button.** The body wraps text with `overflow-wrap: anywhere`, so an
unbreakable word in feed text can't push a layout wide (#292). A `button` resets
it to `break-word`, or a flex row would squeeze its label to one letter per line.
A button that shows feed, user or tag text in a box that sizes to its content
sets `anywhere` again on that text.

---

### The inset panel (`theme/_inset-panel.scss`)

What opens under a row of a settings list, such as a model's settings or the
picker that adds a model, sits in a raised box that starts where the row's text
does; on a phone it takes the whole width. `under-row` draws the box and its
margins; the surface lays out what is inside.

---

### `<app-warning-box>`

The app's one warning callout: a neutral card on `--surface-1` ringed in amber
(`--border-warning`, #854). The sibling of `error-banner` — an error is a filled
danger banner, a warning is a ring. It projects its content, so each surface
keeps its own body; it owns only the ring, surface, radius and padding, never
the layout or wording inside.
Its padding follows the font (`icon-lead.box`), so a note keeps its proportions at every text size.

```html
<app-warning-box class="paywall-note">
  <span class="warning-glyph" aria-hidden="true">⚠</span>
  <span class="warning-text">… <a class="note-link" [href]="url">…</a></span>
</app-warning-box>
```

The host is a `display: flex` row: a leading marker (the paywall glyph) sits in
a gutter with the body hanging indented beside it, while a lone child (the
unhealthy-feed row's mono error) just fills the box. The projected glyph, prose
and in-sentence link or retry button take the global `.warning-glyph`,
`.warning-text` and `.note-link` classes (`theme/_utilities.scss`); a
`.note-link` is amber inside the box and accent outside it. Spacing to its
neighbours and the wording belong to the consumer — the box holds no i18n. Used
by `app-paywall-notice` (#785, #855), the reader's fallback note, the throttled
comments note (#1140), the unhealthy-feed error box (#847), the email
digest's image address check (#3269), the admin's sidebar line about background
tasks that are behind (`app-sidebar-task-warning`, #3342) and the Tasks page's
explanation of it.

**Not for:** a danger message with an action — that is `error-banner`. The
amber ring reads as "heads up", not "this failed".

---

### `<app-toast>` (via the `ToastService`)

The app's one toast: a surface pinned to the bottom of the viewport, with an
optional single action, auto-dismissing after `durationMs` (default 6000ms).
Rendered through the CDK overlay, never `position: fixed` — a transformed
ancestor (an open drawer, a dialog) would re-anchor a fixed child to the wrong
containing block (#85, #100). `hasBackdrop: false`, `autoFocus: false`,
`restoreFocus: false`: a toast must never steal focus from whatever the user
is doing, unlike every other surface in this catalog.

```ts
private readonly toast = inject(ToastService);

this.toast.show({
  message: this.transloco.translate('reader.recommendations.applied'),
  actionLabel: this.transloco.translate('reader.recommendations.undo'),
  action: () => this.undo(),
});
```

A toast carries **either** a `message` or a `content` component, never both.
`ToastData` is a union of the two, so the compiler rejects a toast that tries
to be both at once.

| `ToastData` field | Type | Default |
|---|---|---|
| `message` | `string` — the message mode | — |
| `content` | `Type<unknown>` — the content mode | — |
| `actionLabel` | `string` | `undefined` — omits the button |
| `action` | `() => void` | `undefined` — runs before the toast closes |
| `durationMs` | `number \| null` | `6000`; `null` never auto-dismisses |
| `width` | `'fit' \| 'fixed'` | `'fit'` — the pane sizes to its content |

`ToastService` also exposes `visible: Signal<boolean>` — whether a toast is on
screen at all. It is there for the persistent mode: a feature that raises a
long-lived toast needs to know the user closed it.

`message` and `actionLabel` are already-translated strings — the component
lives in `shared/` and must not know any feature's i18n keys. `content` is a
component built through `NgComponentOutlet`, so it injects and reads its own
feature's services and resolves its own translations; nothing is threaded
through `ToastData`. `show()` replaces whatever toast is already visible,
clearing its timer; there is no queue. There is only one toast, so
`ToastService` is injected directly rather than opened against a template
reference.

**The persistent modes.** `durationMs: null` and `width: 'fixed'` exist for two
callers, and adding a third is a design decision, not a convenience: the
For-You run pill (#398), and the backup restore pill, which `BackupRestorePill`
raises when the backup page is left mid-restore and takes down on return. A recommendation run takes minutes and the user
navigates away from it, so its progress readout is `ForYouProgressComponent`
hosted as `content` with no dismiss timer, and `RecommendationsService` puts the
ready message in the same slot when the run ends. `width: 'fixed'` pins the pane
to `22rem` across that handover — the pane is otherwise content-sized and
centre-anchored, so the box would shrink from both edges at the moment of
completion. Whoever raises a persistent toast owns taking it down: the run's
`finish()` is the single exit from every end state and calls `dismiss()` there.

A persistent toast must also be recoverable, because the ✕ is always available
and a minutes-long surface will get closed. `ToastService.visible` is a signal
for exactly that: the run derives `pillHidden` from `running() && !visible()`
and the reader's list header offers the pill back beside the Stop button.

**Accessibility.** The toast shell owns the `role="status" aria-live="polite"`
region. A `content` component must not declare a second one inside it, and must
hide any value that changes faster than the user can read it — the run pill's
ETA is `aria-hidden`, so only the batch count is announced.

**Not for:** a failure that blocks the surface it reports on — use
`<app-error-banner>` instead, which stays in the document until its own
action or a reload clears it. The message mode is for a transient, dismissible
confirmation of something that already happened (a background refresh
finished, a bulk action applied) that the user does not have to act on.

---

### `<app-new-posts-pill>` (#3295)

The offer over an open list to show the posts that arrived since it loaded: one round-ended box with two buttons,
"12 new posts" and ✕. It lives in `reader/list/new-posts-pill/`, takes `newPosts` (`{ count, more }`; `more` reads
"100+ new posts") and reports `show` and `dismiss`. It holds no state and never closes on a timer.

| Property | Value |
|---|---|
| Box | `--radius-pill`, slightly see-through glass (#3308): `frost.frosted(var(--surface-2), 80%)`, the rim `glass-rim.ring(var(--border), control)`, shadow `0 4px 16px rgb(0 0 0 / 16%)`. At 80 % the text keeps 5:1 over a white picture in dark |
| Text | `--fs-sm`, `--lh-normal`, `--text-primary` |
| Show button | `arrow_upward` at `--icon-sm` in `--accent`, `--space-2` before the text |
| Close button | `close` at `--icon-sm` in `--text-primary` at 60 % opacity, which holds over a picture where a fixed grey fades; behind a 1px `--border` divider |
| Hover | each button tints with 7 % of `--text-primary` |

**Placement is the list's.** The pill's host has no box. `<app-entry-list>` hangs it in its `.new-posts` strip:
centred in the list column, `--space-3` below the header's current lower edge, over the rows and under the header,
moving with the header as the bars retract. Only the pill takes taps. It drops in from under the header on `--spring`
and leaves on a 0.15 s fade.

The list hides it while it loads, while a refresh runs, while the pull-to-refresh tray is out and under an error
banner. Only the route's list has one; a story's list passes no `newPosts`.

**A tap** scrolls up with the back-to-top button's jump (#3328). The posts, read before the pill showed, go in on
arrival, so no row moves under the running scroll; a jump the reader takes over adds nothing, and the pill stays.
The new posts then stand above the list's rows, parted by an `<app-list-divider>` "Earlier posts" (#3300). In a network's
list the page read takes the list's place, its new posts on top, though it goes by publish time and one of them may belong
further down (#3334); the next reload sorts them in. "100+ new posts" also takes the list's place, without a divider. None fetches the list again. While the pill
shows, `NewPostsImages` loads the first six pictures ahead.

**Accessibility.** The box is a polite status region. The show button is named by its text, the close button "Dismiss".
After either, the list moves focus to its title, since the pill and the focused button are gone.

---

### `<app-reader-panel>`

The article's collapsible panel: the header's Contents, Chapters and Transcript,
and the chapter list under an embed (`app-embed-chapters`, #1886): a
`label` input and an `open` model. The body is a projected `<ng-template>`, so
a collapsed panel builds none of it (a transcript runs to hundreds of
paragraphs). Its toggle is a `<button>`; inside `.text-scaled` it follows the text size like
every other control (#2524).

---

### `<app-pane-bar>`

The bar heading a pane: the list header (`list-frame`) and the article toolbar
(`article-layer`) are both one (#2509), so they share one box — a flex row,
`--space-3`/`--space-4` padding, the bottom rule, `--surface-0` at 80% over a
blur (`theme/_frost.scss`), and from `bp-lg` up a `--bar-h` minimum with no
block padding, which lines it up with the sidebar's search row. Content is
projected. Its `resized` output reports the bar's height, whenever it changes,
for the pane to reserve beneath it. A `collapsed` class slims it below `bp-lg`
(the list header scrolled down).

It sets no position, transform or z-index: each pane places and moves its own
instance (the list's rides `--app-bar-shift`, the full-screen article's retracts
under the nameplate). One instance per layer, never one node shared across
layers — swipe-back reveals the list's bar beneath the sliding article, and the
split pane shows both.

---

### `<app-disclosure>`

The one wrapper for a native `<details>`/`<summary>` collapsed-content pattern:
a summary line and the projected body. No open/closed signal, no animation, no
ARIA reimplementation — `<details>` already gives all three for free.

| Input / output | Type | Default |
|---|---|---|
| `label` | `string` | `''` — an already-translated summary line |
| `appearance` | `'pill' \| 'row' \| 'row-lead' \| 'drill-in' \| 'card'` | `'pill'` |
| `startOpen` | `boolean` | `false` — one-way; the caller's state decides the initial open state |
| `opened` | `output<void>` | — fires when the body is revealed, and only then |
| `toggled` | `output<boolean>` | — fires on every toggle with the new open state, also one `startOpen` wrote |

```html
<app-disclosure [label]="'Show the fixed prompt' | transloco">
  <pre class="fixed">…</pre>
</app-disclosure>
```

`label` takes an already-translated string, not an i18n key — the component
lives in `shared/` and must not hardcode a feature's translation keys. A caller
that needs a richer summary projects its own markup into the `[summary]` slot
and leaves `label` unset. Extracted in #321 from the two places this shape had
been hand-rolled (`recommendation-settings-card`'s fixed-prompt panel,
`recommendation-debug-log`'s panel shell). It owns only the toggle line
(cursor, colour, size, full-width block); a host that needs panel-level
layout — margin, base font-size, the bordered entry rows — keeps that on its
own wrapping class, the same way `recommendation-debug-log.component.scss`'s
`.debug-panel` still does.

`appearance` picks the summary chrome. `pill` (default) is the bordered toggle
button. `row` is a flat, full-width list row for one disclosure per list item.
`drill-in` (#541) is a full-width Grouped list row: the projected heading/label
sits on the left, a trailing chevron rotates when the `<details>` opens. It
reuses the same `startOpen`/`opened`/`label`/`[summary]` API. Use `drill-in`
for an advanced or Expert section that expands in place inside a settings
group. `card` (#3339) is the `drill-in` row for a summary of several lines: its
first line is set like a group head (`--fs-lg`, `--lh-tight`), the chevron stands
on that line and takes no width, so the first line keeps clear of it with an end
padding of its own. The further lines run on under it and set their own type. The
top inset is measured to the icon tile that leads the head, not to the shorter title line.

**A counter in the summary.** Settings › Email digest lists its sources as `drill-in`
disclosures in one group: a `sm` icon, the title at weight 600, then "3 of 13" in
`--text-secondary` at `--fs-sm`, right after the title. The counter tells a closed section's
state, so it is absent until the list has loaded and reads "Not loaded" when that failed.
Hairlines separate the sections (`digest-source.component.scss`).

---

### `<app-file-drop>`

A dashed drop target that is also a file picker: drag a file onto it, click
anywhere on it, or use its "Choose file" button. It fills the width of its
container, also inside a flex column that aligns its items to the start. It only hands the caller a
`File`; reading, parsing and uploading stay with the caller.

| Input / output | Type | Default |
|---|---|---|
| `accept` | `string` | required — comma-separated `.suffix` and MIME entries, as in `<input accept>`; `''` accepts everything |
| `label` | `string` | required — an already-translated prompt |
| `disabled` | `boolean` | `false` |
| `picked` | `output<File>` | — fires for a picked file, and for the first dropped file that matches `accept` |

```html
<app-file-drop
  accept=".opml,.xml,text/xml"
  [label]="'settings.import.drop' | transloco"
  (picked)="preview($event)"
/>
```

States: resting (`1px dashed --border-strong`, the sidebar dropzone's hint
treatment), dragged over (`--accent` border on `--accent-soft`), disabled
(dimmed, ignores drops and clicks), and rejected (a drop with no matching file
shows `fileDrop.wrongType` in `--danger` and emits nothing; the next accepted
file clears it). The hidden input's value is reset after every pick, so
choosing the same file twice emits twice. Matching is by suffix or exact MIME
type, a convenience filter and not validation: the caller still handles a file
that parses badly.

**Do** name the accepted formats in `label`. **Don't** wrap it in another click
handler or style its border from outside; a second drop target nested in it
would swallow the drag events.

---

### `<app-info-tip>`

The one info affordance (#372): a small ⓘ icon button that toggles an
explanation panel. The panel is a **floating popover** (#541): it is
`position: absolute`, anchored to the ⓘ trigger, right-aligned and
viewport-clamped (`max-width: min(20rem, calc(100vw - var(--space-4)))`), so it
never clips on a phone. Opening it does not shift the sibling layout. Click/tap
to toggle; Escape or a press outside dismisses (via `DismissOnOutsideDirective`).
Only one tip is open at a time — a module-level reference closes the previous
one when a new one opens. The trigger is a real button with
`aria-expanded`/`aria-controls`. Under `pointer: coarse` the trigger grows to
`--tap-target`.

`.wrap` is the positioning context: an inline anchor holding the trigger, with
the panel absolutely positioned against it. This supersedes the earlier in-flow
arrangement (#433/#372), where host and wrapper were `display: contents` and the
panel claimed a full-width line below the row; #541 clamps the popover in CSS
instead, so a settings row no longer grows a full-width block when a tip opens.

| Input | Type | Default |
|---|---|---|
| `text` | `string` (required) | — |
| `label` | `string` (required) | — |

```html
<app-info-tip
  [text]="'settings.ai.tuning.info.reasoning' | transloco"
  [label]="'settings.ai.tuning.reasoning' | transloco"
/>
```

`text` and `label` take **already-translated strings** (shared component, no
feature keys). `label` is the accessible name of the trigger — pass the label
of the control being explained.

A tip inside a `<summary>` or a wrapping `<label>` is fine — both the trigger
and the panel call `preventDefault` and `stopPropagation`, so no click of
theirs reaches the container to collapse the `<details>` or toggle the control.
`<app-field>` relies on this: its tip sits in the label row inside the
`<label>` that names the control.

**Not for:** validation or state messages (that is `app-field`'s `error`/
`hint`), or anything that must be visible without interaction — a danger
zone keeps its always-visible note.

### `<app-segmented-choice>`

A small segmented control over a fixed set of string options, each labelled
by the translation key `<labelPrefix><option>`. It emits `pick` with the
clicked option; the consumer owns the selection and passes it back as
`selected`.

| Input | Type | Default |
|---|---|---|
| `options` | `readonly T[]` (required) | — |
| `selected` | `T` (required) | — |
| `ariaLabelKey` | `string` (required) | — the group's accessible name, as a translation key |
| `labelPrefix` | `string` (required) | — |
| `disabledOptions` | `readonly T[]` | `[]` — options that cannot be picked now |
| `describedBy` | `string \| null` | `null` — the id of the text that says why an option is disabled |
| `counts` | `Partial<Record<T, number>>` | `{}` — a number shown after an option's label, such as how many items a tab holds |
| `links` | `Readonly<Record<T, Params>> \| null` | `null` — link mode: each option is a link merging these query params into the URL |
| `compact` | `boolean` | `false` — tighter padding, no wrap; for many short options (offline cache size) |

```html
<app-segmented-choice
  [options]="languages"
  [selected]="language.lang()"
  ariaLabelKey="lang.label"
  labelPrefix="lang."
  (pick)="language.set($event)"
/>
```

In link mode the options are `<a>` elements in the same look, the URL owns the
selection (pass the URL's value back as `selected`; `pick` never fires), and the
selected link carries `aria-current="true"` instead of `aria-pressed`. Trending's
`24 h | 7 days` switch uses it, so the window rides in `?window=` (#2017, D40).

A disabled option stays visible at the shared disabled look; say why in a
hint beside the control (the AI model picker's "This provider offers no
LLMs.") and pass that hint's id as `describedBy`, since a disabled button
takes no focus and a keyboard user would otherwise never hear the reason.

The selected option takes the accent treatment of a pressed pill: `--accent-soft`
fill, `--accent` text, semibold, so it reads in light and dark alike. `aria-pressed`
stays the semantic state; the `on` class only draws it.

On a coarse pointer the control keeps its compact look; only each option's hit area grows
to `--tap-target` (an invisible `::after`, as the corner buttons do, #1912). A drawn 44px
switch read as oversized on the iPhone. The list header's tools row owns the touch height
itself, so Trending's header stays as tall as the other lists'.

The control sizes to its labels; a consumer that wants it full width makes
the host `display: flex` and the buttons share the width (the social import
dialog's tabs).

**Not inside `<app-field>`.** The field wraps its control in a `<label>`, and a
click on the label's text presses the first button of the group. Name the group
with `ariaLabelKey` and put a hint in a paragraph under it.

### Export option cards (#2585)

The export dialog offers its formats as one card each: a hairline border, `--radius`, `--space-3` padding, an icon, the name and a description. The selected card takes an accent border, an inset 1px accent shadow and an `--accent-soft` fill, with the icon and name in accent. A visually hidden native radio keeps keyboard and semantics; the focus ring sits on the card.

### `<app-stepper-bar>`

A stepped dial: two glyph buttons either side of a full-height accent bar that
fills from `min` to `max` and resets the dial when clicked, plus a visually
hidden live readout. The caller owns the step and passes it back; the component
knows no translation keys, so every text arrives already translated.

| Input | Type | Default |
|---|---|---|
| `step` | `number` (required) | — the current step |
| `min`, `max` | `number` (required) | — the bar is empty at `min` and full at `max`; the end buttons disable there |
| `decreaseIcon`, `increaseIcon` | `string` | — icon names; each end needs an icon or a text |
| `decreaseText`, `increaseText` | `string` | — a word on that end instead of its icon (the Your stream precision reads "Narrow" / "Wide"); the button sizes to the word with the `--space-3` inline padding |
| `groupLabel` | `string` (required) | — the group's accessible name |
| `decreaseLabel`, `increaseLabel`, `resetLabel` | `string` (required) | — title and `aria-label` of the buttons |
| `readout` | `string` (required) | — the sentence a screen reader hears on change |
| `decreaseClass`, `increaseClass` | `string` | `'decrease'`, `'increase'` — a class on each end button for the caller's tests |

| Output | Fires |
|---|---|
| `decrease`, `increase` | an end button is pressed |
| `resetStep` | the bar is pressed (`reset` is a native DOM event name, which the lint rule forbids) |

```html
<app-stepper-bar
  [step]="brightness.step()"
  [min]="brightness.min()"
  [max]="brightness.max()"
  decreaseIcon="dark_mode"
  increaseIcon="light_mode"
  [groupLabel]="'reader.brightness.aria' | transloco"
  ...
  (decrease)="brightness.decrease()"
/>
```

The host is `display: flex`; the frame inside grows to the host's width, so the
caller sizes the host. Its two users are the sidebar's brightness control and the
Settings → Your stream section's precision. `<app-text-size-control>` is the same pattern with a
visible value in the bar and has not been migrated.

---

### Settings design system

These primitives live in `frontend/src/app/shared/settings/` and are the
canonical building blocks every settings and admin section composes. The
"Grouped" look lives inside them and in the tokens — never in a feature `.scss`.
A feature section stacks these components; its own stylesheet holds only layout
glue. Introduced by #541.

### `<app-settings-stack>`

The vertical rhythm of one settings or admin page: a flex column that stacks the
page's groups with the one canonical gap. It is the template root of every
settings and admin route component, and it takes no inputs.

```html
<app-settings-stack>
  <app-settings-group …>…</app-settings-group>
  <app-settings-group …>…</app-settings-group>
</app-settings-stack>
```

**Why a container and not an adjacent-sibling rule.** The gap it replaces was
`app-settings-card + app-settings-card` in `src/styles/_base.scss`. A sibling
selector cannot cross a component host boundary, so the moment one card was
rendered from inside another component the gap vanished and the child carried a
compensating `margin-block-start` (#454). A stack's children are flex items, so
a child that is another component's host element is spaced identically to a
group written inline. **A section must never carry spacing to sit correctly in a
stack** — if it seems to need one, the stack is missing, not the margin.

`min-width: 0` on the host keeps a wide descendant (a scrolling table, the #409
run-history grid) from widening the page instead of scrolling inside its own
container.

### `<app-settings-group>`

One grouped-settings section: a header (a tinted icon chip, a title and an
optional caption) above a card surface that projects the group's rows or
disclosures.

| Input | Type | Default |
|---|---|---|
| `icon` | `string` | `''` — a Material Symbol name, rendered via `<app-icon>` |
| `title` | `string` | `''` |
| `caption` | `string` | `''` — omits the caption line when empty |
| `headless` | `boolean` | `false` — omits the whole header |
| `bare` | `boolean` | `false` — draws no surface around the content |

A `headless` group omits the whole header: the panel then continues the titled group above it
(Settings › Offline, Settings › AI and Settings › Email digest put their explanation in a headless group below their controls).
A titled group always renders its header, even while its translated title is still empty.
A `bare` group (#3339) keeps the header and draws no surface, rim, radius or shadow around its content, which brings
panels of its own; such a panel takes `settings-panel.surface` (`theme/_settings-panel.scss`), the group's own.

```html
<app-settings-group
  [icon]="'smart_toy'"
  [title]="'settings.ai.forYou.title' | transloco"
  [caption]="'settings.ai.forYou.caption' | transloco"
>
  <app-settings-row …>…</app-settings-row>
</app-settings-group>
```

`icon`, `title` and `caption` take already-translated strings, not i18n keys —
the component lives in `shared/` and must not hardcode a feature's translation
keys. The body (rows, disclosures) projects through the default `<ng-content>`
into a `.panel` card surface: `--surface-1`, `1px --border`, `--radius-lg`, and
the new `--panel-shadow` token (defined for both modes in `theme/tokens.scss`).

**`.panel` is unpadded by design.** `app-settings-row` pads itself, so a group
that stacks only rows needs nothing here. Any *other* direct panel child — a
banner, a skeleton, a loading state, a bordered sub-block — is not a row and
must supply its own inset by reading `--panel-inset-y`/`--panel-inset-x`
(`theme/tokens.scss`, mode-invariant, narrowing at the same `bp.$bp-sm` step
`app-settings-row` does) rather than writing a padding literal. That pair is
the inset's one owner; a feature stylesheet that reaches for
`padding: var(--space-4) var(--space-5)` instead is the twelfth section
about to forget it (#547).

**Not for:** nothing. Every settings and admin section composes a group; the
flat `app-settings-card` it replaced was deleted in #547.

A named `<ng-content select="[groupActions]">` slot sits at the trailing edge of
the header and takes one element — a "New" button, a filter group. The header
wraps, so actions that do not fit drop to their own line instead of crushing the
title. Projection matches only a **direct** child of the group (one `@if` deep
is tolerated, two silently fall through to the panel), so keep the marked
element at the top of the group's content.

### `<app-settings-row>`

One settings row: a title and an optional description stacked on the left, a
projected control on the right, vertically centred. It is the primitive a group
stacks.

| Input | Type | Default |
|---|---|---|
| `title` | `string` | `''` |
| `description` | `string` | `''` — renders the `[rowDescription]` slot instead when empty |
| `stackable` | `boolean` | `false` |
| `labelFor` | `string` | `''` |
| `error` | `string \| null` | `null` — mirrors `app-field`'s error slot; renders a `role="alert"` message below the row |

```html
<app-settings-row
  [title]="'settings.ai.length.title' | transloco"
  [description]="'settings.ai.length.desc' | transloco"
  [stackable]="true"
>
  <app-info-tip rowTitleTip [text]="…" [label]="…" />
  <select>…</select>
</app-settings-row>
```

The control projects through the default `<ng-content>`. A named
`<ng-content select="[rowTitleTip]">` slot places an inline adornment
immediately after the title text inside `.row-title` — an `<app-info-tip>`, or a
small badge such as the preferences page's "Experimental" pill. The slot is
positional, not typed. A second slot, `<ng-content select="[rowDescription]">`, sits
under the title in place of `description` when the description is more than
text, such as a muted post's source with its favicon. The
row sets it in its own `.row-desc` type, and hides the slot while it is empty;
the projecting component styles only what it adds. The inset
hairline divider between rows is
automatic — `:host(:not(:last-child))` draws it, so the parent group supplies
only the box. When `stackable`, on a narrow viewport (`bp.$bp-sm`) a select or
number control fills the row width while a toggle keeps its natural size.

`labelFor` takes the `id` of the control the row holds; the title text then
renders as a `<label for>`, so clicking it operates the control. A toggle row
should always set it — the row title is the larger click target, and a switch
alone is a small one.

### `<app-settings-save-bar>`

The shared save/reset affordance for a settings surface: an "unsaved changes"
indicator, a ghost Reset and a primary Save.

| Input / output | Type | Default |
|---|---|---|
| `dirty` | `boolean` | `false` |
| `saving` | `boolean` | `false` |
| `saveLabel` | `string` | `''` |
| `resetLabel` | `string` | `''` |
| `unsavedLabel` | `string` | `''` |
| `save` | `output<void>` | — |
| `reset` | `output<void>` | — |

```html
<app-settings-save-bar
  [dirty]="dirty()"
  [saving]="saving()"
  [saveLabel]="'settings.save' | transloco"
  [resetLabel]="'settings.reset' | transloco"
  [unsavedLabel]="'settings.unsaved' | transloco"
  (save)="persist()"
  (reset)="revert()"
/>
```

`saveLabel`, `resetLabel` and `unsavedLabel` take already-translated strings, not
i18n keys. The unsaved indicator shows only when `dirty`. Save is disabled unless
`dirty` and shows a spinner while `saving`. This bar does **not** own the success
confirmation: the consumer decides when a persist succeeded and fires the global
`shared/toast` itself. Coupling the toast in here would make the bar guess at an
outcome it never sees.

---

### The rule cards (`settings/rules/`, #3339)

Settings › Rules is a `bare` group holding one card per kind of rule that has rules, all closed when the page opens.
A card is a panel (`settings-panel.surface`) around an `<app-disclosure appearance="card">`. Closed, it says the kind
(its icon in the tile of `theme/_icon-tile.scss`, the title, the number of rules), one line that explains the kind,
and what its rules do: a mute card how much they hide and the first three terms, the label card the first three labels
they set, both with "and N more"; a rule still matching or left without a feed is said there too. The head is one
native toggle and holds nothing clickable. Open, it lists one row per rule and an add button, which is gone while a
search is on. The open label card groups its rows by label, in name order: each group is an
`<app-disclosure appearance="card">` too, with a smaller `--panel-inset-y`, on a band in `--surface-0`, closed at first.
Its head shows the label's `chip` pill (no link), the number of rules in words and the same info line as a mute card
(`<app-rule-info>`), its total the label's own count of posts. No row shows a pill, and rules without a known label come
last as a plain list under an empty band. A count in a row is the quiet link
of `theme/_quiet-link.scss`; the row goes to one line by its own container query, `bp.$container-rule-row-one-line`.

---

### `<app-action-sheet>` (via the `ActionSheet` service)

The row-menu surface for coarse pointers: a sheet pinned to the bottom of the
viewport, titled with the row it acts on. Opened through the `ActionSheet`
service — never instantiated in a template — because the open drawer carries a
transform, which would re-anchor any `position: fixed` child; the CDK overlay
escapes that.

```ts
this.sheet
  .open({ title: tag.name, actions: [{ id: 'edit', label: editLabel }] })
  .subscribe((choice) => { /* undefined on dismiss */ });
```

Labels and title are **already-translated strings** (shared component, no
feature keys). `danger: true` renders the action in the danger colour. An
action may lead with a `symbol` (a Material symbol) or a `logo: { url, color? }`
(drawn through `<app-masked-logo>`), and `ACTION_SHEET_DIVIDER` among the
`actions` renders a separator between groups. A `{ note }` item renders a muted
line of text in place among the actions — a hint no single action owns (the share
sheet's quote hint, #1970). An `ActionSheetCheck` item (`{ id, label, checked, toggle }`,
`checked` a `Signal<boolean>`, and an optional `glyph: { icon, color }` that leads the row as an
`<app-label-glyph>`) renders an `<app-menu-checkbox>`: it calls `toggle` and
leaves the sheet open, its box following the signal (a feed's or tag's surface
switches, #2202). The head (grabber, title, the
round close button) stays pinned while a long list scrolls. Dismissed by the
close button, a backdrop tap, Escape, or a downward pull on a list at its top —
all resolve `undefined`.

**Not for:** fine-pointer surfaces (the sidebar keeps its inline `.pop`
popover on desktop) or a form — fields to fill in and submit are a dialog in
`<app-overlay-panel>`. Check items that save on tap are fine.

---

### `<app-menu-checkbox>`

A checkable row of a `role="menu"`: a `role="menuitemcheckbox"` box and its label
that toggles in place and leaves the menu open. The fine-pointer row popovers
(sidebar, Organise) list it among their `role="menuitem"` buttons, and the action
sheet renders it for an `ActionSheetCheck`, so both pointers show the same switch. It
projects leading content (the label menu's `<app-label-glyph>`) before its text.

```html
<app-menu-checkbox [label]="labelText" [checked]="isIncluded()" (toggled)="flip()" />
```

`label` is an **already-translated string**; `checked` is display only, and the
owner flips its state on `toggled`. Arrow keys step through it with the menu's
other items (`stepMenu` / `stepMenuFocus` in `shared/menu-keys.ts`).

**Not for:** a settings toggle — that is a `<app-settings-row>` control — or a
checkbox outside a menu.

---

### `<app-menu-select>` (`shared/menu-select/`, #3219)

A select whose options carry a glyph, for a short list; the last item can create an option.
Built on the CDK's listbox in a connected overlay. The overlay is an inline popover: it stands
beside the trigger in the DOM, because a screen reader may ignore what lies outside an open
`aria-modal` dialog, and the browser still draws it on top of everything. The options scroll;
the item that creates one stays in view below them.

| Input | Type | Default |
|---|---|---|
| `options` | `readonly MenuSelectOption<T>[]` (required) | — `{ value, label, symbol?, labelGlyph? }`; `label` already translated, `symbol` an icon name, `labelGlyph` a label's `{ icon, color }` |
| `value` | `T \| null` | `null` — a value that is no option shows the placeholder |
| `(pick)` | `T` | — what the reader picked; the owner sets `value` to it |
| `ariaLabel` | `string` (required) | — already translated; the field's name |
| `placeholder` | `string` | `''` |
| `align` | `'start' \| 'end'` | `'start'`; `end` for a field at the right edge of its panel |
| `createLabel` | `string \| null` | `null` — the last item's text; without it there is no such item |
| `createNameLabel`, `createNameMax` | `string`, `number \| null` | `''`, `null` — the name field's placeholder and name, and its longest value |
| `creating` | `boolean` | `false` — the owner is creating the option |
| `createError` | `string \| null` (two-way) | `null` — why the name was refused; the next letter clears it |

```html
<app-menu-select
  ariaLabel="Label"
  [options]="labels()"
  createLabel="New label"
  createNameLabel="Label name"
  [creating]="creating()"
  [(createError)]="createError"
  [value]="labelId()"
  (pick)="labelId.set($event)"
  (create)="createLabel($event)"
/>
```

The name field has an "Add" button below it; the button and Enter do the same, and a press
outside drops the name. `(create)` emits the trimmed name. The owner then sets `value`, which closes the menu, or
`createError`, which keeps the name and shows the text under it. Arrow keys, Home, End and a
first letter move through the options; Escape leaves the name field first, then closes the menu,
never the dialog behind it. The trigger takes `--field-rim-base`, as the text fields beside it do.

**Not for:** a list too long to scan (`<app-searchable-select>`), or a few choices that can all
stay visible (`<app-segmented-choice>`).

---

### `<app-checklist>` (`shared/checklist/`, #3195)

Pick several from a long list: removable chips for the picks (pressed `compact`
[pills](#apppill)), a filter box, and a checkbox per option. A `Checklist` (`checklist.ts`) holds the state, so the owner
reads `keys()` and `hasPick()` for its own Save.

| Input | Type | Default |
|---|---|---|
| `list` | `Checklist<K, O>` (required) | — |
| `filterLabel` | `string` (required) | — already translated; the filter box's placeholder and name |
| `removeLabelKey` | `string` (required) | — translation key taking `name`, for a chip's `aria-label` |
| `noMatchText` | `string \| null` | `null` — already translated; shown where the options would be when none is left |

```html
<app-checklist [list]="countries" [filterLabel]="label" removeLabelKey="…scope.remove">
  <ng-template let-option><span>{{ option.name }}</span></ng-template>
</app-checklist>
```

The projected template renders what stands after the checkbox; its styles belong
to the owner. An option is `{ key, name, detail? }`, and the filter matches name
and detail. The third constructor argument, `unlisted`, decides about a pick that
is not among the options: an option makes it a chip and keeps it in `keys()`,
`null` leaves it out of chips, `keys()` and `hasPick()`. The options scroll inside
`--checklist-max-h` (default `20rem`). The host has `display: contents`, so the
box, heading and count around it are the owner's.

There are also `--checklist-chips-max-h` (default `none`; the chips scroll beyond it) and
`--checklist-inset` (the parts' side padding, default `--space-4`). The rule dialog, whose
checklist is one part among three, sets all of them.

**Not for:** a few fixed choices (`<app-segmented-choice>`) or the entry search.

---

### Label menu (via the `LabelMenu` service, #2581)

`LabelMenu.open(entry, anchor, actions)` puts labels on an entry and takes them
off. On a fine pointer it opens `app-label-menu-panel` as a popover at `anchor`
(`END_MENU_POSITIONS`): an `<app-menu-checkbox>` per label, led by the label's own glyph, a filter field
above them from nine labels on, a "Show more" item past six labels (`cappedRows`, below), and a "New label…" item that turns into a name
field (Enter creates and attaches; a taken name toasts and keeps the field). On
a coarse pointer it opens the `<app-action-sheet>` with an `ActionSheetCheck` per
label and a "New label…" action that opens `NewLabelDialogComponent` in
`<app-overlay-panel>`. Every box reads the entry's row in `EntryRowCache`
through a `LabelledRow`, which keeps the last row seen and lays the menu's own
toggles over it, so a row that leaves a label's list still shows and re-takes its
labels. A row's `app-entry-actions` closes the popover when it leaves the page
(`closeWithin`), so the menu never floats over a gone trigger. `actions` is the caller's `EntryActionHandler`: the
menu renders outside the trigger's injector.

**Not for:** tags — a feed's tags are edited in its own dialog.

---

### `cappedRows` (`shared/row-limit.ts`, #2663)

A list that shows six rows and a "Show N more" / "Show less" link: Saved searches, Followed stories and the
Favorites, Kept and Labels blocks in the sidebar (link: `<app-sidebar-show-more>`), and the label
menu (a `role="menuitem"` of its own). `cappedRows({ rows, isPinned, showAll })` returns
`visible`, `hiddenCount`, `expanded`, `toggle()` and `collapse()`. A pinned row past the cap
still shows (the active saved search or label, every label an entry carries); `showAll`
lifts the cap while organising or filtering. The open state is in memory only, and a
section collapses it when it re-opens.

**Not for:** the magazine's collapsed-run widget (`WIDGET_PREVIEW` in `magazine-planner.ts`), which previews a run inside the list.

---

### `[appFollowEnd]` (`shared/follow-end/`, #3160)

Put it on a scroll box whose text grows, with that text as its value: `<pre [appFollowEnd]="log">`.
The box stays at its end as text arrives, stops once the reader scrolls up, and follows again from
the end. Used by the running update's log in Settings → About.

### `[appFitTitle]` (`shared/fit-title/`, #3287)

Steps a title down until it fits three lines: `<h3 [appFitTitle]="headline()">`, its value the title's text. The
title wears `step-1` … `step-n`, and the last one wraps on, uncut. The smaller sizes stand in the title's own rule,
the biggest first: `@include type.title-steps(var(--fs-xl), var(--fs-title), var(--fs-title-sm))`. The mixin also
tells the directive their number as `--title-steps`; a title without it keeps its size.

| Title | Sizes |
|---|---|
| hero, backdrop, link cover (`type.big-card-title`) | `--fs-xl`, `--fs-title`, `--fs-title-sm` |
| trending story header, in the magazine and on the story page | `--fs-2xl` (midway to `--fs-xl` on a phone), `--fs-xl`, `--fs-title`, `--fs-title-sm` |

A hero showing a post's text has none: `post-text` gives that text a size of its own and sets `--title-steps: 0`.

It counts the lines the title really takes, and counts again when the text, the width, a loaded font or the theme
changes. A `max-width` in `ch` or `em` belongs on a box around the title that keeps the biggest size
(`.title-column` in the story headline): on the title itself every step would hold the same characters a line and
gain nothing. A title that fits is read and never written; all titles of a render are read before the first one is
changed.

### `<app-feed-exclusion-marker>`

The eye badge on a hidden row's lead (see *Hidden-feed favicon*): `role="img"`,
titled and labelled with `exclusionTitle()` for the surfaces it is given. It lives
in `reader/shell/sidebar/`, not `shared/`, because it knows the reader's surface
keys. The host carries `.feed-exclusion-marker`, which `row.hidden-feed-mark`
positions on the lead's corner.

| Input | Type | Default |
|---|---|---|
| `surfaces` | `readonly ExclusionSurface[]` (required) | — |

```html
<app-feed-exclusion-marker [surfaces]="markerSurfaces()" />
```

**Not for:** the Organise row's inline `visibility_off` glyph, which trails the
title instead of riding a lead.

---

### `<app-digest-marker>`

The envelope on a row whose articles go into the digest mail (see *Digest rows*): `role="img"`, titled and
labelled "In the digest". A sign, not a button. No inputs; the row renders it only when it is included. It lives
in `shared/digest-marker/`. A sidebar row's template puts it before the `.count`, and `row.row-parts` styles it
there.

```html
<app-digest-marker />
```

**Not for:** switching the digest — that is the row menu's `<app-menu-checkbox>`, and on a story's header and a
rules row their envelope button.

---

### `<app-spinner>`

The RSS mark, animating, as the app's loading indicator. Used for a fetch whose
result is not a list — a list should show `<app-skeleton>` instead, so the
layout does not jump when rows arrive. An article page shows pulse placeholders,
not the spinner (#3029).

| Input | Type | Default |
|---|---|---|
| `size` | `number` (px) | `18` |
| `decorative` | `boolean` | `false` — keeps `role="status"` and the "Loading" label |
| `animate` | `boolean` | `true` |

```html
@if (loading()) {
  <app-spinner />
}
```

`decorative` is for the brand mark in the top bar, which is not announcing a
load. `animate: false` holds the mark still in the signal colour — the brand
mark only animates while a refresh is actually running.

**Not for:** a list load. Use `<app-skeleton>`.

---

### `<app-loading-overlay>`

The spinner on a card, laid over its nearest positioned ancestor while that loads. It stays in the DOM
and fades with `shown`; its card's motion is under Motion above. It is `aria-hidden`, so the consumer
announces the wait.

| Input | Type | Default |
|---|---|---|
| `shown` | `boolean` | `false` |
| `label` | `string` | `''`, already translated; none renders no caption |
| `spinnerSize` | `number` (px) | `96` |
| `blocking` | `boolean` | `false`; for a panel's fields: a 72 % veil in the panel's fill dims them and takes their clicks, under a tighter card with a `--border-strong` rim and `--text-primary` label |

The Add a feed dialog blocks its fields with it while it looks for a feed (#3315), at a 72px mark. The
footer stays outside, so Cancel works. A search that ends without a feed answers with
`<app-no-feed-answer>`, a card in the same dress, in the place of the hint and the tags until the address
is edited: a `--danger` glyph at `3xl`, a heading and the reason. "Try again" shows only where the same
address may still answer. Editing the address always starts over (#3318): it drops the found cards or the
answer, abandons a running search and brings Preview back; the picked tags stay.

---

### `<app-pending-dots>`

Three accent dots in a wave, sized to an icon slot. It stands in for a row
action's icon while that action waits on its answer: the like button's thumb
until its count lands (#2427), and the tapped arrow of a vote pill until the
score lands (#2429). Hidden from assistive tech; the button or pill carries
`aria-busy` instead. Still under reduced motion.

| Input | Type | Default |
|---|---|---|
| `size` | `'sm' \| 'md'` | `'sm'` — the `--icon-sm` or `--icon-md` slot |

**Not for:** a page or panel load. Use `<app-spinner>`.

---

### `<app-progress-ring>`

A ring filled clockwise from 12 o'clock to the known share of a running task,
sized to the `--icon-sm` slot. Track and arc take the text colour of their
place. The arc glides to a new value on the progress bars' `0.3s ease-out`, not
on a spring, and jumps under reduced motion.

| Input | Type | Default |
|---|---|---|
| `value` | `number` (required) | — 0 to 1, clamped; `NaN` draws as 0 |
| `ariaLabel` | `string` (required) | — already translated; the host is the `progressbar` |

```html
<app-progress-ring [value]="rule.progress ?? 0" [ariaLabel]="…" />
```

**Not for:** a wait of unknown length. Use `<app-pending-dots>`.

---

### `<app-skeleton>`

Placeholder rows for a list that is still loading. Sized from the comfortable
row-density tokens, so the layout does not shift when the real rows arrive.

| Input | Type | Default |
|---|---|---|
| `label` | `string` (required) | — |
| `rows` | `number` | `3` |

```html
@if (store.loading()) {
  <app-skeleton [label]="'settings.tags.loading' | transloco" [rows]="4" />
}
```

`label` takes an already-translated string, not an i18n key. The placeholder
rows are `aria-hidden`; the `role="status"` label is what gets announced. The
pulse animation is disabled under `prefers-reduced-motion`.

The pulse is the app's one loading idiom. It lives in `theme/_loading-pulse.scss`, so
anything else that is still loading pulses the same way. The link-card placeholder
of a link share still being completed (#1502) is the second user, the article page's
placeholders (#3029) the third.

The pulse fills with a tint of `--text-primary` rather than a surface token, so
the rows read on the page, on a card and inside an `<app-overlay-panel>` alike
(#1623). A dialog needs no wrapper around the skeleton.

**Not for:** a non-list fetch — use `<app-spinner>`, which does not pretend to
know the shape of what is coming. An article load is the exception: its shape (title,
lead image, text) is known, so `<app-article-page>` draws its own pulse placeholders
and fades the first screen in once it has settled (#3029).
The entry list is the other: its placeholders take its layout's shape (a row with its
thumbnail in `list`, a wide card in magazine). A new search shows them under the loading
overlay at once rather than the outgoing list's rows; changing the term of the search
shown keeps its rows until the new ones land (#3076). Typing on before the first result
is in still counts as the new search, so the placeholders stay (#3281).

**Controls whose state loads after the row** (favorite, keep, label, like, vote;
#2779): dimmed (`opacity: 0.35`, the `.ib:disabled` idiom), `disabled` and
`aria-busy="true"` until the state lands; no pulse, no pending dots. A toggle takes
`[appFlagToggleBusy]`, the label button `[appLabelButtonBusy]` (both compose `BusyDirective`), the vote pill `[busy]`; the like reads its entry's `stateLoaded`.
The dimming is the `busy.dimmed` mixin in `src/app/theme/_busy.scss`.

**Offline** (#2830): what needs the server goes to the same `busy.$dimmed-opacity`. A
`BusyDirective` button is `disabled` (not `aria-busy`); other network controls bind
`[disabled]` to `ConnectivityService.offline()` and style `:disabled` with
`@include busy.unavailable` (the dimming plus a plain cursor); sidebar sections but Kept, and the
mobile tag row, are `inert`. The header's `<app-offline-pill>` ("Offline") is a `chip` pill, as tall as
the tag chips beside it, in the `signal` tone, so it stands out (#2875), led by the `cloud_off` icon at
`size="sm"` (the offline settings section's icon), in a `role="status"` host: after the name on a wide
bar, after the search button on a narrow one. A player in an article reads "Needs a connection"
(`reader.needsConnection`): in place of the Listen label, and over an embed or a video's 16:9
box as a `--surface-1` panel with `--text-secondary`, `--fs-sm` text.

---

### `<app-avatar>`

A social author's picture, round, falling back to their initials when there is no
picture or it fails to load. The picture goes through the image proxy and is asked
for without a referrer.

| Input | Type | Default |
|---|---|---|
| `name` | `string` (required) | — the initials come from it |
| `url` | `string \| null` | `null` — initials straight away |
| `toneSeed` | `string \| null` | `null` — neutral initials on `--surface-sunken` |
| `size` | `'sm' \| 'md'` | `'sm'` — `--icon-md`; `'md'` is `--space-6` |
| `proxyFallback` | `boolean` | `true` — a failed picture is retried through the image proxy; `false` for a source whose 404 is deliberate (Gravatar's `d=404`) |

```html
<app-avatar [url]="post.authorAvatarUrl" [name]="post.authorName" [toneSeed]="post.authorHandle" />
```

The tones are the four in `theme/_avatar-tone.scss`; a seed (the handle, where there
is one) gives the same author the same tone everywhere. Used by the comments, the
quoted post and the social import dialog.

**Not for:** the signed-in user. Use `<app-user-avatar>`, which reads Gravatar.

---

### `[appPill]`

The one pill: a word, a name, a count or a small action in a round-ended box. The directive
(`shared/pill/pill.directive.ts`) goes on the `<button>`, `<a>` or `<span>` itself and only stamps classes;
`src/styles/_pill.scss` owns height, insets, type size, colours, rim and icon lead. The host keeps its own ARIA:
`pressed` is only the look, so `aria-pressed` or `aria-current` is set beside it.

| Input | Type | Default |
|---|---|---|
| `appPill` | `'mark' \| 'badge' \| 'compact' \| 'chip' \| 'control'` | required |
| `tone` | `'neutral' \| 'outline' \| 'filled' \| 'accent' \| 'signal' \| 'plain' \| 'success' \| 'warning' \| 'danger'` | `'neutral'` |
| `pressed` | `boolean` | `false` |

```html
<button appPill="chip" tone="signal"><app-icon name="cloud_off" size="sm" />Offline</button>
<a appPill="compact" [routerLink]="…"><app-tag-glyph … /><span class="pill-label">{{ tag.name }}</span></a>
<span appPill="badge" tone="accent">{{ unseen() }}</span>
```

**A pill names a size and a tone, and gets the rest.** A component styles only where the pill stands: margins, a
max width, a touch height. One that wants another height, padding, type size or colour has the wrong size or
tone; the exceptions are in [§6](#6-deliberate-exceptions).

| Size | Text | Height | Use it for |
|---|---|---|---|
| `mark` | `--fs-2xs` | 12.5px | a one-letter mark after a name in a dense row (the sidebar's `W` and `P`) |
| `badge` | `--fs-xs` | 18.5px | a word or count that is only read; it fits in a `--fs-sm` line without making it taller |
| `compact` | `--fs-xs` | 22.5px | a small pill to press (tags under an entry), and any pill in a row with those |
| `chip` | `--fs-sm` | 29.5px | the standard pill, pressable or not |
| `control` | `--fs-sm` | `--control-h` | a pill in a row of fields and buttons; `--pill-control-h` on the host gives it that row's height |

Every tone has the 1px border, transparent where it draws no rim, so tones and states never differ in size.
Touch room stays with the component: a coarse pointer's `min-height`, in which the pill centres its line, or a
larger hit area.

| Tone | Fill | Rim | Text | Use it for |
|---|---|---|---|---|
| `neutral` | `--surface-1` | `--border` | `--text-secondary` | the default: tags, filters, choices |
| `outline` | none | `--border` | `--text-secondary` | a quiet label or count beside a title |
| `filled` | 7% of `--text-primary` | none | `--text-secondary` | sources under a card, a status with nothing to report |
| `accent` | `--accent-soft` | none | `--accent` | something new, chosen or counted |
| `signal` | none | `--accent` | `--accent` | an app state that must be noticed |
| `plain` | none | none | `--accent` | a text action in a row of pills ("+2 more") |
| `success`, `warning`, `danger` | `--bg-…` | none | the status colour | a status |

- **Pressed** is the `--accent-soft` fill with `--accent` rim and text. A status tone wins over it: a failed
  network that is still selected stays red.
- **Hover** shows on links and buttons only. `neutral` and `outline` take a `--border-strong` rim and
  `--text-primary` text. `filled` and `plain` take `--text-primary` text too, on a stronger tint of it: 12% and 7%,
  laid over `--pill-fill` where one is set, so the hover shows on every ground. `accent` takes `--surface-0` as its
  fill. `signal`, the status tones and a pressed pill do not change.
- **`--pill-fill`** replaces the tone's own fill where the ground hides it or costs contrast. On an `--accent-soft`
  ground (a selected row) it is `var(--surface-1)`; a tint over the accent falls below 4.5:1 in dark. A pressed
  pill ignores it.
- **Disabled** (`:disabled`, `aria-disabled="true"`) dims, except in a status tone, which stays readable.
- **Text that can outgrow its container goes in `<span class="pill-label">`**, which cuts it with an ellipsis;
  bare text would wrap below its icon. Anything of unknown length counts: a name, a translated label.
- **`class="pill-caps"`** sets a pill in capitals: "Experimental", a run's status, a feed's format.
- **A count or mark after a name goes inside the label**, on the name's baseline.
- **A leading icon is the first child** (see [Icon lead](#icon-lead)); in a `chip` it has `--space-1` more room at
  the start. A trailing icon needs its text in a `.pill-label`: CSS does not see bare text, and would take the
  icon for the first child.
- **An icon or spinner without text carries `class="alone"`**, only while there is no text; the pill keeps its height.
- An unseen count or a title count is rendered only above 0.

`e2e/pill-sizes.spec.ts` pins the heights on real surfaces, and that pressing a pill moves nothing.

**Not for:** the unread discs on icons (`_count-badge`), labels on pictures (`_media-badge`), the vote pill and a
post's actions (boxes with the `--radius` corner, `theme/_action-button.scss`), a thread's `n/N` box
(`<app-thread-count>`), the offer of new posts (`<app-new-posts-pill>`), and square buttons beside controls.

---

### `<app-search-field>`

The entry-search input. It owns every timing rule the search has, so no caller
repeats one: a 300 ms debounce, the three-character floor, the too-short hint,
the trailing clear-or-close button, and `Escape`.

| Input | Type | Default |
|---|---|---|
| `term` | `string` | `''` — the term currently in the URL |
| `dismissible` | `boolean` | `false` — whether this mount can be left |

| Output | Type | Fires |
|---|---|---|
| `search` | `string` | a settled term, or `''` when cleared |
| `dismissed` | `void` | the user asked to leave a field that was already empty |

```html
@if (!screen.isNarrow()) {
  <app-search-field [term]="selection().term ?? ''" (search)="search.emit($event)" />
}
```

The field emits; it never navigates. The shell owns the navigation, so both
mount points — the desktop sidebar and the mobile header bar — drive one code
path.

In the desktop sidebar the field sits in the search card as `<app-search-field class="inset">`: the card draws the rim, and the field becomes a `--surface-0` well 38px tall with its left corners following the card's (#1749). The airy sidebar draws no well: the field sits straight on the sheet (#2493).

`search` emits the settled term after the debounce, but a **clear** emits `''`
at once: waiting 300 ms to leave a search makes the view feel stuck. The
component tracks the term already in effect and moves it from both directions —
its own emissions and the `term` input — so a term retyped after clearing, or
after a Back navigation, still emits.

`dismissed` exists so the mobile bar can implement the two-step exit (first
step clears, second closes) without the field knowing a bar exists, or the bar
reading the field's text. Both steps run through one control and one contract:
`Escape`, and the field's own trailing ✕.

`dismissible` decides only whether that ✕ survives an empty field. The mobile
bar sets it, because on a phone the ✕ is the whole exit — there is no `Escape`
key, and the bar deliberately carries no close button of its own beside the
field's (#550: two ✕ side by side, one clearing and one closing, read as one
control that behaved differently depending on where it was tapped). The
sidebar's permanent mount leaves it `false`: there, the ✕ appears with text and
goes with it. On a coarse pointer the button's hit box grows to `--tap-target`
while the glyph stays put.

A bare `/` anywhere in the document focuses the field. It is ignored when a
modifier is held or when the event target is an `input`, `textarea` or
`contenteditable` — including this field's own input, where `/` types a slash.

**Not for:** any other filter. It is bound to the entry search's rules.

---

### `<app-marked-text>`

Renders text with the matched search terms wrapped in `<mark>`.

| Input | Type | Default |
|---|---|---|
| `text` | `string` | `''` |
| `terms` | `string[]` | `[]` |

```html
<app-marked-text [text]="entry().title" [terms]="terms()" />
```

The marking is a pure function returning text segments, which the template
renders as elements. **There is no `innerHTML` anywhere in this path, and there
must never be** — an entry title is feed-supplied, so a title containing markup
has to render as visible text.

Used on the entry row's title and lead paragraph, which are the two fields the
search actually matches on. Do not mark the feed name or the date; they were
never searched, and a mark there claims a match that does not exist.

Matching is case-insensitive and preserves the original casing. Regular
expression metacharacters in a term match literally, so a search for `c++`
behaves.

**Not for:** general emphasis. Use it only where a term genuinely matched.

---

### `<app-marquee>`

One line of text that, when wider than its box, loops sideways without end
(24 px/s, holding the start still briefly each lap): a hidden second copy follows
the first, so the end runs into the start. The line is an `<ng-template>` child,
since projected content renders only once. A line that fits stays put; under
`prefers-reduced-motion` it ends in an ellipsis instead. No inputs.

```html
<app-marquee class="title">
  <ng-template>{{ chapter.title }} · {{ track.title }}</ng-template>
</app-marquee>
```

Used for the audio player bar's title line (#1829). **Not for:** list rows,
where many moving lines at once compete for attention; truncate those.

---

### `<app-entry-meta>`

The line a magazine card or a list row ends on: `app-entry-pills` on the left
(a Lemmy post's score and comment count lead them), `app-entry-actions`
right-aligned against them. Six of the seven magazine
blocks use it — hero, wide, split, thumb, kicker, quote — and so does the list
layout's `entry-row`.

| Input | Type | Default |
|---|---|---|
| `entry` | `EntryDto` (required) | — |
| `tags` | `SubscriptionTagDto[]` | `[]` |
| `imageShown` | `boolean` | `false` — whether the host draws the entry's image, which decides the Short pill |
| `size` | `'sm' \| 'md'` | `'sm'` — passed to `app-entry-actions`; the list row uses `md` |

```html
<app-entry-meta
  [entry]="entry()"
  [tags]="tags()"
  [imageShown]="showImage()"
/>
```

Three pieces of its geometry are load-bearing, and are why this is a component
rather than a row assembled per host. `align-items: flex-end` keeps the icons
level with the **last** line of a wrapping pill list, so the card's bottom
edge stays the reference. And every image-beside-text block (`split`, `thumb`)
places the row as a sibling *below* its image+text row rather than inside the
text column: beside an image the column cannot hold the audio action cluster
and the pills' names together (#1720), and the row's actions should align to
the card's edge, not the column's (#486). The list layout's `entry-row` ends on
the same component, below its image+text row, with `size="md"` actions (#1745).
The pills carry a floor of `min(100%, 8rem)` and the row wraps: when the action
cluster leaves less than that, the actions drop to their own line, right-aligned,
rather than shrinking the pill names away. An empty pill list has no floor.

An entry that is part of a Trending story shows a "Story (x)" pill, after the saved searches and before the
labels. It is left out in Trending, in a story's own list and under "Related articles" (`WITHIN_STORY`), where every
row would carry it; a story opened over a list leaves the pills of the rows beneath in place.

**Not for:** `entry-compact`, which projects `app-entry-actions` directly onto
its kicker line instead of using this row — see the exception in
[§6](#6-deliberate-exceptions).

### `<app-entry-actions>`

The per-entry actions — label, keep, favorite, mark read — as one control
cluster. `app-entry-meta` renders it inline; `entry-compact` uses it directly,
projected into the kicker line (see the exception in
[§6](#6-deliberate-exceptions)); the reader view renders it at `size="md"` as
the article's action row. It renders with no wrapper element — `:host`
is `inline-flex` — because a wrapper would give the HTML parser a block-level
child to choke on where the component lands inside a `<p>`.

| Input | Type | Default |
|---|---|---|
| `entry` | `EntryDto` (required) | — |
| `size` | `'sm' \| 'md'` | `'sm'` |
| `order` | `'list' \| 'article'` | `'list'` — label, keep, favorite; `'article'` — favorite, keep, label |
| `audio` | `boolean` | `true` — off where the host has its own listen controls |
| `like` | `boolean` | `true` — off where another row carries the like |

It has no outputs: every button calls the `EntryActionHandler` in its injector
(the reader shell's `EntryStateActions`, or a host that provides its own, as
`entry-duplicates` does for its copies).

```html
<app-entry-actions [entry]="entry()" [size]="size()" [like]="false" />
```

Clicks stop propagating: the card around the buttons is itself clickable, and
would otherwise open the entry instead of toggling the flag. Each flag toggle
(favourite, keep, read) is a `button[appFlagToggle]`: muted while off, accent
while on, with the look owned by `frontend/src/styles/_flag-toggle.scss`.
Favourite and keep also fill their glyph while on; the tick has no hollow
form. The reader view's article row is this component at `size="md"`, and its
toolbar Keep/Favorite reuse the same directive, so every keep and favourite toggle in the app looks the same.

The label button (glyph `label`, accent and filled while the entry carries a
label) shows on every entry, in any list and in the article view (#3215). A web
page that is not saved is no entry, so the link reader has none. It opens the
label menu through the `LabelMenu` service. It is a `button[appLabelButton]`, a menu button
and not a toggle: the directive carries the `flag-toggle` look, with
`aria-haspopup="menu"` and `aria-expanded`, never `aria-pressed`. It always sits
next to keep (#3152): label, keep, favorite in lists and in the reader view's
toolbar; favorite, keep, label in its action row and corner discs.

On a coarse pointer the buttons grow to `--tap-target` height on negative
margins alone, so a card never gets taller on a phone, and the gap between
them widens to exactly twice a button's touch padding, so the enlarged hit
boxes tile edge to edge — a tap on the star must never land on keep. A cluster
wider than its row (an episode at 150 % text on a phone) wraps onto a second,
right-aligned line, set a hit box lower.

---

### `<app-more-sources>`

A magazine card's footer slot. A Trending story's line (#2291) holds the story actions, then
`<app-story-source-count>` ("7 sources · 3 shares", on a rising story "7 sources · +4 in 2 h · 3 shares" (#3287), icon and number where the words do not fit beside the buttons),
then at the end the accent toggle for its other outlets (#2036) and its posts without an article (#3237), "x more in the past 24h" or "in the past 7 days" by the Trending window, that opens in place into a stack of full-width mini cards (#2055) — a smaller
compact card on `--surface-sunken`: the copy's picture at `--mini-card-thumb-w`, 104 / 68, from
the smallest rendition covering 104px (else, or when the picture fails to load, its favicon
centred on `--surface-1` in the same box, #2058), a byline of favicon, feed and relative
time, the title (a post's clamped to 4 lines), and one line of dek; a dek that is only a URL is left out. An outlet's mini card opens its
copy; it carries no actions. An article no followed outlet carries is led by its card: the mini card links the real
article in a new tab, carries the link card's "Open in reader" overlay (`<app-open-in-reader>`, top end, the byline
making room), and its byline names the card's site (its host, without `www.`, when the card names none) without a
favicon. Without a picture (or when it fails) it has no thumb box, never the sharer's avatar: the text takes the
width. Any mini card posts share holds `<app-story-sharers>` under its link, inside the same sunken box; nothing in a
mini card (its link, its padding, Enter or Space) reaches the story card around it.
The posts follow the articles under a muted "Posts" line in the dropdown's own type size, each a mini card named by its
poster, with the network's mark and the poster's avatar (else its feed's) in the byline. The first three show; a `plain`
"+N more" pill reveals the rest. The toggle counts them all.

Any other entry with duplicates — the same post in several feeds — renders
`<app-entry-duplicates>` instead: the "Also in" pills that open the copy's row in a popover (#2053).
A Lemmy cross-post (another item of the same canonical group) is a pill too, labelled `c/<community>` with that post's own
score and comment count (muted, `arrow_upward` and `chat_bubble` icons); it opens that post in the reader, with no popover (#2420).

**Not for:** the list view, whose `entry-row` renders `<app-entry-duplicates>` directly.

### `<app-story-sharers>`

A Trending article's sharers (#2229), on the lead row and on every mini card posts share: one pill per sharing account
(keyed by the poster's profile, else the posting feed, else the name: an account that shared it in two feeds is one
pill, opening its newest post; one name on two networks, or two profiles, is two) in the
"Also in" pills' look (`compact`, `filled`): the network's mark (`<app-network-logo>`, when the
network is known), the sharer's avatar (else its feed's favicon) and name, opening that post in the app. The first
three show; a `plain` "+N more" pill reveals the rest. On a coarse pointer the pills keep their height: the rows stand `--space-3` apart, and each pill's hit area reaches half that gap above and below. Posts are never rows of a story; the attribution line counts
them as "· N shares" beside the sources. A mini card names no share count of its own: its pills already count them. A
story no followed outlet carries is headed by the shared card itself: `app-entry-link` drops the post's text above it.

---

### `<app-thread-line>`, `<app-thread-line-post>`, `<app-thread-count>`

An author's self-replies folded into one entry (#1668), drawn as dots on a thin
thread line. `<app-thread-line>` is the list (`role="list"`); each
`<app-thread-line-post>` (`role="listitem"`) is a two-column grid, a
`--space-3` rail and the projected content. The rail holds a `--space-2` dot,
`--text-muted`, the first post's `--text-secondary`, and, on every post but the
last, a 2px `--border-strong` line down to the next dot. `<app-thread-count>` is
the `n/N` box: `--fs-xs`, `--text-secondary` on a `--border` fill,
`--radius-sm`, `aria-hidden`, since the list roles already announce the position.

| Component | Input | Type |
|---|---|---|
| `<app-thread-line>`, `<app-thread-line-post>` | none: content is projected | — |
| `<app-thread-count>` | `position` | `number` (required) |
| | `total` | `number` (required) |

```html
<app-thread-line>
  <app-thread-line-post>
    <p class="reply">{{ reply.text }} <app-thread-count [position]="2" [total]="3" /></p>
    <app-link-card [card]="card" layout="block" />
  </app-thread-line-post>
</app-thread-line>
```

The pill sits inline after a text post's last word, its gap owned by the
caller; a post with only a card shows it alone, above the card. The source line
stays once above the thread and the meta row once below it; a reply's card sits
under that reply.

Used by: the magazine thread block, rows, the article.

**Not for:** replies by other people. Those are the comments panel, threaded by
indent ([§5](#5-magazine-blocks)).

### `<app-vote-pill>`

A Lemmy score (#2217): up arrow, compact score, down arrow, labelled "N points". Without a
`myVote` it is one `role="img"` with inert, dimmed arrows; with one the arrows are vote buttons
in a `role="group"` (#2218). A vote tints only the pressed arrow and the score: accent up,
danger down.

| Input | Type | Default |
|---|---|---|
| `score` | `number` (required) | — |
| `myVote` | `-1 \| 0 \| 1 \| null` | `null` |
| `variant` | `'framed' \| 'bare'` | `'framed'` — `framed` wears a `--radius` ring (list footers, the article head and action rows); `bare` has none (comment bylines) |

A framed pill inherits its colour; the host sizes it with `--vote-pill-height` (the action
row) or `--vote-pill-arrow-padding` (`--space-1` by default, `--space-0` in the list footer).

```html
<app-vote-pill [score]="comment.score" variant="bare" />
```

### `<app-scrubber>`

The seek bar the mini player bar and the big player share (#1810): a native
`<input type="range">` for keyboard and screen-reader seeking, the played and
cached fill drawn on its track (accent, `--text-muted`, `--border`), and a
decorative `aria-hidden` layer of chapter marks over it. A mark is a notch:
`--space-0` wide, the bar's height, in `--surface-1`, so it reads as a gap in the
bar whatever fills it. The first chapter's mark at 0 is omitted. Marks and fill
are drawn in the thumb's travel, `thumb / 2 + (width - thumb) * fraction`, so the
thumb's centre sits on its notch and at the end of the played fill; the range
resets the global input padding and border so its track spans the full width.

| Input / output | Type |
|---|---|
| `position`, `duration`, `buffered` | `number` (required), seconds |
| `chapters` | `readonly ChapterDto[]` (default `[]`) |
| `(seek)` | `number`, the chosen second |
| `(dragging)` | `boolean`, while the pointer holds the bar |

It labels itself (`reader.audioPlayer.seek`). Its size is the host's to set
through custom properties, with the mini bar's values as defaults:
`--scrubber-bar` (track height, `--space-1`), `--scrubber-thumb` (`--space-3`;
`0px` for none, with a unit: it enters `calc`), `--scrubber-tap` (input height, `--space-4`) and
`--scrubber-surface` (the notch colour, `--surface-1`: the surface the bar lies
on). The big player sets a `--space-2` bar, no thumb and a `--tap-target` input,
and thickens the bar while dragging.

```html
<app-scrubber
  [position]="player.position()"
  [duration]="player.duration()"
  [buffered]="player.buffered()"
  [chapters]="player.chapters()"
  (seek)="player.seek($event)"
/>
```

Used by: the audio player bar, the big player.

### `<app-audio-chapters>`

The chapter rows of the article's list (#1808, #1814) as a component (#1810). It
reads nothing from the player: `chapters` (required) and `playhead`
(`ChapterPlayhead | null`: the chapter playback is in and its progress, from
`AudioPlayerService.chapterControls.playhead` or `chapterPlayhead()` in
`reader/audio/track-chapters.ts`) come in, a tapped row's index goes out as
`(pick)`. The current row carries `aria-current="true"`, fills to
`--chapter-progress` in `--accent-soft` and ends in its time left behind a
`schedule` icon. The row rules live in the component's own scss, the one place rows are
drawn; the rows inherit their font size from the list's
host and take their inline inset from `--chapter-row-inset` (`--space-3`), which
the queue zeroes for its nested rows and sets to `--fs-xs`.

Used by: the big player's chapter list, the queue's expanded rows, `app-episode-chapters` (the episode's list in the article header), `app-embed-chapters` (the list under an embedded video or SoundCloud track).

---

## 3. Conventions

### Density

Every list, rail and picker row derives its padding from one of the two token
pairs in [§1](#row-density) — never from raw `--space-*`, and never from a
literal. If a new surface genuinely fits neither, that is a design conversation,
not a third pair invented in a component stylesheet.

**Touch density is a pointer decision, applied locally.** The reader sidebar
raises its rows and hit zones to `--tap-target` (44px) under
`@media (pointer: coarse)` in `_sidebar-row.scss` (#185, #1749). The compact density
tokens themselves never grow — they are shared by the discover rails and the
admin catalog, which stay compact. A new touch surface repeats the pattern
locally: key on `pointer: coarse` (capability), never on viewport width
(presentation), and size hit areas with `--tap-target`.

### Sidebar cards (#1749)

The sidebar is a column of cards on `--surface-0`: the search card (desktop) or the "Feeds" header with refresh, add feed, open a web page (#2999) and close (phone), then the two view groups, in organise mode a Favorites, Kept and Labels card and a Saved searches and Followed stories card (#3257), Tags, Feeds, one per network, and the footer. A card is `glass-rim.filled(var(--surface-1), var(--border))`, `--radius-lg`, `--sidebar-card-pad`; cards stand `--space-2` apart (`--space-3` on a coarse pointer). Only `.sidebar-body` scrolls: the search card and the Organise head sit above it, outside the scroller (#1332, #1798), while the phone's "Feeds" header scrolls away with the body. The footer card rides at the end of the body (`margin-top: auto`) and scrolls with it; its layout and theme row wraps when 44px touch targets do not fit on one line. The mixins live in `reader/shell/sidebar/_sidebar-row.scss`.

**A row** is `row-geometry`: a fixed-height flex line, `0 var(--row-end, var(--space-2)) 0 var(--row-inset, <its lead space>)`, hover `--surface-0`, active `--accent-soft` with accent text, glyph and count. Its height, insets and type size come from the surface it sits on, through the inherited `--row-h`, `--row-inset`, `--row-end` and `--row-fs`, so a row component never reaches into its parent and a parent never pierces a row. The text it trims is the row's `.name` or `.label`; a row whose text sits deeper names it with `$text:`, as a saved search does for the term beside its W/P pills.

**The right edge is columns, per surface.** Every row and head ends count · ⋯ (28px) · chevron (28px) · 8px. A row without a ⋯ puts an empty `.slot` there, and `.slot` and the ⋯ host both carry `margin-right: calc(var(--space-3) * -1)`, so the count sits in the same place either way. A row without a chevron ends in an empty `.trail`. On a coarse pointer the desktop row ⋯ and `.slot` go and the chevron column is 44px. Saved-search and followed-story rows keep theirs on every pointer (*Digest rows* below). Two more stay: the network (Bluesky, Mastodon) head's, the only phone entry to account management, and organise mode's. There the ⋯ of all heads stand in one column and all chevrons in another (#3257): the Favorites, Kept and Labels, Tags and network heads carry both, the Saved searches, Followed stories and Feeds heads only a chevron. Rows of labels, saved searches and stories carry their ⋯ in the chevron column; feed and tag rows keep theirs in the ⋯ column; a network's feed groups have none. The Favorites, Kept and Labels heads and their label rows (#2585) carry a ⋯ on a coarse pointer only there: the heads take the section heads' lead space and columns (#3257) and the label rows lead with the handle column as feed rows do (Unlabeled with a `.handle-gap`), so the rows shift when it toggles, as plain text with no count, and the ⋯ in the chevron column.

**The view groups** (#2593). Two `.card.views-group` cards in `sidebar.component.html`: All items (a folder over Recently read, Liked and Shared), Favorites, Kept, Labels; then Saved searches, For you, Your stream, Trending, Followed stories. In organise mode the same two hold only Favorites, Kept and Labels, and Saved searches and Followed stories (#3257). A card with no view showing is `display: none`. Under the airy style each group is a section with the faint rule above it, except the first outside organise mode, which sits under the search band. A view head (`row.folder-head`: `.folder-head` with a `.section-link`, a bare `size="md"` icon, `.label`, `.section-count`, `.slot`, then `.chevzone` or `.trail`) is a view row in everything: height, inset, type size, weight 400 (600 when current, like an active row), muted lead, the same states, and its count in the plain rows' column. It draws no band when open.

**Collection blocks** (#2581, #2585, #3215, #3228). Favorites, Kept and Labels (`app-sidebar-collection`) are view heads with the star, bookmark or label lead, the collection's total, and a chevron only while a label subfolder shows (open state in `localStorage`, collapsed by default; organise mode keeps its own, see *Phone*). A subfolder is a sub-row led by the label's own glyph (`app-label-glyph`) and its count in that collection (Labels counts unread posts, in its head and its rows, and shows no number at 0), in the block's own label order, as a drag or a move in one leaves the other two alone, while label pills follow Labels (#3230), "Unlabeled" last and fixed. Favorites and Kept list the labels in use there; Labels lists every label, used or not, and has no Unlabeled, so an unused label can be edited or deleted there. The Labels block shows only while an article has a label, as Shared shows only with a shared one, while organising too. The label rows are one `cdkDropList` that takes only its own block's labels: outside organise mode the whole row drags on a fine pointer (a coarse one cannot drag there); in organise mode, by its handle, and the label sheet also offers Move up and Move down, disabled at the ends. Unlabeled sits outside the list, with a `.handle-gap` there. Each label row and the Unlabeled row carry a ⋯, and so does each head: heads offer Export; labels Edit label… (a dialog for name, colour and icon), Export and Delete; Unlabeled Export. A ⋯ is named after its list and label ("Manage Kept – Work"), as one label stands in up to three blocks. On a fine pointer they are row menus. On a coarse pointer the ⋯ exist only in organise mode, where the three get their own card (after the hint, before Saved searches and Followed stories), the heads in the section heads' columns (#3257) and the label rows led by the handle column, the ⋯ in the chevron column, and open sheets on every pointer.

**Sublists** (#2581, #2593). A head's rows are one `.sublist`: sub-row height, `--fs-dense`, `--space-0` apart. A view head's (All items, Favorites, Kept, Labels, Saved searches, Followed stories) is `row.sublist`: it hangs `--space-5` in on the `rail` hairline under the head's lead in both styles. The rail reads `--rail-color`: `--border` boxed, `--airy-rule` where the airy sidebar sets it. A network's is `row.sublist($boxed: flush)`: flush in the boxed card, hung on the rail only under the airy style.

**Digest rows** (#3200). A saved search and a followed story share one row menu (`<app-sidebar-row-menu>`, its ⋯ in the column of every other ⋯, the chevron column empty; on a coarse pointer the ⋯ takes that column, and `row.menu-takes-chevron-column` hands the open menu the `--pop-right` that keeps it inside the row): an `<app-menu-checkbox>` "Include in digest", which flips at once and leaves the menu open, a rule, then the danger item, "Remove saved search" (asks first) or "Unfollow story" (does not). An included row wears `<app-digest-marker>`, an `--accent` envelope just before its count; `row.row-parts` keeps the count's width when it is empty or hidden (#3108), so the envelopes stand in one column beside counts of up to three digits; a longer count pushes its row's envelope to the left. A row that is not included shows nothing there. With mail or the account's digest off, the checkbox, its rule and the marker are gone and the removal stays. A row on Settings › Rules shows the switch a followed story's header has, just before "Edit", on every label rule; a mute rule has none and keeps no slot for it; all of it is gone with mail or the account's digest off. The rule dialog then hides its "Include in digest" line (a label and an `<app-toggle>` on one line under the action's note, for "Add label" only). Organise mode lists both (#3257), a list without rows showing no head: every row without "Show more", counts, links, new-article bubbles, drag handle or current highlight, indented by the handle column so it lines up with the label rows. The row's ⋯ (`Manage {name}`, "Followed story" for a story without a headline) sits in the chevron column and opens a bottom sheet: "Include in digest" as a check that follows the live row, a rule, then the same danger item. The envelope stays, and offline the card is inert. A followed story's header has the switch too, as a third button after Hide and the bell (#3275): the outlined `mail` glyph in both states, `--accent` when included and muted when not, gone with mail or the account's digest off.

**The notifications bell** (#2240, `<app-sidebar-notifications-bell>`) sits in a network's head after the '+', before the count, only while the network has a connected account and not while organising. It is a `row.chevron` button with a `size="dense"` bell, a link to the network's notifications, and turns `--accent` while they are showing. Unseen notifications ride the bell's shoulder as a `count-badge.disc`, capped at `99+`; at 0 there is no disc. The disc is `aria-hidden`: the link's label carries the count ("Bluesky notifications, 3 unseen"; at 0 just "Bluesky notifications"). The count is never added to the head's.

**Section heads** (`section-head`: Tags, Feeds, a network) are 13px/600 `--text-secondary`, sentence case; the size sits on the head, so its lead space follows the title's font, and the title centres on the head's line with no optical nudge. Their title still opens the combined list (#1735). When that list is showing, the whole head row is `.current`: the full-row `--accent-soft` fill with accent title and count. While organising the heads stay neutral and draw no open band, and the title toggles the folder instead of opening a list (#3257).

**Nesting** (two levels below the top, #1736, #1790). An open tag is a grey group (`.group.open`, `--surface-sunken`). Each child tag sits in its own `--surface-1` box, and a grandchild's box is a `.tag-child` inside that one, on the same background and marked only by the compounded margin; the parent's own feeds follow the boxes. Rows inside a box start at the box's edge again, so every chevron keeps the same gap to its own surface. The drop lists stay top-level siblings: the group and the box are plain divs, and the heads and feed lists are rendered through `#tagHead` / `#tagFeeds` templates.

**Phone.** The drawer is a full-height sheet over the app bar, flush left, `--drawer-shadow` over `--drawer-scrim`. Organise mode swaps the header for "Organise" and **Done**, pinned above the body; once the body leaves the top the head takes `.collapsed` (base-size title, sub-row-height Done). It leaves out All items, For you, Your stream and Trending, and lays its rows out as handle (40px) · body · ⋯ · chevron, the last two 44px (*The right edge is columns* above; saved-search and story rows have no handle). Every folder starts collapsed each time the mode starts, the one of the open list included (#3257): Favorites, Kept, Labels, Saved searches, Followed stories, Tags, each tag, Feeds, each network and its feed groups. The head's or row's title or chevron toggles it (a handle still drags, a ⋯ still opens its sheet), and the drawer's folders are as before after Done. A feed can be dropped on a collapsed tag, and a feed drag shows the collapsed Feeds rows (from Feeds to a tag, Tags has to be open). Organise mode's tag sheet offers Edit tag, Move up, Move down, the five surface switches (All items, For You, Your stream, saved searches, Trending) as checks, and Delete tag; the moves reorder within the sibling set the drag uses and disable at its ends.

**Airy** (#2493). The Settings choice `sidebarStyle` (`airy` for a new account since #2565, `boxed` the other option, under the magazine style) puts `.sidebar-airy` on the shell's `aside.sidebar`, and every airy rule is scoped by that class; the magazine's `.airy` is a separate choice. The column is one sheet (`--airy-sheet`: `--surface-2` in light, `--surface-read` in dark) with no card boxes, drawn with hairline rules (`--airy-rule`, and the fainter `--airy-hrule` between sections). The search row is the list header's band, its height and one inset rule running into the header's own. The sheet's edge is a hairline with a faint cast (`--airy-edge-cast`), both shadows so they add no width (#2565). A section head is a heading with no band when open; a network's rows hang `--space-5` in on a hairline, as the view sublists do in both styles (*Sublists* above), while Tags and Feeds keep their own nesting. The current row is accent text plus a 3px inset accent bar, and hover keeps today's fill.

### Notifications list (#2240)

A network's notifications (`reader/notifications/notification-list`) take the entry list's place in the list pane and borrow its chrome from `theme/_list-chrome.scss`: the floating list header (`floating-header`), the rows' `$header-clear` and `$corner-clear`, the error banner under the header. The list reads only what the server has stored; nothing on it fetches from the network.

- **The header** carries the network's logo and "Notifications", then only Refresh and **Mark all seen** (`done_all`, disabled once nothing is unseen). No order, no unread switch, no mark-read discs.
- **A row** is `icon-lg` kind glyph · body · side at comfortable density: the avatars, the sentence with the actors in bold, the excerpt, and the receiving account when the network has several. The side holds the narrow time and, while unseen, an 8px `--accent` dot under it. Unseen is the dot alone, never a row tint.
- **A row is a link** that opens the post or profile on the network, in a new tab.
- **Hints** sit above the rows as `app-warning-box`, one per problem (a missing scope, a lapsed connection), with a warning glyph in `--warning`, `--fs-sm` text and an accent "Reconnect …" link to Settings → Social.
- **The foot** is a sentinel while more is stored, then the muted, centred 30-day end line; an empty list says so in the same style instead.

**Followed stories** (#2982). The count column holds a story's unread articles, as on its page, and falls as one is read; the head sums them. What joined since the last visit is a bubble on the bell (`<app-sidebar-followed-bell>`): the `count-badge.disc` the network bells wear, capped at `99+`, gone at 0 and once the story is opened. It is `aria-hidden`, with "3 new" beside it for a screen reader. It hangs from its right edge, so a wide count grows over the bell and not over the title. The rows run most unread first (#3145), a tie in the server's order; as under saved searches, a row moves as soon as its count changes (`unreadFirstRows`, #3157). Past six stories the rest wait behind `<app-sidebar-show-more>`, the open story staying in view, as under saved searches.

### Account menu and avatar badge (#2240)

The app bar's account button wears the unseen-notification total on its avatar; the menu under it lists where those notifications are.

- **The badge** is a `--accent` disc on the avatar's top-right, `--icon-sm` tall with a `--surface-0` ring, the numeral in `font-size: 10px` (an escape hatch: `--fs-xs` overflows the disc at two digits). It is hidden at 0 and caps at `99+`. It is `aria-hidden`; the button's label carries the count ("Account, 6 unseen notifications").
- **The menu** is 288px wide at `--radius-lg`, in `glass-rim.filled(var(--surface-2))`. Top to bottom: the signed-in head (avatar 32, the email, a muted "Signed in"), a separator, the **Notifications** group, a separator, Settings and Admin (admins only), a separator, Sign out. Every item is an `icon-md` glyph and a label at `--control-h` (`--tap-target` on coarse pointers); Sign out is `--text-secondary`.
- **The Notifications group** appears only while a network has unseen notifications: a `--fs-sm` heading, then one row per such network, in network order, of its logo, its name and its count as an accent `badge` pill. A row opens that network's notifications list and closes the menu.

### Hidden-feed favicon

A feed hidden from All items, For you, saved searches or Trending (#688, #2202) shows it on its favicon, not with a trailing glyph. Settings → Visibility lays every one of these switches, network, tag and feed, out in one matrix. Only the feed's own exclusions mark it: a network-level saved-search exclusion is not repeated on each of the network's rows. It marks the network (Bluesky, Mastodon) head's logo instead, with the same treatment and title (`row.hidden-feed-mark` in `_sidebar-row.scss` styles both). The favicon greys and fades (`--hidden-favicon-opacity`, `grayscale(1)`), and a small eye badge sits on its bottom-right corner:

```html
<span class="favicon-slot" [class.hidden-feed]="excluded()">
  <app-favicon [url]="subscription().faviconUrl" [avatarUrl]="avatarUrl()" />
  @if (excluded()) {
    <app-feed-exclusion-marker [surfaces]="markerSurfaces()" />
  }
</span>
```

The rules a future marker should reuse:

- **It marks the lead, not the line.** The badge rides the favicon, so the label and the count keep their places whether or not it shows.
- **The badge is a chip of its own surface:** `--surface-1` with a 1px `--border` ring, so it reads on the card, the grey group and the inner box alike.
- **Every other favicon renders at full strength.** Only the hidden state fades.
- **A `title` and an `aria-label` name the exact condition** (`exclusionTitle()`), never a generic "hidden".

### Text-size control

`<app-text-size-control>` (local to the sidebar, #1382) sits directly above the
brightness control and shares its shape (`segmented.stepper-bar`): `text_decrease`,
a bar whose fill marks the step and whose label is the percentage, `text_increase`. Steps are 90–150 % in tens,
default 100, per device and theme-independent (`sfr.textSize`), never per account.

The setting is one root property, `--text-scale`. The content area takes the global class
`text-scaled`: the list `.rows`, `.empty-wrap`, `.list-error`, the article `<article>` and its
`.placeholder`, the notification rows, and the duplicates popover (a CDK overlay sits outside the
page's containers, so it takes the class itself). The class multiplies the `--fs-*` and `--icon-*`
tokens and the inherited font size by the scale, and sets `--icon-text-scale` (1 on `:root`),
which `app-favicon` and a `size="md"` `app-avatar` multiply their own size by.

Inside it everything follows the text size, text and icons, in every control: buttons, pills,
links and running text alike (#2524). "Icon" is a Material icon, a tag glyph, a network logo or a
favicon, with the poster avatar `app-favicon` shows in its place. An avatar in front of text (a
comment's byline, a quoted post's author, a notification row's actors) scales with it. There is no fixed-type control and no opt-in class: a new control
sized by `--fs-*` and `--icon-*` tokens, or by inheritance, scales by itself. A row that no longer
fits at 150 % on a phone wraps its actions to their own line (the kicker line), truncates a long
label with an ellipsis (a quoted post's date), or collapses a bar's labels to their icons where
the bar already does so at narrow widths.

Controls and labels on a picture scale like any other: the ALT and GIF badges, the Short badge,
the play button over a thumbnail and "Open in reader" on a link card, text and glyph alike; at 150 %
each still sits inside its picture. What keeps its size is the picture itself (thumbnails, picture
tiles) and a glyph that stands in for one: the favicon in a story-sources mini card's tile
(`--icon-text-scale: 1` on `.thumb.tile`). Spacing does not scale.

The control does not reach outside the content area: the app header, the sidebar and the phone
drawer, the list header, the article's bar, the floating corner buttons, dialogs, menus and
Settings keep their size at every step. A new reading surface takes `text-scaled`.
`frontend/e2e/icons-follow-text-size.spec.ts` measures the rule: per surface, text, icons and
avatars scale by the step, pictures and chrome stay, and nothing is cut at 150 % on a phone.

### Brightness control

`<app-brightness-control>` (local to the sidebar, #832) renders
`<app-stepper-bar>` with a moon (`dark_mode`), a solid progress bar and a sun
(`light_mode`) in the segmented frame it shares with the view-controls groups
(`theme/_segmented.scss`). The bar is one full-height fill over a track the
same surface as the glyph buttons; the soft accent tint is the indicator. It
fills with brightness — empty at the darkest step, full at the brightest — so
the light default sits at the full end and the dark default at the middle.
Clicking the bar resets to the default; the moon disables at the floor and the
sun at the top. A visually hidden `<output aria-live="polite">` reads the value.
Steps are per device and per mode (`sfr.brightness.light` / `.dark`), never per
account.

### Sticky and scroll

**Stickiness lives on the flex-child host, never on an inner wrapper.** A sticky
element inside a content-height host has no room to stick: the host is exactly as
tall as its content, so the sticky element hits the bottom of its containing
block immediately and scrolls away with its parent. This is exactly the
`category-rail` bug #126 reported. The fix is `position: sticky` on `:host`, with
`align-self: flex-start` and a `max-height` so the rail can scroll internally
when the categories outrun it:

```scss
:host {
  position: sticky;
  top: 0;
  display: block;
  align-self: flex-start;
  max-height: 100cqh; /* NOT 100% -- see below */
  overflow-y: auto;
  overscroll-behavior: contain;
}
```

**The reader scrolls the page (#2038).** The list's rows lie on the document; its chrome —
app bar, `.under-header`, list header, rail, corner discs, audio bar — is `position: fixed`.
List chrome sits in the entry list's two `.list-frame`s, placed by `--list-column-left` and
`--list-column-width`, which the shell measures off the `.list` column because `fixed`
measures from the viewport; everything pinned to the foot leaves `--audio-bar-h` free. The
frames take that box from `page-chrome.list-column-box` (`theme/_page-chrome.scss`), and a
pinned page layer takes it from the same two properties. The wide sidebar column, the pane
divider and split view's reader pane are sticky flex children (`page-chrome.pinned-column`:
`top: 0`, a viewport-tall height, `align-self: flex-start`) whose scrollers set
`overscroll-behavior: contain`. A new fixed element is checked for a transformed, filtered or
contained ancestor (#100).

**A full-screen article takes the page from the list (#2038).** The shell's `PageScrollOwner`
keeps one page and a stack of layers (`appPageLayer`: the list column, each `.article-overlay`).
Each article of a related chain is a layer of its own, and so is a link page opened over one, so
back uncovers the article beneath with its offset and open section as they were (#2969). A covered
article is quiet: its players stop and nothing in it autoplays.
The top layer is in the flow and owns the document's offset; every layer beneath carries
`.page-pinned` (`position: fixed` in the list column's box, shifted up by `--page-pin-top`), so
it looks exactly as it did, and its `PageScrollHost` reports the pin, hears no scroll and moves
the pin on a write. While hidden it carries `.page-covered` too. Back pins the leaving layer,
uncovers the one beneath and writes its offset in one call, before the next paint. The uncovered
layer stays pinned, its height reserved on `.main`, until `PageOffsetHold` lets go (600 ms, or the
first touch, wheel or key): iOS WebKit blanks a layer that joins the flow in the frame the page is
scrolled (#2969). An article layer on the page never clips itself, as iOS WebKit
blanks a clipped one for some frames when the offset is written (#2969); `.body` cuts the swipe's
overflow. The article layer's chrome sits in two zero-height **sticky**
wrappers (`.chrome-head`, `.chrome-foot`), never `fixed` boxes: the frame's swipe and the
overlay's slide transform their ancestors, which would trap a fixed child (#100). While pinned,
they turn absolute at `--page-pin-top`. The band the chrome covers pads the article's own content
as `scroll-margin-top`, never the root as `scroll-padding-top`: the root's padding also covers the
sticky chrome and the sticky sidebar, and the browser scrolls a focused control it thinks is
covered, so tabbing into the toolbar threw the article to the top. Split view's reader pane has no handoff and keeps its
element scroller; a split ↔ full-screen switch remounts both panes, which land on their
remembered offsets (a resize can shift those by a row first, through the browser's scroll
anchoring).

**A percentage height inside an overlay panel silently resolves to `auto`.** The
panel is sized by `max-height` alone, and a `max-height` does not make a box's
height definite — so every `height: 100%` / `max-height: 100%` below it computes
to `auto` with no warning, no lint and no visible breakage until the content
outgrows the screen. The rail carried `max-height: 100%` for two years and it
never once applied; the cap only appeared to work because the categories
happened to fit (#561). The same fact is recorded from the other direction in
the `fill-mobile` note in `overlay-panel.component.scss`.

A descendant that must measure the panel body therefore needs the consumer to
opt in to **both** `--panel-h` (gives the panel a definite height) and
`--panel-body-container: size` (makes the body a size container), and then to
measure with `cqh` rather than `%`. Only discover does this today.

**A horizontal strip is not a navigation list once it outgrows a screen.** The
picker's category chips are the only way to reach a category on a phone — the
rail is hidden below the breakpoint — and as one nowrap strip 23 categories ran
to **eight screenfuls** of sideways swiping, with nothing on screen to say more
existed. A category sitting 13th was reported as missing from the live instance
(#561). Chips that serve as navigation wrap into rows and scroll down, capped so
a cut-off row does the "there is more" signalling a cut-off strip cannot.

**A sticky box's cap and its travel want opposite things from its parent.** Cap
it with a percentage and the parent must be one screenful — which is also the
end of the sticky range, so the box scrolls away the moment it is short enough
to fit. Give the parent its content height instead and the travel is right but
the cap is gone. `cqh` is what breaks the tie: it measures the scrollport while
leaving the containing block tall. Both directions are regression-tested in
`frontend/e2e/discover-rail-scroll.spec.ts`, one test each — a fix for either
one alone re-breaks the other.

**A sticky box only travels inside its containing block's _content_ box, so
padding on the parent strands it early.** The article's progress bar is sticky to
the bottom of the reading pane, and the reading tail used to add half a viewport
of `padding-bottom` to that same parent: the bar therefore ran out of containing
block half a screen above the true bottom and scrolled out of sight over the
tail, exactly where the reader was finishing the article (#238). The fix is to
put the space in flow instead — the tail moved onto the `<article>`, which leaves
the parent's height identical and gives the sticky child the whole range.

**A scroll cue on a pane is sticky, never fixed.** `position: fixed` resolves
against the viewport, so a bar meant for one pane runs on under its neighbours on
the split layout — and any transformed ancestor re-anchors it to that ancestor
instead (the trap #100 documents for the back-to-top button, and the reading pane
carries a transform through its return gestures). Sticky is scoped to the pane by
construction and immune to both.

**An internal scroller gets `overscroll-behavior: contain` only where chaining
would give the wrong answer.** Reaching the end of the category rail must not
hand the wheel to the panel body behind it — the sections would scroll and the
rail would appear to jump to a category the reader never picked. The panel body
contains for the same reason: the reader behind the dialog must not move. In use
by the overlay panel body, the category rail, the category chips and the icon
picker grid.

**It does not belong on a nested list whose only outer scroller is the dialog
body.** The edit-subscription tag list capped itself at 220px and contained its
overscroll; on a short phone the dialog body was still left needing a few pixels
of its own scroll, and containment swallowed exactly that remainder. Because the
list fills most of the dialog, nearly every touch starts inside it — so the last
tag was unreachable for good (#561). Chaining is the only fix: the cap cannot
adapt, because sizing the list against "what is left" would need the dialog to
have a definite height, which it does not. Stopping the gesture at the dialog is
already the panel body's job, and it still does it. The add-feed dialog's tag
list has the same shape with a 160px cap; it has not been reported, but it is
the same trap.

**Chrome a tap must reach stays outside the scroller.** On iOS a tap inside a
scroller that is still coasting only stops the scroll; no click fires. The list's
header always sat beside `.rows`, so its icons worked mid-fling, while the
article's toolbar, nameplate and back-to-top button sat inside the article's own
scroller and swallowed the tap (#1332). Float such chrome over the scroller and
reserve its height, as the list and the article both do now, or stack it as a
`flex: none` sibling above an inner scroller, as the sidebar does (#1798).

**Content beneath a floating bar offsets by the measured height plus `--bar-gap`,
never by a literal:**

```scss
padding-top: calc(var(--app-bar-h, var(--bar-h)) + var(--list-bar-h) + var(--bar-gap));
```

One value (`--bar-gap`) tunes the gap everywhere.

### Corner cluster (#2203)

The list and the article float their discs in one `.corner-cluster`
(`circle.corner-cluster` in `_corner-circle-button.scss`): the actions
(`.corner-actions`) and the pair (`.end-corner`: back to top, then the outer disc —
the list's sidebar, the article's back).

- **Stacked, on every pointer** (#3155): everything stacks in one bottom corner, within
  thumb reach: the actions in a column over the pair's outer disc, `--space-2` inside a
  group, `--space-5` between the column and the pair. The list's column reads mark all
  read, mark above as read; the article's label, save, favourite, share.
- **Always there:** the list shows back to top and mark above as read whenever it has
  entries, not only once scrolled (at the top both are harmless no-ops). Every list
  with mark all read has mark above as read under it, so mark all read sits at one height.
- **Handedness** (Settings → Appearance, per account): right puts the stack in the
  bottom-right corner; left mirrors all of it, the outer disc on the left edge.
- Every disc is the same grey (`--text-muted`) at 35% over a frost, so the rows show
  through; only an active toggle (favourite or save when on) takes the accent.
- The list drops the column below `18rem` of list height
  (`$container-list-corner-cluster`), where it would ride over the header, and keeps
  the pair (a landscape phone); below `13rem` the whole cluster hides.

### Overlay

Every interrupt surface renders inside `<app-overlay-panel>`. Every
`dialog.open()` passes `panelClass: 'app-dialog'` — the class lands on the CDK's
`.cdk-overlay-pane` and is what lets `styles.scss` size the pane to the viewport
on a phone, which the full-screen panel needs to reach the screen at all.
Per-consumer width and max-height come from `--panel-w` / `--panel-max-h` set on
the consumer's host.

The CDK's structural overlay CSS is imported by `src/styles.scss`, not by
`angular.json`, so every build configuration gets it. Without it a dialog renders
as a plain block appended after the 100vh reader shell — a full viewport below
the fold (#85).

### Selection share (#1970)

A selection in the article body offers a search for up to ten words (#3064) and a quote from three words on. On a fine pointer a pill-shaped bubble sits under the selection's last line (CDK overlay, `--radius-pill`, glass rim, `--panel-shadow`). On a coarse pointer a bar docks at the foot of the article (the layer's `articleDock` slot). One `<app-selection-share>` per article view, mounted in that slot, renders whichever the pointer calls for; both hold `<app-selection-actions>`. For 3–10 words it leads with a search `appIconButton`, then a hairline divider, one `appIconButton` per connected network and `<app-share-button appearance="compact">`, spread across the phone bar. For 1–2 words it holds only the search button and its `Search for "…"` label, and the whole row is the tap target. Past ten words there is no search: the phone bar shows the word count, the quotes and share. The word count shows only when there is no search. The bubble, the share trigger and its menu wear `appKeepSelection` (`src/app/shared/keep-selection/`), so a mouse press keeps the selection.

### Link menu in article text (#3137)

Opens a link in an article in the app's reader. The preference `articleLinkMenu` is **off by default**; off means no listener, no style and no change to any link, and a plain tap or click always opens the original.

- **Regions:** `appLinkRegion` marks the server HTML it serves: the article body, a comment's text and a thread's further posts. Lists, summaries, cards, quoted posts and link cards never carry it. One `ArticleLinkMenu` per article page serves all its regions.
- **Which links:** `http(s)` links without a picture in them. Jumps within the page and other schemes keep the browser's own menu. Hashtags and mentions (the whole link text is one word starting with `#` or `@`) get the sheet without "Open in reader", and no bubble.
- **Touch:** a 500 ms hold opens the action sheet, titled with the link's host.
- **Mouse and keyboard:** one `<app-link-bubble>` per article page, mounted in the layer's `articleDock` slot, shows an "Open in reader" pill, with the link's host after the label in `--text-secondary`, above the end of the pointed line, or below it where there is no room (CDK overlay, `--radius-pill`, glass rim, `--panel-shadow`, `appKeepSelection`). It comes after 300 ms and goes 400 ms after the pointer or the focus has left, and at once on Escape or a scroll; a scroll during the wait starts the wait again. While its button has the focus, the mouse leaving does not close it, and however it goes, the focus returns to the link. An Escape pressed anywhere but on the link or in the bubble closes the bubble and still does its own work. It yields to the selection bubble and stays away offline. Tab on the link moves into it; Tab, Shift+Tab or Escape in it returns to the link.
- **The opened page** goes by its card's site name, else the name the page gives itself, else its host, so the byline and the split pane's bar always name a source (#3196).

### Audio player chapters (#1810)

Chapters are view-less data on the track (`AudioTrack.chapters`), saved and
restored with the playlist; every surface reads the current one from
`AudioPlayerService`. Where they show:

- **Mini bar:** the title line leads with the chapter, the track title after a
  middle dot in `--text-muted`. Chevron buttons flank the transport while the
  track has chapters; previous/next stay track steps, as they do on the lock
  screen. Below `bp.$bp-sm` the bar is a grid of three rows beside the artwork
  (`--space-7 + --space-5` square): title with the playlist and close buttons,
  the full transport, the scrubber.
- **Big player:** a chapter strip under the transport (previous chapter, the
  current title over "Chapter n of N" and its time left, next chapter); the
  chapter list under the extras, toggled by the strip's title and its own
  heading. It opens by itself only for the only queued track; a longer queue
  starts with it closed (#1821).
  On a phone the closed chapter and playlist cards fit the first screen (#3022):
  `--closed-cards` reserves their height and the artwork gives up the room, down
  to its minimum.
- **Queue:** a chaptered row shows its count after the duration and a chevron
  that expands `<app-audio-chapters class="nested">` inside the same draggable
  row; every row, the playing one too, starts closed, so the chapters never
  show twice on the phone sheet. The nested list is never a `cdkDropList`
  ([Gotchas](../CLAUDE.md)).
- **Lock screen:** Media Session metadata puts the chapter in the title, the
  track as the artist and the feed as the album.

### A player that waits for a press (#3019)

When the browser refuses to start a track without a press, the play button of the
mini bar and the big player carries `.needs-press`: a ring that spreads and fades
until the track plays (`ping.around`, `theme/_ping.scss`), held still under
`prefers-reduced-motion`. The unsaved-changes dot of the settings save bar uses the
same ring. YouTube and audio files report the refusal; SoundCloud and Mixcloud do not.

### Player bar under embeds (#1815)

`app-player-bar` (mounted by `ArticlePlayerBars`, #1888) sits inside a landscape
video's `.reader-cinema` box and after a SoundCloud or other embed Listen can
play. A YouTube video or a SoundCloud track leads with **Listen**
(`play_circle`), which sends the embed's sound to the audio player and pauses
the visible embed, then the queue toggle (`aria-pressed`, "Add to playlist" /
"In playlist"); a landscape video ends with the cinema toggle
(`margin-inline-start: auto`). The bar shows at every width; only the cinema
toggle hides below `bp.$container-reader-cinema`.

The sound plays in a provider frame inside `.hidden-playback`
(`src/styles/_hidden-playback.scss`), the one sanctioned invisible iframe: fixed
in the bottom end corner at `opacity: 0`, never `display: none` or a zero size,
because a browser throttles or refuses media in a frame that does not render.

### Forms

`<app-field>` wraps a labelled control; the native control keeps its own
`formControlName` and its own attributes. Global control styling — border,
radius, height, padding, focus, disabled — lives in `styles/_controls.scss`,
because Angular's `ViewEncapsulation` does not style projected content, and
because a bare `<input>` outside a field should still look like the rest of the
app.

### Settings (#541)

**Save by control type.** A toggle or a select saves on change — an instant
persist confirmed by the one global toast. A text or number field is
dirty-tracked behind the `<app-settings-save-bar>`'s explicit Save, with the
"unsaved changes" indicator until the user saves. This is the settled save
model for settings; do not mix the two on one control. One exception: the image
address of the email digest saves when the field is left, like the rest of its
page, and a check of the address follows (#3269).

**Feature sections compose the primitives, they never restyle.** The Grouped
look lives in the `shared/settings/` primitives and the tokens. A feature
settings section composes `<app-settings-group>` + `<app-settings-row>` +
`<app-disclosure appearance="drill-in">` + `<app-settings-save-bar>` +
`<app-info-tip>`. It does not re-implement the look in its own `.scss`, which
holds only layout glue. If a section needs a new visual pattern, that pattern
becomes (or extends) a `shared/settings/` primitive first.

**Per-field validation (#845).** A settings row surfaces its own error via
`<app-settings-row [error]="…">`, an already-translated string, mirroring
`<app-field>`'s error slot. The control carries
`[attr.aria-invalid]="isFieldInvalid(field)"`, which picks up the shared danger
border from `styles/_controls.scss`. One `fieldError(field)` method merges
client-side checks with the backend 422 `errors` map — keyed by the DTO
property name — into a single code path per field; an edit to that field
clears its error. See `frontend/src/app/settings/admin/mail/mail-section.component.ts`
for the reference implementation. Adopt it when a form is next touched, not as
a sweep.

**The AI page's own patterns (#3176).** Two patterns live in `settings/ai/`,
because no other page uses them. Move one to `shared/` when a second page needs it.

- *Radio list with settings rows* (`model-row/`): the rows of all providers are
  one native radio group. The label fills the line; the chevron beside it opens
  that row's settings in the inset panel. The dot shows what the server has
  confirmed: during the check a spinner takes the radio's place, and a refusal
  shows under its row. Arrow keys only move the focus, because each selection asks the
  provider; Space selects.
- *Two-step header* (`setup-guide/`): an ordered list with a numbered disc per
  step. The open step has the accent disc and `aria-current="step"`, a finished
  one a check mark. The steps are not buttons. The step that opens takes the focus.

---

## 4. Enforcement and escape hatches

`frontend/.stylelintrc.json`, run by `npm run check` (which is `ng lint` +
`prettier --check` + `stylelint "src/**/*.scss"` + `jest`).

| Rule | Effect |
|---|---|
| `color-no-hex` | no hex literals — colours come from tokens |
| `declaration-property-unit-allowed-list` | `padding*`, `margin*`, `gap`/`row-gap`/`column-gap`, `font-size`, `border-radius` accept only `%`/`em`/`rem` — i.e. a raw `px` is a failure, and a `var(--space-*)` is not a unit at all, so tokens pass |
| ↳ same rule, sizing props | `width`/`height`/`min-*`/`max-*` additionally accept `ch`/`vw`/`vh`/`dvw`/`dvh`/`cqi`/`fr` (`cqi` sizes a box from its container, as a portrait cover in a split does) |
| `media-feature-name-unit-allowed-list` | `@media (width …)` accepts **no** unit — forces `bp.$bp-*` |

**Exempt** (all three rules disabled): `src/app/theme/**/*.scss`,
`src/styles/**/*.scss`, `src/styles.scss`. Those files *define* the tokens and
the global chrome, so they are where the literals belong.

### The escape hatch

A tuned component dimension that is genuinely not a spacing value — a panel
measure, a rail width, a menu min-width — disables the rule for one line, with a
reason:

```scss
/* stylelint-disable-next-line declaration-property-unit-allowed-list --
   tuned component dimension, not a spacing value. */
width: 220px;
```

The reason after `--` is mandatory in practice: without it the next reader
cannot tell a considered exception from an unmigrated literal.

### Standing rule: styles go in a `.scss` file

**Stylelint cannot parse `.ts`.** No `customSyntax` is installed, so it throws on
the first line of TypeScript and never reaches an inline `styles:` block:

```
src/app/shared/icon-picker/icon-picker.component.ts
  3:3  ✖  Unknown word booleanAttribute  CssSyntaxError
```

Therefore **component styles must live in a sibling `.scss` file referenced by
`styleUrl`**, or they are silently unenforced — no hex check, no `px` check, no
breakpoint check. All 48 styled components in `src/app` do this today; keep it
that way.

And: **never pass a `.ts` glob to stylelint.** It does not "lint the inline
styles too" — it fails the whole run with a `CssSyntaxError` per file. The
`npm run stylelint` glob is `src/**/*.scss` and should stay that way.

(Inline `template:` is fine — stylelint has no opinion on templates, and
`<app-icon-picker>` keeps one.)

---

## 5. Magazine blocks

The reader's magazine list (`frontend/src/app/reader/list/magazine/`) plans entries
onto thirteen single-entry block types and a source digest, introduced by #148 to replace a layout that had
collapsed to two-thirds compact rows. `magazine-block.ts`'s `BLOCK_HEIGHT`
holds the measured height each contributes to the planner's per-page budget;
`magazine-slot-fit.ts`'s `fits()` decides whether a given entry may fill a
slot of that kind. Heights are measured at a 390px viewport width and are
relative units for the budget, not a layout guarantee.

| Block | Height | Image | Fills when |
|---|---|---|---|
| **Hero** | 463px | full-width, adaptive `aspect-ratio` from the persisted dimensions (fallback 16/9) | image ≥ 500px wide, or width unknown but `imageUrl` is persisted, and the cover is not portrait |
| **Backdrop** (#3148) | 457px | fills the card, cropped, with the source line, headline, tags and actions over it on a `--photo-ink` scrim as tall as the text plus a 7rem fade; no summary. 4:5, and 3:2 from a 480px column; a headline too long even at its smallest size makes it taller. Boxed keeps the card's corners and a hairline rim; airy draws the picture square, as wide as the rules between blocks, with no rule above or below it. A failed picture leaves the text on plain ink | dealt, never planned (below): an entry whose picture is known to be ≥ 800px wide, not portrait and at most 2:1, with a headline of 1–90 characters; no post, share, community post, Short, story, thread or "Also in" line (`fillsBackdrop`) |
| **Link cover** (#3151) | 585px | a link share whose card is `<app-link-cover>`: the shared page's picture fills the card, its site, headline and two-line description over it, in the Backdrop's shape, ink and scrim (`theme/_photo-card.scss`). The post's whole text stays above the card, tags and actions below it. Boxed rounds the card, airy draws it square. A failed picture brings back the plain link card | dealt, never planned (below): any link block but a Trending story. A card without a picture, or with a headline outside 1–110 characters, stays plain in its place (`suitsLinkCover`): the card arrives after the row, and a plan that read it would reshuffle. The API gives no size for the picture, so a small one can look soft |
| **Link** (#1502) | 463px | the shared link's card, under the title and dek; the card states every chrome block shares | a link share (`sharesLink`: `share` is `link`) with its card, or one still being completed — pinned, whatever its slot |
| **Media** (#1522) | 463px | under the title and dek, with the card states every chrome block shares (a post's text clamps at 6 lines), the shared media uncropped and centred in its card: one item at its own aspect ratio, height-capped by `--media-share-max-h`; 2–4 in a 16:9 grid; a video plays inline through hls.js. A YouTube Short's cover is cropped to the picture's `imageAspectRatio`; its play button loads the allow-listed nocookie player in place, which goes back to the cover when an entry opens, the card scrolls away or the block is destroyed (`media-pause`) | a media share (`sharesMedia`: `share` is `media`) with at least one image or video — pinned like Link, whatever its slot |
| **Thread** (#1668) | per entry (`threadHeight`) | the root and its replies on `<app-thread-line>`, counted `n/N`; the root keeps what its own share shows (a media or quote share's media through `<app-post-media>`, a quote's `<app-quoted-post layout="block">`, a link share's card or its placeholder), and each reply's media and card sit under that reply | an entry with its author's self-replies folded in (`sharesThread`: `thread` is not empty) — pinned ahead of Link |
| **Quoting** (#1612) | per entry (`quotingHeight`) | the post's own media through `<app-post-media>`, then the quoted post nested in `<app-quoted-post layout="block">`: avatar, name, @handle, narrow time; the quoted text clamps at 8 lines, the post's own at 6; the quoted media in the media share's grid, a video playable in place. The quoted post's link card follows its media. Clicking the video plays it, the rest of the box opens the quoted post, the rest of the card the entry | a quote share (`sharesQuotedPost`: `share` is `quote` and `quote` is set) — pinned like Link |
| **Wide** | 321px | full-width band at 3:1 | image ≥ 400px wide, or width unknown but `imageUrl` is persisted, and the cover is not portrait |
| **Quote** | 180px | suppressed — the first sentence is set as the pull quote instead | snippet text ≥ 300 characters |
| **Split** | 150px | side image at 38% of the column (148px mobile / 258px desktop) | image ≥ 300px wide, or width unknown but `imageUrl` is persisted; a portrait cover keeps its shape (never narrower than 9:16), as tall as the 3:2 side box |
| **Kicker** | 140px | none — oversized title only | the entry has a summary to show as a dek |
| **Thumb** | 90px | fixed 88px box, `aspect-ratio: 4 / 3` | any persisted image; a portrait cover keeps its shape (never narrower than 9:16), 66px tall |
| **Compact** | 66px | none | always |
| **Group** (source digest) | ~300px (not in `BLOCK_HEIGHT` — it consumes entries directly, not a template slot) | none — each row inside is a `<app-entry-compact>` | a same-source run of ≥ 3 entries whose source holds under 40% of the loaded entries |

**A cover's orientation is the shape of the picture it shows** (#1466): the API's
`imageAspectRatio` when the image file letterboxes the picture (a YouTube Short's 4:3
thumbnail holds a 9:16 cover between bars), else the declared width / height. Below
1 / 1.05 it is portrait; unknown dimensions are not.

**"Width unknown" is not the same treatment everywhere.** `fits()` reads the
persisted `imageWidth` and treats `0` (unknown) differently per kind. The three
large image blocks — `hero`, `wide` and `split` — trust an unknown width only
when `imageUrl` itself is a persisted field, because an inline `<img>` with
neither a persisted URL nor a known width is, in practice, a ~148px archive
thumbnail: exactly what used to produce heroes and bands with no real picture.
`thumb` is the exception — it accepts any image regardless of width, since its
box is fixed at 88px, so even that miniature thumbnail fills it cleanly, which
is precisely why it is the demotion target for the larger image blocks.
A known width is the wider of `imageWidth` and the widest served rendition
(`entryImage()`), the height scaled to keep the lead image's aspect ratio.

An entry that cannot fill its planned slot demotes transitively:
`hero → wide → split → thumb → compact`, and `quote → kicker → compact` —
never one step, since demoting a hero straight to `wide` in an image-less
view would still leave an image block with no image.

The reverse holds too: **an entry with a picture is never left in a text block**
(#1463). A `quote`, `kicker` or `compact` slot that receives one promotes to the
tallest image block the entry fills without outgrowing the slot — `quote → split`
(or `thumb`), `kicker → thumb`, and `compact → thumb`. What counts as a picture
depends on the family: the image family counts any usable image (`thumb`), the text
family only one that fills a `split`. Wire services ship a miniature with every
entry, so promoting those would turn the text family's pull-quotes into a wall of
thumbs.

**Some lists keep their order** (`keepsOrder`). Elsewhere the image family pulls the nearest picture to the front, and a page's
tallest slot may reach two entries ahead. Neither happens in Trending (#3287) or in a list drawn from network feeds only (#3321):
a network, one of its feeds, or a tag, section or All items without any other feed.

**Large cards are dealt after the page is laid out** (#3148, #3151, `withFeature`). Templates alone gave a mixed list one hero
or backdrop in about 30 blocks, because their one hero slot seldom meets a large picture. So an image-family page gives one entry a
backdrop or a link cover when the last of either is 4–5 blocks back, or else a hero when the last large card is 3–4 back. A page
that already has a hero gets no second large card; its hero can become the backdrop. An added card keeps clear of every hero,
backdrop and share beside it, never takes the last slot, and may raise its page to `FEATURED_PAGE_HEIGHT_CAP` (1500) where other
pages stop at 1100. A link cover takes the place of a link the page already shows, so it only keeps clear of other large cards and
the cap does not hold it back. A text-family page deals link covers and nothing else (`withLinkCover`).
It depends only on the page and the blocks before it, so the plan holds as more entries load. Neither card is in a
template or on the demotion ladder.
`fillsBackdrop` reads no field of `ENTRY_STATE_KEYS`: those arrive after the row, and the card would change shape
under the reader.

**Each image block states its rendered width as `sizes`.** An entry with a
rendition ladder (`imageRenditions`, #1330) gets a `srcset` through
`RenditionsDirective` (`reader/list/renditions.directive.ts`), and the browser
loads the smallest file that covers the box. The values are upper bounds read
off the CSS above, and live in `reader/list/rendition-sizes.ts`; a block whose width changes changes its value too:

| Block | `sizes` | Read from |
|---|---|---|
| Hero, Wide | `(max-width: 728px) calc(100vw - 24px), 680px` | a full-width image in the `--magazine-measure` column, inset `--space-3` (boxed) or `--space-5` (airy) a side |
| Backdrop | `backdropSizes(ratio)`, by the picture's own ratio; for a 3:2 picture: `(max-width: 520px) calc((100vw - 24px) * 1.88), (max-width: 728px) calc(100vw - 24px), 680px` | the width the uncropped picture is drawn at, as the crop follows the card's height: a 4:5 card up to 520px, a 3:2 card above |
| Split | `(max-width: 728px) calc(38vw - 18px), 259px` | 38% of that card's content box |
| Thumb, list row | `132px` | the 88×66 cover box, up to a 2:1 picture |

A failing rendition drops the `srcset` (`fallBackToSrc()`) so the browser retries the
plain `src`; only a failing `src` hides the image.

**A link card is one component** (#1502). `<app-link-card>` (`reader/link-card/`) renders a
`LinkCardDto` in two layouts: `article`, under a post in the reader, and `block`, in the
magazine's link block, with the site line first and the image at `link-card.$image-ratio`
(1.91:1). `siteLine` (`first` or `last`) overrides where the layout puts the site line; a
quoted post's card sets `last` (#1974). `_link-card-layout.scss` holds the frame both share
with the `.link-card` that #1499 writes into stored bodies. The chrome is
`theme/_link-card.scss`'s `surface`, which the placeholder of a link share still being
completed shares.
A card with `openableInReader` carries an always-visible corner button (`--media-scrim`, `--on-media-scrim`; `--tap-target` on coarse pointers) that opens the page in the reader (#1664); comment cards leave it off.

**A quoted post is one component** (#1612). `<app-quoted-post>` (`reader/quoted-post/`) renders a `QuotedPostDto` in
two layouts: `block`, in the magazine's quoting block, clamped; `article`, under the post in the reader, whole, with
the absolute time. The box opens the quoted post through a stretched link; videos and the "Quoting a post by @handle"
line sit above it. A quoted link post's card (#1974) sits inside the box as an `<app-link-card>`, above the stretched
link too, in the quote's own layout with its site line last (image, title, description, then site, as in the Bluesky
app); it opens in the reader as a layer in the article and alone in the magazine. The quoted post's media and the
media block's share `<app-post-media>` (`reader/media/post-media/`), whose grid lives in
`reader/media/_post-media-grid.scss`. A quote share's magazine height is computed per entry
(`magazine-block-height.ts`), calibrated at 390px like `BLOCK_HEIGHT`. A quote share can also carry link cards; the
reader view shows the quoted post first, then the cards.

**The comments panel threads replies by indent** (#1616). Each comment sets `--depth` (capped at 5) and indents by
`--depth × --space-4`, a reply carrying a 1px `--border-strong` thread line; below `bp.$bp-sm` the indent caps at two
steps of `--space-3`. A reply's avatar and initials share `theme/_avatar-tone.scss`'s `tones` with `<app-quoted-post>`.

---

## 6. Deliberate exceptions

Each of these was decided during #126 and looks like an oversight from the
outside. They are not. Read the reason before "fixing" one.

**`admin-catalog`'s feed and category rows are a dense data grid, not a form.**
Most controls there have no visible label and no translation key — they are
identified by column position and `aria-label`. They take the global control
styling from `styles/_controls.scss` but not `<app-field>`, whose stacked label
would roughly triple the row height and destroy the grid. The two genuinely
labelled controls on that page (the OPML import file input and the import-mode
select) *do* use `<app-field>`.

**`discover`'s `.mark` keeps an explicit `--icon-sm` footprint.** It reserves
space for a check icon that is usually absent. Sizing it from its content would
let the card titles reflow the moment a card is picked. The token is doing
layout, not icon sizing, which is why it stays even though no icon renders.

**`_controls.scss` scopes `width: 100%` to `app-field` descendants.** Width is
layout, not chrome, so it belongs to the field rather than to the control. Set
globally it stretched the admin grid's selects to the full row width and pushed
each onto a line of its own.

**`_controls.scss` scopes its `:focus` rule away from checkbox, radio and colour
inputs.** Only controls that actually carry a border may trade the focus outline
for an accent border. The unscoped
`input:focus { border-color: …; outline: none }` has specificity (0,1,1) and
outranks `_base.scss`'s `:focus-visible { outline: … }` at (0,1,0) — which left
checkboxes, radios and colour swatches, none of which have a border to tint, with
no visible keyboard focus at all. That is a WCAG 2.4.7 failure, not a cosmetic
one. Since #1723 every ring is `outline: var(--focus-ring)`, the global rule and
the component ones alike: a 1px accent at 60% that reads as a hint, and `none` on
a coarse pointer (outside forced colours), where focus arrives by tap or by
script, not by keyboard. `cdk-dialog-container` has no ring at all: it is a
wrapper that takes a dialog's initial focus when nothing else can, not a control.

**`accent-color: var(--accent)` is set once on `:root` (#1624).** It is inherited,
so every native checkbox, radio, range and progress takes the theme accent; no
component sets its own.

**`entry-list`'s `- 44px` and `reader-header`'s `top: 44px` are positioning
offsets that coincidentally share the `--tap-target` number.** The first is how
far the pull-to-refresh chip parks above the bars; the second is how far the
account dropdown hangs below the account button's top edge. Neither is a touch
target. Tokenising them would couple two unrelated numbers, so that the day
`--tap-target` moves to 48px the chip would silently park in the wrong place.
Both sites carry a comment saying so.

**`ButtonComponent`'s hover rules are per-variant, not a blanket
`button:hover:not(:disabled)`.** `:not()` carries its argument's specificity, so
a blanket rule scores (0,2,1) and outranks `button.danger` at (0,1,1) — it would
repaint a destructive button's border in the accent colour on hover. Each variant
gets its own hover block instead.

**`entry-thumb.component.scss`'s `.img` fixes an 88px flex-basis.** It is the
thumbnail's tuned box proportion, not a spacing value the density scale
models, hence the `stylelint-disable-next-line
declaration-property-unit-allowed-list` comment at the declaration. Tokenising
it as a `--space-*` step would couple an unrelated visual constant to the
spacing scale, so the day spacing changes, the thumbnail would resize with it
for no reason.

**`entry-split.component.scss`'s `.img` fixes a 38% flex-basis.** It is the
split block's defining proportion — the direct fix for "the medium widget
shows images too small" (#148, was 88px) — not a spacing value either. It
carries no `stylelint-disable` comment because `flex`/`flex-basis` is not one
of the properties `declaration-property-unit-allowed-list` governs at all, but
the reasoning is identical to the thumb box above and is recorded in a plain
comment at the declaration so a future reader does not migrate it to a
`--space-*` token anyway.

**`entry-compact` hangs its actions on the kicker line, not on an
`app-entry-meta` row.** A source group shows up to four compact rows; a meta
row each would add a full line per item and inflate the group, while the
right-hand end of the kicker line is already empty — it only holds the time.
So compact projects `app-entry-actions` into the kicker line and leaves its
tag row pills-only. The projected element must stay inline: the kicker is a
`<p>`, and the HTML parser closes a paragraph at a block-level child, which
drops the icons onto a second line without any error.

**Three pills keep a look of their own.** The big player's Show video sits on a picture, so it takes
`--media-scrim` and `--on-media-scrim` over its `plain` tone. The tag picker's suggestions keep a dashed
`--border-strong` border, which says "not chosen yet"; they are `outline` pills that drop the ring, since a
gradient rim cannot show a dash. Add-feed's format fact is upper case with `0.03em` letter spacing.

**`<app-new-posts-pill>` is not an `[appPill]`.** An `[appPill]` is one word or one action on one element; this box
holds two buttons with a divider between them, and floats over the rows, so it needs a shadow and a frosted fill of
its own. It takes the neutral pill's rim to look like one of the family.

**A `chip` with a leading icon has `--space-1` more room at its start than after the icon.** Everywhere else an
icon has the same space on both sides, but the round end makes an even inset look cramped.
`e2e/icon-lead-first-line.spec.ts` expects the difference.

**Reader-body decorators use a plain `<details>`, not `<app-disclosure>`.**
Decorators work on the article body rendered via `[innerHTML]` (#903), which Angular
does not compile. So publisher FAQs are bare `<details>` that the FAQ pass (`reader-faq.ts`) tags and opens, building none; they are styled in
`article-content.component.scss`. A summary that drops the native marker includes
`bare-summary.marker-hidden` (`theme/_bare-summary.scss`), as `<app-disclosure>` does.

**A component inside the article body is mounted, not decorated (#1886).** A decorator that only marks up or adjusts body markup stays a decorator; a widget with its own UI is mounted. A decorator finds the place; `ArticleIslands` (`article-content/article-islands.ts`) mounts the component next to that place, after or before it (`mountAfter`/`mountBefore(anchor, Component, [inputBinding(…)])`), inside the Angular zone, tagged `.reader-island`, and destroys it before the next render. The body's element rules end at `.reader-island` (the `$prose` barrier, `:where(:not(.reader-island *))`, in `article-content.component.scss`), so the bare-element rules never reach a mounted component. Inherited properties still flow in from the body's host (font size, colour), except line-height, which `.reader-island` resets to `--lh-normal`. Class-rooted body rules (`details.reader-faq > …`, `.reader-slideshow--ready ol`, `.reader-card > :first-child`) are not barred either, so a component mounted inside such a wrapper checks them. Users: `app-embed-chapters`, `app-player-bar` (the Listen, queue and Cinema bar under a body player, #1888), `app-narration-toggle` (above a machine-generated narration player, `mountBefore`) and `app-slideshow-controls` (the arrows and counter of a body slideshow). A mounted component drives the body nodes it is handed and never moves them, because a same-DOM re-render releases every island.

---

## 7. Adding a new surface

1. **Reach for the shared component before writing markup.** A labelled control
   is `<app-field>`. A dialog is `<app-overlay-panel>` opened with
   `panelClass: 'app-dialog'`. An action button is `<app-button>`. A pill or
   badge is `[appPill]`. A tag or category is `<app-tag-glyph>`. An icon is `<app-icon>` at a named size.
2. **Derive every spacing value from a token.** No raw `px` for padding, margin,
   gap, font-size or border-radius. If you need a tuned dimension, use the
   documented escape hatch *with a reason*.
3. **`@use '<rel>/theme/breakpoints' as bp;`** and write `bp.$bp-sm/md/lg`. Never
   a literal in a media query — it will not lint, and a custom property will not
   match.
4. **Pick a density pair for rows** — compact or comfortable — and use it for
   every row on the surface.
5. **Put stickiness on the host**, not an inner wrapper, and give any internal
   scroller `overscroll-behavior: contain`.
6. **Styles go in a sibling `.scss` file**, never inline in the `.ts` — inline
   styles are invisible to Stylelint.
7. **Give a full border the glass rim** — `glass-rim.filled(…)` or
   `glass-rim.ring(…)` ([§1 Glass rim](#glass-rim-1402)), never a bare
   `border: 1px solid`; the coverage spec rejects one.
8. **Run `npm run check`** inside the Docker frontend container
   (`docker compose exec -T frontend npm run check`).

## 8. Adding a new settings section

Compose the `shared/settings/` primitives; do not restyle the look (see
[§3 Settings](#settings-541)).

1. **Name its menu group** in `SETTINGS_SECTIONS` (`settings-sections.ts`): `feeds`,
   `recommendations`, `configure`, `info` or `admin`. `pinned` is only Preferences,
   Appearance, Organise and Account.
2. **One `<app-settings-group>` per concern** — an icon, a title, an optional
   caption, and the rows inside it.
3. **One `<app-settings-row>` per control**, with the control projected on the
   right. Add an `<app-info-tip rowTitleTip>` for help on the title.
4. **`<app-disclosure appearance="drill-in">`** for an advanced or Expert
   grouping that expands in place inside the group, or for a long list of rows,
   with a counter in its summary (see [`<app-disclosure>`](#app-disclosure)).
5. **`<app-settings-save-bar>`** for the typed fields (text, number). Toggles
   and selects save on change instead — confirm those with the global toast.
6. **Extend `DraftSettingsService`** (`shared/settings/draft-settings.service.ts`)
   for the section's service: it owns `state`/`busy`/`failure`/`saved`, the
   typed-field `draft` with `dirty` and `pending()`, `load()`, `saveInstant()`
   for the on-change controls and `save()` for the bar. A subclass names its
   `endpoint` and maps server truth to the writable body in `bodyFromState()`.
   Confirm success with `toastOnSaved(svc, key)` (`shared/toast/saved-toast.ts`)
   from the component's constructor. A section with a Test row and typed
   connection fields (proxy, mail) includes the `probe-section` mixin from
   `shared/settings/_probe-section.scss` as its whole stylesheet.

```html
<app-settings-group
  [icon]="'smart_toy'"
  [title]="'settings.ai.forYou.title' | transloco"
>
  <app-settings-row [title]="'settings.ai.enabled.title' | transloco">
    <app-info-tip
      rowTitleTip
      [text]="'settings.ai.enabled.info' | transloco"
      [label]="'settings.ai.enabled.title' | transloco"
    />
    <input type="checkbox" [checked]="enabled()" (change)="toggle()" />
  </app-settings-row>

  <app-disclosure
    appearance="drill-in"
    [label]="'settings.ai.expert.title' | transloco"
  >
    <app-settings-row
      [title]="'settings.ai.temperature.title' | transloco"
      [stackable]="true"
    >
      <input type="number" [value]="temperature()" (input)="onTemperature($event)" />
    </app-settings-row>
  </app-disclosure>
</app-settings-group>

<app-settings-save-bar
  [dirty]="dirty()"
  [saving]="saving()"
  [saveLabel]="'settings.save' | transloco"
  [resetLabel]="'settings.reset' | transloco"
  [unsavedLabel]="'settings.unsaved' | transloco"
  (save)="persist()"
  (reset)="revert()"
/>
```
