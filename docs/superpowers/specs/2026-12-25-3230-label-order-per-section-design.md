# A label order per sidebar section — design (#3230)

Status: approved by Lars in conversation 2026-12-25.

## Intent

Favorites, Kept and Labels each list labels in the sidebar, and a drag in one moves the label in all three. Lars wants
to sort the three independently of each other. This replaces the "one order per user" ruling of #2640, made before the
Labels section existed.

## Goals

- Each of the three sections keeps its own order, set by drag and by Move up / Move down.
- Nothing moves on update: the current order is copied into all three.

## Non-goals

- Sorting by name or count, and any new control. The drag rules of #2640 stay as they are.
- "Unlabeled" stays last and fixed.

## Design

**Storage.** A label has three positions: `position` (Labels, unchanged), `favorites_position` and `kept_position`. The
migration copies `position` into the two new columns. A new label goes last in all three.

**Which order applies elsewhere.** Label pills, the label menu and the rule dialog follow the order of Labels: it is the
one section that lists every label.

**API.** `GET /api/labels` lists the labels in the order of Labels and gives each its
`positions: {labeled, favorites, kept}`. `PATCH /api/labels/reorder {collection, labelIds}` takes
`collection: "favorites" | "kept" | "labeled"` and still the full id list. Without `collection` it means `labeled`, so a
tab opened before the update keeps working.

**Labels a section does not show** keep their places in that section's order, as in #2640.

**Backups.** A `label` line gains `favoritesPosition` and `keptPosition`. A line without them uses `position` for all
three. Labels the file does not list come last in all three orders, alphabetically.

## Approaches

- **Three columns on `label`** (chosen): one migration, and no query gains a join.
- **A table of orders per section:** pays off only if sections become user-defined; every label query would join it.
- **Orders in the browser:** would not reach another device or an iOS client.

## Framework check

**Installed:** Doctrine ORM and Migrations, Symfony's `MapRequestPayload` (backed enums), Angular CDK drag and drop;
using those as the label order already does.
**Not installed:** gedmo/stof Sortable does not fit: it keeps one position per entity and group, and writes it as a side
effect of a flush, where a reorder here checks and stores a whole list.
