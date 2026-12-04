# Credits Section Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Credits section in the user settings that credits the main libraries, the fonts, the icons and the bundled data, each with its licence and a link; admin About links to it (#2731).

**Architecture:** A typed constant (`credits.ts`) holds the four groups. A presentational component renders them with the shared settings primitives, and a `general` section entry plus a route (no guard) put it in the nav. About gets one row with a `routerLink` to it.

**Tech Stack:** Angular 20 standalone + signals, Transloco, Jest (jsdom) in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-04-credits-section-design.md`

## Global Constraints

- Section path `credits`, icon `license`, group `general`, label key `settings.credits.title`, placed directly after `statistics` in `SETTINGS_SECTIONS`.
- No `adminGuard` on the credits route. About keeps `adminGuard` (#1947).
- Entry names and licence strings are not translated. Every other string has en/de/fr/es values (`i18n-dictionaries.spec.ts` enforces key parity).
- Every external link: `target="_blank" rel="noopener noreferrer"`, trailing `<app-icon name="open_in_new" size="xs" />`, same as About.
- Styles in a sibling `.scss`, tokens only (no hex, no raw px); see `docs/design-language.md` §8.
- Jest only inside Docker: `docker compose exec -T frontend npx jest <path>` from the repo root.
- Gate cadence: per task, run only the specs listed. No `npm run check` per task.
- Commits: `feat(#2731): lower-case summary`, no attribution lines.

## Review Focus

1. A regular (non-admin) user opens `/settings/credits`. It must load, so the route carries no guard (Task 1 routes spec).
2. Phone width: a long name ("InfoBubble World RSS Database") and its licence wrap inside the row instead of overflowing. Use `[stackable]="true"` on each row, as About's version rows do (Task 1 template).
3. Every link opens outside the app without handing over `window.opener` (Task 1 component spec checks `target` and `rel` on all 15).
4. A typo'd or `http:` URL in the constant. Every URL starts with `https://` (Task 1 data spec).
5. German strings are longer. Group titles and the intro come from the dictionary, so the key-parity spec covers missing ones. No layout-specific test.

---

### Task 1: Credits section

**Files:**
- Create: `frontend/src/app/settings/credits/credits.ts`
- Create: `frontend/src/app/settings/credits/credits.spec.ts`
- Create: `frontend/src/app/settings/credits/credits-section.component.ts`
- Create: `frontend/src/app/settings/credits/credits-section.component.html`
- Create: `frontend/src/app/settings/credits/credits-section.component.scss`
- Create: `frontend/src/app/settings/credits/credits-section.component.spec.ts`
- Modify: `frontend/src/app/settings/settings-sections.ts` (entry after `statistics`)
- Modify: `frontend/src/app/settings/settings-sections.spec.ts`
- Modify: `frontend/src/app/settings/settings.routes.ts` (route after `statistics`, before the `about` redirect)
- Modify: `frontend/src/app/settings/settings.routes.spec.ts`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`settings.credits.*`)

**Interfaces:**
- Produces:
  ```ts
  export interface Credit { readonly name: string; readonly license: string; readonly url: string; }
  export interface CreditGroup { readonly icon: string; readonly titleKey: string; readonly credits: readonly Credit[]; }
  export const CREDIT_GROUPS: readonly CreditGroup[];
  export class CreditsSectionComponent { readonly groups = CREDIT_GROUPS; }  // selector app-credits-section
  ```
  Section path `'credits'` (a `SettingsSectionPath`), used by Task 2.

**Data (exact, in this order):**

| `icon` | `titleKey` | name / license / url |
|---|---|---|
| `code` | `settings.credits.libraries` | Readability.php / Apache-2.0 / https://github.com/fivefilters/readability.php · league/commonmark / BSD-3-Clause / https://commonmark.thephpleague.com · highlight.js / BSD-3-Clause / https://highlightjs.org · hls.js / Apache-2.0 / https://github.com/video-dev/hls.js · PhotoSwipe / MIT / https://photoswipe.com |
| `font_download` | `settings.credits.fonts` | Newsreader / OFL-1.1 / https://github.com/productiontype/Newsreader · Inrond Soft / OFL-1.1 / https://inrond.hairlineui.com |
| `interests` | `settings.credits.icons` | Material Symbols / Apache-2.0 / https://fonts.google.com/icons · Simple Icons / CC0-1.0 / https://simpleicons.org |
| `database` | `settings.credits.data` | InfoBubble World RSS Database / ODbL-1.0 / https://github.com/infobubble/infobubble-support · The GDELT Project / gdeltproject.org / https://www.gdeltproject.org · Tranco / tranco-list.eu / https://tranco-list.eu · Majestic Million / CC BY 3.0 / https://majestic.com/reports/majestic-million · Google Books Ngram / CC BY 3.0 / https://storage.googleapis.com/books/ngrams/books/datasetsv3.html · Snowball stopwords / BSD-3-Clause / https://snowballstem.org |

**Copy:**

| key | en | de | fr | es |
|---|---|---|---|---|
| `settings.credits.title` | Credits | Credits | Crédits | Créditos |
| `settings.credits.intro` | The open projects and data this app is built on. | Die offenen Projekte und Daten, auf denen diese App aufbaut. | Les projets et données ouverts sur lesquels repose cette application. | Los proyectos y datos abiertos en los que se basa esta aplicación. |
| `settings.credits.libraries` | Libraries | Bibliotheken | Bibliothèques | Bibliotecas |
| `settings.credits.fonts` | Fonts | Schriften | Polices | Fuentes |
| `settings.credits.icons` | Icons | Icons | Icônes | Iconos |
| `settings.credits.data` | Data | Daten | Données | Datos |

- [ ] **Step 1: Write the failing specs**

`credits.spec.ts`:
- `it('lists 15 credits in four groups')`: `CREDIT_GROUPS.length === 4`, and the summed `credits.length` is `15`.
- `it('links every credit over https')`: every `url` matches `/^https:\/\//`.
- `it('names every credit once')`: the names are unique.

`credits-section.component.spec.ts` (TestBed with `provideTranslocoTesting()`):
- `it('renders one external link per credit')`: 15 `a[href^="https://"]`, and the hrefs in DOM order equal the URLs flattened from `CREDIT_GROUPS`.
- `it('opens every link in a new tab without an opener')`: each anchor has `target="_blank"` and `rel="noopener noreferrer"`.
- `it('shows each credit with its licence')`: the text contains `Readability.php`, `Apache-2.0`, `Snowball stopwords` and `tranco-list.eu`.
- `it('titles the four groups')`: the text contains the English `Libraries`, `Fonts`, `Icons` and `Data`.

`settings-sections.spec.ts`:
- `it('lists Credits right after Statistics, for every user (#2731)')`: the path after `statistics` is `credits`, and its `group` is `'general'`.

`settings.routes.spec.ts`:
- `it('opens Credits to every user (#2731)')`: the `credits` child route exists and `canActivate` is `undefined`.

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/settings/credits src/app/settings/settings-sections.spec.ts src/app/settings/settings.routes.spec.ts`
Expected: FAIL. The module `./credits` cannot be found and the `credits` path is missing.

- [ ] **Step 3: Implement**

- `credits.ts`: the interfaces and `CREDIT_GROUPS` from the data table.
- The component is OnPush and imports `SettingsStackComponent`, `SettingsGroupComponent`, `SettingsRowComponent`, `IconComponent` and `TranslocoPipe`.
- The template is one `<app-settings-stack>`. It opens with an intro paragraph (`settings.credits.intro`), followed by `@for` group → `<app-settings-group [icon]="group.icon" [title]="group.titleKey | transloco">`, then `@for` credit → `<app-settings-row [title]="credit.name" [stackable]="true">` holding `<a class="link" [href]="credit.url" target="_blank" rel="noopener noreferrer">{{ credit.license }} <app-icon name="open_in_new" size="xs" /></a>`.
- The SCSS gives `.link` About's `.value.link` look: flex, `gap: var(--space-2)`, `color: var(--accent)`, no underline until hover. The intro paragraph uses `color: var(--text-muted)`, `font-size: var(--fs-sm)` and `margin: 0`.
- Add the section entry `{ path: 'credits', icon: 'license', labelKey: 'settings.credits.title', group: 'general' }` after `statistics`. Add the route `{ path: 'credits', title: sectionLabelKey('credits'), loadComponent: … CreditsSectionComponent }`.
- Add the copy to all four dictionaries under `settings.credits`.

- [ ] **Step 4: Run them to see them pass**

Run: the Step 2 command, plus `docker compose exec -T frontend npx jest src/app/core/i18n src/app/settings/settings-nav.component.spec.ts src/app/settings/settings-hub.component.spec.ts`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/settings frontend/public/i18n
git commit -m "feat(#2731): add a credits section with attribution links"
```

### Task 2: Credits row on About

**Files:**
- Modify: `frontend/src/app/settings/admin/about/about-section.component.{ts,html}`
- Modify: `frontend/src/app/settings/admin/about/about-section.component.spec.ts`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`settings.about.credits`, `settings.about.creditsValue`)

**Interfaces:**
- Consumes: route `/settings/credits` from Task 1.

**Copy:** `settings.about.credits` is Credits / Credits / Crédits / Créditos. `settings.about.creditsValue` is View / Ansehen / Voir / Ver.

- [ ] **Step 1: Write the failing spec.** Add `provideRouter([])` to `mount()`'s providers. Then `it('links to the credits section (#2731)')`: an `a[href="/settings/credits"]` exists, has no `target`, and its text contains `View`.
- [ ] **Step 2: Run it to see it fail.** Run `docker compose exec -T frontend npx jest src/app/settings/admin/about/about-section.component.spec.ts` and expect FAIL: no such anchor.
- [ ] **Step 3: Implement.** Add a row after Changelog, `<app-settings-row [title]="'settings.about.credits' | transloco">`, holding `<a class="value link" routerLink="/settings/credits">{{ 'settings.about.creditsValue' | transloco }}</a>`. It's an in-app route, so it gets no `open_in_new` icon and no `target`. Import `RouterLink`, and add the copy.
- [ ] **Step 4: Run it to see it pass.** Rerun the Step 2 command together with `src/app/core/i18n`, and expect PASS.
- [ ] **Step 5: Commit.** Run `git commit -m "feat(#2731): link about to the credits section"`.
