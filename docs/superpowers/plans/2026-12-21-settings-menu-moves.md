# Settings menu moves Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give the digest's saved searches and Sharing their own pages under Configure, move Diagnostics and its Debug mode switch from For you to AI, and pin Account below Organise.

**Architecture:** Existing components move; nothing is redesigned. The one new unit is a root `DigestAvailabilityService` holding the "can this user get a digest" state that the Email and Saved searches pages both need (`DigestService` cannot hold it: `AuthService` injects it).

**Tech Stack:** Angular 22 standalone components + signals, Transloco, Jest (in the Docker `frontend` container).

**Spec:** GitHub issue #3131 (`gh issue view 3131`).

## Global Constraints

- Frontend and docs only. No backend change, no new dependency.
- Jest only through Docker, from the repo root: `docker compose exec -T frontend npx jest <paths>`. No `npm run check` per task.
- Prettier and ESLint on changed files before each commit: `docker compose exec -T frontend npx prettier --check <paths>` and `npx eslint <paths>`.
- Component styles in a sibling `.scss`; no hex colours, no ad-hoc `px` spacing.
- Every string in all four locales `frontend/public/i18n/{en,de,fr,es}.json`; de *du*, fr *vous*, es *tú*. Remove keys nothing uses any more.
- Default to no comment. Commits: `type(#3131): lower-case summary`, no attribution lines.
- Final menu: pinned `preferences, appearance, organise, account`; configure `offline, social, sharing, email, saved-searches, ai`; info `statistics, credits`.

## Review Focus

1. **Mail off or address unverified, opening Saved searches** — the reason shows and no switches do. Test in Task 1.
2. **Email page before the saved searches have loaded** — the "none included" note must not flash. Test in Task 1.
3. **No saved searches at all, on the Email page** — the note shows and "Send test" is disabled. Test in Task 1.
4. **AI page without a ready connection** — no Diagnostics or Debug mode, and none of their requests is sent. Test in Task 3.
5. **Account open on a fresh device** — reachable without opening a group; the Info group stays closed. Test in Task 4.

---

### Task 1: Saved searches page

**Files:**
- Create: `frontend/src/app/core/preferences/digest-availability.service.{ts,spec.ts}`
- Create: `frontend/src/app/settings/saved-searches/saved-searches-section.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/reader/state/saved-searches.store.{ts,spec.ts}`
- Modify: `frontend/src/app/settings/account/email-section.component.{ts,html,spec.ts}`
- Modify: `frontend/src/app/settings/settings-sections.{ts,spec.ts}`, `settings.routes.ts`, `settings.routes.spec.ts`, the four i18n files

**Interfaces (produced):**
- `type DigestAvailability = 'mailDisabled' | 'unverified' | 'ready'`; `@Injectable({ providedIn: 'root' }) DigestAvailabilityService { readonly state: Signal<DigestAvailability> }`, the body of today's `EmailSectionComponent.state`.
- `SavedSearchesStore.hasLoaded: Signal<boolean>`, false until the first `load()` response is adopted.
- Section `{ path: 'saved-searches', icon: 'search', labelKey: 'settings.savedSearches.title', group: 'configure' }`, directly after `email`.

**Copy** (`settings.savedSearches.*`; `empty` is today's `settings.email.includedSearchesEmpty`, moved; delete both `settings.email.includedSearches*` keys):

| Key | en | de | fr | es |
|---|---|---|---|---|
| `title` | Saved searches | Gespeicherte Suchen | Recherches enregistrées | Búsquedas guardadas |
| `caption` | Choose which saved searches the email digest includes. | Wähle, welche gespeicherten Suchen die E-Mail-Zusammenfassung enthält. | Choisissez les recherches enregistrées à inclure dans le récapitulatif par e-mail. | Elige qué búsquedas guardadas incluye el resumen por correo. |
| `openEmail` | Open Email settings | E-Mail-Einstellungen öffnen | Ouvrir les paramètres E-mail | Abrir los ajustes de Correo |

`settings.email.*`:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `noSearchesIncluded` | No saved search is included, so the digest has nothing to send. | Es ist keine gespeicherte Suche ausgewählt, daher hat die Zusammenfassung nichts zu senden. | Aucune recherche enregistrée n'est incluse, le récapitulatif n'a donc rien à envoyer. | No hay ninguna búsqueda guardada incluida, así que el resumen no tiene nada que enviar. |
| `chooseSearches` | Choose saved searches | Gespeicherte Suchen wählen | Choisir les recherches enregistrées | Elegir búsquedas guardadas |

- [ ] **Step 1: Write the failing tests**
  - `digest-availability.service.spec.ts`: `mail.enabled: false` → `'mailDisabled'`; no user → `'mailDisabled'`; mail on, `emailVerified: false` → `'unverified'`; both true → `'ready'`.
  - `saved-searches.store.spec.ts`: `hasLoaded()` is false before the `/api` response, true after it.
  - `saved-searches-section.component.spec.ts` (move the email spec's `included saved searches` tests and stub here): empty state shows `en.settings.savedSearches.empty` only once `hasLoaded()`; one toggle per search bound to `includeInDigest`; a click calls `setIncludeInDigest(7, true)`; `load` called once; `mailDisabled` shows `en.settings.email.mailDisabled`, no `app-toggle` and no link; `unverified` shows `en.settings.email.unverified`, no `app-toggle`, and a link with `href="/settings/email"`.
  - `email-section.component.spec.ts`: add `hasLoaded: signal(true)` to the stub and `provideRouter([])`. New: with nothing included, `[data-testid="no-searches-included"]` contains `en.settings.email.noSearchesIncluded` and a link `href="/settings/saved-searches"`; same with an empty list; absent when one search is included; absent while `hasLoaded` is false; page has exactly one `app-toggle`. Keep `loads the store on mount`.
  - `settings-sections.spec.ts`: configure is `['offline', 'social', 'email', 'saved-searches', 'ai']`. `settings.routes.spec.ts`: `/saved-searches` loads `SavedSearchesSectionComponent`, in the style of the Muted terms test.
- [ ] **Step 2: Run those five specs; expect the new tests to FAIL.**
- [ ] **Step 3: Implement.** The new page is an `app-settings-stack` with one `app-settings-group icon="search"`, title and caption above, then the reason callout or the rows moved from the email template (ids `digest-search-<id>` unchanged). In the Email page the note is a callout, first child of the test-mail group. The `.callout` base block is then used by both pages: move it to a mixin `frontend/src/app/theme/_callout.scss` and include it in both, leaving `--success`/`--error` in the email stylesheet. Links use `routerLink`.
- [ ] **Step 4: Run them again; expect PASS.** Update the class docblock on `EmailSectionComponent`, which names the included-searches list.
- [ ] **Step 5: Commit** `feat(#3131): give the digest's saved searches their own page`

### Task 2: Sharing page

**Files:**
- Move: `frontend/src/app/settings/preferences/sharing-settings/sharing-settings.component.{ts,html,spec.ts}` → `frontend/src/app/settings/sharing/sharing-section.component.{ts,html,spec.ts}` (`git mv`)
- Modify: `preferences-section.component.{ts,html,spec.ts}`, `settings-sections.{ts,spec.ts}`, `settings.routes.ts`, `settings.routes.spec.ts`

**Interfaces (produced):** `SharingSectionComponent`, selector `app-sharing-section`; section `{ path: 'sharing', icon: 'share', labelKey: 'settings.sharing', group: 'configure' }`, directly after `social`.

- [ ] **Step 1: Write the failing tests.** Preferences spec: `app-sharing-section` is null and `#sharing-toggle` is null. Sections spec: configure is `['offline', 'social', 'sharing', 'email', 'saved-searches', 'ai']`. Routes spec: `/sharing` loads `SharingSectionComponent`. The moved spec keeps its assertions under the new names.
- [ ] **Step 2: Run the four specs; expect FAIL.**
- [ ] **Step 3: Implement.** Wrap the group in `app-settings-stack`; add a sibling `.scss` with the `:host` block the Trending page uses. All `sharing-toggle`, `sharing-remember-toggle` and `share-target-<id>` ids stay.
- [ ] **Step 4: Run them again; expect PASS.**
- [ ] **Step 5: Commit** `feat(#3131): move sharing to its own settings page`

### Task 3: Diagnostics and Debug mode on the AI page

**Files:**
- Create: `frontend/src/app/settings/recommendations/recommendation-debug-toggle.component.{ts,html,spec.ts}` (`.scss` only if it needs one)
- Modify: `frontend/src/app/settings/recommendations/recommendation-settings-card.component.{ts,html,spec.ts}`, `frontend/src/app/settings/for-you/for-you-section.component.{ts,html,spec.ts}`, `frontend/src/app/settings/ai/ai-section.component.{ts,html,spec.ts}`, the docblock in `recommendations/recommendation-debug-log.component.ts` if it no longer matches, the four i18n files.

**Interfaces (produced):** `RecommendationDebugToggleComponent`, selector `app-recommendation-debug-toggle`, no inputs, providing its own `RecommendationSettingsService`: loads on construction, renders the row moved from the card (id `rec-debug-toggle`, info tip, hint, copy keys unchanged) once `svc.state()` is set, saves with `svc.saveInstant({ debugEnabled })`, shows `failureMessage()` in an `app-error-banner`, and confirms a save the way the settings card does. On a failed save the switch returns to the stored value.

**Copy** (`settings.ai.info.debug` stays as it is: the switch is above the log again):

| Key | en | de | fr | es |
|---|---|---|---|---|
| `settings.forYou.guide.step5` | Save. To inspect the next run, turn on Debug mode on the AI page. | Speichern. Um den nächsten Lauf zu untersuchen, schalte auf der KI-Seite den Debug-Modus ein. | Enregistrez. Pour examiner le prochain cycle, activez le mode débogage sur la page IA. | Guarda. Para examinar la próxima ejecución, activa el modo de depuración en la página de IA. |

`settings.ai.recommendations.expertDesc`: drop the mention of debug in every locale (en: `Prompt, caps and context window.`).

- [ ] **Step 1: Write the failing tests.** Toggle spec: loads once and reflects `debugEnabled`; a click sends one PUT to `/api/me/ai/recommendations` whose body is the loaded state's writable fields with `debugEnabled: true`; a failed PUT shows the banner and the switch is off again; a failed GET shows the banner and no switch. Card spec: `#rec-debug-toggle` is null, delete `the debug switch (instant)`. For you: with a ready connection `app-recommendation-run-history`, `app-recommendation-debug-log` and `app-recommendation-debug-toggle` are null; `flushReady` drops both `/api/recommendations/runs/*` requests; delete `'renders the diagnostics group after the For You card'`. AI: `flushReady` gains those two flushes and the GET of `/api/me/ai/recommendations`; `'shows summaries and no Trending stories…'` asserts, in document order, `app-summaries-section`, `app-recommendation-debug-toggle`, `app-recommendation-run-history`, `app-recommendation-debug-log`; a not-ready connection shows none of the three, with `http.verify()` and no flush.
- [ ] **Step 2: Run the four specs; expect FAIL.**
- [ ] **Step 3: Implement.** Move the group below `<app-summaries-section>` inside the same `@if (activeReady())`, the toggle its first child. Remove `debugEnabled` and `onDebug` from the card, and every import nothing uses any more.
- [ ] **Step 4: Run them plus `src/app/settings/recommendations`; expect PASS.**
- [ ] **Step 5: Commit** `feat(#3131): move debug mode and the run diagnostics to the ai page`

### Task 4: Account pinned, e2e and docs

**Files:** Modify `frontend/src/app/settings/settings-sections.{ts,spec.ts}`, `settings-nav.component.spec.ts`, any spec that counts entries, `frontend/e2e/classic-theme.spec.ts`, `docs/design-language.md`, `docs/features.md`, `docs/screenshots.md`.

- [ ] **Step 1: Write the failing tests.** Pinned is `['preferences', 'appearance', 'organise', 'account']`, info is `['statistics', 'credits']` (rename the two test titles to match, citing #3131). Nav spec: pinned hrefs gain `/settings/account`; on `/settings/account` the Info header keeps `aria-expanded="false"`.
- [ ] **Step 2: Run `src/app/settings`; expect FAIL.**
- [ ] **Step 3: Move the `account` entry** directly after `organise` with `group: 'pinned'`.
- [ ] **Step 4: Run `src/app/settings`; expect PASS.**
- [ ] **Step 5: e2e.** In `classic-theme.spec.ts` drop the click that opens Info before "Account". Grep `frontend/e2e` for every moved control (`sharing-toggle`, `share-target-`, `digest-search-`, run history, debug log, `/settings/preferences`, `/settings/for-you`) and fix what a move breaks. Run from `frontend/`: `npx playwright test classic-theme settings-admin-smoke`; expect PASS.
- [ ] **Step 6: Docs.** `design-language.md` §8: pinned is Preferences, Appearance, Organise and Account. `features.md`: the digest bullet names Settings → Saved searches. `screenshots.md`: correct any text that places a moved setting. Take no new screenshots. Grep `docs/*.md` for other stale locations.
- [ ] **Step 7: Commit** `feat(#3131): pin account below organise` and `docs(#3131): name the settings' new places`
