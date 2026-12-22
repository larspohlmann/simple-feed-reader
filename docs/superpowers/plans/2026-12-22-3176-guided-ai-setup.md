# Guided AI setup Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Settings → AI speaks of providers, models and the one model in use, guides a new account through two steps, and switches models with one click.

**Architecture:** The backend's flat configuration list stays the source of truth; pure functions derive providers from it. `AiSettingsService` gains the three-call add and one `picking` state that says which picker is open. The one large page component splits into a status row, a guide, provider blocks, model rows and a shared model picker; the page only composes them. Each new part is built beside the old page, and Task 5 swaps them in.

**Tech Stack:** Angular 22 standalone components and signals, Transloco, Jest (in Docker), Playwright.

**Spec:** `docs/superpowers/specs/2026-12-22-3176-guided-ai-setup-design.md`

## Global Constraints

- No file under `backend/` changes. If a step seems to need one, stop and report.
- Vocabulary on the AI page: provider, model, in use. Never "configuration", "connection", "Active", "Use this one", "Duplicate", "Manage", "Done".
- Every UI string in `frontend/public/i18n/{en,de,fr,es}.json`: German *du*, French *vous*, Spanish *tú*, loanwords where readers use them. Glossary: `docs/superpowers/plans/2026-11-13-2205-french-spanish-translations.md`. `i18n-dictionaries.spec.ts` demands equal keys and placeholders.
- The English copy below is exact.
- Component styles in a sibling `.scss`, tokens only: no hex, no ad-hoc `px`, no media-query literals. Read `docs/design-language.md` (§2 for the components used, §3 Settings, Icon lead) before styling.
- Names per CLAUDE.md: no abbreviations, methods start with a verb. Default to no comment.
- The model list is fetched per need, never for all rows: the account has 30 provider calls per 15 minutes.
- The typed key is never a field on a service, never stored, logged or put in a URL.
- Run Jest only in the container: `docker compose exec -T frontend npx jest <path>`. Per task: the touched specs only, plus ESLint/Prettier/Stylelint on changed files. No `npm run check`. Foreground commands only.
- Commits: `type(#3176): lower-case summary`, no Claude attribution.

## Review Focus

1. **Cancelling a slow model list.** The late answer must not reopen the picker, and the page must not stay busy. → Task 1
2. **A refused switch.** The native radio must show the model still in use, although the browser already moved the dot on click. → Task 4
3. **An address that is no URL, or a preset typed with a trailing slash or capitals.** The page must still render and name the preset. → Task 1
4. **Focus after a step replaces the button that was pressed.** Keyboard and screen-reader users must land on the new step or the status row, not on `<body>`. → Tasks 3 and 5
5. **Deleting the model in use or the last model.** The status row must turn to `inactive` or `missing`, and no banner may name a deleted model. → Task 5

---

## File structure

All under `frontend/src/app/settings/ai/`:

| File | Responsibility |
|---|---|
| `provider-presets.ts` | The preset constant and `providerLabel()` |
| `ai-providers.ts` | `AiProvider`, `groupByProvider()` |
| `ai-settings.service.ts`, `ai-failure.ts` | `addModel()`, `picking`, `switchingTo`, the `addModel` scope |
| `model-picker/` | List, kind choice and save, shared by all three flows |
| `setup-guide/` | The two-step header; hosts `provider-form/` and the picker |
| `provider-form/` | Step 1 |
| `model-tuning/` | Today's tuning controls, moved |
| `model-row/` | Radio, badges, chevron, a model's settings and actions |
| `provider-block/` | Provider head, its rows, "Add another model" |
| `ai-status/` | The status row |
| `ai-explanation/` | The headless explanation |
| `ai-section.component.*` | Composition, guide state, added banner |

---

### Task 1: Providers, presets and the service

**Files:**
- Create: `provider-presets.ts`, `provider-presets.spec.ts`, `ai-providers.ts`, `ai-providers.spec.ts`
- Modify: `ai-settings.service.ts`, `ai-failure.ts`, `ai-failure-text.ts`, `ai-settings.service.spec.ts`, and `ai-section.component.{ts,html,spec.ts}` only as far as the rename of `choosingModelFor` needs

**Interfaces — Produces:**

```ts
// provider-presets.ts
export interface ProviderPreset {
  readonly id: string;
  readonly label: string;
  readonly baseUrl: string;
  readonly location: 'hosted' | 'local';
}
export const PROVIDER_PRESETS: readonly ProviderPreset[]; // the spec's table, in its order
export function providerLabel(baseUrl: string): string;

// ai-providers.ts
export interface AiProvider {
  readonly key: string;            // unique per baseUrl + apiKeyHint
  readonly label: string;
  readonly apiKeyHint: string | null; // '' from the server becomes null
  readonly models: readonly AiConfig[]; // never empty, in list order
}
export function groupByProvider(configs: readonly AiConfig[]): readonly AiProvider[];
export function hasUnfinishedModel(provider: AiProvider): boolean; // a row without a model

// ai-failure.ts: AiFailureScope gains
  | { readonly action: 'addModel'; readonly sourceId: number }

// ai-settings.service.ts
export interface ModelPicking { readonly purpose: 'choose' | 'add'; readonly configId: number; }
readonly picking: Signal<ModelPicking | null>;      // replaces choosingModelFor; set when the request starts
readonly switchingTo: Signal<number | null>;        // the row whose activation is in flight
isPicking(purpose: ModelPicking['purpose'], configId: number): boolean;
load(onLoaded?: () => void): void;
loadModels(id: number): void;                       // picking {choose, id}, failure scope row
loadModelsToAdd(sourceId: number): void;            // picking {add, sourceId}, failure scope addModel
stopPicking(): void;
chooseModel(id: number, model: string, onChosen?: (config: AiConfig) => void): void;
addModel(sourceId: number, model: string, onAdded: (config: AiConfig) => void): void;
```

- [ ] **Step 1: Write the failing tests for the pure functions**

`provider-presets.spec.ts`:
- `holds exactly these addresses`: the ten `[label, baseUrl, location]` rows of the spec's table as literals.
- `names a preset by its label`: `providerLabel('https://openrouter.ai/api/v1')` → `'OpenRouter'`; also for `'https://OpenRouter.ai/api/v1/'`.
- `names any other address by its host and port`: `'http://shiva.local:1234/v1'` → `'shiva.local:1234'`.
- `gives back an address it cannot read`: `'not a url'` → `'not a url'`.

`ai-providers.spec.ts`:
- `groups models sharing address and key hint`: configs A(openrouter, 8d37), B(openai, 4f2a), C(openrouter, 8d37) → labels `['OpenRouter', 'OpenAI']`, model ids `[[A, C], [B]]`.
- `keeps two keys for one address apart`: same `baseUrl`, hints `1111`/`2222` → two providers with different `key`.
- `reports an empty hint as no key`: `apiKeyHint: ''` → `null`.
- `knows an unfinished model`: `hasUnfinishedModel` true with a `model: null` row, false otherwise.

- [ ] **Step 2: Run them, expect FAIL** (`Cannot find module './provider-presets'`)

Run: `docker compose exec -T frontend npx jest src/app/settings/ai/provider-presets.spec.ts src/app/settings/ai/ai-providers.spec.ts`

- [ ] **Step 3: Implement both files.** Compare addresses after `parseUrl()` (`shared/url-host.ts`) and stripping one trailing slash.

- [ ] **Step 4: Run them, expect PASS**

- [ ] **Step 5: Write the failing service tests** in `ai-settings.service.spec.ts`

- `adds a model with three calls in order`: `addModel(1, 'acme/new', onAdded)` → `POST …/1/duplicate`; flush copy 9 → `PUT …/9/name` with `{name: null}`; flush → `PUT …/9/model` with `{model: 'acme/new'}`; flush → `onAdded` called once with that config, `configs()` holds it, `picking()` null, `busy()` false.
- `writes nothing after a refused copy`: the POST fails → no further request, `configs()` unchanged, `failure().scope` is `{action: 'addModel', sourceId: 1}`, `picking()` still `{purpose: 'add', configId: 1}`, `onAdded` not called.
- `leaves the copy as an unfinished row when its model is refused`: the third call fails → config 9 in `configs()` with `model: null`, scope `{action: 'row', configId: 9}`, `picking()` null. Same scope when the second call fails, and then no third call.
- `opens the picker while the list loads`: `loadModelsToAdd(1)` → at once `picking()` = `{purpose: 'add', configId: 1}` and `models()` = `[]`; after the flush `models()` holds the list. A failed list keeps `picking()` with scope `addModel`; `loadModels(1)` fails with scope `row`.
- `forgets a cancelled list`: `loadModels(1)`, `stopPicking()` → the request is cancelled, `busy()` false, `picking()` null, `models()` `[]`.
- `closes the picker once a model is chosen`: `chooseModel` success → `picking()` null and `onChosen` called with the answer; failure → `picking()` unchanged, `onChosen` not called.
- `marks the row it switches to`: `activate(2)` → `switchingTo()` 2 until the answer, null after success and after failure.
- `tells when the first list is here`: `load(onLoaded)` → called after success with `configs()` already set, never after a failure.
- Adapt the existing `choosingModelFor` assertions to `picking()`.

- [ ] **Step 6: Run, expect FAIL; implement; run, expect PASS**

`addModel` chains with `switchMap` and upserts after each answer, so a later failure leaves the true row. The scope changes from `addModel` to `row` once the copy exists, so give `run()` the scope as something it reads when the error arrives. Keep `run()` the one place that sets `busy` and `failure`.

- [ ] **Step 7: Run every spec that uses the service**

Run: `docker compose exec -T frontend npx jest src/app/settings/ai src/app/settings/for-you src/app/settings/article-summaries src/app/settings/trending`
Expected: PASS

- [ ] **Step 8: Commit** — `feat(#3176): derive providers and add a model in one step`

---

### Task 2: The shared model picker

**Files:**
- Create: `model-picker/model-picker.component.{ts,html,scss,spec.ts}`
- Modify: the four dictionaries

**Interfaces:**
- Consumes: `AiSettingsService.models/busy`, `MODEL_KINDS`, `SCORING_FAMILIES`.
- Produces: `app-ai-model-picker`, class `ModelPickerComponent`:

```ts
readonly provider = input.required<string>();          // label, for texts
readonly inputId = input.required<string>();
readonly currentKind = input<ModelKind>('llm');
readonly saveLabel = input.required<string>();         // already translated
readonly cancelLabel = input.required<string>();
readonly failure = input<string | null>(null);         // already translated
readonly save = output<string>();                      // the model id
readonly dismiss = output<void>();
readonly retry = output<void>();
```

New key: `settings.ai.picker.loading` = `Asking {{provider}} for its models…`, `settings.ai.picker.retry` = `Try again`.

- [ ] **Step 1: Write the failing spec.** Move the picker cases of `ai-section.component.spec.ts` (from `marks a scoring model that would borrow its profile…` to `keeps the reader's kind while a row is written`) here, driven by a stub with `models` and `busy`, with their assertions unchanged except for the host. "Another row" cases become "a new list": setting new `models` resets the kind and the pick. Copy them; the originals go in Task 5. Add:
  - `says it is asking while no list is here`: `models` empty, `failure` null → text `Asking OpenRouter for its models…` with an `app-spinner`, no select.
  - `offers a retry when the list failed`: `models` empty, `failure` set → `app-error-banner` with it, "Try again" emits `retry`, `dismiss` still possible.
  - `keeps the pick when the save failed`: pick a model, set `failure` → banner shown, the select still shows the pick, save enabled.
  - `emits the pick`: save is disabled without a pick and while busy; click emits `save` with the id. Cancel is disabled while busy with a list on screen, and enabled while the list loads.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/settings/ai/model-picker`
- [ ] **Step 3: Implement**, moving the kind, options, hint and family code out of `AiSectionComponent` (leave the original until Task 5). Existing `modelKind`, `modelHint`, `modelFamily`, `modelFamilyHint`, `model`, `modelPlaceholder` keys stay. Drop the info tip on the select; its content moves to the explanation (Task 5).
- [ ] **Step 4: Run, expect PASS**, plus `i18n-dictionaries.spec.ts`
- [ ] **Step 5: Commit** — `feat(#3176): one model picker for every flow`

---

### Task 3: The two-step guide

**Files:**
- Create: `provider-form/provider-form.component.{ts,html,scss,spec.ts}`, `setup-guide/setup-guide.component.{ts,html,scss,spec.ts}`
- Modify: the four dictionaries

**Interfaces:**
- Consumes: `PROVIDER_PRESETS`, `providerLabel`, `ModelPickerComponent`, `ai.add(draft, onAdded)`, `ai.chooseModel(id, model, onChosen)`, `AiFailureText`.
- Produces:

```ts
// app-ai-provider-form, ProviderFormComponent
readonly connected = output<number>();
readonly dismiss = output<void>();

// app-ai-setup-guide, SetupGuideComponent
readonly connection = input.required<AiConfig | null>(); // null: step 1; else step 2 for this unfinished row
readonly connected = output<number>();   // step 1 done; the page passes the row back in
readonly finished = output<AiConfig>();  // a model was saved
readonly dismiss = output<void>();       // Cancel or Not now
```

English copy under `settings.ai.guide` (delete nothing there yet; the old keys go in Task 5):

| Key | Text |
|---|---|
| `stepsLabel` | Setup steps |
| `stepProvider` | Provider and key |
| `stepModel` | Model |
| `connected` | {{provider}} connected |
| `provider` | Provider |
| `chooseProvider` | Choose a provider |
| `localGroup` | On your own machine |
| `other` | Other address… |
| `address` | Address |
| `addressHint` | The full address of an OpenAI-compatible API, including any version path. |
| `localAddressHint` | The server running this reader opens this address, not your browser. If the reader runs in Docker, replace localhost with host.docker.internal. |
| `apiKey` | API key |
| `apiKeyHint` | Stored encrypted and never shown again. |
| `apiKeyOptionalHint` | Leave it empty if the server needs no key. A key is stored encrypted and never shown again. |
| `connect` | Connect |
| `modelsOne` / `modelsOther` | {{provider}} offers {{count}} model. / {{provider}} offers {{count}} models. |
| `offUntilChosen` | AI stays off until you choose one. |
| `keepsUsing` | AI keeps using {{current}} until you switch. |
| `useModel` | Use this model |
| `addModel` | Add model |
| `notNow` | Not now |

- [ ] **Step 1: Write the failing `provider-form` spec**
  - `lists the hosted providers, the local ones in a group, and a free address`: option texts in order; the `optgroup` label; nothing chosen at first and no address or key field shown.
  - `shows a hosted address and requires a key`: choose OpenRouter → the text `https://openrouter.ai/api/v1`, no address input; Connect disabled until a non-blank key is typed; click → `ai.add` with `{name: null, baseUrl: 'https://openrouter.ai/api/v1', apiKey: 'sk-1'}`.
  - `prefills a local address and asks for no key`: choose Ollama → address input `http://localhost:11434/v1`, the `localAddressHint` text, Connect enabled; edit the address → the edited value is sent.
  - `takes any address`: Other → empty address, Connect disabled until filled.
  - `resets the address but keeps the key when the provider changes`.
  - `keeps what was typed when the provider refuses`: the `add` failure shows in an `app-error-banner` inside the form; provider, address and key unchanged.
  - `clears the key and reports the connection on success`: invoke the `onAdded` passed to `ai.add` with 5 → `connected` emits 5 and the key input is empty.
- [ ] **Step 2: Run, expect FAIL; implement; run, expect PASS.** A native `<form>` whose submit button is Connect, so Enter works.
- [ ] **Step 3: Write the failing `setup-guide` spec**
  - `shows both steps from the start`: `connection` null → an `ol` named `Setup steps`, items `Provider and key`, `Model`; `aria-current="step"` on the first.
  - `moves to the model`: `connection` set → first item reads `OpenRouter connected`, `aria-current` on the second, and the texts `OpenRouter offers 3 models.` and `AI stays off until you choose one.`; button `Use this model`.
  - `says what stays in use while another model is`: `ai.activeConfig` present with model `gpt-6` → `AI keeps using gpt-6 until you switch.`, button `Add model`.
  - `saves the pick and reports it`: picker save → `ai.chooseModel(id, model, …)`; its callback → `finished` emits the config.
  - `shows the row's failure and retries the list`: failure scope `row` for this id → in the picker; retry → `ai.loadModels(id)`.
  - `moves the focus to the step that opens`: after creation, and again after `connection` changes from null to a row, `document.activeElement` is the current step's item (`tabindex="-1"`).
- [ ] **Step 4: Run, expect FAIL; implement; run, expect PASS** with `i18n-dictionaries.spec.ts`. The step number is a `--accent` disc for the current step, outlined for the coming one, a check icon for the done one. The header must fit a 375px screen on one line, or wrap between the steps, in all four languages.
- [ ] **Step 5: Commit** — `feat(#3176): guide a new provider in two steps`

---

### Task 4: Model rows and provider blocks

**Files:**
- Create: `model-tuning/`, `model-row/`, `provider-block/`, each `<name>.component.{ts,html,scss,spec.ts}`
- Modify: the four dictionaries

**Interfaces:**
- Consumes: Tasks 1 and 2; `ConfirmService.confirmThen`; `AiFailureText.message`.
- Produces:

```ts
// app-ai-model-tuning, ModelTuningComponent
readonly config = input.required<AiConfig>();

// app-ai-model-row, ModelRowComponent
readonly config = input.required<AiConfig>();
readonly provider = input.required<AiProvider>();
readonly finish = output<number>();        // "Choose a model" on an unfinished row

// app-ai-provider-block, ProviderBlockComponent
readonly provider = input.required<AiProvider>();
readonly finish = output<number>();
readonly added = output<AiConfig>();
```

English copy:

| Key (`settings.ai.…`) | Text |
|---|---|
| `block.keyEnding` | key ending in {{hint}} |
| `block.noKey` | no key |
| `block.addAnother` | Add another model from {{provider}} |
| `block.addModel` | Add model |
| `row.inUse` | In use |
| `row.checking` | Checking with {{provider}}… |
| `row.unfinished` | No model chosen yet |
| `row.chooseModel` | Choose a model |
| `row.remove` | Remove |
| `row.settings` | Settings for {{model}} |
| `row.changeModel` | Change model |
| `row.saveModel` | Save model |
| `row.rename` | Rename |
| `row.renameLabel` | Name (optional) |
| `row.renameSave` | Save name |
| `row.delete` | Delete |
| `row.deleteTitle` | Delete {{model}}? |
| `row.deleteMessage` | The model and its settings are removed from this list. |
| `row.deleteInUse` | It is the model in use, so AI features stop until you select another one. |
| `row.deleteLast` | It is the last model from {{provider}}, so the stored key is deleted too. |
| `row.removeTitle` | Remove {{provider}}? |

The tuning keeps `settings.ai.configs.{reasoning,reasoningRefused,slowModel,maxBatchSize,batchConcurrency,saved}` and their `info` tips; move them to `settings.ai.tuning.*` and `settings.ai.tuning.info.*` as copies, wording "connection"/"configuration" out of them ("Gives this model much longer to answer…"). The old keys go in Task 5.

- [ ] **Step 1: `model-tuning`.** Copy the tuning cases of `ai-section.component.spec.ts` (`toggles the reasoning preference…` to `shows a saved confirmation only on the row…`) with their assertions, hosted on one config; run, expect FAIL; move the markup and handlers; run, expect PASS.
- [ ] **Step 2: Write the failing `model-row` spec**
  - `is a radio of one shared group`: `input[type=radio][name="ai-model-in-use"]`, checked iff `config.active`, its label holding the model id; `In use` only on the active row; `Scoring model` iff `kind === 'scoring'`; an own name shown after the id in `.nickname`, none for `name: null`.
  - `switches on a click`: click → `ai.activate(id)`; a click on the active row or while `ai.busy()` calls nothing.
  - `keeps the radio on the model in use until the server agrees`: after the click the clicked radio's `checked` is false; with `switchingTo` = id the row shows `Checking with OpenRouter…` and a spinner in the radio's place, and focus stays in the row.
  - `shows a refused switch with a way out`: failure scope `row` for this id → banner visible while the row is closed, with `Change model`, which opens the row and calls `ai.loadModels(id)`.
  - `opens its settings with the chevron`: button named `Settings for acme/chat-1`, `aria-expanded`, `aria-controls`; opening switches nothing and shows the tuning, `Change model`, `Rename`, `Delete`.
  - `changes the model in the row`: with `picking` = `{choose, id}` the picker shows; save → `ai.chooseModel(id, model)`; dismiss → `ai.stopPicking()`; retry → `ai.loadModels(id)`.
  - `renames`: copy the three rename cases of the old spec.
  - `says what a delete takes along`: dialog message for a plain row = `deleteMessage`; active adds `deleteInUse`; the provider's only model adds `deleteLast`, omitted when `apiKeyHint` is null; title `Delete acme/chat-1?`; danger; dismiss calls nothing, confirm → `ai.remove(id)`.
  - `is unfinished without a model`: no radio, no chevron, amber `No model chosen yet`, `Choose a model` emits `finish`, `Remove` asks with `Remove OpenRouter?` when it is the provider's only row, then `ai.remove(id)`.
- [ ] **Step 3: Run, expect FAIL; implement; run, expect PASS.** `click` with `preventDefault()` keeps the native radio where the server's truth is; `[checked]` binds `config.active`. The label is the click target for the row's whole width up to the chevron; both reach `--tap-target` on a coarse pointer. The row in use has the `--accent-soft` fill. Long model ids wrap with `overflow-wrap: anywhere`.
- [ ] **Step 4: Write the failing `provider-block` spec**
  - `heads its models with the provider and its key`: heading `OpenRouter`, `key ending in 8d37`; `no key` for a null hint; one row per model, the block a `section` or group named by the heading.
  - `adds another model`: click → `ai.loadModelsToAdd(<first model's id>)`; with `picking` = `{add, thatId}` the picker replaces the link, button `Add model`; save → `ai.addModel(thatId, model, …)`, its callback → `added` emits; dismiss → `ai.stopPicking()`; failure scope `addModel` with that id shows in the picker; retry → `loadModelsToAdd`.
  - `offers no second model while one is unfinished`.
  - `keeps the picker of a sibling flow apart`: `picking` = `{choose, firstId}` opens no picker under the models.
- [ ] **Step 5: Run, expect FAIL; implement; run, expect PASS** with `i18n-dictionaries.spec.ts`
- [ ] **Step 6: Commit** — `feat(#3176): models as radio rows grouped by provider`

---

### Task 5: The page

**Files:**
- Create: `ai-status/ai-status.component.{ts,html,scss,spec.ts}`, `ai-explanation/ai-explanation.component.{ts,html,scss,spec.ts}`
- Rewrite: `ai-section.component.{ts,html,scss,spec.ts}`
- Modify: the four dictionaries, `ai-failure-text.ts` consumers if a key moves; `ai-settings.service.ts` (delete the public `duplicate()`, which loses its last caller)

**Interfaces:**
- Consumes: everything above; `connectionSetup()`.
- Produces: `app-ai-status` with `connect = output<void>()`, `finish = output<number>()`, and `focus(): void`; `app-ai-explanation` (no inputs).

English copy:

| Key (`settings.ai.…`) | Text |
|---|---|
| `page.title` / `page.caption` | AI model / The model that works for For You, article summaries and trending stories. |
| `page.connectAnother` | Connect another provider |
| `status.offTitle` / `status.offText` | AI is off / No provider is connected yet. |
| `status.offStep1` / `status.offStep2` | Connect a provider: choose it and enter your key. / Choose the model that does the work. |
| `status.connect` | Connect a provider |
| `status.notReadyTitle` / `status.notReadyText` | AI is not ready yet / {{provider}} is connected, but no model is chosen. |
| `status.chooseModel` | Choose a model |
| `status.noneTitle` / `status.noneText` | No model is in use / Select one below. |
| `status.onTitle` / `status.onText` / `status.switchHint` | AI is on / Using {{model}} from {{provider}}. / Select another model below to switch. |
| `added.text` / `added.switch` / `added.keep` | {{model}} is added. AI still uses {{current}}. / Switch to it / Keep |
| `explanation.providers` | A provider is a service that runs AI models: a company such as OpenRouter or OpenAI, or a program on your own machine such as Ollama. Any OpenAI-compatible API works. |
| `explanation.inUse` | AI features use the one model you select here. The profile, trending stories and article summaries can each pick their own model on their settings pages. |
| `explanation.scoringTitle` | Use a scoring model |
| `explanation.scoringIntro` | A scoring model rates every article for you instead of writing a list with reasons. It needs an LLM for your reading profile, so set one up first. |
| `explanation.scoringStep1` | Connect OpenRouter, or choose “Other address…” and enter https://api.typesafe.ai/v1 with a TypeSafe key. |
| `explanation.scoringStep2` | Choose “Scoring model” above the model list and pick a model tagged “Decision model” (for example ~typesafe/jev-latest) or “Reranker” (for example cohere/rerank-4-fast). |
| `explanation.scoringStep3` | Open Settings → For You and choose your LLM under Profile. |
| `explanation.scoringStep4` | Select the scoring model in the list above. The picks then carry a score but no reasons. |

Reworded in place: `errors.provider` "The provider could not be used. Check the address and the key.", `errors.notConfigured` "Connect a provider first.", `errors.limit` "You have reached the maximum number of saved models.", `errors.unreadableKey` "The stored API key can no longer be read. Connect the provider again and delete its old models.", `fields.baseUrl` "Address", `fields.name` "Name".

- [ ] **Step 1: Write the failing `ai-status` spec** — one case per state with the exact texts above: `missing` lists both steps and emits `connect`; `modelless` names the provider by `providerLabel` and emits `finish` with the row's id; `inactive` has no button; `ready` with one model has no switch hint, with two it has. The row is a polite live region.
- [ ] **Step 2: Write the failing page spec** (real child components, the service stubbed as today). Keep the diagnostics and list-failure cases. Add:
  - `shows nothing but a load failure before the list is here` (no "AI is off" while `loaded` is false).
  - `opens the guide from the status row`: Connect → guide on step 1, no blocks, no foot; Cancel → back, with the status row focused.
  - `goes on to the model after connecting`: `connected` → step 2 for the new row; `finished` with an active config → guide closed, no banner, status focused.
  - `opens the open step by itself, once`: on the first load with only unfinished rows → `ai.loadModels(<first id>)` called once and step 2 shown; `Not now` → `ai.stopPicking()`, blocks shown; a later list change does not reopen it. With a finished model elsewhere it stays closed.
  - `finishes a row on request`: `finish` from the status row or a block → `ai.loadModels(id)` and step 2.
  - `says what changed after adding`: `added` (or `finished`) with a config that is not active while another is → banner `acme/new is added. AI still uses acme/chat-1.`; `Switch to it` → `ai.activate(id)`; the banner goes once that row is active, on `Keep`, and when either model is deleted.
  - `asks for a pick after deleting the model in use`: remaining ready row, none active → `No model is in use`; no rows → `AI is off`.
  - `lists one block per provider and one foot button`.
- [ ] **Step 3: Run, expect FAIL.** Move every old case that a child spec now owns out of `ai-section.component.spec.ts`; the coverage of the cases copied in Tasks 2 and 4 must not appear twice.
- [ ] **Step 4: Implement.** Guide state is one signal: closed, connecting, or the id being finished. The first-visit opening hangs on `ai.load(onLoaded)`, not on an effect. The banner stores an id and derives the rest. The banner uses `theme/_notice-row.scss`.
- [ ] **Step 5: Delete what lost its use**: old markup, styles, component code, the service's public `duplicate()` and its test, and every `settings.ai.*` key without a use in `src` or `e2e` (`lead` and `ready` are dead already), in all four files. Prove it: list the leaf keys under `settings.ai`, grep each in `frontend/src` and `frontend/e2e`, and account for the ones built from a prefix (`modelKind.`, `modelFamily.`, `modelFamilyHint.`, `errors.`, `fields.`, `runKind.`, `info.`).
- [ ] **Step 6: Run, expect PASS**: `docker compose exec -T frontend npx jest src/app/settings src/app/core/i18n`, then `cd frontend && npm run build` once, since Jest misses template errors.
- [ ] **Step 7: Commit** — `feat(#3176): show whether AI is on and switch models with one click`

---

### Task 6: The same words on the other pages

**Files:**
- Modify: `ai-connection-notice/*`, the four dictionaries, specs asserting the old texts (`for-you`, `article-summaries`, `trending`, `profile`, `stories`, `summaries`)

- [ ] **Step 1: Change the expected texts in the specs, run, expect FAIL**

| Key | Text |
|---|---|
| `settings.forYou.needsConnection` | For You needs an AI model. |
| `settings.summaries.needsConnection` | Article summaries need an AI model. |
| `settings.ai.notice.modelless` | {{provider}} is connected, but no model is chosen. |
| `settings.ai.notice.inactive` / `inactiveAction` | No AI model is in use. / Select one |
| `settings.{profile,stories,summaries}.connection` | Model |
| `….connectionActive` | The model in use |
| `settings.profile.connectionDesc` / `connectionUnusable` | The LLM that writes your profile. / A model that can no longer build profiles |
| `settings.stories.connectionDesc` / `connectionUnusable` | The LLM that writes titles and synopses. / A model that can no longer write text |
| `settings.summaries.connectionDesc` / `connectionUnusable` | The LLM that writes summaries. / A model that can no longer write text |
| `settings.profile.chooseConnection` | No model can build your profile. Choose one below, or add an LLM under AI. |
| `settings.forYou.guide.step1` | These are the settings above. They are shown because AI is on. |

The `modelless` notice shows the `needs` text first, then the sentence and "Choose a model"; `provider` is `providerLabel(connection.baseUrl)`. In the dictionaries' article-summary errors, `summaries_unavailable` and `summary_connection_rejected` say "model" for "connection", and `ai_key_unreadable` reads "The provider's API key can no longer be read. Connect it again in the AI settings." Keys keep their names.

- [ ] **Step 2: Implement; run, expect PASS**: `docker compose exec -T frontend npx jest src/app/settings src/app/core/i18n`
- [ ] **Step 3: Commit** — `feat(#3176): say model instead of connection on the other AI pages`

---

### Task 7: End-to-end specs and documentation

**Files:**
- Modify: `frontend/e2e/ai-config-rejected.spec.ts`, `ai-model-kind-picker.spec.ts`, `ai-connection-without-model.spec.ts`, `support/settings-rows.ts`, `icon-lead-slots.spec.ts`
- Create: `frontend/e2e/ai-switch-model.spec.ts`
- Modify: `docs/features.md`, `docs/design-language.md`

- [ ] **Step 1: Rewrite the three specs for the new page**, all stubbed with `stubAuthToken` so none is skipped without the seeded admin:
  - *rejected*: one ready model; "Connect another provider" → Other address → over-long key → Connect: the banner `API key: …` inside the form, none elsewhere, address and key kept.
  - *kind picker*: open the row's settings → "Change model"; the kind and option assertions stay.
  - *without a model*: step 2 is open by itself, exactly one model request; "Not now" shows `No model chosen yet`.
- [ ] **Step 2: Write `ai-switch-model.spec.ts`**
  - `one click switches the model`: two models; hold the `PUT …/2/active` answer: the first radio stays checked and `Checking with` shows; release → the second is checked, the status row names it.
  - `a refused switch leaves the model in use`: the PUT answers 422 `ai_provider_rejected` → first radio still checked, the error in the second row.
- [ ] **Step 3: Point `AI_CONNECTION`** at the status row and give `icon-lead-slots` its selector.
- [ ] **Step 4: Run them**: `cd frontend && npx playwright test e2e/ai- e2e/icon-lead-slots.spec.ts`. First check how the Playwright config starts or restarts containers (project memory: the repo config recreates `php`); if it would, stop and report instead of running.
- [ ] **Step 5: Docs.** `docs/features.md`, "For you" section: choose the provider from a list or enter an address, keep several models and switch with one click, "model" for "connection". `docs/design-language.md`: the radio list with settings rows and the two-step header as local patterns of the AI folder, in a few lines.
- [ ] **Step 6: Commit** — `test(#3176): cover the guide and switching end to end` and `docs(#3176): describe the guided AI setup`

---

## After the tasks

1. Whole-branch review, then `/simplify`.
2. The real page with stubbed data for Lars: four states plus both guide steps, desktop and phone portrait, before the PR. The public screenshot `docs/screenshots/settings-ai-dark.webp` is retaken after his sign-off.
3. Gates once: `npm run check` in the container, then `npm run build`, then the Playwright specs above. No backend gates: no backend file changes.
