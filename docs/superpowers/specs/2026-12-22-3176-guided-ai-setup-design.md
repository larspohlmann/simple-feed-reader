# Guided AI setup: providers, models and one-click switching — design

Issue: #3176. Journey approved by Lars on 2026-12-22; his answers to the four open points are recorded below.

## Intent

Settings → AI is confusing in three places: creating a connection, the model that must still be chosen afterwards, and
switching the active model. The page must state plainly whether AI works, name the next step when it does not, and make
switching one click. The endpoint becomes a dropdown of common providers with a free address as the way out.

## Goals

- A new account gets from "AI is off" to "AI is on" without reading a guide.
- An abandoned setup says which step is open, here and in the For You and Article summaries notices.
- Switching is one click on a radio.
- A second model from a connected provider needs no key.
- The page uses three words: **provider** (a service plus its key), **model** (one configuration), **in use** (the one
  the AI features use). "Configuration", "connection", "Active", "Use this one", "Duplicate", "Manage" and "Done" leave
  the page.

## Non-goals

- No backend change: no route, DTO, entity or migration, no file under `backend/`.
- No way to replace a stored key (no endpoint exists for it).
- No automatic choice of a model.

## Lars's answers (2026-12-22)

1. **"Used by" chips: left out.** One sentence in the explanation says that the profile, Trending and summaries can each
   pick their own model on their pages.
2. **"Where do I get a key" links: left out.**
3. **The pickers on For You, Trending and Article summaries are reworded** to "Model" and "The model in use". Text only,
   all four languages.
4. **TypeSafe is no preset.** It stays reachable through "Other address…", and its Jev through OpenRouter. The
   explanation names its address, `https://api.typesafe.ai/v1` (docs.typesafe.ai, checked 2026-12-22).

## The page

One group, "AI model", always fully visible, then Diagnostics (unchanged, while a model is in use), then a headless
explanation group.

1. **Status row**, from `connectionSetup()`:

   | State | Look | Text | Action |
   |---|---|---|---|
   | `missing` | neutral | AI is off. No provider is connected yet. Plus the two steps spelled out | Connect a provider (primary) |
   | `modelless` | amber | AI is not ready yet. {{provider}} is connected, but no model is chosen. | Choose a model (primary) |
   | `inactive` | amber | No model is in use. Select one below. | — |
   | `ready` | green | AI is on. Using {{model}} from {{provider}}. With more than one model: Select another model below to switch. | — |

   Nothing but the load failure shows until the list has loaded, so a set-up account never flashes "AI is off".
2. **Provider blocks**, one per `baseUrl` + `apiKeyHint`, in the order the first model of each was created: the name,
   "key ending in 8d37" or "no key", then the models as radio rows. The checked row carries "In use", a scoring model
   "Scoring model", and an own name shows muted after the model id. A chevron button beside the radio opens the model's settings.
   Below: "+ Add another model from {{provider}}".
3. **Foot:** "Connect another provider".

### The guide (first setup, and every further provider)

It replaces the blocks and the foot while it is open. The header shows **1 Provider and key → 2 Model** from the start.

- **Step 1.** A native `<select>` with the hosted presets, an `<optgroup>` "On your own machine", and "Other address…".
  - Hosted: the address as a read-only line; the key is required.
  - Local: an editable, prefilled address; the key is optional.
  - Other: an empty address; the key is optional.
  - Changing the provider resets the address and keeps the typed key.
  - "Connect" posts with `name: null`; a refusal shows under the form, saves nothing and keeps what was typed.
    "Cancel" closes the guide.
- **Step 2** opens on the models the same answer carries: the picker, "Use this model", "Not now".
- "Not now" leaves an amber "No model chosen yet" row with "Choose a model" and "Remove".
- Step 2 opens by itself on a visit while no model is chosen anywhere, once per visit.

### Switching

A click on another radio calls `PUT …/active`. Until the answer the checked radio stays where it was and the clicked row
shows "Checking with {{provider}}…". On failure the row shows the error with "Change model" beside it.

### Another model from a connected provider

The block loads the model list and opens the picker. "Add model" runs duplicate → rename to `null` → set model. Afterwards
a banner says "{{model}} is added. AI still uses {{current}}." with "Switch to it" and "Keep".

### A model row, opened

The tuning controls as today, then "Change model", "Rename", "Delete". The confirm dialog adds a sentence when the model is
in use, and one when it is the provider's last, because its stored key goes with it.

## Provider presets

Checked on 2026-12-22 against each provider's documentation; `GET {base}/models` is documented with Bearer auth and
answers `{"data":[{"id":…}]}` unless noted.

| Label | Base URL | Note |
|---|---|---|
| OpenAI | `https://api.openai.com/v1` | |
| Anthropic | `https://api.anthropic.com/v1` | documents Bearer; the catalog's retry sends the version header |
| OpenRouter | `https://openrouter.ai/api/v1` | |
| Google Gemini | `https://generativelanguage.googleapis.com/v1beta/openai` | documented through the SDK, no raw body shown |
| Mistral | `https://api.mistral.ai/v1` | |
| Groq | `https://api.groq.com/openai/v1` | |
| DeepSeek | `https://api.deepseek.com` | **corrected**: the issue had `/v1`, which its documentation no longer gives |
| xAI | `https://api.grok.com/v1` | **corrected**: the issue had `api.x.ai`, which still answers |
| Ollama | `http://localhost:11434/v1` | shape confirmed in Ollama's source |
| LM Studio | `http://localhost:1234/v1` | route documented, body not shown; the catalog already names it as working |

No preset was tried with a real key. A configuration whose address equals a preset's shows the preset's label, any other
its host, port included. A local preset the reader edited is another address and shows its host.

## Approaches

- **Guide plus radio list on the existing API** (picked): the journey Lars approved.
- **Badges and self-opening rows on today's page** (#3164): tried and still confusing; the rows keep mixing provider and
  model.
- **Separate provider and model entities:** the clean data model, but a backend change, which Lars ruled out. The
  grouping is derived in the frontend instead.

## Framework check

**Installed:**
- Native radio inputs in one named group give the one-of-many semantics and the arrow keys. `@angular/cdk/listbox` does
  not fit: a listbox option may not hold the chevron, the badge and the row's settings.
- `@angular/cdk/stepper` does not fit: it owns navigation between steps the reader can revisit, while here step 2 exists
  only once the server has answered and step 1 cannot be reopened. The header is an ordered list with `aria-current="step"`.
- RxJS `switchMap` chains the three calls of "Add model". `httpResource` does not fit: these are writes, and the service
  keeps its list in upsert form.
- Existing pieces: `app-settings-group`, `app-field`, `app-password-input`, `app-searchable-select`,
  `app-segmented-choice`, `app-error-banner`, `ConfirmService`, `theme/_notice-row.scss`, `theme/_icon-lead.scss`.

**Not installed:** Angular Material's stepper and radio would bring a second design system for two small pieces; Angular
Aria offers no radio group that native inputs do not already give. Nothing is worth proposing.

## Calls made here

- **A second provider is not switched to.** The server only puts the first model in use. While a model is in use, step 2
  says "AI keeps using {{current}} until you switch.", its button reads "Add model", and the same banner follows.
- **A block with an unfinished row offers no "Add another model"**, since finishing that row is the same act.
- **The added model copies the tuning** of the provider's first model, because the duplicate endpoint does.
- **Where an add fails decides where it shows.** Before the copy exists: under the picker, which keeps the pick. After:
  on the unfinished row the copy left behind.
- **Local addresses carry a hint:** the server opens them, not the browser, so in Docker `localhost` is the container and
  `host.docker.internal` reaches the machine. Without it the prefilled address fails on every Docker install.
- **Deleting the model in use** leaves the state `inactive`; the page asks for a pick instead of choosing one.
- **A fourth failure scope, `addModel`**, joins `load`, `add` and `row`, so a failed list or copy shows under the picker.
- **The picker's kind-first choice, hints and family tags** (#1397) move unchanged into the shared picker.

## Edges, named and not built

- Two keys for one address that end in the same four characters fall into one block.
- Anthropic lists 20 models per page and the catalog reads one page. This is the backend's behaviour today.
- Arrow keys in a radio group select, so each press asks the provider. Presses during a check are ignored.
- A model row's own address or key cannot be edited; reconnect and delete the old models.
