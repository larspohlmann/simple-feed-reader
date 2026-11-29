# Return-to Interstitial Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A page request whose redirect chain lands on a different URL that carries the requested URL in its query string fails as a challenge interstitial, so the reader falls back to the feed summary instead of extracting a consent wall (#2678).

**Architecture:** `LandingChallenge` gains a second, URL-based recognition next to its body markers. `PageLanding::land()` — the one landing step both `HtmlPageFetcher` and `PageHeadFetcher` go through — asks it after the success check and throws `PageFetchException`. Host-agnostic: no Golem string anywhere in `src`.

**Tech Stack:** PHP 8.5, Symfony HttpClient `MockHttpClient`/`MockResponse`, PHPUnit 12.

**Spec:** issue #2678 (body is the spec).

## Global Constraints

- Host-agnostic: no host name or site path in `src`.
- CLAUDE.md naming: a yes/no method starts with `is…`; no abbreviations; no new class (the check belongs to `LandingChallenge`, which already "recognises a bot- or consent-gate interstitial").
- HTTP statuses in tests as `Response::HTTP_*`, never a literal.
- Commit format `fix(#2678): lower-case summary`; no attribution lines.
- Gate cadence: targeted tests + `composer cs`/`composer stan` on changed files only; no full legs, no infection.

## Review Focus

- A redirect to the canonical URL (no query, or a query not carrying the requested URL) must still land normally.
- A query value that merely *contains* the requested URL (prefix/suffix, e.g. `?from=https://x/a-other`) is not a match: exact equality of the decoded value only.
- No redirect at all (landed URL equals requested URL, even if the requested URL's own query carries itself) is not a match.
- Array-valued query parameters (`?from[]=…`) must not crash.
- The link-card head fetch (`PageHeadFetcher`) rejects the same interstitial, since it shares `land()`.

---

### Task 1: Recognise a return-to interstitial and reject it on landing

**Files:**
- Modify: `backend/src/Service/Content/Reader/LandingChallenge.php`
- Modify: `backend/src/Service/Content/Reader/PageLanding.php` (`land()`)
- Test: `backend/tests/Service/Content/Reader/LandingChallengeTest.php`
- Test: `backend/tests/Service/Content/Reader/HtmlPageFetcherTest.php`
- Test: `backend/tests/Service/Content/Reader/PageHeadFetcherTest.php`

**Interfaces:**
- Produces: `LandingChallenge::isReturnToInterstitial(string $requestedUrl, string $landedUrl): bool`

- [ ] **Step 1: Write the failing unit tests** in `LandingChallengeTest`

```php
// Data provider returnToLandings(): iterable<string, array{string, string}> — each row is true
yield 'consent page carrying the article' => [
    'https://news.example/article-2611-215791.html',
    'https://news.example/consent/choice.html?from=https%3A%2F%2Fnews.example%2Farticle-2611-215791.html',
];
yield 'login gate on another host, among other params' => [
    'https://news.example/a/7',
    'https://login.example/?lang=de&next=https%3A%2F%2Fnews.example%2Fa%2F7',
];
// testRecognisesAReturnToInterstitial(string $requested, string $landed): assertTrue(isReturnToInterstitial(...))

// Data provider ordinaryLandings(): each row is false
yield 'no redirect' => ['https://news.example/a?self=https%3A%2F%2Fnews.example%2Fa', 'https://news.example/a?self=https%3A%2F%2Fnews.example%2Fa'];
yield 'canonical redirect without query' => ['http://news.example/a/7', 'https://news.example/a/7'];
yield 'query carries a different url' => ['https://news.example/a/7', 'https://news.example/a/8?ref=https%3A%2F%2Fnews.example%2Fa%2F77'];
yield 'requested url only a prefix of the value' => ['https://news.example/a', 'https://news.example/b?from=https%3A%2F%2Fnews.example%2Fa-other'];
yield 'array-valued parameter' => ['https://news.example/a/7', 'https://news.example/b?from%5B%5D=https%3A%2F%2Fnews.example%2Fa%2F7'];
// testLetsAnOrdinaryLandingPass(string $requested, string $landed): assertFalse(...)
```

- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Content/Reader/LandingChallengeTest.php` — expected FAIL: undefined method `isReturnToInterstitial`.

- [ ] **Step 3: Implement `isReturnToInterstitial()`**: false when the landed URL equals the requested one; otherwise `parse_str` the landed URL's query and return true when any top-level **string** value equals the requested URL exactly (arrays skipped). Extend the class docblock by one clause: a landing whose query names the requested URL is the same kind of gate.

- [ ] **Step 4: Run** the unit test — expected PASS.

- [ ] **Step 5: Write the failing fetcher tests**

`HtmlPageFetcherTest::testARedirectToAPageCarryingTheRequestedUrlFailsAsAnInterstitial`: responses `302` with `Location: https://example.com/consent?from=https%3A%2F%2Fexample.com%2Farticle`, then `200` with `<html lang="en"><body><h1>Accept cookies</h1></body></html>`; fetching `https://example.com/article` throws `PageFetchException` whose message contains `return-to interstitial`.

`PageHeadFetcherTest::testAHeadRedirectedToAReturnToInterstitialThrows`: same two responses, same expectation through `PageHeadFetcher::fetch()`.

- [ ] **Step 6: Run** both tests — expected FAIL (no exception thrown).

- [ ] **Step 7: Implement in `PageLanding::land()`**: after `assertSuccess($landed)`, when `$this->challenge->isReturnToInterstitial($url, $landed->url)`, cancel the response and throw `new PageFetchException(sprintf('%s: return-to interstitial at %s', $url, $landed->url))`. Extract to a private `assertNotReturnTo(string $url, LandedResponse $landed): void` next to `assertSuccess` to keep `land()` reading as a sentence.

- [ ] **Step 8: Run** `php bin/phpunit tests/Service/Content/Reader/` — expected all PASS. Then break-check: remove the call in `land()`, confirm both fetcher tests FAIL with the verbatim output quoted; restore. Remove the equality guard in `isReturnToInterstitial()`, confirm `no redirect` row FAILs; restore.

- [ ] **Step 9: Gates on changed files**: `composer cs`, `composer stan`, `vendor/bin/phpmd` codesize on the two `src` files — all clean.

- [ ] **Step 10: Commit**

```bash
git add backend/src/Service/Content/Reader/LandingChallenge.php backend/src/Service/Content/Reader/PageLanding.php backend/tests/Service/Content/Reader/
git commit -m "fix(#2678): a page that redirects to a return-to interstitial fails like a challenge"
```
