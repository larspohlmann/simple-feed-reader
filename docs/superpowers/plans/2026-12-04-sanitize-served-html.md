# Sanitize served body HTML Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every body-HTML field an API response carries passes the sanitizer in its mapper, so stored bodies from before #2710 and any future writer that skips the sanitizer are covered.

**Architecture:** The allow-list moves out of `EntrySanitizer` into one shared policy, `EntryHtmlPolicy::buildConfig(int $maxInputLength)`. `EntrySanitizer` (write time, 150k cap) and a new `ServedHtmlSanitizer` (serve time, 1,000,000 cap) both build from it. The served sanitizer is injected into `EntryJson`, `ThreadPostJson`, `CommentsJson` and `GoogleReaderStarredResponseFactory`. Write-time sanitizing is unchanged.

**Tech Stack:** Symfony 8.1, `symfony/html-sanitizer`, PHPUnit 12.

**Spec:** issue #2728, which follows the #2712 spike write-up (https://github.com/larspohlmann/simple-feed-reader/issues/2712#issuecomment-7401846155).

## Global Constraints

- Write-time sanitizing stays exactly as it is: every current `EntrySanitizer` caller and its 150,000 cap are unchanged.
- The served cap must exceed every stored body. Five stored bodies are already over 150,000 bytes (the largest seen is 188,194), and Symfony's default cap is 20,000. Use `1_000_000`.
- One allow-list. The two sanitizers must not be able to drift apart.
- Out of scope: `ReaderJson`, the reader article. It is already sanitized as the last step of `ArticleExtractor::extractPage`, and touching `ReaderJson` would rotate `Reader-Version`.
- In `EntryJson::detail`, sanitize `$served->contentHtml`, which is the output of `DescriptionChapters`. That step re-serializes the body, so the pass has to come after it.
- CLAUDE.md house rules apply: `final readonly`, no `new` on a collaborator in a method, no constructor defaults with `new` (`NoCollaboratorDefaultRule`), and `Support/` holds static-only helpers.

## Review Focus

1. **A stored body over 150k.** It must come out of the detail endpoint untruncated. Pinned in Task 1 (served sanitizer, 200k input) and Task 2 (detail endpoint).
2. **A stored body with `<script>` and `id`** written directly with `recordText`, bypassing the writers. The detail response has neither. Pinned in Task 2.
3. **A null body.** `contentHtml` stays `null` on the detail shape and does not become `''`. Pinned in Task 2.
4. **Thread-post `html` on list rows** (`completed()`), not only on the detail. A stored dirty `thread_post` comes out clean in the list response. Pinned in Task 2.
5. **Thread-post `text`** (the plain-text snippet) still has the words of a body whose markup the sanitizer drops. Leave `text` built from the original `$post->html`; the existing `ThreadPostJsonTest` keeps pinning it.

---

### Task 1: Shared policy and the served sanitizer

**Files:**
- Create: `backend/src/Service/Foundation/Sanitize/Support/EntryHtmlPolicy.php`
- Create: `backend/src/Service/Foundation/Sanitize/ServedHtmlSanitizer.php`
- Modify: `backend/src/Service/Foundation/Sanitize/EntrySanitizer.php` (build the config from the policy)
- Test: `backend/tests/Service/Foundation/Sanitize/ServedHtmlSanitizerTest.php`, plus the existing `EntrySanitizerTest` unchanged

**Interfaces:**
- Produces:
  - `final class EntryHtmlPolicy { public static function buildConfig(int $maxInputLength): HtmlSanitizerConfig }`
  - `final readonly class ServedHtmlSanitizer { public function sanitize(string $html): string }`. It has no constructor parameters, holds an `HtmlSanitizer` built from `EntryHtmlPolicy::buildConfig(self::MAX_INPUT_LENGTH)`, and `MAX_INPUT_LENGTH = 1_000_000`. It returns the HtmlSanitizer output as is: no trim, no trailing-blank removal, and no null, because stored bodies already went through those steps.

- [ ] **Step 1: Write the failing tests** in `ServedHtmlSanitizerTest`:
  - `testStripsScriptsEventHandlersAndClobberingAttributes`: input `'<p id="a" name="b" onclick="x()">Hi</p><script>alert(1)</script>'`. The output contains `<p>Hi</p>` and none of `script`, `onclick`, `id=` or `name=`.
  - `testKeepsWhatTheWriteTimeAllowListKeeps`: input `'<figure class="figure"><img src="https://i.example/a.jpg" data-srcset="https://i.example/a.jpg 640w" loading="lazy"></figure><audio class="audio" src="https://a.example/a.mp3"></audio>'`. Assert the output equals `(string) (new EntrySanitizer(new TrailingBlankRemover()))->sanitize($input)`. This pins the shared allow-list.
  - `testServesABodyLongerThanTheWriteCapWhole`: input `'<p>' . str_repeat('a', 200_000) . '</p>'` comes out identical.
  - `testForcesSafeLinkAttributes`: `<a href="https://x.example/">x</a>` gains `rel="noopener noreferrer"` and `target="_blank"`.
- [ ] **Step 2:** Run `php bin/phpunit tests/Service/Foundation/Sanitize/ServedHtmlSanitizerTest.php`. Expected: FAIL, because the class does not exist yet.
- [ ] **Step 3:** Move the config chain from `EntrySanitizer::__construct` into `EntryHtmlPolicy::buildConfig($maxInputLength)` verbatim, keeping both comments (the `class` one and the DOM-clobbering one). `EntrySanitizer` then calls `EntryHtmlPolicy::buildConfig(self::MAX_INPUT_LENGTH)`. Its docblock keeps the SECURITY sentence. Implement `ServedHtmlSanitizer` with a one-line docblock saying it is the XSS barrier on the response path and that its cap exceeds every stored body.
- [ ] **Step 4:** Run `php bin/phpunit tests/Service/Foundation/Sanitize/`. Expected: all pass, including the untouched `EntrySanitizerTest`.
- [ ] **Step 5:** Run `composer cs` and `composer stan` on the changed files, then `vendor/bin/phpmd src/Service/Foundation/Sanitize text phpmd.xml.dist` (or the repository's md config).
- [ ] **Step 6: Commit** with `feat(#2728): share the entry html allow-list with a served-html sanitizer`.

### Task 2: Sanitize in the entry, thread-post and comment mappers

**Files:**
- Modify: `backend/src/Http/EntryJson.php` (`detail()`), `backend/src/Http/ThreadPostJson.php` (`from()`), `backend/src/Http/CommentsJson.php` (`comment()`)
- Modify: `backend/tests/Support/JsonMappers.php` (pass `new ServedHtmlSanitizer()` into the three mappers)
- Test: `backend/tests/Http/ThreadPostJsonTest.php`, `backend/tests/Http/CommentsJsonTest.php`, `backend/tests/Controller/Api/EntryControllerTest.php`

**Interfaces:**
- Consumes: `ServedHtmlSanitizer::sanitize(string): string` from Task 1.
- Produces: the constructor parameter `private ServedHtmlSanitizer $servedHtmlSanitizer` on `EntryJson`, `ThreadPostJson` and `CommentsJson`, placed last in each constructor.

- [ ] **Step 1: Write the failing tests:**
  - `ThreadPostJsonTest::testServesTheReplyHtmlSanitized`: html `'<p id="t">ok</p><script>x()</script>'` gives `'html' => '<p>ok</p>'`, and `text` is `'ok'`.
  - `CommentsJsonTest::testServesTheCommentHtmlSanitized`: the same input on `comment()` gives `html` without `script` or `id=`. Build the `EntryCommentModel` the way the existing tests in that file do.
  - `EntryControllerTest::testDetailServesAStoredBodySanitized`: store `'<p id="lead">Body</p><script>alert(1)</script>'` with `recordText` and `withContentHtml`, as `testGetReturnsContentHtmlOnTheDetailShape` does. `GET /api/entries/{id}` returns `contentHtml` `'<p>Body</p>'`.
  - `EntryControllerTest::testDetailServesABodyOverTheWriteCapWhole`: store `'<p>' . str_repeat('a', 160_000) . '</p>'`. The detail's `contentHtml` has length 160,007.
  - `EntryControllerTest::testDetailKeepsANullBodyNull`: an entry with no body gives `contentHtml` `null`.
  - `EntryControllerTest::testListRowsServeStoredThreadPostsSanitized`: persist `new ThreadPost($entry, 1, new ThreadPostContent('https://x.example/2', null, '<p name="n">two</p><script>x()</script>', []))` for a subscribed entry (see `tests/Repository/ThreadPostRepositoryTest.php`). The list response row for that entry has `thread[0].html` equal to `'<p>two</p>'`. Use the list request the surrounding tests use.
- [ ] **Step 2:** Run those tests. Expected: FAIL, with the raw `script`, `id` and `name` still present.
- [ ] **Step 3:** Implement:
  - `detail()`: `'contentHtml' => $served->contentHtml === null ? null : $this->servedHtmlSanitizer->sanitize($served->contentHtml)`.
  - `ThreadPostJson::from()`: `'html'` is sanitized, and `'text'` stays `EntrySnippet::fromPost($post->html)`.
  - `CommentsJson::comment()`: `'html'` is sanitized.
  - Update `JsonMappers`.
- [ ] **Step 4:** Run `php bin/phpunit tests/Http tests/Controller/Api/EntryControllerTest.php tests/Controller/Api/EntryCommentsControllerTest.php`. Expected: PASS. Existing fixtures that assert exact `html` containing an `<a>` without `rel`/`target`, or an `id`, now get the sanitized form. Update those expectations to the sanitized output, and only those.
- [ ] **Step 5:** Run `composer cs` and `composer stan` on the changed files.
- [ ] **Step 6: Commit** with `feat(#2728): serve entry bodies, thread posts and comments sanitized`.

### Task 3: Sanitize the Google Reader export

**Files:**
- Modify: `backend/src/Http/Factory/GoogleReaderStarredResponseFactory.php`
- Test: `backend/tests/Http/Factory/GoogleReaderStarredResponseFactoryTest.php`, `backend/tests/Controller/Api/SavedListExportGoogleReaderTest.php`

**Interfaces:**
- Consumes: `ServedHtmlSanitizer::sanitize(string): string`.
- Produces: the constructor `__construct(private ClockInterface $clock, private ServedHtmlSanitizer $servedHtmlSanitizer)`.

- [ ] **Step 1: Write the failing tests:**
  - `GoogleReaderStarredResponseFactoryTest::testServesTheContentSanitized`: content `'<p id="x">kept</p><script>x()</script>'` gives `items[0].content.content` `'<p>kept</p>'`.
  - `SavedListExportGoogleReaderTest::testItExportsAStoredBodySanitized`: a kept entry whose stored body, written directly, holds `<script>` and `id`. The exported `content.content` has neither. Use the file's `keptEntry` helper, or a variant of it that takes a body.
  - Keep `testInvalidUtf8InContentIsSubstitutedAndTheDocumentParses` passing. If the sanitizer changes the substitution, its expectation follows the sanitized output, and the document must still parse.
- [ ] **Step 2:** Run both test files. Expected: the new tests FAIL.
- [ ] **Step 3:** Implement. `buildItem` becomes an instance method and the stream closure becomes non-static. The `content` field is `$this->servedHtmlSanitizer->sanitize($entry->contentHtml)`. `SavedListEntryModel::$contentHtml` is a non-null `string`. Pass `new ServedHtmlSanitizer()` into the existing unit test's factory.
- [ ] **Step 4:** Run `php bin/phpunit tests/Http/Factory tests/Controller/Api/SavedListExportGoogleReaderTest.php`. Expected: PASS.
- [ ] **Step 5:** Run `composer cs` and `composer stan` on the changed files.
- [ ] **Step 6: Commit** with `feat(#2728): export google reader content sanitized`.
