# An AI connection without a model looks unfinished — design

Issue: #3164. Approved by Lars on 2026-12-22 ("Build it").

## Intent

Lars had an AI connection without a chosen model. For You refused to work, and the AI settings did not show that
anything was missing. An unfinished connection must look unfinished, and the next step must be obvious from both places.

## Goals

- **Badge.** A connection row without a model carries a warning badge, "No model chosen".
- **Opens by itself.** The row opens on its model picker after "Add configuration". It also opens when the page is
  visited and no connection has a model yet; if there are several, only the first opens. Any row without a model loads its
  model list when it is opened.
- **Row content.** Until a model is saved, the row shows "Choose a model to finish setting up this connection.", then the
  picker, and no tuning controls. The button reads "Choose model" and is primary; it gives way to the picker's own "Save
  model". "Use this one" is hidden.
- **Notice** in Settings → For You and → Article summaries:
  - no connection: today's text, "Set up AI";
  - connections, none with a model: "Your AI connection {{name}} has no model yet.", "Choose a model";
  - a model chosen but no active connection: "None of your AI connections is active.", "Choose one".
- **Setup guide** says that the first connection with a model becomes active on its own.
- All texts in en, de, fr and es.

## Non-goals

- No backend or API change; no automatic choice of a model.
- Trending keeps showing no notice.

## Approaches

- **Guide to the picker** (picked): badge, self-opening row and specific texts. Costs one model-list request to the
  provider when an unfinished row opens.
- **Badge and texts only:** smaller, but the picker stays hidden after adding.
- **Choose a model automatically:** could pick an expensive or unsuitable one.

## Framework check

**Installed:** the native `<details>` behind `app-disclosure` opens the row through `startOpen` and reports it through
`opened`; Angular `computed` derives the setup state. Nothing further is needed.
**Not installed:** nothing applies; this is state the page already holds.

## Calls made here

- After an add the new row scrolls into view, because it appears above the form the reader is looking at.
- A duplicated connection gets the badge but stays closed.
