# Discussion link from the entry body, and the article's own site (#2911) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An aggregator entry (Bubbles) gets its aggregator post as its Discussion link without the "Open on Bubbles"
paragraph, and article view names the article's own site with a favicon kept in a filesystem cache pool.

**Architecture:** A new ingest step, `BodySiteDiscussion`, runs after the platform rules in `EntryIngestor` and
`StoredEntryRefresher`: it takes the first body link to the feed's own site as the discussion page and drops a block
holding only that link. The reader pipeline reads the page's declared icon from the raw document it already parses
(`DeclaredPreview`), and a new `Content/ArticleSite` module keeps icons per host behind `SiteIconInterface`, with a
`CachedSiteIcon` decorator over a filesystem pool. `GET /api/entries/{id}` carries `articleSite`; the reader response
carries `siteIconUrl`; the article view's byline leads with the site.

**Tech Stack:** Symfony 8.1 / PHP 8.5 (`\Dom\HTMLDocument`, `symfony/cache` filesystem pool, `#[AsDecorator]`),
Angular 20 signals, Jest in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-13-2911-in-body-discussion-link-design.md`

## Global Constraints

- No schema change, no migration, no query change; no favicon in the database.
- No rule keyed to `bubbles.town` or any named host.
- Hosts compare with `HostKey::tryForUrl()` (case, port and a leading `www.` folded).
- Feed's own site: `FeedWebsite::resolveWebsite($feed->getUrl(), $feed->getSiteUrl())`.
- An explicit discussion page (RSS `<comments>`, Atom `rel="replies"`, a platform rule) always wins over a body link.
- Body content still passes through `EntrySanitizer` after the step; the step only removes nodes.
- Site icon pool: `site_icon.cache`, `cache.adapter.filesystem`, `default_lifetime: 2592000`, keyed by host.
- Caches are decorators: the plain `SiteIconInterface` implementation knows no pool; `CachedSiteIcon` holds every
  pool read and write (pattern: `src/Service/Social/Bluesky/HiddenProfiles/CachedHiddenProfiles.php`).
- Rendering never fetches a favicon.
- `articleSite` only for non-social feeds (`SourceFormat::isSocial()` false) whose entry URL host differs from the
  feed's own site host; otherwise `null`.
- Article site only in article view; lists, magazine and two-pane rows unchanged.
- House rules from CLAUDE.md apply (naming verbs, `final readonly`, no comments unless they clear the bar,
  `Response::HTTP_*`, PHPMD-clean touched files, no PHPStan rule edits or ignores). Per-task gates: the tests that
  cover the touched code plus `composer cs` / `composer stan` on changed files; frontend specs in the container.
  The full gate set runs once before the PR.
- Subagents run foreground commands only: no background shells, no `until`/`sleep` loops.

## Review Focus

1. **An ordinary blog that links its own archive** (entry URL on its own host): no discussion link, no body change.
   Pinned in Task 2.
2. **A link inside a sentence** (`<p>Read it <a href="https://agg.example/p/1">here</a> today</p>`): the link
   becomes the discussion page, and the paragraph and its text stay. Pinned in Task 2.
3. **An entry with `<comments>` and a body link to the feed's site** (Hacker News): the `<comments>` page stays and
   the body is untouched. Pinned in Task 2.
4. **A site root or the entry's own URL as the only own-site link** (`https://agg.example/`): not taken. Pinned in
   Task 2.
5. **A page that declares no icon, or only `http:` / `data:` icons**: the icon falls back to
   `https://<host>/favicon.ico`, never `http:` or `data:`. Pinned in Tasks 1 and 4.

---

### Task 1: `DeclaredIcon` shared by the favicon resolver and the reader

**Files:**
- Create: `backend/src/Service/Outbound/Fetch/Support/DeclaredIcon.php`
- Modify: `backend/src/Service/Outbound/Fetch/FaviconResolver/FaviconResolver.php` (`pickIcon`, `largestSize` move
  out; parse with `HtmlDocumentParser::parseOrEmpty()`)
- Test: `backend/tests/Service/Outbound/Fetch/Support/DeclaredIconTest.php`; existing
  `backend/tests/Service/Outbound/Fetch/FaviconResolver/FaviconResolverTest.php` stays green unchanged

**Interfaces:**
- Produces: `DeclaredIcon::findIn(\Dom\HTMLDocument $document, PageUrls $pageUrls): ?string`: the largest declared
  `<link rel*="icon">` (`sizes="any"` beats every raster size; no `sizes` scores 0), resolved with
  `PageUrls::httpUrl()` and kept only when `HttpsImageUrl::parseUrl()` accepts it; null when none qualifies.

- [ ] **Step 1: Write the failing tests** in `DeclaredIconTest`:
  - `testPicksTheLargestDeclaredIcon`: links `16x16`, `32x32 64x64`, `48x48` → the `64x64` one's href.
  - `testScalableIconBeatsRasterSizes`: `sizes="any"` beats `180x180`.
  - `testMatchesShortcutAndAppleTouchIcons`: `rel="shortcut icon"` and `rel="apple-touch-icon"` both count.
  - `testResolvesRelativeHrefAgainstThePage`: page `https://site.example/a/b`, href `/i.png` →
    `https://site.example/i.png`.
  - `testSkipsDataAndPlainHttpIcons`: only `data:` and `http://` hrefs → `null`.
  - `testNoIconLinkGivesNull`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Outbound/Fetch/Support/DeclaredIconTest.php`. Expected: FAIL,
  class not found.
- [ ] **Step 3: Implement** `DeclaredIcon::findIn()` by moving `pickIcon`/`largestSize` out of `FaviconResolver` and
  porting them to `\Dom\HTMLDocument` (`querySelectorAll('link')`); `FaviconResolver::iconFrom()` parses the body with
  `HtmlDocumentParser::parseOrEmpty()` and calls `DeclaredIcon::findIn()`, then falls back to `LemmySiteIcon::in()` as
  before.
- [ ] **Step 4: Run** both test files. Expected: PASS.
- [ ] **Step 5: Commit** `refactor(#2911): declared page icon picked by one helper on the HTML5 DOM`.

### Task 2: `BodySiteDiscussion` takes the body's own-site link at ingest

**Files:**
- Create: `backend/src/Service/Ingestion/Ingest/BodySiteDiscussion.php`
- Create: `backend/src/Service/Ingestion/Ingest/Support/BodySiteLink.php`
- Modify: `backend/src/Service/Ingestion/Parser/Model/ParsedEntryModel.php` (add `withDiscussion`)
- Modify: `backend/src/Service/Ingestion/Ingest/EntryIngestor.php` (apply after `$this->platformRules->apply()`)
- Test: `backend/tests/Service/Ingestion/Ingest/Support/BodySiteLinkTest.php`,
  `backend/tests/Service/Ingestion/Ingest/BodySiteDiscussionTest.php`, one case in
  `backend/tests/Service/Ingestion/Ingest/EntryIngestorTest.php`

**Interfaces:**
- Produces:
  - `ParsedEntryModel::withDiscussion(Discussion $discussion): self` (`#[\NoDiscard]`, keeps `url`, unlike
    `asDiscussionThread`).
  - `BodySiteLink::findLink(?string $html, string $siteHost, ?string $entryUrl): ?string`: the first `<a href>` that
    is an absolute http(s) URL whose `HostKey` equals `$siteHost`, whose path is not empty or `/`, and that is not
    `$entryUrl`; null otherwise.
  - `BodySiteLink::withoutLinkOnlyBlock(string $html, string $href): string`: removes every `<p>` or `<div>` whose
    only non-whitespace content is one `<a>` with that `href`; returns the input unchanged when none matches. Parse
    with `HtmlDocumentParser::parseFragment()`, serialise the body's inner HTML.
  - `BodySiteDiscussion::apply(ParsedEntryModel $entry, Feed $feed): ParsedEntryModel`: unchanged when
    `$entry->discussion->url !== null`, when the entry URL's host is the feed site's host, or when no link is found;
    otherwise `withDiscussion(Discussion::fromPageAndFeed($link, null, CommentsLoad::Manual))` and
    `withPostText($entry->headline, $summary, $contentHtml)` with the link-only block removed from both
    `contentHtml` and a non-null `summary`.

- [ ] **Step 1: Write the failing tests.**
  `BodySiteLinkTest`:
  - `testFindsTheFirstLinkToTheSiteHost`: body
    `<p><a href="https://bubbles.town/entry/44838426">🫧 Open on Bubbles</a></p><p>AI might…</p>`, host
    `bubbles.town`, entry `https://modelsandrisk.org/blog/x/` → `https://bubbles.town/entry/44838426`.
  - `testFoldsWwwAndCase`: `https://WWW.Bubbles.town/entry/1` matches host `bubbles.town`.
  - `testIgnoresTheSiteRoot`: only `https://bubbles.town/` → `null`.
  - `testIgnoresTheEntryItself`: the only link equals `$entryUrl` → `null`.
  - `testRemovesALinkOnlyParagraph`: the Bubbles body → exactly `<p>AI might…</p>`.
  - `testKeepsAParagraphWithText`: `<p>Read it <a href="https://agg.example/p/1">here</a> today</p>` unchanged.
  `BodySiteDiscussionTest` (feed URL `https://bubbles.town/feed/votes/2`, site URL `https://bubbles.town/`):
  - `testBubblesEntryGetsTheDiscussionAndLosesTheLinkParagraph`: `discussion->url` is
    `https://bubbles.town/entry/44838426`, `contentHtml` starts with `<p>AI might`, `url` unchanged.
  - `testExplicitCommentsPageWins`: entry with `Discussion::fromPageAndFeed('https://news.ycombinator.com/item?id=1',
    null, CommentsLoad::Manual)` on a feed at `https://news.ycombinator.com/rss` whose body links
    `https://news.ycombinator.com/item?id=1`: returned model is the same instance.
  - `testOwnSiteEntryIsUntouched`: blog feed `https://blog.example/feed`, entry `https://blog.example/post-2`, body
    links `https://blog.example/post-1` → same instance.
  - `testLinkInsideASentenceIsTakenAndTextKept`.
  - `testFeedSummaryLosesTheLinkParagraphToo`: a non-null `summary` holding the same link paragraph is cleaned.
  `EntryIngestorTest`: `testBodyLinkToTheFeedSiteBecomesTheDiscussion`: the persisted entry's
  `getDiscussion()->url` is the Bubbles link and `getText()->getSummary()` starts with `AI might`.
- [ ] **Step 2: Run** the three test files. Expected: FAIL.
- [ ] **Step 3: Implement** `withDiscussion`, `BodySiteLink`, `BodySiteDiscussion`, and in `EntryIngestor::ingest()`
  map each parsed entry through `$this->bodySiteDiscussion->apply($this->platformRules->apply($parsedEntry), $feed)`.
- [ ] **Step 4: Run** the three test files plus `tests/Service/Ingestion/Ingest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2911): a body link to the feed's own site becomes the discussion page`.

### Task 3: Stored entries catch up on refresh

**Files:**
- Modify: `backend/src/Service/Ingestion/Ingest/Factory/IngestedEntryFactory.php` (`completeText` becomes public
  `buildText`)
- Modify: `backend/src/Service/Ingestion/Ingest/StoredEntryRefresher.php`
- Test: `backend/tests/Service/Ingestion/Ingest/RefreshStoredEntriesTest.php`

**Interfaces:**
- Consumes: `BodySiteDiscussion::apply()` (Task 2).
- Produces: `IngestedEntryFactory::buildText(Entry $entry, ParsedEntryModel $parsed): EntryText` (the feed is
  `$entry->getFeed()`); `create()` uses it.

- [ ] **Step 1: Write the failing tests** in `RefreshStoredEntriesTest`:
  - `testStoredAggregatorEntryGainsTheDiscussionAndCleanText`: a stored Bubbles entry with no discussion URL and the
    "Open on Bubbles" body; after a refresh with the same item, `getDiscussion()->url` is the Bubbles link,
    `getText()->getContentHtml()` has no `Open on Bubbles`, and `getText()->getSummary()` starts with `AI might`.
  - `testStoredEntryWithADiscussionKeepsItsText`: a stored entry that already has a discussion URL keeps its
    discussion and its text byte for byte.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Ingestion/Ingest/RefreshStoredEntriesTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**: in `refreshStoredEntries()`, apply `BodySiteDiscussion` after the platform rules; when
  the stored entry's `getDiscussion()->url` is null and the applied model's is not, `setDiscussion()` with the applied
  discussion (keeping the stored `homeUrl`) and `recordText($this->entryFactory->buildText($entry, $applied))`.
- [ ] **Step 4: Run** the refresher test and `tests/Service/Ingestion/Ingest/Factory`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2911): stored entries gain the body's discussion link on refresh`.

### Task 4: `SiteIconInterface` and its cached decorator

**Files:**
- Create: `backend/src/Service/Content/ArticleSite/SiteIcon/SiteIconInterface.php`,
  `.../SiteIcon/PageSiteIcon.php`, `.../SiteIcon/CachedSiteIcon.php`
- Modify: `backend/config/packages/cache.yaml` (pool `site_icon.cache`, with a one-line comment like its neighbours)
- Test: `backend/tests/Service/Content/ArticleSite/SiteIcon/PageSiteIconTest.php`,
  `.../SiteIcon/CachedSiteIconTest.php`

**Interfaces:**
- Produces `SiteIconInterface`:
  - `resolveIcon(string $pageUrl, ?string $declaredIcon): ?string`: `$declaredIcon` when given, else
    `https://<host>/favicon.ico` for the page's host; null when the page URL has no host.
  - `findKnownIcon(string $url): ?string`: a stored icon for the URL's host, never a fetch.
- `PageSiteIcon` (plain): `findKnownIcon()` always returns null.
- `CachedSiteIcon` (`#[AsDecorator(PageSiteIcon::class)]`, takes the inner `SiteIconInterface` and
  `#[Target('site_icon.cache')] CacheItemPoolInterface`): `resolveIcon()` stores the inner result under the
  `HostKey` (sanitised for a cache key) and returns it; `findKnownIcon()` reads the pool, then asks the inner.

- [ ] **Step 1: Write the failing tests.**
  `PageSiteIconTest`: `testDeclaredIconWins`; `testFallsBackToTheOriginFavicon`
  (`http://www.site.example:8080/a` → `https://www.site.example/favicon.ico`); `testNoHostGivesNull`;
  `testKnowsNoStoredIcon`.
  `CachedSiteIconTest` (over `ArrayAdapter`): `testResolvedIconIsKnownForTheSameHost`
  (resolve for `https://site.example/a`, then `findKnownIcon('https://WWW.site.example/b')` returns it);
  `testOtherHostIsUnknown`; `testLaterResolveReplacesTheStoredIcon`.
- [ ] **Step 2: Run** both files. Expected: FAIL.
- [ ] **Step 3: Implement** the interface, both classes and the pool; alias `SiteIconInterface` to `PageSiteIcon` so
  the decorator applies.
- [ ] **Step 4: Run** both files plus `bin/console debug:container SiteIconInterface` (it resolves to
  `CachedSiteIcon`). Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2911): site icons kept per host in a filesystem cache pool`.

### Task 5: The reader returns the page's site icon

**Files:**
- Modify: `backend/src/Service/Content/Reader/Model/PagePreviewModel.php` (`public ?string $iconUrl = null`, last)
- Modify: `backend/src/Service/Content/Reader/Support/DeclaredPreview.php` (fill it with
  `DeclaredIcon::findIn($document, new PageUrls($finalUrl))`)
- Modify: `backend/src/Service/Content/Reader/Model/ExtractionResultModel.php` (`public ?string $siteIconUrl`;
  `ok(..., ?string $siteIconUrl = null)`; `failed()` leaves it null)
- Modify: `backend/src/Service/Content/Reader/ArticleExtractor/ArticleExtractor.php` (inject `SiteIconInterface`,
  pass `resolveIcon($page->finalUrl, $articlePage->preview->iconUrl)`)
- Modify: `backend/src/Http/ReaderJson.php` (`siteIconUrl` beside `siteName`, in the ok branch and its array shape)
- Test: `backend/tests/Service/Content/Reader/Support/DeclaredPreviewTest.php`,
  `backend/tests/Controller/Api/EntryReaderControllerTest.php`

**Interfaces:**
- Consumes: `DeclaredIcon::findIn()` (Task 1), `SiteIconInterface::resolveIcon()` (Task 4).
- Produces: reader JSON `siteIconUrl: string|null` on `status: 'ok'`.

- [ ] **Step 1: Write the failing tests.** `DeclaredPreviewTest::testReadsTheDeclaredIcon` (head with
  `<link rel="icon" href="/fav.png">` at `https://site.example/a` → `iconUrl` `https://site.example/fav.png`) and
  `testNoDeclaredIconIsNull`. `EntryReaderControllerTest::testOkResponseCarriesTheSiteIcon`: the stubbed page
  declares an icon; the JSON has `siteIconUrl` equal to it. Add `testPageWithoutIconFallsBackToFaviconIco`.
- [ ] **Step 2: Run** both files. Expected: FAIL.
- [ ] **Step 3: Implement** the changes listed under Files. `LinkArticleReader` and `PlayerPageExtractor` keep
  calling `ok()` without an icon.
- [ ] **Step 4: Run** both files plus `tests/Service/Content/Reader` and `tests/Service/Content/LinkCard`. Expected:
  PASS.
- [ ] **Step 5: Commit** `feat(#2911): the reader returns the page's site icon`.

### Task 6: `articleSite` on the single-entry response

**Files:**
- Create: `backend/src/Service/Content/ArticleSite/ArticleSites.php`,
  `backend/src/Service/Content/ArticleSite/Model/ArticleSiteModel.php`, `backend/src/Http/ArticleSiteJson.php`
- Modify: `backend/src/Controller/Api/EntryDetailController.php` (`'entry' => $this->entryJson->detail(...) +
  ['articleSite' => ArticleSiteJson::from($this->articleSites->findSite($row->entry))]`)
- Test: `backend/tests/Service/Content/ArticleSite/ArticleSitesTest.php`,
  `backend/tests/Controller/Api/EntryDetailControllerTest.php`

**Interfaces:**
- Consumes: `SiteIconInterface::findKnownIcon()` (Task 4).
- Produces:
  - `ArticleSiteModel(string $name, string $url, ?string $iconUrl)`.
  - `ArticleSites::findSite(Entry $entry): ?ArticleSiteModel`: null for a social feed, an entry without a URL, or one
    on the feed's own site host. Name: the author's name when the author URL's `HostKey` equals the entry URL's,
    else the entry URL's `HostKey`. `url` is the entry URL. `iconUrl` comes from `findKnownIcon($entryUrl)`.
  - JSON `articleSite: {name: string, url: string, iconUrl: string|null} | null` inside `entry`.

- [ ] **Step 1: Write the failing tests.** `ArticleSitesTest` (a `SiteIconInterface` stub):
  - `testBubblesEntryNamesTheAuthorSite`: author `Models and Risk - Blog`, author URL `https://modelsandrisk.org`,
    entry `https://modelsandrisk.org/blog/x/` → name `Models and Risk - Blog`, `url` the entry URL, `iconUrl` from the
    stub.
  - `testFallsBackToTheHost`: no author URL → name `modelsandrisk.org`.
  - `testOwnSiteEntryHasNone`, `testSocialFeedHasNone`.
  `EntryDetailControllerTest::testOffSiteEntryCarriesItsArticleSite` and `testOwnSiteEntryHasNoArticleSite`.
- [ ] **Step 2: Run** both files. Expected: FAIL.
- [ ] **Step 3: Implement** the files listed.
- [ ] **Step 4: Run** both files. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2911): the entry response names the article's own site`.

### Task 7: Article view's byline leads with the article's site

**Files:**
- Create: `frontend/src/app/reader/article/article-site/article-site.component.{ts,html,scss}` and its `.spec.ts`
- Modify: `frontend/src/app/reader/models.ts` (`ArticleSiteDto`; `EntryDetailDto.articleSite: ArticleSiteDto | null`)
- Modify: `frontend/src/app/reader/reader-content.ts` (`ReaderArticle.siteIconUrl: string | null`)
- Modify: `frontend/src/app/reader/article/content/entry-body.service.ts` (`BodyOfDetail` also picks `articleSite`)
- Modify: `frontend/src/app/reader/article/content/article-source.service.ts` (public `articleSite` computed)
- Modify: `frontend/src/app/reader/article/reader-view/reader-view.component.{html,ts}` (byline)
- Modify: `frontend/src/assets/i18n/{en,de,fr,es}.json` (`reader.via`)
- Test: `article-site.component.spec.ts`, `article-source.service.spec.ts`, `reader-view.component.spec.ts`

**Interfaces:**
- Consumes: `articleSite` (Task 6), `siteIconUrl` (Task 5).
- Produces: `ArticleSource.articleSite: Signal<ArticleSiteDto | null>`: null when the detail has none; otherwise
  `name` = the reader article's `siteName` when it is non-empty, else the detail's; `iconUrl` = the reader article's
  `siteIconUrl` ?? the detail's; `url` = the detail's.

- [ ] **Step 1: Write the failing specs.**
  - `article-source.service.spec.ts`: `articleSite is null without a detail site`; `reader siteName and icon override
    the detail's once the article arrives`; `detail values stand while the reader is loading or failed`.
  - `article-site.component.spec.ts`: renders `app-favicon` with `iconUrl` and a link to `url` with `name`, target
    `_blank`, `rel="noopener noreferrer"`; renders no icon element when `iconUrl` is null.
  - `reader-view.component.spec.ts`: with a site, the byline reads `<site> · via <feed> · <time>` (en
    `reader.via` = `via`); the `· author` part is absent when the author equals the site name; without a site the
    byline is unchanged.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest <the three spec paths>`. Expected: FAIL.
- [ ] **Step 3: Implement.** Translations of `reader.via`: en `via`, de `über`, fr `via`, es `vía`. Styles in the
  sibling `.scss` with tokens only (no hex, no raw `px`); read `docs/design-language.md` for the byline's tokens.
- [ ] **Step 4: Run** the three specs. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2911): article view leads its byline with the article's own site`.

## Before the PR

Live check in the real app: the Docker stack serves the main checkout's backend, so it needs this branch checked out
there (only once that checkout is free). A Bubbles entry must show the site, its icon once the reader has loaded,
"Discussion ↗" to the Bubbles post, and a preview without "Open on Bubbles". Send Lars a screenshot.
