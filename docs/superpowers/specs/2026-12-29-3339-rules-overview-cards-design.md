# Rules overview: one collapsed card per kind — design (#3339)

## Intent

With more than a few rules, Settings › Rules is hard to take in. Every rule is a tall row that repeats the same "Mute"
pill, the kind and "All feeds"; 54 rules make a rules area of 4187px on desktop and 6499px on a phone. Lars wants a
quick overview of the rules that exist, an easy way to rules of one kind, and a page that does not put off a casual user.

Rules are made on this page only; nothing in the reader creates one. So every user meets rules here, on an empty page,
and comes back with a handful of rules to add one, check one or remove one. The page has to explain itself in plain
words with 0 to 5 rules and stay short with 50.

## Goals, non-goals, anti-goals

- **Goals:** the whole rule set readable on one desktop screen; each kind of rule findable by its name; every text on
  the page understood without learning a notation; an empty page that offers a first rule.
- **Non-goals:** no change to what a rule is or does, to the rule dialog's fields, to the muted-posts pages or to the
  API. No grouping by topic or by feed.
- **Anti-goals:** anything a reader must decode: a number without its unit, an icon or a favicon without words beside
  it, sentence fragments to assemble, columns with an unclear reading order. An earlier sketch set the rules as a book
  index and failed on exactly this.

## The page

From top to bottom, in one `<app-settings-stack>`:

1. **The head** as today: icon, "Rules", the caption, "New rule".
2. **The bar**, only with more than five rules: a text field "Search rules" and the sort menu, in a panel of their own.
3. **The cards**, one per kind that has rules, in this order: Muted words, Muted accounts, Muted titles, Muted
   categories, Labelled automatically. Each is a panel; `--space-3` between panels and between bar and first card.
4. **"Show all muted posts"**, the quiet link of today, on a line of its own under the last card while a mute rule exists.
5. **The explanation group** of today, unchanged.

The sketches are the spec for the look: `.superpowers/brainstorm/3339-rules-overview/` (local, not in git).
`c-many-*` is the closed page with 54 rules, `c-open-*` an open mute card, `c-open-label-*` the open label card,
`c-few-*` five rules, `c-search-*` a search, `p-empty-*` the empty page. Two things differ from them, see "Calls made
here".

With the 54 rules of the dev account the closed page's rules area is 814px on desktop and 1100px on a phone.

## A card

A card is closed when the page opens, with few rules as with many. Open or closed is kept in memory only.

**Closed**, top to bottom:

- The kind's icon in the tinted tile a group head uses, the title in the group head's size and weight, the number of
  rules after it in `--fs-sm` `--text-secondary`, and a chevron at the trailing edge.
- One line that explains the kind, `--fs-sm` `--text-muted`.
- The info line, `--fs-sm`. On a mute card: what its rules hide in total, weight 600 in `--text-primary`, then the
  first three terms in the chosen order, joined by commas, and "and 16 more" when there are more. With three rules or
  fewer the closed card so names every rule. On a phone the terms go on a line of their own.

| Kind | Icon | Title | Explanation | Add button |
|---|---|---|---|---|
| mute, words | `notes` | Muted words | Posts with one of these in the title or the text are hidden. | Mute words |
| mute, account | `person_off` | Muted accounts | Posts these accounts wrote are hidden. | Mute an account |
| mute, title | `title` | Muted titles | Posts with one of these titles are hidden. | Mute a title |
| mute, category | `category` | Muted categories | Posts the feed filed under one of these are hidden. | Mute a category |
| label, any kind | `label` | Labelled automatically | Matching posts get the label as they arrive. | Label posts |

- A mute card's total is the sum of its rules' counts. That sum is exact: a hidden post counts for one rule only
  (`muted_entry` holds one row per post). It reads "951 hidden", and "Nothing hidden yet" at zero.
- The label card's info line holds no total and no terms: it shows the labels its rules set, each once, as `chip`
  pills that are not links, the first three in the chosen rule order, then "and 2 more", counting labels. A post that
  two label rules match counts for both (`entry_label_rule` holds a row per rule and post), so a sum would overstate.

**Open:** the same head with the chevron turned; a mute card keeps its total and drops the terms, the label card has
no info line. Then one row per rule; then a last row with one outline `sm` button, named as in the table. The whole
head toggles the card.

**The open label card groups its rows by label**, one label under the other in name order by the page's collator. Each
group is a disclosure of its own, closed when the page opens, and opens without the others; this too is kept in memory
only. Its header is one native toggle on a band in `--surface-0`, inset like the rows, with an `h4`:

- The label's `chip` pill, not a link; the number of its rules in words ("5 rules"), `--fs-sm` `--text-secondary`; the
  chevron at the trailing edge.
- **Closed**, the info line of a mute card: how many posts carry the label ("1,408 labelled", "Nothing labelled yet" at
  zero), the first three terms in the chosen order and "and 2 more", "Matching" with the ring while a rule matches, and
  the warning line when a rule has no feed left. **Open**, the number of rules and the total stay; the rows say the rest.
- The total is the label's own count of posts, the length of the list the rows link to, not a sum of the rules' counts:
  a post two rules match counts for both. It includes posts labelled by hand.

Inside a group the rules keep the chosen order. A single label has its group too. Rules whose label is not known, not
loaded yet or gone, are a plain list at the end without a header, always shown, set off by an empty band.

**A card opens by itself** when a rule is saved into it, new or changed, and while a search matches inside it. So does a
label group.

## A rule's row

Left to right on desktop: the term at weight 550; a note in `--fs-sm` `--text-secondary`; the count; on a label rule
the digest switch of today, while the digest is on; the outline `sm` "Edit" button of today.

- **Note, mute rule:** nothing for a rule on all feeds. Else "Only in" and the feeds as today's short names with their
  favicon before each, the full names in the tooltip and for screen readers. More feeds than the names shown end in
  "and 2 more" where today's text says "+2" (`settings.rules.feeds.more`, all four languages). "None of its feeds
  are left" in `--warning` as today.
- **Note, label rule:** the kind's name ("Words"), then the feeds as above. The label stands in the group's header, not
  in the row.
- **Count:** "215 hidden" links to that rule's muted posts, "147 labelled" to the labelled view, both as today's quiet
  link. Zero reads "Nothing hidden yet" or "Nothing labelled yet", `--text-muted`, no link. A rule still matching shows
  "Matching" and the progress ring as today.
- **Gone from the row:** the "Mute" pill, the kind on a mute rule, "All feeds".
- **On a phone:** the term on the first line with the digest switch and "Edit" at its end, the count below, the note
  on a third line when there is one.
- Mute rows and label rows share the one layout; `c-open-label-*` shows a label row at both widths.

## Order

A new order, **Newest first** (highest id first), heads the sort menu and is the default; the four orders of today
follow it. It keeps a rule just made at the top of its card. The order applies to the rows and to the terms a closed
card names.

## Search

The field filters as the reader types, with no delay: a rule stays when the text is found, case ignored, in its term,
in the name of one of its chosen feeds, or in its label's name. While the field holds text:

- cards with a match are open and list the matches only, their count and total those of the matches;
- so are the label groups with a match, which count the matches and leave the total out, as it cannot be narrowed to them;
- cards without one are not shown, nor are the add rows and "Show all muted posts";
- the found text is marked in the terms (`<app-marked-text>`);
- with no match at all the page says "No rule matches."

Clearing the field gives every card and label group back the state it had.

## The empty page

With no rules, once loaded and without an error, one panel under the head replaces "No rules yet.": the sentence
"A rule hides posts you do not want to see, or puts a label on posts you want to find again. Start with one of these:"
and five rows, each with the kind's icon, a title, an example in `--text-muted` and an outline `sm` "Add" button:

| Title | Example |
|---|---|
| Mute words | e.g. crypto |
| Mute an account | e.g. name@mastodon.social |
| Mute a title | e.g. Weekly roundup |
| Mute a category | e.g. Sponsored |
| Label posts | e.g. everything about Harry Potter |

The four mute examples are the dialog's placeholders.

## The dialog

`RuleDialogData` takes an optional preset, a kind and an action type, that a new rule's form starts from. A card's add
button and an empty-page row pass theirs; "New rule" passes none. Nothing else in the dialog changes.

## Gone from the page

The All / Mute / Label switch with its counts, and the texts only it used (`filter.*`, `filterRules`, `empty.mute`,
`empty.label`, `empty.all`). `<app-segmented-choice>` stays; other pages use it.

## Texts

All four dictionaries get every new text. German, French and Spanish follow the words the page already uses
("Stummschalten" and "Ausgeblendet", "Masquer" and "Masqués", "Silenciar" and "Ocultos", "Label", "libellé", "rótulo")
and the glossary in `docs/superpowers/plans/2026-11-13-2205-french-spanish-translations.md`. Card titles:

| en | de | fr | es |
|---|---|---|---|
| Muted words | Stummgeschaltete Wörter | Mots masqués | Palabras silenciadas |
| Muted accounts | Stummgeschaltete Accounts | Comptes masqués | Cuentas silenciadas |
| Muted titles | Stummgeschaltete Titel | Titres masqués | Títulos silenciados |
| Muted categories | Stummgeschaltete Kategorien | Catégories masquées | Categorías silenciadas |
| Labelled automatically | Automatisch mit Label versehen | Libellés automatiques | Rótulos automáticos |

"and 16 more" is a plural text of its own per language, used for terms, labels and feeds. A mute card's total reuses
`settings.rules.count.mute`.

## Constraints

- Frontend only. No endpoint, DTO or migration changes; ids order the rules by age.
- Tokens only, styles in sibling `.scss` files, shared components from `src/app/shared/` where one fits.
- A card's head is one native toggle: nothing inside it takes a click of its own.
- `docs/design-language.md` gets the card pattern and whatever a shared component gains.
- `e2e/rules.spec.ts` follows: it opens a card before it works on a row.
- The finished page is shown to Lars on a real render, desktop and phone, before the PR.

## Calls made here

Lars agreed the sketches. These are not in them, or differ from them, and are mine:

- "Show all muted posts" sits under the last card. The sketches draw it in the bar, which five rules or fewer do not
  have.
- On a phone the terms of the info line start a new line; the sketch leaves a stray "·" where the line wraps.
- A closed card whose rule has no feed left says so in `--warning` on a line under the info line ("1 rule has no feed
  left"), so the warning is not buried in a closed card.
- While a rule of a closed card is matching, the info line ends with "Matching" and the progress ring; the total
  counts the finished rules.
- The label card shows no total. The sketch Lars agreed showed "158 labelled"; the reason is in "A card".
- A row's feeds end in "and 2 more", not "+2".
- Search also looks in feed names and label names.
- The open label card groups its rows by label, and a group expands under a header that sums it up. Asked for by Lars
  after the sketches, which show a flat list with a pill in each row.
- Open or closed is not remembered between visits.

## Approaches

- **Picked by Lars: plain cards per kind, collapsed.** The kinds carry the names social apps use for the same thing,
  each card explains itself, and a closed card still says how much it does and names its newest rules.
- The same cards open, five rules each with "Show all": Lars liked it and asked for the collapsed state in its place.
  1866px on desktop against 814px.
- A compact one-line list, collapsed groups with a line of terms, a chip board: the first round. Lars: more effort
  into the design, not a reordering of the same row.
- An index of sentences ("Mute posts *with the words* bundesliga ……… 215"): the shortest, 1073px. Lars: more confusing
  to a casual user. See the anti-goals.
- A bar per rule for how much it hides: dropped, with one rule in a card it says nothing.

## Left to the builder

- How the page splits into components, and their names.
- Whether a card is `<app-disclosure appearance="drill-in">` with a projected summary, as Settings › Email digest
  uses it, or needs an appearance of its own; the catalog entry follows either way.
- Whether a row is `<app-settings-row>` or a layout of the card's own; the sketch decides, not the component.
- Where focus goes when a card closes, a row leaves or a dialog closes; today's rule is that it never falls to the body.
- The final German, French and Spanish wording of the explanations and the smaller texts.

## Framework check

**Installed:** using the native `<details>` through the shared `<app-disclosure>`, Angular signals for filter, order
and open state, Transloco plurals for "and 16 more", `<app-marked-text>`, `<app-menu-select>`, `[appPill]`,
and `<app-favicon>` from `shared/`. The CDK accordion (`@angular/cdk/accordion`) is installed and does not fit: it
coordinates one-open-at-a-time panels, and these cards open independently, which `<details>` already does.
**Not installed:** nothing applies; no package would replace what `shared/` and the CDK already give.
