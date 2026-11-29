# Label icon and colour — design

## Intent

A label is a name only; every label draws the same `label` glyph. Lars wants to give each
label his own icon and colour so he can tell labels apart at a glance on an entry's pills
and in the Favorites/Kept sidebar sublists.

## Goals

- A label carries an optional icon (Material Symbol) and an optional colour, set by its owner.
- Both show wherever a label is drawn: entry pills, the sidebar label rows (normal, organising
  and rename states), and the label menu beside the corner disc.
- A label with neither set looks exactly as it does today.

## Non-goals

- Picking icon or colour while creating a label: the corner-menu name field stays a one-liner.
- Changing tags, the tag dialog, or the colour field and icon picker themselves.

## Anti-goals

- Slowing the quick label-from-the-corner-disc flow (#2643).

## Approaches

- **A — mirror tags (chosen).** Nullable `color`/`icon` columns on `Label`; the existing
  `PATCH /api/labels/{id}` takes name, colour and icon; an *Edit label…* dialog (name, colour,
  icon) replaces inline rename; every label renders through `app-tag-glyph`. One edit surface,
  reuses everything tags already have; costs inline rename.
- B — keep inline rename, add a separate *Appearance…* item. Least change, but two places
  edit one label.
- C — pick both at creation. Every label gets a look up front, but slows the corner-disc flow.

## Decided

- Backend: `Label` gains `color` (nullable, same length and validation as `Tag::$color`) and
  `icon` (nullable, same as `Tag::$icon`), with a migration for SQLite and MySQL. `LabelJson`
  emits both on every label shape (pill, tally, list). The PATCH body accepts `name`, `color`
  and `icon`; `null` clears a colour or icon.
- Frontend: `LabelPill` gains `color: string | null` and `icon: string | null`.
- *Edit label…* replaces *Rename* in the sidebar row menu and in the organising ⋯ sheet;
  inline rename is removed. The dialog follows the tag form: name field, `app-color-field`,
  `app-icon-picker inline`.
- Rendering: `app-tag-glyph` with `name = label.icon ?? 'label'` and `color = label.color`,
  so an unset icon keeps the `label` glyph (never the tag's colour-dot fallback) and an unset
  colour keeps today's tint.
- The label menu's rows show the label's glyph beside its name.

## Left to the builder

- How `app-menu-checkbox` takes a leading glyph (an input or a projected slot).
- Whether the glyph in an active sidebar row keeps the label's colour or the highlight colour
  (follow what tag rows do).
- Validation messages and their translations (en, de, fr, es).
