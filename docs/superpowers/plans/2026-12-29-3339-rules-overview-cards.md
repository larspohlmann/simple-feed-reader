# Rules overview: collapsed cards per kind — implementation plan (#3339)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Settings › Rules shows one collapsed card per kind of rule, each saying what it is and how much it does, in
place of one long list.

**Architecture:** The page keeps `RulesStore` and the dialog. It groups the rules into cards with pure functions, holds
which cards are open and what is searched as signals, and renders each card through two new components: a card (a
`<app-disclosure>` with a summary) and a row. No endpoint changes.

**Tech stack:** Angular 22 standalone components and signals, Transloco, Jest in the Docker `frontend` container,
Playwright, SCSS with the design tokens.

**Spec:** `docs/superpowers/specs/2026-12-29-3339-rules-overview-cards-design.md`. The sketches it names are in
`.superpowers/brainstorm/3339-rules-overview/` (local). Read both before a task that draws anything.

## Global constraints

- Frontend only: no endpoint, DTO or migration changes. All paths below are under `frontend/`.
- Tokens only in `.scss`: no hex colour, no ad-hoc `px` spacing, no media-query literal; phone is `bp.$bp-sm`.
- Component styles in a sibling `.scss` (`styleUrl`), never inline. Standalone components, `OnPush`, signals.
- A card's head is one native toggle: nothing inside the `<summary>` is a link or a button.
- Every new text exists in `public/i18n/en.json`, `de.json`, `fr.json` and `es.json`; German *du*, French *vous*,
  Spanish *tú*.
- Per task: run the specs named in the task, in the container, e.g.
  `docker compose exec -T frontend npx jest src/app/settings/rules/rules-order.spec.ts`. No `npm run check`, no build,
  no e2e inside a task; Task 9 runs them once. Foreground commands only.
- Commits: `type(#3339): lower-case summary`, no attribution lines.
- No comment unless a reader would get the code wrong without it; one line then.

## Review focus

1. **A card closed by hand, then a rule saved into it:** the card opens again. `<app-disclosure [startOpen]>` writes
   only when its bound value flips, so the page's open state has to follow hand toggles. Test in Task 8.
2. **Search text that is no plain word:** `*`, `(g+)`, only spaces. It is matched literally, blank text filters
   nothing, and nothing throws. Tests in Tasks 2 and 6.
3. **A rule changed into another kind or action:** it leaves its card, its new card opens, an emptied card goes, and
   the focus lands on "New rule". Test in Task 8.
4. **Search text held while the rules drop to five or fewer:** the bar goes, so the filter must stop applying; nothing
   could lift it. Test in Task 8.
5. **A label rule whose label is not known** (labels not loaded, or the label is gone): the row shows no pill and
   still works, the closed card leaves that label out. Tests in Tasks 6 and 7.

---

### Task 1: The texts and the "Newest first" order

**Files:**
- Modify: `public/i18n/en.json`, `de.json`, `fr.json`, `es.json` (inside `settings.rules`)
- Modify: `src/app/settings/rules/rules-order.ts`, `rules-order.spec.ts`
- Modify: `src/app/settings/rules/rules-section.component.spec.ts` (the one sorting test that counts the orders)

**Interfaces:**
- Produces: `RULES_ORDERS = ['newest', 'nameAscending', 'nameDescending', 'matchesDescending', 'matchesAscending']`;
  `RulesOrder` gains `'newest'`. `DEFAULT_ORDER` stays `'nameAscending'` until Task 8.
- Produces: the keys below. Later tasks use them by these names.

- [ ] **Step 1: Write the failing test** in `rules-order.spec.ts`

```ts
it('puts the newest rule first, by id', () => {
  const rules = [aRule({ id: 1, term: 'b' }), aRule({ id: 3, term: 'c' }), aRule({ id: 2, term: 'a' })];
  expect(sortRules(rules, 'newest', collator).map((rule) => rule.term)).toEqual(['c', 'a', 'b']);
});
it('offers the newest first, ahead of the four other orders', () => {
  expect(RULES_ORDERS[0]).toBe('newest');
  expect(RULES_ORDERS).toHaveLength(5);
});
```

- [ ] **Step 2: Run it**: `npx jest src/app/settings/rules/rules-order.spec.ts` in the container. Expected: FAIL.
- [ ] **Step 3: Add `'newest'` to `RULES_ORDERS` and its comparator** (`right.id - left.id`) in `rules-order.ts`.
- [ ] **Step 4: Add the texts.** New keys under `settings.rules`, English:

```json
"search": "Search rules",
"noMatch": "No rule matches.",
"add": "Add",
"start": "A rule hides posts you do not want to see, or puts a label on posts you want to find again. Start with one of these:",
"more": { "one": "and 1 more", "other": "and {{count}} more" },
"none": { "mute": "Nothing hidden yet", "label": "Nothing labelled yet" },
"noFeedLeft": { "one": "1 rule has no feed left", "other": "{{count}} rules have no feed left" },
"card": {
  "words": { "title": "Muted words", "caption": "Posts with one of these in the title or the text are hidden.", "add": "Mute words" },
  "account": { "title": "Muted accounts", "caption": "Posts these accounts wrote are hidden.", "add": "Mute an account" },
  "title": { "title": "Muted titles", "caption": "Posts with one of these titles are hidden.", "add": "Mute a title" },
  "category": { "title": "Muted categories", "caption": "Posts the feed filed under one of these are hidden.", "add": "Mute a category" },
  "label": { "title": "Labelled automatically", "caption": "Matching posts get the label as they arrive.", "add": "Label posts", "example": "e.g. everything about Harry Potter" }
}
```

and `"newest": "Newest first"` as the first key of `sort`, `"onlyIn": "Only in"` in `feeds`. The other languages:

| Key | de | fr | es |
|---|---|---|---|
| `search` | Regeln durchsuchen | Rechercher dans les règles | Buscar reglas |
| `noMatch` | Keine Regel passt. | Aucune règle ne correspond. | Ninguna regla coincide. |
| `add` | Hinzufügen | Ajouter | Añadir |
| `start` | Eine Regel blendet Beiträge aus, die du nicht sehen willst, oder versieht Beiträge mit einem Label, die du wiederfinden willst. Fang mit einer davon an: | Une règle masque les publications que vous ne voulez pas voir, ou ajoute un libellé à celles que vous voulez retrouver. Commencez par l'une de celles-ci : | Una regla oculta las publicaciones que no quieres ver, o pone un rótulo a las que quieres volver a encontrar. Empieza por una de estas: |
| `more.one` / `more.other` | und 1 mehr / und {{count}} mehr | et 1 de plus / et {{count}} de plus | y 1 más / y {{count}} más |
| `none.mute` / `none.label` | Noch nichts ausgeblendet / Noch nichts mit Label | Rien de masqué pour l'instant / Aucun libellé ajouté pour l'instant | Nada oculto todavía / Nada rotulado todavía |
| `noFeedLeft.one` / `.other` | 1 Regel hat keinen Feed mehr / {{count}} Regeln haben keinen Feed mehr | 1 règle n'a plus de flux / {{count}} règles n'ont plus de flux | 1 regla se quedó sin feeds / {{count}} reglas se quedaron sin feeds |
| `sort.newest` | Neueste zuerst | Plus récentes d'abord | Más recientes primero |
| `feeds.onlyIn` | Nur in | Seulement dans | Solo en |
| `card.words` title / caption / add | Stummgeschaltete Wörter / Beiträge, die eines davon im Titel oder im Text haben, werden ausgeblendet. / Wörter stummschalten | Mots masqués / Les publications qui en contiennent un dans le titre ou le texte sont masquées. / Masquer des mots | Palabras silenciadas / Se ocultan las publicaciones que tienen alguna en el título o en el texto. / Silenciar palabras |
| `card.account` | Stummgeschaltete Accounts / Beiträge, die diese Accounts geschrieben haben, werden ausgeblendet. / Account stummschalten | Comptes masqués / Les publications écrites par ces comptes sont masquées. / Masquer un compte | Cuentas silenciadas / Se ocultan las publicaciones que escribieron estas cuentas. / Silenciar una cuenta |
| `card.title` | Stummgeschaltete Titel / Beiträge mit einem dieser Titel werden ausgeblendet. / Titel stummschalten | Titres masqués / Les publications qui portent l'un de ces titres sont masquées. / Masquer un titre | Títulos silenciados / Se ocultan las publicaciones con alguno de estos títulos. / Silenciar un título |
| `card.category` | Stummgeschaltete Kategorien / Beiträge, die der Feed in eine davon eingeordnet hat, werden ausgeblendet. / Kategorie stummschalten | Catégories masquées / Les publications que le flux a classées dans l'une d'elles sont masquées. / Masquer une catégorie | Categorías silenciadas / Se ocultan las publicaciones que el feed puso en alguna de ellas. / Silenciar una categoría |
| `card.label` title / caption / add / example | Automatisch mit Label versehen / Passende Beiträge bekommen das Label, sobald sie eintreffen. / Beiträge mit Label versehen / z. B. alles über Harry Potter | Libellés automatiques / Les publications correspondantes reçoivent le libellé dès leur arrivée. / Ajouter un libellé aux publications / p. ex. tout sur Harry Potter | Rótulos automáticos / Las publicaciones que coinciden reciben el rótulo en cuanto llegan. / Rotular publicaciones / p. ej. todo sobre Harry Potter |

Check each against `docs/superpowers/plans/2026-11-13-2205-french-spanish-translations.md`; where the glossary names
another word for post, label, feed or mute, the glossary wins.

- [ ] **Step 5: In the page spec**, the test "offers four orders and opens sorted by name, A to Z" now expects five
  labels, `'Newest first'` first, and still opens on `'Name A–Z'`. Rename it to say five. It is the only test that
  lists the labels.
- [ ] **Step 6: Run** `npx jest src/app/settings/rules src/app/core/i18n/i18n-dictionaries.spec.ts`. Expected: PASS.
- [ ] **Step 7: Commit** `feat(#3339): texts for the rule cards and a newest-first order`.

### Task 2: Cards and search as pure functions

**Files:**
- Modify: `src/app/settings/rules/rule.ts`
- Create: `src/app/settings/rules/rule-cards.ts`, `rule-cards.spec.ts`, `rule-search.ts`, `rule-search.spec.ts`

**Interfaces — produces:**

```ts
// rule.ts
export interface RulePreset { readonly kind: RuleKind; readonly actionType: RuleActionType }

// rule-cards.ts
export const RULE_CARD_KEYS = ['words', 'account', 'title', 'category', 'label'] as const;
export type RuleCardKey = (typeof RULE_CARD_KEYS)[number];
export const CARD_SYMBOLS: Record<RuleCardKey, string>; // notes, person_off, title, category, label
export const NAMED_IN_CARD = 3;
export interface RuleCard { readonly key: RuleCardKey; readonly rules: readonly RuleDto[] }
export function cardKeyOf(rule: Pick<RuleDto, 'kind' | 'action'>): RuleCardKey; // a label rule → 'label', else its kind
export function groupIntoCards(rules: readonly RuleDto[]): RuleCard[]; // RULE_CARD_KEYS order, rules in the order given, no empty card
export function presetOf(key: RuleCardKey): RulePreset; // 'label' → { kind: 'words', actionType: 'label' }, else { kind: key, actionType: 'mute' }
export function countMatches(rules: readonly RuleDto[]): number; // sum of matchCount, a rule still matching as 0
export function labelIdsOf(rules: readonly RuleDto[]): number[]; // each label once, in rule order
export function moreKey(count: number): string; // 'settings.rules.more.one' for 1, else '…more.other'

// rule-search.ts
export interface RuleSearchNames { readonly feedTitles: readonly string[]; readonly labelName: string | null }
export function matchesSearch(rule: Pick<RuleDto, 'term'>, text: string, names: RuleSearchNames): boolean;
```

- [ ] **Step 1: Write the failing tests.** `rule-cards.spec.ts`:

```ts
const mute = (id: number, kind: RuleKind) => aRule({ id, kind });
const label = (id: number, labelId: number, kind: RuleKind = 'words') => aRule({ id, kind, action: { type: 'label', labelId } });

it('puts a mute rule in the card of its kind and every label rule in the label card', () => {
  expect(cardKeyOf(mute(1, 'title'))).toBe('title');
  expect(cardKeyOf(label(2, 9, 'title'))).toBe('label');
});
it('lists the cards in their fixed order, keeps the given order inside one, and leaves empty ones out', () => {
  const cards = groupIntoCards([label(5, 9), mute(4, 'category'), mute(3, 'words'), mute(2, 'category')]);
  expect(cards.map((card) => card.key)).toEqual(['words', 'category', 'label']);
  expect(cards[1].rules.map((rule) => rule.id)).toEqual([4, 2]);
});
it('presets a new rule from its card', () => {
  expect(presetOf('account')).toEqual({ kind: 'account', actionType: 'mute' });
  expect(presetOf('label')).toEqual({ kind: 'words', actionType: 'label' });
});
it('adds up the counts, a rule still matching as nothing', () => {
  expect(countMatches([aRule({ matchCount: 3 }), aRule({ matchCount: 40, matching: true }), aRule({ matchCount: 2 })])).toBe(5);
});
it('names each label once, in the order of its rules', () => {
  expect(labelIdsOf([label(1, 7), label(2, 9), label(3, 7), mute(4, 'words')])).toEqual([7, 9]);
});
it('picks the singular text for one more only', () => {
  expect(moreKey(1)).toBe('settings.rules.more.one');
  expect(moreKey(2)).toBe('settings.rules.more.other');
});
```

`rule-search.spec.ts`, with `const none = { feedTitles: [], labelName: null }`:

```ts
it('finds the text in the term, case ignored', () => expect(matchesSearch({ term: 'Tagesschau' }, 'tages', none)).toBe(true));
it('finds it in a feed name or the label name', () => {
  expect(matchesSearch({ term: 'x' }, 'heise', { feedTitles: ['Heise online'], labelName: null })).toBe(true);
  expect(matchesSearch({ term: 'x' }, 'ener', { feedTitles: [], labelName: 'Energy' })).toBe(true);
});
it('keeps every rule for blank text', () => expect(matchesSearch({ term: 'x' }, '   ', none)).toBe(true));
it('takes the text literally', () => {
  expect(matchesSearch({ term: '*ball*' }, '*', none)).toBe(true);
  expect(matchesSearch({ term: 'ball' }, '*', none)).toBe(false);
  expect(matchesSearch({ term: '(g+)' }, '(g+', none)).toBe(true);
});
it('says no when nothing holds the text', () => expect(matchesSearch({ term: 'x' }, 'y', none)).toBe(false));
```

- [ ] **Step 2: Run** `npx jest src/app/settings/rules/rule-cards.spec.ts src/app/settings/rules/rule-search.spec.ts`. Expected: FAIL.
- [ ] **Step 3: Implement** the functions above. `matchesSearch` trims the text and compares with `toLocaleLowerCase()` and `includes`.
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3339): group rules into cards and search them`.

### Task 3: Feeds a row can draw

**Files:**
- Modify: `src/app/settings/rules/rule-feeds.ts`, `rule-feeds.spec.ts`, `rule-feed-lines.ts`
- Modify: `rules-section.component.spec.ts` (expected feed texts), the four dictionaries (drop `settings.rules.feeds.more`)

**Interfaces:**
- Consumes: `moreKey` (Task 2).
- Produces: `namedFeeds(feeds, sortedByTitle): { feeds: SubscriptionDto[]; more: number }` (was `names: string[]`).
- Produces on `RuleFeedLines`: `named(feeds: RuleFeeds): { feeds: SubscriptionDto[]; more: number }` and
  `titles(feeds: RuleFeeds): string[]` (every known chosen feed's title, for search). `format` and `formatShort` end
  in the `more` text: "Golem, Heise and 2 more".

- [ ] **Step 1: Change the tests.** In `rule-feeds.spec.ts` the `namedFeeds` tests compare `feeds.map(title)` in place
  of `names`. In the page spec, "names two of them and counts the rest, as plain text" expects `'Golem, Heise and 2 more'`
  where it expected `'Golem, Heise +2'`, and "loads once for a chosen feed the rows lack, and counts it as more" follows.
- [ ] **Step 2: Run** `npx jest src/app/settings/rules`. Expected: FAIL on those tests.
- [ ] **Step 3: Implement.** `formatNamed` joins the names with `', '` and, when `more > 0`, adds a space and
  `translate(moreKey(more), { count: more })`. Remove `feeds.more` from the four dictionaries.
- [ ] **Step 4: Run** `npx jest src/app/settings/rules src/app/core/i18n/i18n-dictionaries.spec.ts`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3339): a rule's feeds as rows to draw, the rest counted in words`.

### Task 4: The dialog starts from a preset

**Files:**
- Modify: `src/app/settings/rules/rule-dialog/rule-form.ts`, `rule-form.spec.ts`, `rule-dialog.component.ts`,
  `rule-dialog.component.spec.ts`

**Interfaces:**
- Consumes: `RulePreset` (Task 2).
- Produces: `RuleDialogData { readonly rule: RuleDto | null; readonly preset?: RulePreset }` and
  `new RuleForm(rule, sources, preset?: RulePreset)`.

- [ ] **Step 1: Write the failing tests.** In `rule-form.spec.ts`:

```ts
it('starts a new rule from its preset', () => {
  const form = new RuleForm(null, sources, { kind: 'account', actionType: 'mute' });
  expect(form.kind()).toBe('account');
  expect(form.actionType()).toBe('mute');
  expect(form.term()).toBe('');
});
it("ignores a preset when it edits a rule", () => {
  const form = new RuleForm(aRule({ kind: 'title' }), sources, { kind: 'account', actionType: 'label' });
  expect(form.kind()).toBe('title');
  expect(form.actionType()).toBe('mute');
});
```

In `rule-dialog.component.spec.ts`: opened with `{ rule: null, preset: { kind: 'category', actionType: 'label' } }`,
the kind menu reads "Category" and the action menu "Add label"; opened with `{ rule: null }` they read "Words" and "Mute".

- [ ] **Step 2: Run** `npx jest src/app/settings/rules/rule-dialog`. Expected: FAIL.
- [ ] **Step 3: Implement** the third constructor parameter and pass `data.preset` from the dialog.
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3339): the rule dialog starts from a preset kind and action`.

### Task 5: The shared pieces: a disclosure that reports its state, and a group that is only a head

**Files:**
- Modify: `src/app/shared/disclosure/disclosure.component.ts`, `.html`, `.scss`, `.spec.ts`
- Modify: `src/app/shared/settings/settings-group/settings-group.component.ts`, `.html`, `.scss`, `.spec.ts`
- Create: `src/app/theme/_settings-panel.scss`
- Modify: `docs/design-language.md` (the `<app-disclosure>` and `<app-settings-group>` entries)

**Interfaces — produces:**
- `<app-disclosure>`: `toggled = output<boolean>()`, fired on every toggle with the new open state (`opened` stays);
  `appearance` gains `'card'`: the `drill-in` row with `align-items: flex-start`, the chevron on the first line of the
  summary, for a summary of several lines.
- `<app-settings-group>`: `bare = input(false)`. A bare group draws its head and puts no surface, rim, radius or
  shadow around its content, which then brings panels of its own.
- `@mixin settings-panel.surface` in `theme/_settings-panel.scss`: the three declarations of today's `.panel`
  (`glass-rim.filled(var(--surface-1))`, `--radius-lg`, `--panel-shadow`). `settings-group.component.scss` uses it;
  Tasks 7 and 8 use it for the cards, the bar and the empty page's panel. `theme/glass-rim-coverage.spec.ts` must
  stay green.

- [ ] **Step 1: Write the failing tests** next to "announces when it is opened":

```ts
it('reports each toggle with its new state', async () => {
  // open by a click on the summary, then close: the handler got true, then false
  expect(toggled.mock.calls).toEqual([[true], [false]]);
});
it('applies the card appearance class when appearance is "card"', async () => {
  expect(summary.classList).toContain('is-card');
});
```

  and in `settings-group.component.spec.ts`:

```ts
it('draws no panel around the content of a bare group, and keeps its head', () => {
  // host with [bare]="true": .panel carries the class "bare", .g-head is there
});
it('draws the panel by default', () => { /* .panel does not carry "bare" */ });
```

- [ ] **Step 2: Run** `npx jest src/app/shared/disclosure src/app/shared/settings/settings-group`. Expected: FAIL.
- [ ] **Step 3: Implement**; `summary.is-card` shares the `is-drill-in` rules and differs only in the two alignments.
- [ ] **Step 4: Run** `npx jest src/app/shared/disclosure src/app/shared/settings src/app/theme`. Expected: PASS.
- [ ] **Step 5: Catalog.** Add `card` to the appearance list, the `toggled` output and the `bare` input to their
  tables, one sentence each.
- [ ] **Step 6: Commit** `feat(#3339): a disclosure that reports its state, and a settings group that is only a head`.

### Task 6: A rule's row

**Files:**
- Create: `src/app/settings/rules/rule-row/rule-row.component.ts`, `.html`, `.scss`, `.spec.ts`

**Interfaces:**
- Consumes: `RuleFeedLines.named`, `.format`, `.canName` (Task 3; the page provides `RuleFeedLines`, the spec provides
  it itself), `LabelsStore.byId`, `DigestAvailabilityService.digestOn`, `hasNoFeedLeft`, `selectionQueryParams`.
- Produces: `<app-rule-row [rule]="rule" [marked]="text" (edit)="…" (digestToggled)="…" />`; inputs
  `rule = input.required<RuleDto>()`, `marked = input('')`; outputs `edit = output<void>()`,
  `digestToggled = output<void>()`. Host carries `data-testid="rule-row"`.
- Test ids inside: `rule-term`, `rule-kind` (label rules), `rule-result` (the label pill), `rule-feeds`, `rule-count`
  (the link), `rule-none`, `rule-digest-switch`, `rule-edit`.

The row is the spec's "A rule's row". Today's row in `rules-section.component.html` holds every piece but the layout:
move the feeds text with its short and full form, the count link and its two targets, the ring, the label pill link,
the digest switch with its `aria-label`, `title` and `aria-describedby`, and the Edit button with its `ariaLabel` and
`ariaDescribedBy`. New: favicons before the feed names (`<app-favicon>`), "Only in" before them, the kind's name on a
label rule, `settings.rules.none.*` at zero, `<app-marked-text [text]="rule().term" [terms]="[marked()]">` for the
term while `marked()` is not blank. Gone: the "Mute" pill, the kind on a mute rule, "All feeds".

Layout, desktop: one line, term (weight 550, one line, ellipsis) | note | count (end-aligned, tabular figures) |
digest switch and Edit. Phone (`bp.$bp-sm`): term with switch and Edit on the first line, count below, note third.
Compare with `c-open-desktop.png`, `c-open-phone.png`, `c-open-label-*.png`.

- [ ] **Step 1: Write the failing tests** (`rule-row.component.spec.ts`; providers as the page spec's, plus
  `RuleFeedLines`; `FEEDS` and `ENERGY` as there):

```ts
it('shows a mute rule on all feeds as its term and its count, with no pill, kind or feeds', () => {
  mount(aRule({ term: 'crypto', matchCount: 3 }));
  expect(text('rule-term')).toBe('crypto');
  expect(find('rule-count')!.textContent!.trim()).toBe('3 hidden');
  expect(find('rule-count')!.getAttribute('href')).toBe('/settings/rules/muted/1');
  expect(find('rule-result')).toBeNull(); expect(find('rule-kind')).toBeNull(); expect(find('rule-feeds')).toBeNull();
});
it('says "Only in" with a favicon before each of two feeds, and counts the rest in words', () => {
  mount(aRule(onlyFeeds(1, 2, 3, 4)));
  expect(textOf(find('rule-feeds'))).toBe('Only in Golem, Heise and 2 more');
  expect(find('rule-feeds')!.querySelectorAll('app-favicon')).toHaveLength(2);
});
it('keeps the full feed names for the tooltip and the screen reader', …);   // title attr and .sr-only, as today's test
it('says in the warning colour when no feed is left, in place of the count', …); // .gone, no rule-count, no rule-none
it('says "Nothing hidden yet" at zero, as no link', () => {
  mount(aRule({ matchCount: 0 }));
  expect(text('rule-none')).toBe('Nothing hidden yet'); expect(find('rule-count')).toBeNull();
});
it('shows the ring with the progress while the rule is matching, and no count', …); // as today's test
it("shows a label rule's kind, its label as a link to its posts, and its count as that link too", () => {
  mount(aLabelRule());
  expect(text('rule-kind')).toBe('Words');
  expect(find('rule-result')!.getAttribute('href')).toBe('/?view=labeled&label=2');
  expect(find('rule-count')!.textContent!.trim()).toBe('23 labelled');
});
it('shows no pill for a label that is not known, and still switches the digest', …);
it('has the digest switch on a label rule only, and only while the digest is on', …);
it('names the Edit button after the rule and announces a click', () => {
  mount(aRule({ term: 'crypto' }));
  expect(editButton().getAttribute('aria-label')).toBe('Edit rule “crypto”');
  editButton().click(); expect(edited).toHaveBeenCalledTimes(1);
});
it('marks the searched text in the term, taken literally', () => {
  mount(aRule({ term: '*ball*' }), '*');
  expect(Array.from(find('rule-term')!.querySelectorAll('mark')).map((mark) => mark.textContent)).toEqual(['*', '*']);
});
```

  Where a line says "as today's test", carry the assertions of the page spec's test of that name over unchanged.
- [ ] **Step 2: Run** `npx jest src/app/settings/rules/rule-row`. Expected: FAIL, the component does not exist.
- [ ] **Step 3: Build the component.**
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3339): a rule's row for the cards`.

### Task 7: A card

**Files:**
- Create: `src/app/settings/rules/rule-card/rule-card.component.ts`, `.html`, `.scss`, `.spec.ts`

**Interfaces:**
- Consumes: `RuleCardKey`, `CARD_SYMBOLS`, `NAMED_IN_CARD`, `countMatches`, `labelIdsOf`, `moreKey` (Task 2);
  `<app-disclosure appearance="card" [startOpen] (toggled)>` (Task 5); `<app-rule-row>` (Task 6); `hasNoFeedLeft`;
  `LabelsStore.byId`.
- Produces: `<app-rule-card [key] [rules] [open] [marked] (toggled) (edit) (add) (digestToggled) />`; inputs
  `key = input.required<RuleCardKey>()`, `rules = input.required<readonly RuleDto[]>()`, `open = input(false)`,
  `marked = input('')`; outputs `toggled = output<boolean>()`, `edit = output<RuleDto>()`, `add = output<void>()`,
  `digestToggled = output<RuleDto>()`. Host carries `data-testid="rule-card"` and `[attr.data-card]="key()"`.
- Test ids inside: `rule-card-title`, `rule-card-count`, `rule-card-total`, `rule-card-terms`, `rule-card-labels`,
  `rule-card-warning`, `rule-card-matching`, `rule-card-add`.

The card is the spec's "A card". The summary, top to bottom: the icon tile as `.g-icon` in
`settings-group.component.scss` draws it, the title (`--fs-lg`, weight 620) with the rule count; the caption; the
info line. Caption and info line start under the title; on a phone the terms start a line of their own under the
total. The ring beside "Matching" shows the lowest `progress` among the card's matching rules, `null` as 0. The body:
a hairline, the rows, and, while `marked()` is blank, a last row with one outline `sm` button reading
`card.<key>.add`. Each card is a panel (`settings-panel.surface`, Task 5). Compare with every `c-*.png`.

- [ ] **Step 1: Write the failing tests** (`rule-card.component.spec.ts`; the same providers as Task 6):

```ts
it('names itself, counts its rules and explains its kind', () => {
  mount('title', [aRule({ kind: 'title' }), aRule({ id: 2, kind: 'title' })]);
  expect(text('rule-card-title')).toBe('Muted titles'); expect(text('rule-card-count')).toBe('2');
  expect(root().textContent).toContain('Posts with one of these titles are hidden.');
});
it('closed, a mute card adds up what its rules hide and names the first three, the rest counted', () => {
  mount('words', ['a', 'b', 'c', 'd', 'e'].map((term, index) => aRule({ id: index + 1, term, matchCount: 10 })));
  expect(text('rule-card-total')).toBe('50 hidden');
  expect(text('rule-card-terms')).toBe('a, b, c and 2 more');
});
it('names every rule when there are three or fewer', …);                       // 'a, b', no "more"
it('says "Nothing hidden yet" when its rules have hidden nothing', …);
it('leaves a rule that is still matching out of the total and says "Matching" with the ring', …); // rule-card-matching
it('warns when a rule has no feed left', () => {
  mount('words', [aRule(onlyFeeds()), aRule({ id: 2 })]);
  expect(text('rule-card-warning')).toBe('1 rule has no feed left');
});
it('closed, the label card shows its labels as plain pills, each once, and no total or terms', () => {
  mount('label', [aLabelRule(), aLabelRule({ id: 3 })]);
  expect(find('rule-card-labels')!.querySelectorAll('.app-pill')).toHaveLength(1);
  expect(find('rule-card-labels')!.querySelector('a')).toBeNull();
  expect(find('rule-card-total')).toBeNull(); expect(find('rule-card-terms')).toBeNull();
});
it('leaves a label it does not know out of the pills', …);                     // labels.labels.set([]) → no pill, no error
it('counts the labels past the third', …);                                     // five labels → three pills + 'and 2 more'
it('holds nothing clickable in its head', () => {
  expect(root().querySelector('summary')!.querySelector('a, button')).toBeNull();
});
it('open, keeps the total, drops the terms, lists a row per rule and ends in its add button', () => {
  mount('category', [aRule({ kind: 'category' })], { open: true });
  expect(find('rule-card-terms')).toBeNull(); expect(rows()).toHaveLength(1);
  expect(find('rule-card-add')!.textContent!.trim()).toBe('Mute a category');
  find('rule-card-add')!.querySelector('button')!.click(); expect(added).toHaveBeenCalledTimes(1);
});
it('has no add button while a search marks its rows', …);                      // marked = 'x'
it('reports a toggle by hand and passes Edit and the digest switch on with their rule', …);
```

- [ ] **Step 2: Run** `npx jest src/app/settings/rules/rule-card`. Expected: FAIL.
- [ ] **Step 3: Build the component.** Whether the terms show is decided from `open()`, not from the `<details>`.
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3339): a collapsed card for the rules of one kind`.

### Task 8: The page

**Files:**
- Modify: `src/app/settings/rules/rules-section.component.ts`, `.html`, `.scss`, `.spec.ts`
- Modify: `src/app/settings/rules/rules-order.ts` (`DEFAULT_ORDER = 'newest'`), `rules-order.spec.ts`
- Modify: the four dictionaries (drop `settings.rules.filterRules`, `filter.*`, `empty.*`)

**Interfaces — consumes:** everything Tasks 1 to 7 produce. Test ids on the page: `rule-new`, `rules-bar`,
`rules-search` (the `<input type="search">`), `rules-sort`, `rules-start` (the empty page's panel) with one
`rules-start-add` per row, `rules-no-match`, `rules-show-all`.

The page is the spec's "The page", "Order", "Search", "The empty page" and "Gone from the page".

- State: `order` (starts at `DEFAULT_ORDER`), `searchText`, `openCards` (a set of `RuleCardKey`, empty at first).
- `showsBar` is `rules().length > 5`. `searching` is `showsBar()` and a non-blank `searchText()`.
- The cards are `groupIntoCards` of the rules that pass `matchesSearch` while searching, sorted by `sortRules`.
- A card is open while searching, else when `openCards` holds its key. A hand toggle updates `openCards` only while
  not searching. A saved rule adds `cardKeyOf(change.rule)` to `openCards`.
- The search field is the checklist's: an `<app-icon name="search" size="sm">` and an `<input type="search">` with the
  `filter-field` mixins from `theme/_filter-field.scss`, `aria-label` and placeholder `settings.rules.search`.
- The first `<app-settings-group>` is `bare` (Task 5). Its content is a column with `--space-3` between the bar's
  panel, the cards and the empty page's panel; bar and empty page use `settings-panel.surface`. `rules-show-all`
  follows the last card.
- A rule's search names are `feedLines.titles(rule)` and, for a label rule, the name of `labels.byId(labelId)`.
- "New rule" opens `{ rule: null }`; a card's add `{ rule: null, preset: presetOf(key) }`; an empty-page row the
  preset of its card key. The empty page lists `RULE_CARD_KEYS`, each with `CARD_SYMBOLS[key]`, `card.<key>.add` and,
  as its example, `dialog.placeholder.<key>` for the four kinds and `card.label.example` for the label.

- [ ] **Step 1: Rewrite the page spec.** Drop the `filtering` block and every test Tasks 6 and 7 now own (the result
  pill, the digest envelope, the count, feeds). Keep, adapted to cards: loading and error, the explanation, the
  subscription loads, sorting through the menu, the dialog's results, the poll. Add:

```ts
const cards = () => Array.from(root().querySelectorAll<HTMLElement>('[data-testid="rule-card"]'));
const cardKeys = () => cards().map((card) => card.dataset['card']);
const isOpen = (key: string) => root().querySelector<HTMLDetailsElement>(`[data-card="${key}"] details`)!.open;
const toggle = (key: string) => { root().querySelector<HTMLElement>(`[data-card="${key}"] summary`)!.click(); fixture.detectChanges(); };
const SIX = [1, 2, 3, 4, 5, 6].map((id) => aRule({ id, term: `term ${id}` }));

it('shows a card per kind that has rules, in the fixed order, all closed', () => {
  mount([aLabelRule(), aRule({ id: 3, kind: 'category' }), aRule({ id: 4 })]);
  expect(cardKeys()).toEqual(['words', 'category', 'label']);
  expect(cardKeys().some(isOpen)).toBe(false);
});
it('opens on the newest rule first', …);                    // closed card's terms: ids 3,2,1 → their terms in that order
it('has no bar for five rules and has it for six', …);      // rules-bar null / present
it('offers five ways to start when there are no rules, each opening the dialog with its preset', () => {
  mount([]);
  expect(find('rules-start')!.textContent).toContain('Start with one of these:');
  const adds = root().querySelectorAll<HTMLElement>('[data-testid="rules-start-add"] button');
  expect(adds).toHaveLength(5);
  adds[1].click();
  expect(dialog.open.mock.calls[0][1].data).toEqual({ rule: null, preset: { kind: 'account', actionType: 'mute' } });
});
it("opens the dialog with the card's preset from its add button, and without one from New rule", …);
it('opens the card a new rule lands in', …);                // closeDialog({ type: 'saved', rule }) → isOpen('words')
it('opens a card again that was closed by hand before a rule was saved into it', () => {
  mount(SIX); toggle('words'); toggle('words'); expect(isOpen('words')).toBe(false);
  openNewRule(); closeDialog({ type: 'saved', rule: aRule({ id: 9, term: 'new' }) });
  expect(isOpen('words')).toBe(true);
});
it('moves a rule that changed its kind to its new card, opens that, drops the emptied one and focuses New rule', …);
it('while searching, opens the cards with a match, lists only the matches and hides the rest', () => {
  mount([...SIX, aRule({ id: 7, kind: 'title', term: 'Tagesschau' })]);
  type('tages');
  expect(cardKeys()).toEqual(['title']); expect(isOpen('title')).toBe(true);
  expect(find('rules-show-all')).toBeNull(); expect(find('rule-card-add')).toBeNull();
});
it('finds a rule by the name of one of its feeds and by its label', …);
it('says so when no rule matches', …);                      // rules-no-match = 'No rule matches.'
it('gives every card its state back when the search is cleared', …); // open 'words', search, clear → words open, title closed
it('stops filtering when the rules drop to five while a search text is held', () => {
  mount(SIX); type('term 1'); expect(rows()).toHaveLength(1);
  /* open Edit on that row */ closeDialog({ type: 'removed', ruleId: 1 });
  expect(find('rules-bar')).toBeNull(); expect(cardKeys()).toEqual(['words']);
});
it('links to every muted post under the last card while a mute rule exists', …);
```

- [ ] **Step 2: Run** `npx jest src/app/settings/rules`. Expected: FAIL.
- [ ] **Step 3: Rebuild the page** and set `DEFAULT_ORDER = 'newest'`; in `rules-order.spec.ts` assert it.
- [ ] **Step 4: Remove** the three gone text groups from the four dictionaries and what the page no longer uses
  (`SegmentedChoiceComponent`, `PillDirective` and the other imports the row took over, the `.bar`'s filter styles).
- [ ] **Step 5: Run** `npx jest src/app/settings/rules src/app/core/i18n/i18n-dictionaries.spec.ts`. Expected: PASS.
- [ ] **Step 6: Commit** `feat(#3339): the rules page as collapsed cards per kind`.

### Task 9: End to end, the catalog, and the real render

**Files:**
- Modify: `e2e/rules.spec.ts`, `docs/design-language.md`

- [ ] **Step 1: Adapt `e2e/rules.spec.ts`.** A row is reached after its card is open: the card of a rule just saved
  is open by itself; for a stubbed rule add a helper `openCard(page, title)` that clicks the card's summary. Where a
  test expected the "Mute" pill (`rule-result` reading "Mute"), it expects the row inside the "Muted words" card;
  `rules-empty` becomes `rules-start`. Add one test on the phone layout: with a stubbed rule whose term is 80
  characters without a space, restricted to a feed with a 60-character title, the opened card is no wider than the
  viewport (`scrollWidth <= clientWidth` on `document.documentElement`).
- [ ] **Step 2: Catalog.** In `docs/design-language.md`, under the settings design system: a short entry for the
  rules page's cards (a page of collapsed cards, each a panel with a `card` disclosure; what a closed card says; that
  its head holds nothing clickable), and correct the two places that describe the rules row (around "a rules row's
  digest switch").
- [ ] **Step 3: The whole frontend gate, once.** From the repo root, one after the other:
  `docker compose exec -T frontend npm run check`, then `docker compose exec -T frontend npm run build`, then from
  `frontend/` `npm run e2e -- rules.spec.ts`. Expected: all green. Backend gates do not apply.
- [ ] **Step 4: The real render for Lars.** On `http://localhost:4200/settings/rules` with the dev account, screenshot
  at 1280×900 and 390×844: the closed page, one mute card open, the label card open, a search, and the empty page (a
  stubbed empty list). Put each next to its sketch and list every difference; the known one is the chevron, which is
  the disclosure's own and not the sketch's glyph. Send the screenshots and the list, and wait for Lars before the PR.
- [ ] **Step 5: Commit** `test(#3339): the rules e2e follows the cards` and `docs(#3339): the rule cards in the design language`.
