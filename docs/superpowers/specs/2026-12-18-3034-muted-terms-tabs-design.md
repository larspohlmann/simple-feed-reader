# Muted terms: kind tabs and sortable terms (#3034)

## Intent

Today the muted terms page has one form with a kind picker (Words, Account, Title, Category) and one
mixed list of every saved term, each row labelled with a kind badge. Lars wants the kind to be the
page's main structure: pick a kind, then see and add only the terms of that kind. The list should
also sort, so a long list stays usable: by name to find a term, by hidden count to see which terms
do the work.

## Goals

- The four kinds are **tabs** above the form and the list. A tab lists only its kind's terms and
  shows that kind's term count beside its label.
- The **add form sits inside the active tab**: it mutes a term of that kind. The form's field label,
  placeholder and wildcard hint follow the tab as they follow the picker today. The separate kind
  picker goes.
- The terms **sort by name (A–Z / Z–A) and by hidden posts (most / fewest)**.

## Non-goals

- No "All" tab: every tab owns a kind, so the form always knows what it adds.
- No backend change: `GET /api/muted-terms` already returns every term with its kind and
  `mutedCount`, so filtering, counting and sorting happen in the browser.
- The hidden-posts pages (`/settings/muted-terms/hidden[/:termId]`) keep their layout.
- No other `app-segmented-choice` consumer changes look.

## Decided

| Question | Decision |
|---|---|
| Layout | Mockup **A**: underline tabs with the count, sort chips above the list (`.superpowers/brainstorm/…/muted-terms-layouts-v3.html`) |
| Default sort | **Name A–Z** |
| Sort remembered between visits | **No**, every visit opens on Name A–Z |
| Active tab | **In the URL** as `?kind=account`; no param (or an unknown value) means Words |
| How the tabs are built | A **tabs look on `app-segmented-choice`** in its existing link mode |

## Design

### Tabs: a tabs look on `app-segmented-choice`

- New input `variant: 'segments' | 'tabs'`, default `'segments'`, so every current consumer is untouched.
- `'tabs'` draws the options as underline tabs: no boxed frame. A hairline bottom border runs the
  host's full width, and the selected option has a 2px `--accent` underline, `--accent` text, semibold
  weight, with its count in accent too. An unselected option has `--text-secondary` text and a
  `--text-muted` count.
- The page uses link mode: `links` maps `words → { kind: null }` and every other kind to
  `{ kind: '<kind>' }`. The URL owns the selection and the selected link carries `aria-current`, as
  Trending's window switch does. The coarse-pointer hit area is reused unchanged.
- Width: the tabs size to their labels, starting at the group's inset, on wide screens. Below `bp-md`
  they share the width equally so all four fit on a phone (German "Kategorie" is the longest label).
- `docs/design-language.md` §`<app-segmented-choice>` gains the `variant` row and a paragraph on the
  tabs look.

### Page (`muted-terms-section`)

- The active kind is read from the route's `kind` query param (`toSignal`). An unknown value reads as Words.
- Order: the group's title and caption, the tab strip, the add form, the sort bar, the rows, and
  "Show all muted posts".
- The add form drops its `app-segmented-choice`. `add()` posts the active tab's kind, so a term
  added on Account lands on Account and its count goes up by one.
- Rows lose the `.kind-badge`. The rest of a row (hidden-count link, "Matching" with its dots, Remove)
  stays as it is.
- Empty tab: a kind-specific line, "No muted words yet." / accounts / titles / categories, in all
  four languages. It replaces `settings.mutedTerms.empty`.

### Sort bar

- A right-aligned line above the rows: a muted "Sort" label, then two chip buttons, **Name** and **Hidden**.
- The active chip takes the `--accent-soft` fill with `--accent` text and shows its direction:
  Name shows "A–Z"/"Z–A", Hidden shows "↓" (most first) or "↑" (fewest first).
- Tapping the inactive chip sorts by it in its default direction (Name A–Z, Hidden most first).
  Tapping the active chip flips its direction.
- Each chip is a `<button>` with `aria-pressed`, and an accessible name that says the whole state
  ("Sort by name, A to Z").
- Name order is `Intl.Collator` in the active UI language, case-insensitive. A tie on hidden count
  falls back to name order. A term that is still matching sorts as 0 hidden.
- The state is a page signal: switching tabs keeps it, leaving the page drops it.
- The bar shows only when the tab has at least two terms.

### Coming back to the right tab

- A term's hidden-count link already opens `hidden/:termId`. That page's back link returns to
  `/settings/muted-terms` with `?kind=` taken from the term label the API gives it (`label.kind`;
  omitted for Words).
- "Show all muted posts" carries the active `?kind=` along. The all-posts page's back link hands it
  back, so its back link returns to the tab it came from.

## Framework check

**Installed:** `@angular/router` covers the tab state: `routerLink` + `queryParams` +
`queryParamsHandling="merge"` (link mode already uses it) and `ActivatedRoute.queryParamMap` via
`toSignal`. No `withInMemoryScrolling` is configured, so a tab link doesn't scroll and needs no
`scroll="manual"`. `@angular/cdk/a11y`'s `FocusKeyManager` was considered for arrow-key roving
between tabs. It doesn't fit: the tabs are links, reached with Tab like every other link-mode
segmented choice. `Intl.Collator` (the platform) handles name order. Using the existing
`app-segmented-choice` for the tabs.

**Not installed:** `@angular/aria` ships a headless `ngTabList`/`ngTab`/`ngTabPanel` with roving
focus. It does not fit: it models in-page tab panels with a `selectedTab` model, while these tabs
are URL navigation. It is also a new package tied to a newer Angular line than our 20.x. Nothing
else applies.

## Left to the builder

- Spacing tokens for the tab strip and the sort bar (the mockup's 10px/6px map onto the `--space-*`
  scale).
- The i18n keys and the fr/es/de wording for the sort bar, the chip names and the four empty lines.
- Spec updates: `segmented-choice.component.spec.ts` (tabs variant), `muted-terms-section.component.spec.ts`
  (tab filtering, counts, URL kind, sort chips and flips, add lands on the active kind), the
  hidden-posts page's back link, and `frontend/e2e/muted-terms.spec.ts` where it drives the old kind picker.
- Real-render sign-off on desktop and phone before the PR.
