# AI Article Summary Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A reader can have their AI connection write a short summary of the article (or link-reader page) they are viewing; the text streams in word by word, is saved per user, and appears in a card at the top of the article (option C).

**Architecture:** A new `Service/Curation/Summary` module owns settings, saved summaries and generation. `POST` endpoints answer with a Symfony `EventStreamResponse`: the existing streaming chat client reports text per chunk, a tee observer feeds it both to the run recorder and to an SSE listener, and the finished text is saved. Summaries are their own AI run kind. The SPA reads the stream through `HttpClient` download-progress events and renders option C in the shared article page, so the entry view and the link reader both get it.

**Tech Stack:** Symfony 8.1 (HttpFoundation `EventStreamResponse`/`ServerEvent`, Lock, RateLimiter, Doctrine ORM + migrations), PHPUnit 12; Angular 20 standalone components + signals, Transloco, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-12-2886-ai-article-summary-design.md` — read it before your task; it carries the visual spec of option C and every ruling.

## Global Constraints

- Issue #2886, branch `feature/2886-ai-article-summary`; commits `type(#2886): lower-case summary`; no Claude attribution.
- MySQL and SQLite are both production engines: every migration works on both (`doctrine:migrations:migrate` from empty + `doctrine:schema:validate` on both).
- Datetimes are naive UTC (`NaiveUtcClock`).
- Summary text: about 60–80 words, one paragraph, most important point first, in the article's language, no preamble, no opinion.
- English copy, verbatim: "Summarize this article", "Writing summary…", "AI summary", "Regenerate", "Copy".
- Languages: every new key in `frontend/public/i18n/{en,de,fr,es}.json`; fr/es use loanwords over literal translations, `vous`/`tú`.
- Clean Code rules of `CLAUDE.md` (verbs, folder roles, thin controllers, queries in `src/Repository`, typed exceptions mapped in a `*Problems` class, no HTTP in domain code, `final readonly`, `Response::HTTP_*` constants, no comments unless a future reader would get the code wrong).
- Frontend: tokens only, styles in a sibling `.scss`, no hex outside theme; `docs/design-language.md` before adding the surface.
- Gate cadence: per task, the tests covering the change plus `composer cs`/`composer stan` on changed files (frontend: the relevant spec in the Docker `frontend` container). The full gate set runs once before the PR.
- Subagents run foreground commands only: no background shells, no `sleep`/`until` loops.

## Review Focus

1. **Reader leaves mid-stream** — the server finishes, saves the summary and records the run, even though writing to the client fails. Pinned in Task 5 (listener that throws).
2. **Second tap while one is writing** (double click, two tabs) — the second request gets `409 summary_in_progress` and the first carries on. Pinned in Task 6.
3. **Model answers with nothing usable** (empty, whitespace only, reasoning only) — nothing is saved, the stream ends with an `error` event, the card offers Retry. Pinned in Tasks 5 and 9.
4. **Multi-byte text at the cut-off and newlines in the summary** — the source cut never splits a UTF-8 character, and an SSE event split across network chunks or carrying a newline is still read correctly. Pinned in Task 5 (`SummaryText`) and Task 8 (parser).
5. **Feature switched off or connection removed after the page loaded** — the tap answers `409 summaries_unavailable` as `application/problem+json` before any stream starts; the card shows the error instead of hanging. Pinned in Task 6.

---

### Task 1: Plain-text completions

The chat client always sends a `json_schema` `response_format`; summaries need plain prose.

**Files:**
- Modify: `backend/src/Service/Curation/Recommendation/Llm/Completion/Model/CompletionRequestModel.php`
- Modify: `backend/src/Service/Curation/Recommendation/Llm/Completion/ChatCompletionClient/OpenAiCompatibleChatClient.php` (`completionPayload()`)
- Create: `backend/src/Service/Curation/Recommendation/Llm/Completion/CompletionStreamObserver/TeeCompletionStreamObserver.php`
- Modify: `backend/src/Service/Curation/Recommendation/Llm/Run/RecommendationProviderCall.php`
- Modify: `backend/tests/Support/StubChatClient.php` (record a null schema as `responseSchemaName: null`)
- Test: the existing `OpenAiCompatibleChatClientTest`, `RecommendationProviderCallTest` (create if absent), `TeeCompletionStreamObserverTest`

**Interfaces:**
- Produces: `CompletionRequestModel::$responseSchema` is `?JsonSchemaModel` (null = plain text); `CompletionRequestModel::plainText(string $model, array $messages, int $maxAnswerTokens, Reasoning $reasoning, TokenLimitParameter $tokenLimitParameter): self`.
- Produces: `final readonly class TeeCompletionStreamObserver implements CompletionStreamObserverInterface { __construct(CompletionStreamObserverInterface $first, CompletionStreamObserverInterface $second) }` — reports to `$first`, then `$second`.
- Produces: `RecommendationProviderCall::completeObserved(ProviderCallRouteModel $route, CompletionRequestModel $request, RecordedCall $recordedCall, CompletionStreamObserverInterface $listener): string` — like `complete()`, with the recorded-call observer teed to `$listener`.

- [ ] **Step 1: Write the failing tests**
  - `testPlainTextRequestSendsNoResponseFormat`: a `plainText(...)` request's captured payload has no `response_format` key, keeps `stream: true` and the token-limit field.
  - `testSchemaRequestStillSendsJsonSchema`: unchanged behaviour for a request with a schema.
  - `testTeeReportsToBothInOrder`: two recording observers receive the same `CallProgressModel`, first before second.
  - `testCompleteObservedReportsChunksToListener`: with `StubChatClient::queueStreamedReply(new CallProgressModel('Hello', 5))`, the listener sees `answerSoFar === 'Hello'` and the recorded call still finishes.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit --filter 'PlainText|SchemaRequest|Tee|CompleteObserved'`
- [ ] **Step 3: Implement** — `completionPayload()` adds `response_format` only when `$request->responseSchema !== null`; every existing reader of `responseSchema` (budget, stub, recorder rendering) handles null.
- [ ] **Step 4: Run them, expect PASS**; also the existing completion and story AI tests: `php bin/phpunit tests/Service/Curation/Recommendation/Llm tests/Service/Curation/StoryAi`
- [ ] **Step 5: Commit** — `feat(#2886): plain-text chat completions and a teed stream observer`

---

### Task 2: Summary settings

**Files:**
- Create: `backend/src/Entity/SummarySettings.php` (table `user_summary_settings`, `KeyedByUser`, `connection_id` nullable `onDelete: SET NULL`, `enabled` bool default `true`, `DEFAULT_ENABLED = true`, `update(?AiProviderSettings, bool)`, `getConnection()`, `isEnabled()`, `forgetConnection(AiProviderSettings)`) — mirror `StorySettings`.
- Create: `backend/src/Repository/SummarySettingsRepository.php` (`findForUser(User): ?SummarySettings`)
- Create in `backend/src/Service/Curation/Summary/`: `SummaryConnections.php`, `SummarySettingsProvider.php`, `SummarySettingsEditor.php`, `Model/SummarySettingsModel.php`, `Model/SummarySettingsChangeModel.php`, `Exception/SummaryConnectionRejectedException.php`
- Create: `backend/src/Controller/Api/SummarySettingsController.php`, `backend/src/Dto/Summary/SaveSummarySettingsRequest.php`, `backend/src/Http/SummarySettingsJson.php`, `backend/src/Http/Problem/ExceptionProblems/SummaryProblems.php`
- Modify: `backend/src/Http/ActiveAiJson.php` (add `summaries`), `backend/src/Service/Curation/Ai/AiProviderConfigurator.php` (forget the connection, next to the story line at :168), `backend/src/Repository/AccountWipeRepository.php` (delete `SummarySettings`)
- Create: `backend/migrations/Version20261212100000.php`
- Test: `backend/tests/Controller/Api/SummarySettingsControllerTest.php`, `backend/tests/Service/Curation/Summary/SummarySettingsProviderTest.php`, the existing `MeController`/`ActiveAiJson` test

**Interfaces:**
- Produces: `SummaryConnections::findUsableConnectionGiven(User, ?SummarySettings): ?AiProviderSettings`, `requireAllowedPickIfSet(User, ?SummarySettings, ?int): ?AiProviderSettings` (throws `ConfigurationNotFoundException`, `SummaryConnectionRejectedException`), `canWriteText(AiProviderSettings): bool` (ready and `RecommendationEngineKind::Llm`), `findCandidates(User): list<AiProviderSettings>` — same shape as `StoryWritingConnections`, through `ConnectionPicks`.
- Produces: `SummarySettingsProvider::forUser(User): SummarySettingsModel` (`enabled`, `storedConnection`, `connection`, `candidates`) and `findWritingConnection(User): ?AiProviderSettings` — null while off or when none can write.
- Produces: `SummarySettingsEditor::save(User, SummarySettingsChangeModel): void`; `SummarySettingsChangeModel(?int $connectionId, bool $enabled)`.
- Produces: `GET`/`PUT /api/me/ai/summaries` → `{enabled, connectionId, connection, candidates}` (connection rows `{id, name, baseUrl, model}` as in `StorySettingsJson`).
- Produces: `/api/me` `ai.summaries = {available: bool, model: ?string}`, where available = enabled and a usable connection.
- Produces: problem `summary_connection_rejected`, 422.

- [ ] **Step 1: Write the failing tests**
  - Controller: GET with no row → `enabled: true`, `connectionId: null`, the active ready LLM connection as `connection`; PUT `{enabled: false, connectionId: null}` → GET shows `enabled: false`; PUT with another account's connection id → 404 problem; PUT with a non-LLM connection → 422 `summary_connection_rejected`.
  - Provider: `findWritingConnection` is null when disabled, and null when the only connection is not ready.
  - `/api/me`: `ai.summaries.available` is true with a ready LLM active connection and false after `enabled: false`.
  - Removing a connection that is the stored pick sets `connection_id` to null.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit --filter 'SummarySettings|ActiveAi|MeController'`
- [ ] **Step 3: Implement** the files above; the controller mirrors `StorySettingsController` (with `#[ListCacheEffect(ListCacheWriteEffect::None)]` on PUT). The migration creates `user_summary_settings` on both platforms (copy the shape of the `user_story_settings` migration).
- [ ] **Step 4: Run, expect PASS**; then `bin/console doctrine:migrations:migrate -n` on the dev database and `doctrine:schema:validate`.
- [ ] **Step 5: Commit** — `feat(#2886): summary settings with their own connection pick`

---

### Task 3: Saved summaries, purged with their article

**Files:**
- Create: `backend/src/Enum/SummarySource.php` (`Reader = 'reader'`, `Original = 'original'`, `Transcript = 'transcript'`)
- Create: `backend/src/Entity/ArticleSummary.php` (table `article_summary`; `user_id` CASCADE; `entry_id` nullable CASCADE; `shared_link_id` nullable CASCADE; `text` TEXT; `source` nullable `SummarySource` (null for a link); `model` nullable string; `created_at`; unique `uniq_article_summary_user_entry (user_id, entry_id)` and `uniq_article_summary_user_link (user_id, shared_link_id)`; named constructors `forEntry(User, Entry, ...)`, `forLink(User, SharedLink, ...)`; `rewrite(string $text, ?SummarySource $source, ?string $model, \DateTimeImmutable $at): void`)
- Create: `backend/src/Repository/ArticleSummaryRepository.php` (`findForEntry(User, Entry): ?ArticleSummary`, `findForLink(User, SharedLink): ?ArticleSummary`)
- Create: `backend/src/Service/Curation/Summary/SavedSummaries.php`
- Create: `backend/src/Http/ArticleSummaryJson.php`
- Modify: `backend/src/Controller/Api/EntryDetailController.php` (response gains `summary`), `backend/src/Controller/Api/SignedUrlReaderController.php` (response gains `summary`)
- Create: `backend/migrations/Version20261212110000.php`
- Test: `backend/tests/Repository/ArticleSummaryRetentionTest.php`, `backend/tests/Controller/Api/EntryDetailControllerTest.php` (extend), `backend/tests/Controller/Api/SignedUrlReaderControllerTest.php` (extend)

**Interfaces:**
- Produces: `SavedSummaries::findForEntry(User, Entry): ?ArticleSummary` and `findForLinkUrl(User, string $url): ?ArticleSummary` — returned whether or not summaries are enabled (Lars: switching off removes the button, never saved summaries).
- Produces: `ArticleSummaryJson::saved(?ArticleSummary): ?array{text: string, source: ?string, model: ?string, createdAt: string}` (createdAt ISO 8601 with `Z`).
- Produces: `GET /api/entries/{id}` → `{entry, completed, summary}`; `GET /api/reader` → reader JSON plus `summary`.
- Consumes: the `SharedLink` URL-hash lookup in `SharedLinkRepository` (add `findByUrl(string): ?SharedLink` if no such finder exists).

- [ ] **Step 1: Write the failing tests**
  - `testPrunedEntryTakesItsSummary`: an entry with a summary, deleted through `RetentionRepository::deleteUnprotectedEntries([$id])` → `article_summary` row count 0.
  - `testSweptLinkTakesItsSummary`: a `SharedLink` with a summary and no referencing entry, `sweepUnreferenced()` twice across the grace period → link and summary gone.
  - `testSummaryDoesNotKeepALinkAlive`: same setup; the summary must not stop the sweep (guards `OWNING_REFERENCES`).
  - `testDeletingAUserTakesTheirSummaries`.
  - Entry detail: `summary` is null with none saved, carries `{text, source: 'reader', model}` when saved, and is still returned after `enabled: false`.
  - Reader: `GET /api/reader?url&token` carries the user's link summary; another user's summary for the same link is not shown.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit --filter 'ArticleSummary|EntryDetailController|SignedUrlReaderController'`
- [ ] **Step 3: Implement** — foreign keys carry database-level `onDelete: 'CASCADE'` (`#[ORM\JoinColumn(onDelete: 'CASCADE')]`); do not add `article_summary` to `SharedLinkRepository::OWNING_REFERENCES`.
- [ ] **Step 4: Run, expect PASS**, plus `php bin/phpunit tests/Service/Ingestion/Retention`; then migrate on SQLite and on Docker MySQL (`docker compose exec php bin/console doctrine:migrations:migrate -n`) and validate both.
- [ ] **Step 5: Commit** — `feat(#2886): saved article summaries that go with their article`

---

### Task 4: Summaries as their own AI run kind

**Files:**
- Create: `backend/src/Entity/SummaryRun.php` (table `summary_run`; `user_id` CASCADE; `entry_id` and `shared_link_id` nullable `SET NULL`; `created_at`; `streamed_chars` default 0; embedded `ProviderUsage`; `stampProvider()`; index `idx_summary_run_user`) — mirror `StoryAiRun`.
- Create: `backend/src/Repository/SummaryRunRepository.php` (`findNewestForUser(User, int $limit): list<SummaryRun>`, `findNewestIdsForUser(User, int $limit): list<int>`)
- Modify: `backend/src/Enum/AiRunKind.php` (`Summary = 'summary'`, `tieRank()` → `-1`), `backend/src/Enum/RunLogOwner.php` (`SummaryRun = 'summaryRun'`)
- Modify: `backend/src/Entity/RecommendationRunLog.php` (`summary_run_id` nullable CASCADE + index `idx_recommendation_run_log_summary_run`, `forSummaryRun()`), `backend/src/Repository/CallingRun.php` (`summaryRun(int)` → `summary_run` / `summary_run_id`), `backend/src/Service/Curation/Recommendation/Run/Factory/RecommendationRunLogFactory.php` (`createForSummaryRun`), `backend/src/Service/Curation/Recommendation/Run/RecommendationCallRecorder.php` and `backend/src/Service/Curation/Recommendation/Llm/Run/CompletionCallRecorder.php` (`beginForSummaryRun(SummaryRun, …): RecordedCall`), `backend/src/Repository/RecommendationRunHistoryRepository.php`, `backend/src/Repository/RecommendationRunLogRepository.php` (`resolveOwner`, the join in `getOneForUser`), `backend/src/Service/Curation/Recommendation/Feed/Model/DebugLogRunModel.php` (`fromSummaryRun`), `backend/src/Service/Curation/Recommendation/Feed/RecommendationDebugLogLoader.php`, `backend/src/Repository/AccountWipeRepository.php`
- Create: `backend/src/Service/Curation/Summary/SummaryRuns.php`
- Create: `backend/migrations/Version20261212120000.php`
- Test: extend `RecommendationRunHistoryControllerTest`, the debug-log loader test and the account-wipe test; `backend/tests/Service/Curation/Summary/SummaryRunsTest.php`

**Interfaces:**
- Produces: `SummaryRuns::open(User $user, SummaryTargetModel $target, AiProviderSettings $connection): SummaryRun` — persists, flushes, stamps provider and model, then keeps call logs only for the newest `RunLogRetention::RUNS` summary runs (`RunLogOwner::SummaryRun`).
- Produces: `CompletionCallRecorder::beginForSummaryRun(SummaryRun, CompletionRequestModel): RecordedCall`.
- Produces (used by Tasks 5 and 6): `Service/Curation/Summary/Model/SummaryTargetModel` with `forEntry(Entry, SummarySource)`, `forLink(SharedLink)`, readonly `?Entry $entry`, `?SharedLink $sharedLink`, `?SummarySource $source`.

- [ ] **Step 1: Write the failing tests**
  - History: a summary run with usage appears in `GET` run history with `kind: 'summary'` and its cost; the `summary` filter returns only it; the spend timeline counts it.
  - Debug log: a summary run's log lists under its own kind; opening 15 summary runs keeps logs for the newest `RunLogRetention::RUNS` only and leaves story-run logs untouched.
  - Account wipe removes summary runs and their logs.
  - Deleting the run's entry keeps the run (entry reference becomes null).
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit --filter 'RunHistory|DebugLog|AccountWipe|SummaryRuns'`
- [ ] **Step 3: Implement** — follow every place that names `StoryAiRun`/`AiRunKind::Story` today (listed under Files); in SQLite, adding the nullable FK column to `recommendation_run_log` must not rebuild the table (no FTS triggers involved, but check the migration on both engines).
- [ ] **Step 4: Run, expect PASS**; migrate and validate on both engines.
- [ ] **Step 5: Commit** — `feat(#2886): summary runs in the AI run history and debug log`

---

### Task 5: Writing a summary

**Files (all under `backend/src/Service/Curation/Summary/` unless noted):**
- Create: `SummaryWriter.php`, `SummaryTextListener/SummaryTextListenerInterface.php`, `Pass/SummaryStreamObserver.php`, `Factory/SummaryCompletionRequestFactory.php`, `Support/SummaryText.php`, `Support/SummaryLength.php`, `Model/SummaryRequestModel.php`
- Create: `Exception/SummariesUnavailableException.php`, `Exception/SummaryInProgressException.php`, `Exception/SummarySourceTooShortException.php`, `Exception/EmptySummaryException.php`
- Modify: `backend/src/Http/Problem/ExceptionProblems/SummaryProblems.php`
- Test: `backend/tests/Service/Curation/Summary/SummaryWriterTest.php`, `SummaryTextTest.php`, `SummaryCompletionRequestFactoryTest.php`

**Interfaces:**
- Produces: `interface SummaryTextListenerInterface { public function textGrew(string $textSoFar): void; }`
- Produces: `SummaryRequestModel(User $user, SummaryTargetModel $target, string $title, string $sourceText, ?FeedLanguage $language)`.
- Produces: `SummaryWriter::write(SummaryRequestModel $request, SummaryTextListenerInterface $listener): ArticleSummary` — throws `SummariesUnavailableException` (off / no usable connection), `SummarySourceTooShortException`, `SummaryInProgressException`, `EmptySummaryException`, and the provider exceptions of `RecommendationProviderCall`.
- Produces: `SummaryWriter::requireConnection(User): AiProviderSettings` (throws `SummariesUnavailableException`) — the controller's pre-stream check.
- Produces: `SummaryLength`: `MIN_SOURCE_WORDS = 200`, `MAX_SOURCE_CHARS = 20_000`, `MAX_ANSWER_TOKENS = 400`; `SummaryText::fromSource(string): string` (collapse whitespace, trim, cut at a word boundary to `MAX_SOURCE_CHARS` with `mb_*`), `SummaryText::countWords(string): int`.
- Produces: problems — `summaries_unavailable` 409, `summary_in_progress` 409, `summary_source_too_short` 422, `summary_empty` 502.

Behaviour of `write()`, in order: require connection → clean and measure text → take a non-blocking Symfony lock `summary-{userId}-{entry|link}-{id}` (300 s TTL) or throw `SummaryInProgressException` → `SummaryRuns::open` → `CompletionCallRecorder::beginForSummaryRun` → `RecommendationProviderCall::completeObserved` with `new SummaryStreamObserver($listener)` → trimmed answer empty → `finishUnusable` + `EmptySummaryException`; else `finishUsable`, upsert `ArticleSummary` (`rewrite` when one exists), flush, release lock, return it. `SummaryStreamObserver` forwards `answerSoFar` only when it grew, and swallows a listener failure after the first one (the reader left; generation and saving go on).

Prompt (`SummaryCompletionRequestFactory::create(AiProviderSettings, SummaryRequestModel): CompletionRequestModel`, built with `CompletionRequestModel::plainText`): a system message stating the Global Constraints' summary rules and "Write in {language name}" when the language is known, otherwise "in the language of the article"; a user message with the title and the cleaned text. Reasoning headroom as `OutputLimitModel::fromConnection()` gives it.

- [ ] **Step 1: Write the failing tests**
  - `testWritesAndSavesTheSummary`: stub reply "One. Two." → returns an `ArticleSummary` with that text, `source` reader, the connection's model; one `SummaryRun` with a usable log.
  - `testRegenerateReplacesTheSavedSummary`: two writes → one row, second text.
  - `testListenerSeesTheTextGrow`: two queued progress reports → `textGrew('One.')`, `textGrew('One. Two.')`.
  - `testReaderLeavingDoesNotStopTheSave`: a listener that throws on every call → summary still saved, run finished usable.
  - `testEmptyAnswerSavesNothing` (whitespace answer) → `EmptySummaryException`, no `article_summary` row, log finished unusable.
  - `testDisabledFeatureRefuses` → `SummariesUnavailableException`, no run row.
  - `testShortSourceRefuses` (199 words) → `SummarySourceTooShortException`.
  - `testHeldLockRefuses`: lock already acquired for the same target → `SummaryInProgressException`.
  - `SummaryTextTest`: 25 000 chars of "Größe 🙂 " cut to ≤ 20 000 chars, valid UTF-8 (`mb_check_encoding`), ends on a whole word.
  - Factory: request has null `responseSchema`, `maxAnswerTokens` ≥ 400, system message names German for `FeedLanguage::German`.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Curation/Summary`
- [ ] **Step 3: Implement** the files above.
- [ ] **Step 4: Run, expect PASS**; `composer stan` and `composer md` on the new files (PHPMD-clean before commit).
- [ ] **Step 5: Commit** — `feat(#2886): write and save an article summary from a streamed completion`

---

### Task 6: Streaming endpoints

**Files:**
- Create: `backend/src/Controller/Api/EntrySummaryController.php` (`POST /api/entries/{id}/summary`, name `api_entries_summary`)
- Create: `backend/src/Controller/Api/LinkSummaryController.php` (`POST /api/reader/summary`, name `api_reader_summary`)
- Create: `backend/src/Dto/Summary/GenerateEntrySummaryRequest.php` (`text` NotBlank, max 200 000 chars; `source` Choice of `SummarySource` values; `toSource(): SummarySource`), `backend/src/Dto/Summary/GenerateLinkSummaryRequest.php` (`url`, `token`, `text`)
- Create: `backend/src/Http/SummaryEventStream.php`, `backend/src/Http/ServerEventSummaryListener.php`
- Modify: `backend/config/packages/rate_limiter.yaml` (limiter `summary`: `sliding_window`, limit 30, interval `'1 hour'`, `cache_pool: cache.rate_limiter`)
- Test: `backend/tests/Controller/Api/EntrySummaryControllerTest.php`, `LinkSummaryControllerTest.php`

**Interfaces:**
- Consumes: `SummaryWriter::requireConnection`, `SummaryWriter::write` (Task 5); `ArticleSummaryJson::saved` (Task 3); `ProblemCatalog::resolve(\Throwable, string $path): ResolvedProblem`.
- Produces: `SummaryEventStream::respond(string $path, \Closure(SummaryTextListenerInterface): ArticleSummary $write): EventStreamResponse` — headers `X-Accel-Buffering: no`; calls `ignore_user_abort(true)`; events `delta` (`{"text": textSoFar}`), `done` (`ArticleSummaryJson::saved`), `error` (the resolved problem's array, with `status`). Every `data` is one JSON line.
- Produces wire contract: pre-stream failures (unknown/foreign entry 404, bad token, rate limit 429, `summaries_unavailable` 409, `summary_in_progress` 409, short source 422, validation 422) are ordinary `application/problem+json`; anything after the first byte is an `error` event.

Controller order: load the user's entry row (`EntryListRepository::getRowForUser`, 404 otherwise) or verify the link signature (`ReaderUrlSignature::verify`) and find its `SharedLink` (404 if none) → `RateLimitGuard::enforceForUser` with the `summary` limiter → `requireConnection` → `respond()` with a closure calling `write()`. Language for an entry: `EntryText::getLanguage()`; for a link: null. Title: the entry's title, or the link card's title.

- [ ] **Step 1: Write the failing tests**
  - Entry happy path: queued reply → body has ≥ 1 `delta` and one `done` whose `text` matches; `GET /api/entries/{id}` then carries it.
  - Feature off → 409 `application/problem+json`, `type` ends with `summaries_unavailable`, no run created.
  - Another user's entry → 404.
  - Second request while the lock is held → 409 `summary_in_progress`.
  - Provider failure mid-call (`queueFailure(new ProviderUnreachableException(...))`) → 200 stream ending in an `error` event with that problem's `status`; nothing saved.
  - Empty answer → `error` event `summary_empty`.
  - 31st request inside the hour → 429.
  - Link: bad token → 403 (as `GET /api/reader`); good token → `done`, then `GET /api/reader` carries the summary.
  - Response has `Content-Type: text/event-stream` and `X-Accel-Buffering: no`.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit --filter 'EntrySummaryController|LinkSummaryController'`
- [ ] **Step 3: Implement**; check `ThinControllerRule` passes (`composer stan`).
- [ ] **Step 4: Run, expect PASS**; then by hand on the Docker stack: `curl -N -H "Authorization: Bearer …" -X POST https://localhost:8443/api/entries/<id>/summary -d '{"text":"…","source":"reader"}'` shows `delta` events arriving over time, not all at once (nginx buffering off).
- [ ] **Step 5: Commit** — `feat(#2886): stream an article summary over server-sent events`

---

### Task 7: Settings section and run history in the SPA

**Files:**
- Modify: `frontend/src/app/core/ai-availability.service.ts` (`AiAvailability.summaries: SummaryAvailability`, signal `summaries`, `applySummaries(SummaryAvailability)`, reset to `{available: false, model: null}`)
- Create: `frontend/src/app/settings/summaries/summaries-settings.service.ts`, `summaries-section.component.{ts,html,scss,spec.ts}`, `summaries-settings.service.spec.ts`
- Modify: `frontend/src/app/settings/ai/ai-section.component.html` (add `<app-summaries-section [connections]="ai.configs()" />` after `app-stories-section`), `frontend/src/app/settings/settings.models.ts` (`AiRunKind` adds `'summary'`), `frontend/src/app/settings/recommendations/recommendation-run-history.component.ts` (filter option `{ option: 'runKind.summary', kind: 'summary' }`), `recommendation-run-history-month.component.ts` if it maps labels
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` — `settings.summaries.{title,caption,enabled,enabledDesc,connection,connectionDesc,connectionActive,connectionUnusable}`, `runKind.summary`

**Interfaces:**
- Produces: `interface SummaryAvailability { readonly available: boolean; readonly model: string | null }`; `AiAvailabilityService.summaries: Signal<SummaryAvailability>`.
- Produces: `SummariesSettingsState { enabled; connectionId; connection: ConnectionChoice | null; candidates: readonly ConnectionChoice[] }`; `SummariesSettingsService extends DraftSettingsService<…>` on `/api/me/ai/summaries`.

The section copies `stories-section` exactly: `app-settings-group` (icon `auto_awesome`), an `app-toggle` row (`data-testid="summaries-enabled"`) and a stackable `app-connection-select` row (`data-testid="summaries-connection"`, hidden while disabled), `reloadOnConnectionChange`, error banner. After each save it calls `AiAvailabilityService.applySummaries` from the answer (available = enabled && connection !== null).

- [ ] **Step 1: Write the failing specs** — section renders the toggle on, the select with candidates; toggling off PUTs `{enabled: false, connectionId}` and `applySummaries({available: false, …})`; the select is hidden while off; `adopt()` reads `user.ai.summaries`; run history offers the Summaries filter.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/settings/summaries src/app/core/ai-availability src/app/settings/recommendations/recommendation-run-history`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#2886): summaries section in the AI settings`

---

### Task 8: Summary API and stream reader

**Files:**
- Create: `frontend/src/app/reader/article/summary/summary.models.ts`, `server-events.ts`, `server-events.spec.ts`, `article-summary-api.ts`, `article-summary-api.spec.ts`, `body-text.ts`, `body-text.spec.ts`

**Interfaces:**
- Produces: `type SummarySource = 'reader' | 'original' | 'transcript'`; `interface SavedSummary { text: string; source: SummarySource | null; model: string | null; createdAt: string }`; `type SummaryTarget = { kind: 'entry'; entryId: number; source: SummarySource } | { kind: 'link'; url: string; token: string }`.
- Produces: `type SummaryStreamEvent = { type: 'delta'; text: string } | { type: 'done'; summary: SavedSummary } | { type: 'error'; problem: ApiProblemBody }` (reuse the app's existing problem-body type).
- Produces: `class ServerEventReader { read(partialText: string): ServerEvent[] }` — remembers how far it has read; returns only events completed since the last call; `ServerEvent = { event: string; data: string }`.
- Produces: `ArticleSummaryApi.generate(target: SummaryTarget, text: string): Observable<SummaryStreamEvent>` — `HttpClient.request('POST', …, { body, observe: 'events', reportProgress: true, responseType: 'text' })`; maps `DownloadProgress.partialText` through `ServerEventReader`; a non-2xx answer surfaces as `HttpErrorResponse` (problem JSON) as elsewhere.
- Produces: `plainTextOf(html: string): string` (DOMParser `textContent`, whitespace collapsed), `countWords(text: string): number`.

- [ ] **Step 1: Write the failing specs**
  - `server-events`: `'event: delta\ndata: {"text":"A"}\n\n'` → one event; the same split at every offset across two `read()` calls → still exactly one event, never a partial; two events in one chunk → two; `data` holding an escaped `\n` decodes with the newline.
  - API: an `HttpTestingController` request flushed with progress events yields `delta` then `done`; posts `{text, source}` to `/api/entries/7/summary` and `{url, token, text}` to `/api/reader/summary`.
  - `body-text`: `'<p>Größe</p><p>two words</p>'` → `'Größe two words'`; `countWords` of that is 3.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/article/summary`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#2886): read a streamed summary from the API`

---

### Task 9: The summary card (option C) in the article page

**Files:**
- Modify: `frontend/src/app/reader/article/article-page/article-page-source.ts` (`summaryTarget: Signal<SummaryTarget | null>`, `savedSummary: Signal<SavedSummary | null>`), every implementer: `reader-view/entry-article-page.ts`, `link-reader/link-article-source.service.ts`, and the test fakes
- Modify: `frontend/src/app/reader/reader-api.ts` (`EntryDetailResponse.summary: SavedSummary | null`) and the link reader's response type (`summary`)
- Create: `frontend/src/app/reader/article/summary/article-summary.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/reader/article/article-page/article-page.component.html` (`<app-article-summary />` right after `<ng-content select="[pageHead]" />`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` — `reader.summary.{summarize,writing,title,regenerate,copy,copied,expand,collapse,failed,retry}`
- Create: `frontend/e2e/article-summary.spec.ts`

**Interfaces:**
- Consumes: `ArticleSummaryApi.generate`, `plainTextOf`, `countWords` (Task 8); `AiAvailabilityService.summaries` (Task 7); `ARTICLE_PAGE_SOURCE`.
- Entry source: `summaryTarget` = `{kind: 'entry', entryId, source}` with source from the reader mode (`reader` / `original`, `transcript` when `transcriptIsTheBody`); `savedSummary` from the entry detail response. Link source: `{kind: 'link', url, token}` and the reader response's `summary`.

States (signals): `idle` | `writing` (text so far) | `done` (SavedSummary, with `expanded: boolean`) | `failed` (problem). Visual spec: the spec's "Design (option C)" section, verbatim — dashed strip, card with `--surface-1`, `--border`, `--panel-shadow`, `--radius-lg`, pulsing dot + caret while writing, footer model · Regenerate · Copy; model name on the strip and on the collapsed row hidden below the phone breakpoint. Collapsed row and chevrons as in the spec's "Collapsed" bullet; no ×.

Rules: with no saved summary, the component renders nothing while `summaries().available` is false (feature off or no usable connection); a saved summary from the payload always renders, collapsed on open — with the feature off, offline or without a connection, Regenerate is hidden; a summary just written ends expanded; the header row toggles `expanded` (button with `aria-expanded`), per visit only, nothing persisted; the strip is hidden offline (`appNeedsServer`) and when `countWords(plainTextOf(body.html)) < 200`; leaving the article unsubscribes; a new article (source `key()` change) resets state.

- [ ] **Step 1: Write the failing specs**
  - Idle strip shows "Summarize this article"; clicking posts the shown text and switches to writing; `delta` events show the growing text and the caret; `done` shows "AI summary", the text and model; Regenerate posts again; Copy writes the text to the clipboard.
  - A saved summary opens collapsed (`aria-expanded="false"`, text not rendered); tapping the row expands it, tapping the header collapses it; reopening the article starts collapsed again.
  - A summary that just finished writing stays expanded.
  - With `available: false` (feature off) a saved summary still renders collapsed and expands, without Regenerate; no strip renders.
  - `error` event (`summary_empty`) and a 409 `summaries_unavailable` response both show the error banner with Retry.
  - Strip hidden for a 150-word body and when `available` is false with nothing saved.
  - Expanding and collapsing never sends a request.
  - Link source: posts `{url, token, text}`.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/article/summary src/app/reader/article/article-page`
- [ ] **Step 3: Implement**; read `docs/design-language.md` first.
- [ ] **Step 4: Run, expect PASS.** Then the Playwright smoke (`npm run e2e -- article-summary`) stubbing `/api/entries/*`, `/api/entries/*/reader` and `/api/entries/*/summary` (an SSE body with two `delta` and one `done`), and owning its data (see `e2e/magazine-kicker-one-line.spec.ts`): asserts strip → writing → done. Capture desktop (1440×900) and phone (390×760, 2×) screenshots of idle, writing, done and collapsed against the dev stack on :4200, and compare them with the agreed option C mock-ups.
- [ ] **Step 5: Commit** — `feat(#2886): option C summary card in the article page and link reader`

---

## After the last task

- Whole-branch review, `/simplify`, then the full gate set once (cs, stan, md, tramp, both test legs, `infection:diff`, `composer perf`, PhpStorm lint, `npm run check`, `npm run build`).
- Real-render sign-off: send Lars the desktop and phone screenshots before the PR.
- Strato check (needs Lars's go before any write there): after deploy, a summary on Strato streams word by word, or arrives whole if FastCGI buffers — report which.
