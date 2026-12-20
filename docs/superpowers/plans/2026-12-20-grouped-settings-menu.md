# Grouped settings menu Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Split the AI settings page into AI and For you, then render the settings menu as two pinned entries plus five collapsible groups that remember their state on the device.

**Architecture:** `SETTINGS_SECTIONS` stays the one list both navs draw from; each section's `group` names one of `pinned` + five collapsible groups. A root-provided `SettingsNavExpansion` holds one `persistedToggle` per group (shared by rail and hub). The nav derives every badge once into a map keyed by section path, so an entry and its closed group header render the same badges.

**Tech Stack:** Angular 22 standalone components + signals, Transloco, Jest (in the Docker `frontend` container).

**Spec:** GitHub issue #3127 (`gh issue view 3127`).

## Global Constraints

- Frontend only. No backend change, no new dependency.
- Jest only through Docker: `docker compose exec -T frontend npx jest <paths>` from the repo root. No `npm run check` per task (once per branch, before the PR).
- Component styles in a sibling `.scss`; no hex colours, no ad-hoc `px` spacing (tokens from `docs/design-language.md`).
- Every new string in all four locales: `frontend/public/i18n/{en,de,fr,es}.json`. fr uses *vous*, es *tú*, de *du*.
- Commit format: `type(#3127): lower-case summary`. No attribution lines.
- Group storage keys are device-wide, not per account: `sfr.settings.nav.<group>.collapsed`, start `'collapsed'`.

## Review Focus

1. **Deep link into a closed group** (`/settings/admin/mail` on a fresh device) — the Admin group opens and the active entry is visible. Test in Task 2.
2. **Rail and hub both mounted** (shell rail hidden by CSS on a phone while the hub shows) — toggling a group in one is reflected in the other, since both read one root store. Test in Task 2.
3. **Badges inside a closed group** — the Admin header shows the mail count and the update pill while closed, and stops showing them once open (the entries show them then). Test in Task 2.
4. **For you with no ready connection** — the page shows the hint and the link to AI, and fires none of the recommendation/profile requests. Test in Task 1.
5. **Blocked `localStorage`** (Safari private mode) — groups still toggle for the visit. `persistedToggle` already handles this; no new test, reviewer checks nothing bypasses it.

---

### Task 1: Split the AI page into AI and For you

**Files:**
- Create: `frontend/src/app/settings/for-you/for-you-section.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/settings/ai/ai-settings.service.ts` (add `activeReady`)
- Modify: `frontend/src/app/settings/ai/ai-section.component.{ts,html,spec.ts}`
- Modify: `frontend/src/app/settings/settings-sections.ts`, `settings-sections.spec.ts`
- Modify: `frontend/src/app/settings/settings.routes.ts`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`

**Interfaces:**
- Produces: route `/settings/for-you`; section `{ path: 'for-you', icon: 'auto_awesome', labelKey: 'settings.forYou.title', group: 'general' }` placed directly after `your-stream` (Task 2 regroups it); `AiSettingsService.activeReady: Signal<boolean>`.

- [ ] **Step 1: Write the failing tests**

In `for-you-section.component.spec.ts` (mount like `ai-section.component.spec.ts`: override the component's `AiSettingsService` provider with the same stub shape; move that spec's `flushProfile`/`flushReady` helpers here, dropping the stories and summaries requests from them):
- `it('loads the connections on construction')` — `ai.load` called once.
- `it('shows the setup hint linking to AI while no active connection is ready, and fetches nothing')` — configs `[config({ id: 1, active: true, ready: false })]`; `.for-you-needs-connection` text contains `'For You needs an AI connection'`; its `a` has `href="/settings/ai"`; `app-profile-section` and `app-recommendation-settings-card` are null; `http.verify()` passes with no flush.
- Move from the AI spec, retargeted at this component: `'shows the recommendation settings card once the active config is ready, and not before'` and `'shows the profile group between the connections and the For You card'` (rename to `'shows the profile group before the For You card'`).
- `it('renders the diagnostics group after the For You card')` — ready config, `flushReady()`; `app-recommendation-run-history` is inside an element after `app-recommendation-settings-card` in document order.

In `ai-section.component.spec.ts`:
- Rewrite `'shows the stories section next to the profile once a connection is ready'` as `'shows stories then summaries once a connection is ready, and no For You content'` — `story-titles` before `app-summaries-section`; `app-profile-section`, `app-recommendation-settings-card`, `app-recommendation-run-history` all null.
- Every remaining `flushReady()` call in this spec flushes only `/api/me/ai/stories` and `/api/me/ai/summaries`.

In `settings-sections.spec.ts`: replace `'lists Your stream directly before AI'` with `'lists For you directly after Your stream'`.

- [ ] **Step 2: Run them to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/settings/for-you src/app/settings/ai/ai-section src/app/settings/settings-sections`
Expected: FAIL — `for-you-section.component` not found, AI spec still finds the For You card.

- [ ] **Step 3: Implement**

- `AiSettingsService`: `readonly activeReady = computed(() => this.configs().find((config) => config.active)?.ready ?? false)`. `AiSectionComponent.activeReady` reads it instead of its own computed (keep `activeConfig` where the template still needs it).
- `ForYouSectionComponent` (`app-for-you-section`, `providers: [AiSettingsService]`, calls `ai.load()` in its constructor): inside `<app-settings-stack>`, while `ai.activeReady()` render `<app-profile-section [connections]="ai.configs()" />`, `<app-recommendation-settings-card />` and the Diagnostics `<app-settings-group>` moved verbatim from the AI template; otherwise a `<p class="for-you-needs-connection">` with `settings.forYou.needsConnection` and `<a routerLink="/settings/ai">` reading `settings.forYou.setUpAi`.
- `ai-section.component.html`: after the provider group keep only `<app-stories-section>` and `<app-summaries-section>` under `@if (activeReady())`; drop the now-unused imports from the `.ts`.
- Route `for-you` (`title: sectionLabelKey('for-you')`, lazy `loadComponent`), and `{ path: 'profile', redirectTo: 'for-you', pathMatch: 'full' }`.
- i18n:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `settings.forYou.title` | For You | Für dich | Pour vous | Para ti |
| `settings.forYou.needsConnection` | For You needs an AI connection with a chosen model. | Für dich braucht eine KI-Verbindung mit gewähltem Modell. | Pour vous a besoin d'une connexion IA avec un modèle choisi. | Para ti necesita una conexión de IA con un modelo elegido. |
| `settings.forYou.setUpAi` | Set up AI | KI einrichten | Configurer l'IA | Configurar la IA |
| `settings.ai.provider.caption` | The connection your AI features use. | Die Verbindung, die deine KI-Funktionen nutzen. | La connexion qu'utilisent vos fonctions d'IA. | La conexión que usan tus funciones de IA. |

  In `settings.ai.modelHint.borrowedProfile`, `settings.ai.info.modelPicker` and `settings.ai.guide.scoringStep4`, the page that holds the profile is now For you: replace "Settings → AI" (and each locale's equivalent) with "Settings → For You" in that locale's wording, keeping the rest of the sentence.

- [ ] **Step 4: Run the tests to verify they pass**

Run: the Step 2 command, plus `docker compose exec -T frontend npx jest src/app/settings/settings.routes src/app/settings/profile`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/settings frontend/public/i18n
git commit -m "feat(#3127): move profile, for you and diagnostics to their own for you settings page"
```

---

### Task 2: Collapsible settings menu groups

**Files:**
- Modify: `frontend/src/app/settings/settings-sections.ts`, `settings-sections.spec.ts`
- Create: `frontend/src/app/settings/settings-nav-expansion.ts`, `settings-nav-expansion.spec.ts`
- Modify: `frontend/src/app/settings/settings-nav.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/settings/settings-shell.component.ts` (use `findSectionForUrl`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`
- Modify: `docs/design-language.md` §8 "Adding a new settings section"

**Interfaces:**
- Consumes: section `for-you` from Task 1.
- Produces, in `settings-sections.ts`:
  - `export const COLLAPSIBLE_SETTINGS_GROUPS = ['feeds', 'recommendations', 'configure', 'info', 'admin'] as const;`
  - `export type CollapsibleSettingsGroup = (typeof COLLAPSIBLE_SETTINGS_GROUPS)[number];`
  - `export type SettingsGroup = 'pinned' | CollapsibleSettingsGroup;`
  - `export function findSectionForUrl(url: string): SettingsSection | null` — the shell's current `startsWith('/settings/' + path)` match, moved here.
- Produces, in `settings-nav-expansion.ts`: `@Injectable({ providedIn: 'root' }) export class SettingsNavExpansion { toggleFor(group: CollapsibleSettingsGroup): PersistedToggle }` — one `persistedToggle(() => 'sfr.settings.nav.' + group + '.collapsed', 'collapsed')` per group, created once.

- [ ] **Step 1: Write the failing tests**

`settings-sections.spec.ts`:
- `it('pins Preferences then Organise, and nothing else')` — sections with `group === 'pinned'` have paths `['preferences', 'organise']`.
- `it('lists each group as one run, in menu order')` — the sequence of `group` values with consecutive duplicates collapsed equals `['pinned', 'feeds', 'recommendations', 'configure', 'info', 'admin']`.
- `it('puts each entry in the group #3127 names')` — paths per group: feeds `['visibility', 'muted-terms', 'feed-directory', 'import', 'send-to-reader']`; recommendations `['your-stream', 'for-you']`; configure `['offline', 'social', 'email', 'ai']`; info `['account', 'statistics', 'credits']`. Drop the order assertions this supersedes (Visibility after Organise, Muted after Visibility, Credits after Statistics, Send to reader after Import keeps only its icon/label assertions) and the `group === 'general'` checks.
- `it('finds the section for a nested url')` — `findSectionForUrl('/settings/muted-terms/hidden/4')?.path` is `'muted-terms'`; `findSectionForUrl('/settings')` is null.

`settings-nav-expansion.spec.ts`:
- `it('starts every group closed')`, `it('remembers an opened group under sfr.settings.nav.<group>.collapsed')` — after `toggleFor('feeds').toggle()`, `localStorage.getItem('sfr.settings.nav.feeds.collapsed')` is `'false'`, and a fresh `TestBed` instance reads `expanded()` true.
- `it('hands out the same toggle for a group every time')` — `toggleFor('info') === toggleFor('info')`.

`settings-nav.component.spec.ts` (`localStorage.clear()` in `afterEach`; `provideRouter` with a catch-all route so `router.navigateByUrl` works; existing badge tests open the relevant group first or assert on the header):
- `it('shows the pinned entries and closed group headers for a plain user')` — visible links are exactly `/settings/preferences`, `/settings/organise`; four `button.group-head`, each `aria-expanded="false"`; no Admin header.
- `it('opens a group on its header and shows its entries')` — click the Feeds header: `aria-expanded="true"`, its `aria-controls` names the id of the list now holding five links.
- `it('shares a group\'s state between the rail and the hub')` — mount both variants in one `TestBed`; open Feeds in the hub; after `detectChanges` the rail's Feeds header is `aria-expanded="true"`.
- `it('opens the group of the page it lands on')` — navigate to `/settings/admin/mail` as an admin; the Admin header is expanded and the mail link visible.
- `it('rolls the admin badges up onto the closed Admin header')` — admin, `mailFailureCount: 3`, `updateAvailable: true`: the closed Admin header holds `.badge` text `3` and `.badge.update` text `Update`; after opening it the header holds no `.badge` and the entries do.
- `it('keeps the Organise badge on the pinned entry')` — existing assertion, unchanged.
- Rewrite `'renders a link per general section…'` and `'renders the admin group for an admin'` against the new structure (header counts, not link counts).

- [ ] **Step 2: Run them to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/settings/settings-sections src/app/settings/settings-nav src/app/settings/settings-shell`
Expected: FAIL — `findSectionForUrl`, `SettingsNavExpansion`, `button.group-head` missing.

- [ ] **Step 3: Implement**

- `settings-sections.ts`: regroup and reorder `SETTINGS_SECTIONS` to the paths in Step 1 (pinned, feeds, recommendations, configure, info, admin); label of a collapsible group is `settings.nav.<group>`.
- `settings-shell.component.ts`: `section` reads `findSectionForUrl(this.url())`.
- `settings-nav.component.ts`:
  - `type NavBadge = { readonly kind: 'count'; readonly count: number; readonly labelKey: string } | { readonly kind: 'update'; readonly version: string };`
  - `readonly badges = computed<ReadonlyMap<SettingsSectionPath, NavBadge>>` — Organise → unhealthy count (`settings.health.badgeLabel`), `admin/mail` → failure count (`settings.mail.health.badgeLabel`), `admin/about` → update; each only when nonzero/available.
  - `pinned` (sections in `pinned`) and `groups = computed<readonly NavGroup[]>` with `NavGroup { id; labelKey; sections; toggle: PersistedToggle; badges: readonly NavBadge[] }`, Admin only for an admin.
  - An `effect` on the router URL (same `NavigationEnd` signal the shell uses) calls `toggleFor(group).open()` for the group of `findSectionForUrl(url)`, when it is collapsible.
- Template: the badge markup once, in an `<ng-template #badge let-badge>` used by entries and headers; the three `@if (s.path === …)` blocks go. Each group: `<button type="button" class="group-head" [attr.aria-expanded]="g.toggle.expanded()" [attr.aria-controls]="'settings-group-' + g.id" (click)="g.toggle.toggle()">` with label, the group's badges only while closed, and an `expand_more` icon; the `<ul [id]="'settings-group-' + g.id">` renders only while expanded.
- SCSS: `.group-head` takes the old `.group` label type (xs, uppercase, muted) as a full-width row button; rail rows use `--row-pad-y`/`--row-pad-x`, hub rows `--row-pad-comfy-*` and `min-height: var(--tap-target)`; the chevron turns 180° when `[aria-expanded='true']`, within the motion rules of `docs/design-language.md`.
- i18n `settings.nav`: `feeds` Feeds/Feeds/Flux/Feeds; `recommendations` Recommendations/Empfehlungen/Recommandations/Recomendaciones; `configure` Configure/Einrichten/Configurer/Configurar; `info` Info/Info/Infos/Información (en/de/fr/es). `admin` exists.
- `docs/design-language.md` §8: add a step — a new section names its menu group in `SETTINGS_SECTIONS` (`pinned` is only Preferences and Organise).

- [ ] **Step 4: Run the tests to verify they pass**

Run: the Step 2 command, plus `docker compose exec -T frontend npx jest src/app/settings/settings-hub`
Expected: PASS.

- [ ] **Step 5: Live check**

On `http://localhost:4200/settings` in the built-in browser (desktop width, then 375×812): groups closed on a fresh device, a group opened survives a reload, `/settings/admin/mail` opens Admin, closed-Admin badges show. Screenshot both widths for the controller.

- [ ] **Step 6: Commit**

```bash
git add frontend/src/app/settings frontend/public/i18n docs/design-language.md
git commit -m "feat(#3127): group the settings menu into collapsible sections remembered on the device"
```

---

## Addendum (2026-12-20): Appearance and Trending pages

The issue was extended: a pinned **Appearance** page takes the display rows out of Preferences, and a **Trending** page, first in Recommendations, takes the Trending switch from Preferences and the Trending stories group from the AI page. Rulings from Lars: Appearance holds Reading focus, Magazine style, Sidebar style, Sidebar counts, Theme, Handedness, Reading width; Language, Scrape websites, Confirm before marking read, Autoplay videos and Sharing stay in Preferences; pinned order Preferences, Appearance, Organise; Recommendations order Trending, Your stream, For you.

### Task 3: Appearance page

**Files:**
- Create: `frontend/src/app/settings/appearance/appearance-section.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/settings/preferences/preferences-section.component.{ts,html,spec.ts}`
- Modify: `frontend/src/app/settings/settings-sections.ts`, `settings-sections.spec.ts`, `settings.routes.ts`, `settings-nav.component.spec.ts` (pinned hrefs)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`
- Modify: `frontend/e2e/classic-theme.spec.ts:452` (theme picker now on `/settings/appearance`)
- Modify: `docs/design-language.md:71,2517`, `docs/screenshots.md:50` ("Settings → Preferences" → "Settings → Appearance" where they name a moved row)

**Interfaces:**
- Produces: section `{ path: 'appearance', icon: 'palette', labelKey: 'settings.appearance.title', group: 'pinned' }` between `preferences` and `organise`; route `appearance` (lazy, `title: sectionLabelKey('appearance')`).

- [ ] **Step 1: Write the failing tests**
  - `appearance-section.component.spec.ts`: move from the Preferences spec every test about Reading focus, Magazine style, Sidebar style, Sidebar counts, Theme, Handedness and Reading width (with their banner tests), retargeted at `AppearanceSectionComponent`; add `it('renders the appearance rows in one settings group, in order')` — row titles, in order: Reading focus, Magazine style, Sidebar style, Sidebar counts, Theme, Handedness, Article width (en labels as rendered).
  - Preferences spec: `it('keeps language, scraping, mark-read confirmation and list autoplay, and no appearance row')` — the segmented choice set is exactly the language one; no `#reading-focus-toggle`, `#sidebar-counts-toggle`; `app-sharing-settings` present. Rewrite `'offers a segmented choice for the language, …'` to the language alone. (Trending rows stay until Task 4.)
  - `settings-sections.spec.ts`: pinned paths `['preferences', 'appearance', 'organise']`.
  - `settings-nav.component.spec.ts`: pinned hrefs `['/settings/preferences', '/settings/appearance', '/settings/organise']`.
- [ ] **Step 2: Run them to verify they fail** — `docker compose exec -T frontend npx jest src/app/settings/appearance src/app/settings/preferences src/app/settings/settings-` → FAIL (component missing).
- [ ] **Step 3: Implement** — `AppearanceSectionComponent` (`app-appearance-section`) with one `<app-settings-group icon="palette" [title]="'settings.appearance.title' | transloco">` holding the seven rows and their banners moved verbatim from Preferences, with the services and option constants they need; Preferences loses them (and the now-unused injections/imports). i18n `settings.appearance.title`: Appearance / Darstellung / Apparence / Apariencia. Update the e2e spec and the three doc lines.
- [ ] **Step 4: Run them to verify they pass** — Step 2's command → PASS. Then from `frontend/`: `npx playwright test e2e/classic-theme.spec.ts --trace off` → passes.
- [ ] **Step 5: Commit** — `feat(#3127): move the display preferences to their own appearance settings page`.

### Task 4: Trending page

**Files:**
- Create: `frontend/src/app/settings/trending/trending-section.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/settings/preferences/preferences-section.component.{html,spec.ts}` (Trending row and banner leave)
- Modify: `frontend/src/app/settings/ai/ai-section.component.{ts,html,spec.ts}` (Trending stories leaves; Provider + Summaries stay)
- Modify: `frontend/src/app/settings/settings-sections.ts`, `settings-sections.spec.ts`, `settings.routes.ts`
- Modify: `docs/features.md:176` ("turn Trending off in Settings → Preferences" → Settings → Trending)

**Interfaces:**
- Consumes: `AiSettingsService` (`load()`, `configs`, `activeReady`), `PreferencesService` (`trendingEnabled`, `setTrendingEnabled`, `trendingSaveFailed`), `StoriesSectionComponent` (`[connections]`).
- Produces: section `{ path: 'trending', icon: 'trending_up', labelKey: 'settings.trending', group: 'recommendations' }` first in Recommendations; route `trending`.

- [ ] **Step 1: Write the failing tests**
  - `trending-section.component.spec.ts` (stub `AiSettingsService` as in `for-you-section.component.spec.ts`, real or stubbed `PreferencesService` as the Preferences spec does):
    - `it('offers the Trending switch, shown by default, with or without an AI connection')` — moved from the Preferences spec's Trending tests (`'offers Trending, shown by default…'`, `'writes the Trending preference when toggled'`, `'surfaces a banner when the Trending write failed'`), no AI connection configured.
    - `it('shows the Trending stories settings only while an AI connection is ready')` — not ready: no `app-stories-section`, no `/api/me/ai/stories` request; ready: `data-testid="story-titles"` present after flushing `/api/me/ai/stories`.
    - `it('loads the connections on construction')`.
  - AI spec: `'shows stories then summaries once a connection is ready, …'` becomes `'shows summaries and no Trending stories once a connection is ready'`; every ready-state flush drops `/api/me/ai/stories`.
  - Preferences spec: no `#trending-toggle`.
  - `settings-sections.spec.ts`: recommendations paths `['trending', 'your-stream', 'for-you']`.
- [ ] **Step 2: Run them to verify they fail** — `docker compose exec -T frontend npx jest src/app/settings/trending src/app/settings/ai src/app/settings/preferences src/app/settings/settings-sections` → FAIL.
- [ ] **Step 3: Implement** — `TrendingSectionComponent` (`app-trending-section`, `providers: [AiSettingsService]`, `ai.load()` in the constructor): `<app-settings-stack>` with an `<app-settings-group icon="trending_up" [title]="'settings.trending' | transloco">` holding the Trending row and its banner moved verbatim from Preferences, then `@if (ai.activeReady()) { <app-stories-section [connections]="ai.configs()" /> }`. Remove the row from Preferences and the stories section from the AI page (and its import). Update the doc line. No new i18n keys.
- [ ] **Step 4: Run them to verify they pass** — Step 2's command → PASS.
- [ ] **Step 5: Commit** — `feat(#3127): give trending its own settings page with the switch and the story settings`.
