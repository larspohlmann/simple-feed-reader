# A web page's publication date Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An ordinary page opened by its address carries the publication date it states, so `POST /api/reader` answers
it and keeping the page stores it.

**Architecture:** A new stateless service `PublicationDate` reads `datePublished` from the raw document's JSON-LD, then
`article:published_time`, strictly as ISO 8601 in UTC with plausibility bounds. `ArticlePageReader` puts it on
`ArticlePageModel`; `ArticleExtractor` puts it on the result with the existing `withPublishedAt()`. Everything after
that (JSON, frontend label, saving) exists since #3010.

**Tech Stack:** PHP 8.5, `Dom\HTMLDocument`, `Psr\Clock\ClockInterface` (`Symfony\Component\Clock\MockClock` in tests),
PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-18-web-page-published-date-design.md`

## Global Constraints

- Returned dates are UTC (`->setTimezone(new \DateTimeZone('UTC'))`); a zone-less value is read as UTC.
- Strict ISO 8601 only: `YYYY-MM-DD`, optionally `T` or a space, `HH:MM`, optional `:SS`, optional `.fraction`,
  optional `Z` or `±HH:MM` / `±HHMM`. Nothing else (no `yesterday`, `now`, RFC 2822).
- A date before `1990-01-01T00:00:00Z` is no date; a date more than 14 hours after the clock's now is no date.
- Only `datePublished` counts, never `dateModified`/`dateCreated`.
- No frontend, API-shape or schema change.
- House style (CLAUDE.md): `final readonly`, intent-revealing names, `find…` returns null when absent, guard clauses,
  no comments unless a reader would get the code wrong, PHPMD-clean, PHPStan max.

## Review Focus

- A JSON-LD block that is invalid JSON or a scalar: skipped, the next block or the meta tag still answers.
- `@type` given as a list (`["NewsArticle", "Article"]`): still an article node.
- A page whose `@graph` holds its own article plus a `WebPage` and a `BreadcrumbList` with no dates: the article's date.
- `datePublished` given as a non-string (number, object, list): that node has no date.
- A meta tag with an offset (`2024-03-05T10:00:00+01:00`): returned as `2024-03-05 09:00:00` UTC.

Each is pinned by a named test in Task 1.

---

### Task 1: `PublicationDate` reads the date a page states

**Files:**
- Create: `backend/src/Service/Content/Reader/PublicationDate.php`
- Test: `backend/tests/Service/Content/Reader/PublicationDateTest.php`

**Interfaces:**
- Produces: `App\Service\Content\Reader\PublicationDate`, `final readonly`, constructor
  `__construct(private ClockInterface $clock)`, public
  `findPublishedAt(\Dom\HTMLDocument $rawDocument, string $pageUrl): ?\DateTimeImmutable`.

Decisions the implementer cannot make alone:

- Article types (exact match against each string of `@type`, which may be a string or a list): `Article`,
  `AdvertiserContentArticle`, `NewsArticle`, `AnalysisNewsArticle`, `AskPublicNewsArticle`, `BackgroundNewsArticle`,
  `OpinionNewsArticle`, `ReportageNewsArticle`, `ReviewNewsArticle`, `Report`, `SatiricalArticle`, `ScholarlyArticle`,
  `MedicalScholarlyArticle`, `SocialMediaPosting`, `BlogPosting`, `LiveBlogPosting`, `DiscussionForumPosting`,
  `TechArticle`, `APIReference` (Readability's list; do not reuse its regex, which only anchors the first and last
  alternative).
- Candidates: for each `JsonLd::findScripts()` block, `JsonLd::decode()`; the block itself if it is a map, each map in
  it if it is a list, and each map in a map's `@graph` list. Never descend into other properties.
- Naming the page: a candidate's `url`, `@id`, or `mainEntityOfPage` (a string, or a map's `@id`), compared to
  `$pageUrl` after dropping the fragment and one trailing `/` from both.
- Choice: the dated candidate naming the page wins; else, if every dated candidate states the same instant, that
  instant; else JSON-LD gives nothing and `MetaTags::contentByKey($rawDocument)['article:published_time']` is tried.
- A value failing parsing or plausibility is "not dated" for that candidate/source.
- PHPMD may push the JSON-LD candidate walk and the strict parse out of this class; if so, the parse goes to
  `Content/Reader/Support/IsoDate.php` (`IsoDate::parseUtc(string $value): ?\DateTimeImmutable`, static, the regex and
  UTC conversion, no plausibility). Do not split ahead of a finding.

- [ ] **Step 1: Write the failing tests**

`PublicationDateTest extends TestCase`, clock `new MockClock('2026-12-18 12:00:00', 'UTC')`, page URL
`https://site.test/news/story`. A helper builds a document from a head snippet with
`\Dom\HTMLDocument::createFromString('<!doctype html><html><head>' . $head . '</head><body></body></html>', LIBXML_NOERROR)`
and another wraps JSON in `<script type="application/ld+json">`. Every expected date is compared with
`self::assertEquals(new \DateTimeImmutable('<value>', new \DateTimeZone('UTC')), $actual)`; nulls with `assertNull`.

| Test | Input | Expected |
|---|---|---|
| `testReadsTheArticleNodesDatePublished` | `{"@context":"https://schema.org","@type":"NewsArticle","datePublished":"2024-03-05T10:00:00Z"}` | `2024-03-05 10:00:00` |
| `testReadsAnArticleInAGraph` | `@graph` with `WebPage` (no date), `BreadcrumbList`, `BlogPosting` dated `2024-03-05T10:00:00Z` | `2024-03-05 10:00:00` |
| `testReadsAnArticleInATopLevelList` | `[{"@type":"Organization"},{"@type":"Article","datePublished":"2024-03-05T10:00:00Z"}]` | `2024-03-05 10:00:00` |
| `testAcceptsATypeList` | `"@type":["NewsArticle","Article"]` dated `2024-03-05T10:00:00Z` | `2024-03-05 10:00:00` |
| `testIgnoresDateModified` | Article with only `dateModified` | `null` |
| `testIgnoresArticlesNestedInProperties` | Article without date whose `hasPart` and `relatedLink` hold dated Articles | `null` |
| `testIgnoresANonArticleNodesDate` | `{"@type":"WebPage","datePublished":"2024-03-05T10:00:00Z"}` | `null` |
| `testTheNodeNamingThePageWins` | `@graph`: Article `url` `https://site.test/other` dated `2020-01-01`, Article `mainEntityOfPage` `{"@id":"https://site.test/news/story/"}` dated `2024-03-05T10:00:00Z` | `2024-03-05 10:00:00` |
| `testAgreeingNodesGiveTheirDate` | two Articles, no url, both `2024-03-05T10:00:00Z` (one written `2024-03-05T11:00:00+01:00`) | `2024-03-05 10:00:00` |
| `testDisagreeingNodesFallBackToTheMetaTag` | two Articles, no url, `2024-03-05` and `2020-01-01`, plus `<meta property="article:published_time" content="2023-06-01T08:00:00Z">` | `2023-06-01 08:00:00` |
| `testDisagreeingNodesWithoutAMetaTagGiveNoDate` | as above without the meta tag | `null` |
| `testReadsTheMetaTag` | meta only, `2024-03-05T10:00:00+01:00` | `2024-03-05 09:00:00` |
| `testJsonLdComesBeforeTheMetaTag` | Article `2024-03-05T10:00:00Z` and meta `2023-06-01T08:00:00Z` | `2024-03-05 10:00:00` |
| `testSkipsInvalidJsonLd` | `<script type="application/ld+json">{not json</script>`, then a valid Article block `2024-03-05T10:00:00Z` | `2024-03-05 10:00:00` |
| `testANonStringDateIsNoDate` | Article `datePublished` `1709632800`, meta absent | `null` |
| `testAZoneLessTimeIsReadAsUtc` | `2024-03-05T10:00:00` | `2024-03-05 10:00:00` |
| `testADateOnlyIsMidnightUtc` | `2024-03-05` | `2024-03-05 00:00:00` |
| `testReadsFractionsAndCompactOffsets` | `2024-03-05T10:00:00.123+0100` | `2024-03-05 09:00:00.123` |
| `testRejectsWhatIsNotIso8601` (data provider) | `yesterday`, `now`, `Tue, 05 Mar 2024 10:00:00 GMT`, `05.03.2024`, `2024-13-45`, `` | `null` (each via meta) |
| `testRejectsAPlaceholderBefore1990` (data provider) | `0000-00-00`, `1970-01-01T00:00:00Z`, `1989-12-31T23:59:59Z` | `null` |
| `testKeepsADateUpTo14HoursAhead` | `2026-12-19T02:00:00Z` | `2026-12-19 02:00:00` |
| `testRejectsADateFurtherAhead` | `2026-12-19T02:00:01Z` | `null` |
| `testAPageStatingNoDateHasNone` | `<title>x</title>` only | `null` |

`2024-13-45` must be rejected: after the regex, check that the parsed value formats back to the same calendar date
(or use `\DateTimeImmutable::createFromFormat` with `getLastErrors()` warnings), since PHP rolls invalid dates over.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Content/Reader/PublicationDateTest.php`
Expected: FAIL, class `App\Service\Content\Reader\PublicationDate` not found.

- [ ] **Step 3: Implement `PublicationDate::findPublishedAt(\Dom\HTMLDocument $rawDocument, string $pageUrl): ?\DateTimeImmutable`**

Use `App\Service\Foundation\Html\Support\JsonLd` and `MetaTags`. Plausibility bounds as named constants
(`EARLIEST = '1990-01-01T00:00:00Z'`, `LEAD = 'PT14H'`).

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Content/Reader/PublicationDateTest.php`
Expected: PASS. Then `vendor/bin/phpcs src/Service/Content/Reader/PublicationDate.php tests/Service/Content/Reader/PublicationDateTest.php`,
`vendor/bin/phpstan analyse src/Service/Content/Reader/PublicationDate.php tests/Service/Content/Reader/PublicationDateTest.php`,
`vendor/bin/phpmd src/Service/Content/Reader/PublicationDate.php text phpmd.xml.dist` (or the ruleset `composer md` uses): clean.

- [ ] **Step 5: Commit**

```bash
git add backend/src/Service/Content/Reader/PublicationDate.php backend/tests/Service/Content/Reader/PublicationDateTest.php
git commit -m "feat(#3011): read the publication date a page states"
```

### Task 2: The extraction result carries the page's date

**Files:**
- Modify: `backend/src/Service/Content/Reader/Model/ArticlePageModel.php` (new last constructor property)
- Modify: `backend/src/Service/Content/Reader/ArticlePageReader.php` (inject `PublicationDate`, fill the property)
- Modify: `backend/src/Service/Content/Reader/ArticleExtractor/ArticleExtractor.php` (`extractPage()`)
- Test: `backend/tests/Service/Content/Reader/ArticleExtractor/ArticleExtractorTest.php`

**Interfaces:**
- Consumes: `PublicationDate::findPublishedAt(\Dom\HTMLDocument $rawDocument, string $pageUrl): ?\DateTimeImmutable` (Task 1).
- Produces: `ArticlePageModel::$publishedAt` (`public ?\DateTimeImmutable`); `ArticlePageReader::__construct(…, PaywallSignals $paywall, PublicationDate $publicationDate)`.

- [ ] **Step 1: Write the failing tests** in `ArticleExtractorTest`

The test's `ArticlePageReader` gets `new PublicationDate(new MockClock('2026-12-18 12:00:00', 'UTC'))`. Use the file's
existing pattern for serving an article page from `MockHttpClient` (an existing ok-extraction test's HTML with
substantial prose).

- `testAnOkResultCarriesTheDateThePageStates`: the page's head holds
  `<script type="application/ld+json">{"@context":"https://schema.org","@type":"NewsArticle","datePublished":"2024-03-05T10:00:00+01:00"}</script>`;
  `assertTrue($result->ok)`, `assertEquals(new \DateTimeImmutable('2024-03-05 09:00:00', new \DateTimeZone('UTC')), $result->publishedAt)`.
- `testAPageStatingNoDateCarriesNone`: same page without the script; `assertTrue($result->ok)`, `assertNull($result->publishedAt)`.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Content/Reader/ArticleExtractor/ArticleExtractorTest.php`
Expected: FAIL (`ArticlePageReader` takes no `PublicationDate`, or `publishedAt` null).

- [ ] **Step 3: Implement**

`ArticlePageReader::read()` passes `publishedAt: $this->publicationDate->findPublishedAt($rawPage->document, $page->finalUrl)`.
`ArticleExtractor::extractPage()` returns `ExtractionResultModel::ok(…)->withPublishedAt($articlePage->publishedAt)`.
Autowiring needs no config change; confirm with `bin/console debug:container 'App\Service\Content\Reader\PublicationDate'`.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Content/Reader/ArticleExtractor/ tests/Service/Content/Reader/EntryArticleReaderTest.php tests/Service/Content/LinkCard/ tests/Controller/Api/SignedUrlReaderControllerTest.php tests/Controller/Api/SavePageControllerTest.php`
Expected: PASS. Then phpcs and phpstan on the four changed files: clean.

- [ ] **Step 5: Commit**

```bash
git add backend/src/Service/Content/Reader/Model/ArticlePageModel.php backend/src/Service/Content/Reader/ArticlePageReader.php backend/src/Service/Content/Reader/ArticleExtractor/ArticleExtractor.php backend/tests/Service/Content/Reader/ArticleExtractor/ArticleExtractorTest.php
git commit -m "feat(#3011): an opened page carries the date it states"
```
