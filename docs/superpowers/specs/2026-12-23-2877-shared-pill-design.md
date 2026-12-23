# One shared pill — design

Issue: #2877. Lars decided on 2026-12-23: existing pills converge on shared sizes, and the shared pill is a directive.

## Intent

About 40 pills each define their own size, inset, colour and icon spacing. The header's Offline pill ended up smaller
than the chips beside it, and the fix was to copy their geometry by hand (#2875). After this change a pill names a size
and a tone and gets everything else, so it matches its neighbours without anyone measuring.

## Goals

- One directive, `appPill`, and one stylesheet own every pill's height, inset, type size, colours and icon lead.
- Every pill in the mapping below uses it; the old pill mixins and utility classes are gone.
- `docs/design-language.md` names the sizes and tones and says when to use which.
- A pill's height changes by at most a few pixels, and Lars signs off on before/after screenshots.

## Non-goals

- No change to what a pill says or does: text, casing, links, clicks and ARIA stay.
- No backend change. No new dependency.
- No lint rule against hand-written pills. Tracks, dots and avatars use `--radius-pill` too, so a rule would mostly
  report them.

**It has failed if** a component needs to override a pill's height, padding, font size or colour to look right.

## Approaches

| Approach | Trade-off |
|---|---|
| **Directive plus one global stylesheet (picked)** | Size and tone are typed and the CSS ships once; `appIconButton` and `appListAction` already work this way. Every pill's template changes. A component can still override the look, so review has to catch that. |
| Sass mixin per component | Smaller diff. The CSS is compiled into each component, runtime tones need a class each, and optional mixins are how the pills drifted. |
| `<app-pill>` component | Dropped: pills are buttons, links and spans, so it needs a wrapper or a variant for each. |

## The directive

`frontend/src/app/shared/pill/pill.directive.ts`, styled by `frontend/src/styles/_pill.scss` (loaded by `styles.scss`).

```html
<button appPill="chip" tone="signal"><app-icon name="cloud_off" size="sm" />Offline</button>
<a appPill="compact" [routerLink]="…"><app-tag-glyph … /><span class="pill-label">{{ tag.name }}</span></a>
<button appPill="chip" [pressed]="tag.id === activeTagId()">…</button>
```

| Input | Type | Default |
|---|---|---|
| `appPill` | `'mark' \| 'badge' \| 'compact' \| 'chip' \| 'control'` | required |
| `tone` | `'neutral' \| 'outline' \| 'filled' \| 'accent' \| 'signal' \| 'plain' \| 'success' \| 'warning' \| 'danger'` | `'neutral'` |
| `pressed` | `boolean` | `false` |

It only stamps classes. The host keeps its own ARIA (`aria-pressed`, `aria-current`), because the right attribute differs.

### Sizes

Heights are the whole box, a 1px border included. Every pill has that border, transparent where the tone draws no rim,
so tones never differ in height.

| Size | Text | Height | Sides | Use it for |
|---|---|---|---|---|
| `mark` | `--fs-2xs` | 12.5px | `--space-1`, border included | a one-letter mark after a name in a dense row; added at the sign-off, where `badge` was too big |
| `badge` | `--fs-xs` | 18.5px | `--space-2` | a word or count you only read; it fits in a line of 13px text without making it taller |
| `compact` | `--fs-xs` | 22.5px | lead space of `--space-0` | an 11px pill you can press, and any pill sharing a row with those |
| `chip` | `--fs-sm` | 29.5px | lead space of `--space-1` | the standard 13px pill, pressable or not |
| `control` | `--fs-sm` | `--pill-control-h`, by default `--control-h` | `--space-3` | a pill in a row of fields and buttons |

- `line-height` is `--lh-normal` in every size but `mark`, and `font-weight` 400 in every size and state, so selecting
  a pill never moves its neighbours. Digits in a `badge` are tabular, and a `badge` is at least as wide as it is tall.
- **One scale for content and chrome.** `.text-scaled` already multiplies the `--fs-*` and `--icon-*` tokens, so pills in
  the list and the article grow with the text setting and header pills do not. Nothing new is needed.
- **Touch:** a host that has a touch height or an enlarged hit area today keeps it as local layout
  (`min-height: var(--tap-target)` or its `::after`). The pill centres its line in a taller box.

### Icon lead

- A leading icon is the pill's **first child**: `app-icon`, `app-tag-glyph`, `app-label-glyph`, `app-network-logo`,
  `app-favicon`, `app-pending-dots` or `app-spinner`. It goes through `icon-lead`, so it centres on the text's cap
  middle. Bare text lines up on the baseline (`$text: null`); a `.pill-label` is the named, trimmed text, as the entry
  pills' names are today.
- In a `chip` a leading icon gets `--space-1` more room at the start: the Offline pill's rule from #2875, now for all.
  `icon-lead-first-line.spec.ts` asserts equal space on both sides of the icon, so for a `chip` it expects the 4px.
- A trailing icon (chevron, close) or count centres in the pill, `--space-1` after the text.
- Text that must truncate goes in `<span class="pill-label">`, which clips sideways only. The host sets any max width.

### Tones

| Tone | Fill | Rim | Text | For |
|---|---|---|---|---|
| `neutral` | `--surface-1` | `--border` | `--text-secondary` | the default |
| `outline` | none | `--border` | `--text-secondary` | quiet labels and counts beside a title |
| `filled` | 7% of `--text-primary` | — | `--text-secondary` | source pills under a card, neutral statuses |
| `accent` | `--accent-soft` | — | `--accent` | something new, chosen or counted |
| `signal` | none | `--accent` | `--accent` | an app state that must be noticed (Offline) |
| `plain` | none | — | `--accent` | a text action shaped like the pills beside it ("+2 more") |
| `success`, `warning`, `danger` | `--bg-…` | — | `--success`, `--warning`, `--danger` | a status |

- **`filled` is a tint**, not a surface token: graphite's light `--surface-1` and `--surface-2` are both white, so a
  rimless surface fill would vanish on a card. The sidebar's touch chevrons use the same tint.
- **Pressed:** `--accent-soft` fill, `--accent` rim, `--accent` text. A status tone wins over it, so a failed network that
  is still selected stays red.
- **Hover**, on links and buttons only, inside `(hover: hover)`: rimmed tones take `--border-strong` and `--text-primary`
  (`signal` and pressed keep their colours). `filled` and `plain` take `--text-primary` text on a 12% and a 7% tint of
  it, which shows on every ground; `accent` takes `--surface-0`. Status tones do not change.
- **Disabled** (`:disabled` or `aria-disabled="true"`): opacity 0.7 and a plain cursor, as `pill-toggle` has now. A
  status tone does not dim: a sent network stays readable, as today.
- Rims come from `glass-rim` in the `control` tier: `ring` for the see-through rimmed tones, `filled` for the rest. Only
  `outline` and `signal` therefore use the host's `::after`.
- **One colour knob:** `--pill-fill` replaces a tone's own fill where the pill sits on a surface that hides it. A pressed
  pill ignores it.

## Mapping

Heights are today → after, in px, from the stylesheets; the build measures them.

### Reader and header

| Pill | File (under `src/app`) | Becomes | Height |
|---|---|---|---|
| Tag, feed, saved-search, label, Short and "+N" pills | `reader/entry/entry-pills` | `compact` neutral | 22.5 → 22.5 |
| "Also in" copies; "+N more" | `reader/list/magazine/entry-duplicates` | `compact` filled; plain | 24.5 → 22.5 |
| Sharers; "+N more" | `reader/trending/story-sharers` | `compact` filled; plain | 20.5 → 22.5 |
| Story-sources toggle | `reader/list/magazine/story-sources` | `compact` plain | 24.5 → 22.5 |
| Recommendation score | `reader/list/recommendation-strip` | `badge` accent | 16.5 → 18.5 |
| OP marker | `reader/article/entry-comments` | `badge` accent | 13.8 → 18.5 |
| Whole-word and phrase markers in the header | `reader/list/list-header` | `badge` accent | 13.8 → 18.5 |
| The same markers in the sidebar | `reader/shell/sidebar/sidebar-saved-searches` | `mark` accent | 12.5 → 12.5 |
| Counts beside a title | `reader/list/list-header` | `badge` outline | 18.5 (search result count 16) → 18.5 |
| Mobile tag row | `reader/shell/header` | `chip` neutral, `--pill-fill: --surface-2`, pressed | 29.5 → 29.5 |
| Offline | `offline/offline-pill` | `chip` signal | 29.5 → 29.5 |
| Unseen count | `shared/count-pill` (component deleted) | `badge` accent | 18.3 → 18.5 |
| Pull-to-refresh | `reader/list/entry-list` | `chip` neutral; pressed when armed | ~30 → 30 |
| Update available | `reader/shell/sidebar/sidebar-foot` | `compact` accent | 22.5 → 22.5 |
| Hide video, Wider | `reader/shell/audio-player-bar/big-player` | `chip` plain | 27.5 → 29.5 |
| Show video | same | `chip` plain, scrim colours kept locally (see Exceptions) | 27.5 → 29.5 |
| Chapter count | same | `badge` filled | 20.5 → 18.5 |

### Dialogs and discover

| Pill | File | Becomes | Height |
|---|---|---|---|
| Chosen tags | `reader/feeds/tag-picker/tag-chips` | `chip` filled; 32px floor on touch | 28 → 29.5 |
| Suggested tags | `reader/feeds/tag-picker/tag-picker` | `chip` outline, dashed border kept locally (see Exceptions) | 29.5 → 29.5 |
| Import filters | `reader/feeds/social-picker/social-import-dialog` | `chip` neutral, pressed | 29.5 → 29.5 |
| Import row "new", "no longer followed" | same | `badge` accent, warning | 13.8, 20.5 → 18.5 |
| Feed preview facts | `reader/feeds/add-feed` | `badge` outline; format `signal`; experimental `filled` | 21.5 → 18.5 |
| Composer networks | `reader/social/composer/network-pills` | `chip` outline, pressed; sent `success`; failed `danger` | 32.5 → 29.5 |
| Category chips | `discover/category-chips` | `control` neutral, pressed | 37.5 → 40 |
| Select all, Clear | `discover/discover` | `chip` accent | 29.5 → 29.5 |

### Settings and admin

| Pill | File | Becomes | Height |
|---|---|---|---|
| "Experimental" | `settings/appearance`, `preferences`, `offline`, `send-to-reader` | `badge` outline | ~18.5 → 18.5 |
| Navigation counts; update | `settings/settings-nav` | `badge` warning; accent | 13.8 → 18.5 |
| Failed-mail count | `settings/admin/mail` | `badge` danger | 13.8 → 18.5 |
| Social account status | `settings/social` | `chip` success, warning | 29.5 → 29.5 |
| Model badges | `settings/ai/model-row` | `badge` success, filled, warning; on the selected row every badge takes `--pill-fill: --surface-1`, as the filled tint over `--accent-soft` falls below 4.5:1 in dark | 19.5 → 18.5 |
| Debug verdict | `settings/debug-log/debug-log-entry` | `badge` filled, success, danger | 16.5 → 18.5 |
| Run status | `settings/recommendations` (debug log, run history) | `badge` filled, success, danger; the narrow history shows its icon in an element of its own, not in a stripped pill | 16.5 → 18.5 |
| Directory scope | `settings/feed-directory` | `badge` neutral | 20.5 → 18.5 |
| Directory filters | `settings/feed-directory/filter-pill` | `control` neutral, `--pill-control-h: --tool-h`, pressed | 34 → 34 |
| Directory row: Following | `settings/feed-directory/row` | `badge` accent | 18.5 → 18.5 |
| Directory row: categories | same | `compact` neutral, pressed | 20.5 → 22.5 |
| Directory scope picks | `settings/feed-directory/scope-picker` | `compact` neutral, always pressed | 20.5 → 22.5 |
| Bulk tag choice | `settings/organise/bulk-tag-dialog` | `chip` neutral, pressed | 29.5 → 29.5 |
| Feed health | `settings/organise/health` | `badge` danger, warning | 16.5 → 18.5 |
| Feed row tags | `settings/organise/organise-feed-row` | `compact` neutral, `--pill-fill: --surface-0` | 18.5 → 22.5 |
| Tag-filter count | `settings/organise/organise-section` | `badge` accent | 16.5 → 18.5 |
| Inactive | `admin/catalog` | `badge` outline | 18.5 → 18.5 |
| User statuses, trial, custom limit | `admin/users` (list, header, limits) | `badge` filled, success, warning, danger | 19.5 → 18.5 |
| User filters | `admin/users/admin-users` | `control` outline, pressed | 37.5 → 40 |
| Unsaved changes | `shared/settings/save-bar` | `chip` neutral | 29.5 → 29.5 |

### Changes beyond a few pixels

These follow from sharing one style, and the sign-off should look at them first:

1. **Discover's active category** goes from solid accent with bold text to the shared pressed look.
2. **Text gets smaller**, 13px to 11px, in the admin user badges, the feed preview facts and the model badges.
3. **Rounded boxes become pills:** the feed preview facts and the model badges.
4. **Bold goes** from the score, unseen counts, run statuses, update badges, the video buttons and selected pills.
5. **Composer network pills** go from 15px to 13px text.
6. **The header's whole-word and phrase markers** get taller and wider; the sidebar's keep their size.
7. **Tag picker on touch:** chosen and suggested tags go from 15px to 13px text; their touch height stays.
8. **`filled` pills get the tint:** "Also in", sharers and chosen tags change shade slightly, and show their shape on white
   cards.
9. **A failed composer network** gets a red fill instead of a red rim.
10. **Chips with a leading icon** get 4px wider, the mobile tag row included.

### Exceptions

Two pills keep local colours or borders, recorded in the design doc:

- **Show video** sits on a picture, so it keeps `--media-scrim`.
- **Suggested tags** keep their dashed border, which says "not chosen yet".

### Not pills, left alone

- Tracks, dots, knobs, discs, avatars, round icon buttons and the floating link and selection bubbles.
- `_count-badge` (the unread discs on icons) and `_media-badge` (Short, ALT and GIF labels on pictures).
- `<app-thread-count>`, a thread's `n/N`: a box with the `--radius-sm` corner, inside the text line.
- The vote pill and the post actions (like, repost, reply): boxes with the `--radius` corner, sized by the action row.
- Organise's "Tags" filter button and the muted-terms sort buttons: boxes matching the controls beside them.

## What goes away

- `theme/_settings-badge.scss`, `settings/send-to-reader/_experimental-badge.scss`, `admin/users/_pill.scss`,
  `shared/count-pill/`, and `.accent-pill`, `.whole-word-badge`, `.phrase-badge`, `.count-pill` in `_utilities.scss`.
- `theme/_pill-toggle.scss`: the post actions are its only users left, so what they need moves into
  `_action-button.scss`. Their pressed colours come from the same mixin as the pill's.

## Tests and verification

- **Directive spec** (Jest): each size, tone and `pressed` stamps its class, and a change swaps it.
- **`e2e/pill-sizes.spec.ts`**: heights of a badge, compact, chip and control pill on real surfaces; the Offline pill
  equals the tag chip beside it; pressing a pill changes neither its width nor its height; no `badge` makes its row
  taller.
- **Existing specs** that find pills by a removed class move to the directive's class or a `data-testid`. The icon-lead,
  text-size, discover-chips and magazine specs keep their tolerances; only the 4px chip lead changes an expectation.
- **Contrast:** `--text-secondary` on the `filled` tint is at least 4.5:1 in every theme.
- **Before/after screenshots:** a throwaway script outside the repo's test config, on the dev stack at
  `localhost:4200`. It captures every mapped surface before the first style change and again at the end, in light and dark,
  desktop and phone, with the same stubbed data; plus graphite and classic themes for one surface per size. Lars gets
  side-by-side pairs, the ten changes above first. Nothing merges before his sign-off.

## Framework check

- **Installed:** Angular 22 directives with host class bindings, using that: it is how `appIconButton` works. The CDK has
  no chip or badge primitive (its listbox is about selection, not looks).
- **Not installed:** Angular Material's chips and badge do not fit because they bring their own theme system, DOM and
  keyboard model for what is only a look here.

## Delivery

One branch, `feature/2877-shared-pill`, and one PR. First the "before" screenshots, the directive and its stylesheet;
then one task per mapping table; then the removals, the design doc and the "after" screenshots.

## Left to the builder

- Selector structure in `_pill.scss`, class names, and how `ring` and `filled` are combined.
- The order of files within a table, and which existing specs switch to a `data-testid`.
- Whether a wrapper's layout (row gap, negative margin) needs adjusting so that rows keep their alignment.
