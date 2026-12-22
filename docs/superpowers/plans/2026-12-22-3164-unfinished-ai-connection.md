# Unfinished AI Connection Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make an AI connection without a model look unfinished, and say what is missing in For You and Article summaries.

**Architecture:** One pure function derives the account's setup state from the loaded connections. The AI section uses it to
open the unfinished row; the shared notice uses it to pick its text. Loading models hangs on the row's `opened` output, so
an automatic and a manual opening take the same path.

**Tech Stack:** Angular 22 signals, Transloco, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-22-3164-unfinished-ai-connection-design.md`

## Global Constraints

- Frontend only; no API change.
- Every text in `frontend/public/i18n/{en,de,fr,es}.json`, with the copy given below. French *vous*, Spanish *tú*.
- No hex colours, ad-hoc `px` or inline styles; the badge uses `--bg-warning` and `--warning`.
- Default to no comment. Commits: `type(#3164): lower-case summary`, no attribution.
- Jest runs in a throwaway container over the worktree, never the stack's `frontend` container (it serves the main checkout).
  From the worktree root:
  `docker run --rm -v "$PWD/frontend:/app" -v simple-feed-reader_frontend-node-modules:/app/node_modules:ro -w /app node:26-slim node_modules/.bin/jest <paths>`

## Review Focus

- The model list cannot be fetched when the row opens by itself: the error shows in that row and "Choose model" retries (Task 2).
- The row opened after an add already has its models: opening it sends no second request (Task 2).
- A second connection is added while another is active: the new row opens, and stays open after its model is saved so that
  "Use this one" is in reach (Task 2).
- The active connection was deleted and another has a model: the notice says none is active, not that a model is missing (Task 1).
- A connection without a name: the notice shows its host (Task 3).

---

### Task 1: Setup state

**Files:**
- Create: `frontend/src/app/settings/ai/connection-setup.ts`
- Test: `frontend/src/app/settings/ai/connection-setup.spec.ts`

**Interfaces:**
- Consumes: `AiConfig` from `./ai-settings.service`; `aiConfig()` from `frontend/src/testing/ai-config-testing.ts`.
- Produces:

```ts
export type ConnectionSetup =
  | { readonly state: 'missing' }
  | { readonly state: 'modelless'; readonly connection: AiConfig }
  | { readonly state: 'inactive' }
  | { readonly state: 'ready' };
export function connectionSetup(connections: readonly AiConfig[]): ConnectionSetup;
```

- [ ] **Step 1: Write the failing tests**

```ts
const modelless = aiConfig({ id: 1 });
const usable = aiConfig({ id: 2, model: 'gpt-4o', ready: true });

it('is missing without connections', () =>
  expect(connectionSetup([])).toEqual({ state: 'missing' }));
it('names the first connection when none has a model', () =>
  expect(connectionSetup([modelless, aiConfig({ id: 3 })])).toEqual({ state: 'modelless', connection: modelless }));
it('is inactive when a connection has a model but none is active', () =>
  expect(connectionSetup([modelless, usable])).toEqual({ state: 'inactive' }));
it('is ready when the active connection has a model', () =>
  expect(connectionSetup([modelless, { ...usable, active: true }])).toEqual({ state: 'ready' }));
```

- [ ] **Step 2: Run it.** Expected: FAIL, cannot find module `./connection-setup`.
- [ ] **Step 3: Implement `connectionSetup`** with guard clauses in the order missing, ready, inactive (some `ready`), modelless (`connections[0]`; the server's `ready` means "has a model", so here every one lacks it).
- [ ] **Step 4: Run it.** Expected: PASS, 4 tests.
- [ ] **Step 5: Commit** `feat(#3164): derive what an AI setup still needs`

### Task 2: The unfinished row in the AI settings

**Files:**
- Modify: `frontend/src/app/settings/ai/ai-section.component.{ts,html,scss}`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `frontend/src/app/settings/ai/ai-section.component.spec.ts`; Create: `frontend/e2e/ai-connection-without-model.spec.ts`

**Interfaces:**
- Consumes: `connectionSetup()` from Task 1; `DisclosureComponent`'s `startOpen` input and `opened` output;
  `AiSettingsService.loadModels(id)`, `choosingModelFor()`, `models()`.
- Produces on `AiSectionComponent`:
  - `opensOnPicker(config: AiConfig): boolean`: this row is `choosingModelFor()`, or the `modelless` setup's connection.
  - `offerModels(config: AiConfig): void`: calls `loadModels` only when the config has no model and is not `choosingModelFor()`.
  - `showsPicker(config: AiConfig): boolean`: the existing picker condition, now used twice.

Copy, under `settings.ai.configs`:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `noModel` | No model chosen | Kein Modell gewählt | Aucun modèle choisi | Ningún modelo elegido |
| `chooseModel` | Choose model | Modell wählen | Choisir un modèle | Elegir modelo |
| `finishSetup` | Choose a model to finish setting up this connection. | Wähle ein Modell, um diese Verbindung fertig einzurichten. | Choisissez un modèle pour terminer la configuration de cette connexion. | Elige un modelo para terminar de configurar esta conexión. |

Copy, under `settings.ai.guide` (replaces today's text):

| | `connectionStep4` | `connectionStep5` |
|---|---|---|
| en | Press “Add configuration”, then choose a model from the list that opens and save it. | The first connection with a model becomes active on its own. For any other, press “Use this one”. |
| de | Drücke „Konfiguration hinzufügen“, wähle dann ein Modell aus der Liste, die sich öffnet, und speichere es. | Die erste Verbindung mit Modell wird von selbst aktiv. Bei jeder weiteren drückst du „Diesen verwenden“. |
| fr | Appuyez sur « Ajouter la configuration », puis choisissez un modèle dans la liste qui s'ouvre et enregistrez-le. | La première connexion dotée d'un modèle devient active d'elle-même. Pour toute autre, appuyez sur « Utiliser celle-ci ». |
| es | Pulsa “Añadir configuración”, elige un modelo de la lista que se abre y guárdalo. | La primera conexión con un modelo se activa sola. Para cualquier otra, pulsa “Usar esta”. |

- [ ] **Step 1: Write the failing tests** in `describe('a connection without a model')`. `details(i)` is row `i`'s `details` element.

| Test | Setup | Assertions |
|---|---|---|
| badges only the row without a model | `[{id:1}, {id:2, model:'m', ready:true}]` | row 0 `.badge.is-missing` text is `No model chosen`; row 1 has none |
| opens the first such row while none has a model | `[{id:1}, {id:2}]` | `details(0).open` true, `details(1).open` false |
| opens none when another has a model | `[{id:1}, {id:2, model:'m', ready:true, active:true}]`, `managing.set(true)` | both closed |
| loads the models of a row that opens | `[{id:1}]`, dispatch `toggle` on the open `details(0)` | `loadModels` called with `1` |
| sends no second request for a row whose models are here | same, `choosingModelFor.set(1)` first | `loadModels` not called |
| loads nothing when a row with a model opens | `[{id:1, model:'m'}]`, expand | `loadModels` not called |
| opens the row being given a model beside an active one, and keeps it open once saved | active id 1, `choosingModelFor.set(2)`; then row 2 gets `model:'m', ready:true` | `details(1).open` true both times; `.activate button` present and enabled after |
| asks for the model first | `[{id:1}]` | text contains `Choose a model to finish setting up this connection.`; no `.reasoning-toggle`, no `.activate`; `.change-model` reads `Choose model` with `variant` primary |
| gives way to the picker | same, `choosingModelFor.set(1)`, one model | `.model-picker` present, `.change-model` absent |
| shows a failed model list in the row and offers a retry | `[{id:1}]`, `failure` scoped `{action:'row', configId:1}` | banner in row 0; `.change-model button` click calls `loadModels(1)` |
| scrolls the added row into view | spy `Element.prototype.scrollIntoView`; `add()`, set configs and `choosingModelFor`, run the `onAdded` callback, `detectChanges` | called once on row of the added id |

- [ ] **Step 2: Run it.** Expected: the new tests FAIL.
- [ ] **Step 3: Implement.** On the row: `[startOpen]="opensOnPicker(config)"`, `(opened)="offerModels(config)"`. The badge is
  `<span class="badge is-missing">`. For a config without a model, `finishSetup` stands above the picker, the tuning block is
  not rendered, and the picker precedes the action bar. Scroll with `afterNextRender` in the `add` success callback and
  `{ block: 'nearest' }`.
- [ ] **Step 4: Adapt existing tests** that expand an `aiConfig` without a model to reach tuning controls, "Use this one" or
  "Change model": give their config `model: 'm', ready: true`. Assertions stay. For "collapses a row by default" do the same.
- [ ] **Step 5: Run the spec.** Expected: PASS.
- [ ] **Step 6: Write the e2e spec**, stubbing `/api/me/ai` and `/api/me/ai/configs/1/models` as `ai-model-kind-picker.spec.ts`
  does, with `model: null, ready: false, active: false`. Assert on `/settings/ai` without a click: the row's `No model chosen`
  badge and its model picker are visible, and `/models` was requested exactly once.
- [ ] **Step 7: Commit** `feat(#3164): open an AI connection without a model on its picker`

### Task 3: The notice names what is missing

**Files:**
- Modify: `frontend/src/app/settings/ai/ai-connection-notice/ai-connection-notice.component.{ts,html}`, the four dictionaries
- Test: `ai-connection-notice.component.spec.ts`; adapt `for-you-section.component.spec.ts` and `article-summaries-section.component.spec.ts` only where they mount a connection without a model

**Interfaces:**
- Consumes: `connectionSetup()` from Task 1; `connectionLabel()` from `settings/connection-choice.ts` (name, else host).
- Produces: nothing new; `needs` stays the text for the `missing` state, and an empty `needs` still hides every notice.

Copy, under `settings.ai.notice`:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `modelless` | Your AI connection {{name}} has no model yet. | Deine KI-Verbindung {{name}} hat noch kein Modell. | Votre connexion IA {{name}} n'a pas encore de modèle. | Tu conexión de IA {{name}} aún no tiene modelo. |
| `modellessAction` | Choose a model | Modell wählen | Choisir un modèle | Elegir un modelo |
| `inactive` | None of your AI connections is active. | Keine deiner KI-Verbindungen ist aktiv. | Aucune de vos connexions IA n'est active. | Ninguna de tus conexiones de IA está activa. |
| `inactiveAction` | Choose one | Eine wählen | En choisir une | Elegir una |

- [ ] **Step 1: Write the failing tests**, each mounted with `'Needs a connection.'`; the link is always `/settings/ai`:
  - `[{name:'My provider'}]`: text contains `Your AI connection My provider has no model yet.`, link `Choose a model`, and not `Needs a connection.`
  - `[{name:null}]`: contains `Your AI connection api.example.test has no model yet.`
  - `[{model:'m', ready:true}]`: contains `None of your AI connections is active.`, link `Choose one`
  - no `needs`, `[{}]`: no `.needs-connection`
- [ ] **Step 2: Run it.** Expected: the first three FAIL.
- [ ] **Step 3: Implement** with a `computed` setup and an `@switch` on its state.
- [ ] **Step 4: Run the notice, for-you, article-summaries and trending specs.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3164): say what an AI setup is missing in For You and summaries`

### Before the PR

Live check with stubbed responses on a natively served worktree build (`ng serve --port 4201`), phone portrait and desktop,
light and dark; then the whole-branch review, `/simplify`, `npm run check`, `npm run build` and both AI e2e specs.
