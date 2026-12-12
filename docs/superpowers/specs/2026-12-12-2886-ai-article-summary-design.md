# AI summary of an article (#2886)

## Intent

A reader opening an article can ask their own AI connection for a short summary of it, to decide quickly whether
the piece is worth reading in full, or to recall what it said. The summary is written on demand, appears
word by word while the model writes, and stays saved so reopening the article shows it at once. People who don't
want AI in their reader can switch the feature off entirely.

## Goals

- A "Summarize this article" control at the top of the article view; the summary appears in a card in the same
  place, with visible progress while it is written.
- A Summaries section in the AI settings: on/off, and which connection (and so which model) writes summaries.
- One saved summary per article per user; Regenerate replaces it.
- Same design on desktop and phone.

## Non-goals

- Summaries in the entry list, magazine cards, digests or notifications.
- Summaries generated ahead of time in the background.
- Sharing one summary between users of the same article.
- Asking follow-up questions about the article (chat).

## Anti-goals

- A summary that reads as if the publisher wrote it: it is always labelled as AI and names the model.
- A Summarize button or Regenerate for someone who switched the feature off, or who has no AI connection (their
  saved summaries stay readable).
- A long summary that pushes the article off the first screen on a phone.

## Design (option C, as mocked)

Reference images: the "option C" sheet shown in the conversation (desktop and phone, idle → writing → done).

- **Idle:** below the action icons (`app-entry-actions` in `reader-view.component.html`) and above the lead image,
  a full-width strip with a dashed `--border-strong` border, `--radius-lg`, transparent background, accent-coloured
  `auto_awesome` icon and the label "Summarize this article". Desktop shows the model name in muted text on the
  right; the phone hides it.
- **Writing:** the strip becomes a card: `--surface-1` background, 1px `--border`, `--panel-shadow`,
  `--radius-lg`. Header row: a small pulsing accent dot, "Writing summary…", and the model name on the right in
  muted text. Body: the text received so far with a blinking accent caret at its end.
- **Done (expanded):** header "✦ AI summary" with a collapse chevron (`expand_less`) on the right; the summary as one
  paragraph; a footer in `--fs-sm` muted text: model name · Regenerate · Copy (actions in accent colour). A summary
  that was just written stays expanded.
- **Collapsed:** the same card reduced to its header row: `auto_awesome` icon, "AI summary" in `--text-primary`,
  the model name in muted text on the right (desktop only), and an expand chevron (`expand_more`); padding
  `--space-3` `--space-5`. The whole row is one button with `aria-expanded`; tapping it expands, tapping the
  expanded header collapses. *(Lars's decision; look as mocked in the "saved-collapsed" sheet.)*
- **Saved summary on open:** collapsed, every time the article is opened; expanding and collapsing are manual and
  last for that visit only. There is no close (×): collapsing replaces it.
- **Failure:** the card shows the existing `app-error-banner` with a Retry action, mapped from the problem the
  server sends (no connection, provider rejected, unreachable, rate limited).
- **A saved summary when generating is unavailable:** with the feature switched off, offline, or with no usable
  connection, a saved summary still shows (collapsed on open, expandable), without Regenerate; with no saved
  summary, nothing shows. Switching the feature off removes the button, never the summaries already written.
  *(Lars's decision.)*
- **Strip hidden when:** the feature is off; the user has no usable connection for summaries; the app is offline (the
  existing `appNeedsServer` behaviour); the article is very short (under roughly one minute of reading, about 200
  words of text) — a summary of a short piece adds nothing.

The mock-up is the spec: every property above maps to an existing design token, and the build is signed off on a
real render, desktop and phone (`docs/design-language.md` before adding the surface).

## Summary content

- About 60–80 words, one paragraph, most important point first, in the article's language (`EntryText::language`,
  falling back to the language the text is detected in). No preamble ("This article…") and no opinion of its own.
- Grounding: newsroom practice puts a short block of key points at the top of the story (WSJ "Key Points",
  Bloomberg "Takeaways", Yahoo's on-demand "Key Takeaways"); Nielsen Norman Group asks AI text to be concise,
  scannable and inverted-pyramid. No controlled study gives a word count; 40–80 words is the common working range.
- Source text: what the article view shows at the moment of the tap. The server keeps no copy of the reader
  extraction (`EntryArticleReader::read()` extracts live; the frontend caches it), so the client sends the plain text
  it is showing in the POST body — reader extraction, original feed content, or a transcript that is the body — plus
  which of those it is (`source`: `reader` | `original` | `transcript`). The server checks the entry is the user's,
  cuts the text to a bounded length and never fetches the page itself: no second outbound fetch, no reader
  rate-limit spend, the whole timing budget left for the model. The saved summary records its `source`; switching
  between reader and original does not regenerate on its own — Regenerate summarises what is shown then. *(Author's
  call after the builder check: re-extracting server-side was rejected for cost and failure modes; feed content
  only was rejected because it is often just a teaser.)*

## Approaches considered

1. **The tap's request streams the text back (chosen).** One POST; the server calls the model through the existing
   streaming chat client and forwards each piece of text to the app as it arrives, then saves the finished summary.
   Works the same on worker and cron-only installs; a native iOS client can read a streamed response. Risk: a
   front server that buffers the response (Strato's FastCGI) delivers the text in one piece — still correct, only
   without the word-by-word effect. Verify on Strato early.
2. **Background job, app polls.** The recommendation-run pattern. Rejected: Strato has no worker, so jobs only run
   on the 5-minute cron tick and a summary could take minutes to start.
3. **No streaming.** One request, spinner, whole text at the end. Rejected: drops the writing state of option C.

## Backend

### Settings

- New entity `SummarySettings` keyed by user (`KeyedByUser`, like `StorySettings`): `enabled` (default true) and
  `connection` (nullable `AiProviderSettings`, `onDelete: SET NULL`; null = the active connection). No row = the
  defaults.
- `GET`/`PUT /api/me/ai/summaries`, shaped like `/api/me/ai/stories`: `enabled`, `connectionId`, `candidates`
  (connections that can serve), the usable connection, and `availability` (`{available, model}`, the block
  `/api/me` carries under `ai.summaries`). Connection rules come from `ConnectionPicks`, exactly as
  `StoryWritingConnections` uses them; `forgetConnection` runs when a connection is removed.
- The profile (`GET /api/me`) or the settings response tells the article view whether summaries are available
  (enabled and a usable connection), so the strip can be hidden without an extra call per article.

### Saved summaries

- New entity `EntrySummary`: user, entry (both `onDelete: CASCADE`), text, model name, connection label,
  `createdAt` (naive UTC). Unique on (user, entry). Regenerate overwrites the row. Migration for MySQL and SQLite;
  the CI migrate-from-empty leg covers it.
- The entry payload the article view already loads (`GET /api/entries/{id}` or the reader response — builder's
  choice of the one with least cost) carries the saved summary, so opening an article needs no extra request.
- **Purged with its article.** A summary lives exactly as long as its entry. Retention deletes entry rows
  (`EntryPruner` → `RetentionRepository::deleteUnprotectedEntries`), so the foreign key `entry_summary.entry_id`
  carries a database-level `ON DELETE CASCADE` (`#[ORM\JoinColumn(onDelete: 'CASCADE')]`): the purge removes the
  summaries in the same statement, on MySQL and on SQLite (which runs with `PRAGMA foreign_keys = ON`). Kept and
  favourite entries that retention protects keep their summaries. A test prunes an entry that has a summary and
  asserts the summary row is gone, on both engines.

### Link reader (`?link=`)

The link reader is an article view, so it gets the same strip and card (Lars's decision). Its pages are always link
cards: the URL and its `readerToken` come from `LinkCardJson`, and every link card is a `SharedLink` row (one per
URL, `url_hash`).

- **Saved against the link:** a link-reader summary belongs to (user, `SharedLink`) instead of (user, entry). The
  summary row has exactly one of the two references; unique per (user, entry) and per (user, shared link). Whether
  that is one table with two nullable references or two tables is the builder's call.
- **Generation:** `POST /api/reader/summary` with the signed `url` and `token` in the body, verified by
  `ReaderUrlSignature` like `GET /api/reader`; the server finds the `SharedLink` by URL hash (none → problem 404).
  Same body, events, errors, lock and rate limit as the entry endpoint.
- **Loading a saved one:** the link reader's response (`GET /api/reader`) carries the user's saved summary for that
  link, as the entry payload does for articles.
- **Purged with its link:** the reference to `shared_link` is `ON DELETE CASCADE`. `SharedLinkRepository::
  sweepUnreferenced()` deletes a link once no entry references it (after its grace period), which happens when the
  articles that shared it are purged — so link summaries go with their articles too. A summary must **not** count
  as an owning reference (`OWNING_REFERENCES`), or it would keep the link alive forever. Tested on both engines.
- **Runs:** a `SummaryRun` references either the entry or the shared link it summarised, both `ON DELETE SET NULL`.

### Generation endpoint

- `POST /api/entries/{id}/summary` returns `text/event-stream` (Symfony `EventStreamResponse` + `ServerEvent`).
  Events: `delta` (the text so far, or the new piece — builder's choice, documented), `done` (the saved summary as
  JSON, same shape as in the entry payload), `error` (an `application/problem+json`-shaped body).
- Errors known before streaming starts (feature off, no usable connection, entry not the user's, rate limit
  refused) are ordinary `application/problem+json` responses with a status, mapped through a new
  `src/Http/Problem/ExceptionProblems/*Problems` mapper.
- The request keeps running and saves the summary if the client disconnects (`ignore_user_abort`), so leaving the
  article mid-way still yields a saved summary. Response headers disable proxy buffering (`X-Accel-Buffering: no`).
- One generation per user and entry at a time: a second POST while one runs is refused (Symfony Lock).
- Rate limit per user with Symfony RateLimiter, in line with the other AI endpoints.
- **Recorded as its own run kind (Lars's decision: option 1).** Every summary call is a run of a new kind, so it
  shows in the AI run history with its cost and has its own debug log, apart from story and recommendation runs:
  - a new entity `SummaryRun` (one per generation, like `StoryAiRun`), with the entry or link it summarised;
  - `AiRunKind::Summary` and a `RunLogOwner` case, a nullable foreign key on the run-log row for it, and a
    `CompletionCallRecorder::beginForSummaryRun()`;
  - its own `RunLogRetention` budget, so frequent summaries never push story or recommendation logs out;
  - the run history repository, the debug-log loader and the account wipe learn the new kind;
  - the frontend run history gains a "Summaries" filter and label in every shipped language;
  - one migration for MySQL and SQLite. Deleting an entry does not delete its runs (cost history stays); the run's
    entry reference is `ON DELETE SET NULL`.
- The answer is plain text, not JSON: the chat client today always sends a `json_schema` `response_format`.
  Make the schema optional on `CompletionRequestModel` (absent = plain text) so the streamed text can be forwarded
  as-is. `CompletionStreamObserverInterface::streamProgressed` already reports `answerSoFar` per chunk; a
  summary-specific observer turns that into `delta` events.
- Module: a new `Service/Curation/Summary` module, following the folder roles in `docs/architecture.md` §10. It
  depends on `Curation/Ai` and on `Curation/Recommendation`, where the completion client
  (`ChatCompletionClientInterface`, `RecommendationProviderCall`, `CompletionCallRecorder`) lives; nothing depends
  on it, so no module cycle forms.

### iOS constraint (architecture §6)

Bearer auth, stateless, JSON in, `text/event-stream` out with problem bodies for errors before the stream starts.
No browser-only input; `URLSession` reads the stream line by line.

## Frontend

- **Settings:** a Summaries group in the AI settings page next to `app-stories-section`, built the same way: an
  `app-toggle` row (on/off) and a stackable `app-connection-select` row, with the same `reloadOnConnectionChange`
  wiring. Any long explanation goes in an untitled group below the controls.
- **Article view:** a standalone `app-article-summary` component in the `pageHead` slot of `reader-view`, after
  `app-entry-actions`. Its own sibling `.scss`, tokens only.
- **Streaming:** `HttpClient` POST with `observe: 'events'`, `reportProgress: true`, `responseType: 'text'`; each
  `DownloadProgress` event's `partialText` is parsed as server-sent events. The auth interceptor stays in the path.
  Leaving the article unsubscribes; the server still finishes and saves.
- **State:** signals; idle / writing / done / failed. A saved summary from the entry payload opens straight into
  done.
- **Strings:** new transloco keys in every shipped language (en, de, fr, es and the others in the tree).

## Framework check

**Installed:** Symfony 8.1 `EventStreamResponse`/`ServerEvent` (HttpFoundation) for the streamed response; the
project's `HttpClient` streaming chat client and `CompletionStreamObserverInterface` for the provider side;
Symfony Lock for one generation at a time; Symfony RateLimiter for the per-user limit; Angular `HttpClient`
download-progress events (`partialText`) for reading the stream without a hand-rolled `fetch`.

**Not installed:** Mercure would push updates through a hub, but it needs a separate hub process that Strato cannot run, and one
streamed response per request does the job; not proposed.

## Constraints

- MySQL and SQLite both production engines; the new tables and the unique key work on both.
- Datetimes stored as naive UTC.
- `nginx` `fastcgi_read_timeout` is 180 s in Docker; a slow local model must finish inside it (the chat client's
  existing timeouts apply).
- Clean Code rules in `CLAUDE.md`: thin controller, queries in repositories, typed exceptions, no HTTP in domain code.

## Left to the builder

- Exact prompt wording, the source-text cut-off and the token cap, within the length rules above.
- Whether `delta` carries the full text so far or only the new piece.
- Which existing entry response carries the saved summary.
- Pulse/caret animation timing and the phone breakpoint for hiding the model name.
