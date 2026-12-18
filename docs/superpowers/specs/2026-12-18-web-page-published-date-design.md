# The publication date of an ordinary web page (#3011)

## Intent

A page opened by its address shows its site's name but not its age; a feed article and, since #3010, an opened
YouTube video do. The opened page should show how old it is when the page states when it was published, and a page
kept or favourited from there should store that date. A page that states none shows none: no guessing.

## Where it fits

Since #3010 everything after extraction already carries the date: `ExtractionResultModel::withPublishedAt()`,
`ReaderJson`'s `publishedAt`, the link reader's age label next to the site name, and `SavedPageFactory`, which stores
it on the kept article (saving re-extracts through `LinkArticleReader` → `ArticleExtractor`; the list still sorts a
kept article by when it was saved). Only `ArticleExtractor` never sets it. That is the whole change: read the date off
the fetched page and put it on the result. No frontend, API-shape or schema change.

## Framework check

**Installed:** fivefilters/readability.php exposes `Article::$publishedTime` (first article-typed JSON-LD node, then
`article:published_time`, then `parsely-pub-date`). It does not fit: `FetchedPageNormalizer` cuts every `<script>`
before Readability scores the page, so the JSON-LD is gone by then, and the value is an unparsed string with no UTC or
plausibility rule. Its choice of article types is reused. Symfony ships nothing for reading a page's dates.
`DateParser` (Ingestion) is too lenient here: it reads `now` or `yesterday` as a date.
**Not installed:** nothing considered; a metadata-scraping package would be a dependency for two lookups.

## Approaches

1. **Our own reader over the raw document, in `ArticlePageReader`** (chosen). It reads the raw document (with its
   scripts), like `DeclaredPreview` and the paywall signals, and carries the date on `ArticlePageModel` to the result.
2. Readability's `publishedTime`. It would only see the meta tag, because the JSON-LD is cut first, and it parses nothing.
3. Put the date in `PagePreviewModel`/`DeclaredPreview`. The preview is the stored link card for shared links and
   opened pages. A date there spreads into storage it isn't needed in.

## Design

A stateless service `App\Service\Content\Reader\PublicationDate` (needs the clock, so not a `Support/` helper):
`findPublishedAt(HTMLDocument $rawDocument, string $pageUrl): ?\DateTimeImmutable`.

- **JSON-LD first.** Article nodes are those whose `@type` (string or list) is one of Readability's
  `JSON_LD_ARTICLE_TYPES`. They are looked for only at a block's top level, in a top-level list and in `@graph`, never
  inside properties (`hasPart`, `itemListElement`, `relatedLink`, `mainEntity` …), so related articles nested in the
  page's own article are not candidates. Only `datePublished` counts, never `dateModified` or `dateCreated`.
  - If one candidate names this page (its `url`, `@id` or `mainEntityOfPage` — a string or an object's `@id` — equals
    the page URL ignoring the fragment and a trailing slash), its date wins.
  - Otherwise, if every candidate with a valid date states the same instant, that instant wins.
  - Otherwise (candidates disagree and none names the page) JSON-LD gives no date.
- **Then** `<meta property="article:published_time">` (`MetaTags::contentByKey`).
- **Parsing is strict ISO 8601:** `YYYY-MM-DD`, or that with `T` (or a space) and `HH:MM[:SS[.fraction]]`, then an
  optional `Z` or `±HH[:]MM`. Anything else is no date. A value without a zone is read as UTC. The result is converted
  to UTC (CLAUDE.md: naive UTC storage).
- **Plausibility:** a date before 1990 is a placeholder (`0000-00-00`, `1970-01-01`) and is no date. A date more than
  14 hours after now is no date. 14 hours is the widest UTC offset, so a zone-less local time on a fresh article
  survives. A date up to 14 hours ahead is kept as stated, and the frontend's `relativeTime` already shows it as
  "now".
- A value that fails a rule makes that source give nothing, and the next source is tried.

Wiring: `ArticlePageModel` gains `?\DateTimeImmutable $publishedAt`. `ArticlePageReader::read()` fills it from
`$rawPage->document` and `$page->finalUrl`. `ArticleExtractor::extractPage()` returns `…::ok(…)->withPublishedAt(
$articlePage->publishedAt)`. Feed-entry extraction (`EntryArticleReader`) carries the date too. The feed reader keeps
showing the entry's own date, so nothing changes for it.

## Calls I made (autonomy rulings)

- JSON-LD before the meta tag, as Readability orders them. Both describe the page; JSON-LD is usually exact to the
  second and carries the zone.
- Disagreeing JSON-LD with no node naming the page gives no date rather than the first node's: "no guessing".
- Zone-less → UTC; future tolerance 14 h; before 1990 dropped.
- Only the two sources the issue names; `parsely-pub-date`, microdata and `<time>` are left out until a page needs them.

## Non-goals

- No date guessed from the URL, the body text or HTTP headers.
- No change to how kept pages sort (by when they were saved).

## Testing

Unit tests for `PublicationDate`: each rule above (top-level, list, `@graph`; nested related articles ignored; the
node naming the page wins; disagreeing nodes → meta fallback; agreeing nodes; meta only; zone-less; offset converted to
UTC; date-only; lenient strings like `yesterday` rejected; pre-1990; beyond +14 h; within +14 h kept; invalid JSON
skipped). An `ArticleExtractor`/`ArticlePageReader` test that a page stating a date yields `publishedAt` on the result,
and a page without one yields none. The controller paths need no new test: both controllers run against a stubbed extractor, and #3010's `SavePageControllerTest::testAKeptVideoKeepsItsDateAndIsListedAsNew`, `ReaderJsonTest` and the response-shape check already cover a result's date reaching the answer and the kept article.
