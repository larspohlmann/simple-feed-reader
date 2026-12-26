# A filter switch and a sort menu above the rules — design (#3270)

## Intent

Lars finds the bar above the rules list hard to read. The text is small and grey, a count looks like part of its label,
and filter and sort are the same chips although they do different things.

## The bar

```
[ All 43 | Mute 41 | Label 2 ]                    [ Name A–Z  v ]
```

- The filter is one framed switch. Labels are `--fs-base` in `--text-primary`; the count after each is `--fs-sm` in
  `--text-secondary`, regular weight. The picked option keeps the switch's accent look.
- The sort is a menu: Name A–Z, Name Z–A, Most matches, Fewest matches. It starts at Name A–Z, as today.
- Both are `--control-h` tall. The menu opens flush with the right edge of its field.
- On a phone (`bp-sm` and below) each takes the full width, the switch above the menu. German "Stummschalten 41" fits.
- The sketches are the spec: `.superpowers/brainstorm/3270-rules-header/` (local, not in git).

## Unchanged

- What filters and sorts do, the counts, and that the bar shows only from two rules on.
- The page head with its grey caption, the rows, and every other page that uses the switch or the menu.

## Approaches

- **Picked by Lars: A, switch and menu.** Two shapes for two jobs, both from shared components.
- B, tabs with an underline: lightest, but a tab style used nowhere else.
- C, two headed lists without a filter: reads best, but cannot show one kind alone, and labels push the mutes down.

## Shape

- `<app-segmented-choice>` gets an opt-in larger size, as other pages share it. Its default look does not change.
- `<app-menu-select>` gets an opt-in end alignment. It opens flush left today and would hang past the panel.
- The page's own `.chip` styles and `nextOrder()`, which reverses the order on a second tap, go away.
- Texts in all four languages: one per sort order replaces the arrows and their spoken variants. German: "Meiste
  Treffer", "Wenigste Treffer"; French: "Plus de correspondances", "Moins de correspondances"; Spanish: "Más
  coincidencias", "Menos coincidencias".
- `docs/design-language.md` follows with both new inputs.

## Left to the builder

The names of the two inputs. The finished page is shown to Lars on a real render, desktop and phone, before the PR.

## Framework check

**Installed:** using the CDK listbox and connected overlay inside `<app-menu-select>`, and Angular signals and inputs.
**Not installed:** nothing applies; both controls exist in `shared/`.
