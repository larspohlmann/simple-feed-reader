# Link Reader Player Page Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A link card for a video page (YouTube, Vimeo, any `EmbedProviders` provider) opened in the reader shows the provider's player, not "This page could not be read here" (#2680).

**Architecture:** `PlayerPageExtractor` answers `player_page` for every URL an embed provider resolves (#1461); the entry reader then shows the feed body, which `VideoPageEntryRule` already led with a player link. The link reader has no feed body. `LinkArticleReader` answers a `player_page` failure with an ok article whose body is that same player link plus the stored card's description; the frontend's `upgradeMediaEmbeds` turns the link into a player as it does for entries. No frontend change.

**Tech Stack:** Symfony 8.1, PHP 8.5, PHPUnit 12.

**Spec:** GitHub issue #2680 (option A of the diagnosis).

## Global Constraints

- Host-agnostic: the player comes from `EmbedProviders::resolve()`, never a YouTube check.
- The player link markup is the one `MediaMarkup::embedLink()` builds — one source for entries and links.
- A player-page answer never refreshes the stored `SharedLink` row (only an ok *extraction* refreshes, see the class doc).
- Backend only; `ExtractionResultModel::ok(...)` shape unchanged, so `ReaderJson` and the frontend need no change.

## Review Focus

- A video URL with no stored `SharedLink` row (opened from a comment's card): still a player, titled by the provider label (`EmbedTargetModel::$label`), no description paragraph.
- A stored description with HTML-special characters (`<`, `&`, quotes) must be escaped text, never markup.
- A non-player failure (`Fetch`, `Unextractable`, …) is returned unchanged — the existing `testAFailedExtractionChangesNothing` keeps pinning it.
- A tracked address (`?utm_source=…`) of a video still finds its row (existing `existing()` normalises it).
- A `player_page` answer whose URL no provider resolves (impossible today, but the two checks could drift): return the failure unchanged rather than throw.

---

### Task 1: The link reader answers a player page with its player

**Files:**
- Modify: `backend/src/Service/Content/Reader/Media/MediaMarkup.php` (add `embedLinkHtml`)
- Modify: `backend/src/Service/Ingestion/Ingest/PlatformEntryRule/VideoPageEntryRule.php` (drop private `playerLink()`, call `embedLinkHtml`)
- Modify: `backend/src/Service/Content/LinkCard/LinkArticleReader.php`
- Test: `backend/tests/Service/Content/LinkCard/LinkArticleReaderTest.php`
- Test (unchanged, must stay green): `backend/tests/Service/Ingestion/Ingest/PlatformEntryRule/VideoPageEntryRuleTest.php`

**Interfaces:**
- Produces: `MediaMarkup::embedLinkHtml(EmbedTargetModel $target): string` — the `embedLink()` element serialised on an empty `HTMLDocument` (exactly what `VideoPageEntryRule::playerLink()` does today).
- `LinkArticleReader::__construct` gains `private EmbedProviders $embeds, private MediaMarkup $markup` (autowired).

- [ ] **Step 1: Write the failing tests** in `LinkArticleReaderTest` (build the reader with `new EmbedProviders([new YouTubeEmbedProvider()])` and `new MediaMarkup()`; add a `WATCH = 'https://www.youtube.com/watch?v=Xic3faS00Qs'` constant and `PLAYER_LINK` copied from `VideoPageEntryRuleTest`; `storeRow` takes the URL it stores, or a sibling helper does)

```php
public function testAPlayerPageOpensAsItsPlayerWithTheCardsText(): void
{
    // row for WATCH: title 'A talk', description 'Said <first> & more', site 'YouTube'
    $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

    $result = $this->reader()->extract(self::WATCH);

    self::assertTrue($result->ok);
    self::assertSame(self::WATCH, $result->url);
    self::assertSame('A talk', $result->title);
    self::assertSame('YouTube', $result->siteName);
    self::assertSame(self::PLAYER_LINK . '<p>Said &lt;first&gt; &amp; more</p>', $result->contentHtml);
    self::assertNull($result->preview);
}

public function testAPlayerPageWithoutARowIsTitledByItsProvider(): void
{
    $this->extractor->willReturn(ExtractionResultModel::failed(self::WATCH, ExtractionFailure::PlayerPage));

    $result = $this->reader()->extract(self::WATCH);

    self::assertSame('Watch on YouTube', $result->title);
    self::assertSame(self::PLAYER_LINK, $result->contentHtml);
    self::assertNull($result->siteName);
    self::assertSame(0, $this->countRows());
}

public function testAPlayerPageLeavesItsRowAlone(): void
{
    // same row as the first test; after extract, storedRow(WATCH)->preview() equals what was stored
}

public function testAPlayerPageNoProviderPlaysStaysFailed(): void
{
    $failed = ExtractionResultModel::failed(self::URL, ExtractionFailure::PlayerPage);
    $this->extractor->willReturn($failed);

    self::assertSame($failed, $this->reader()->extract(self::URL));
}
```

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Content/LinkCard/LinkArticleReaderTest.php`
Expected: the three player tests FAIL (`ok` false / constructor arity); the no-provider test may already pass.

- [ ] **Step 3: Implement**
  - `MediaMarkup::embedLinkHtml()`; `VideoPageEntryRule::apply()` uses it and its private `playerLink()` goes.
  - `LinkArticleReader::extract()`: a guard clause — when `$result->reason === ExtractionFailure::PlayerPage`, return the player article (a private method, e.g. `readPlayer(string $url, ExtractionResultModel $failed): ExtractionResultModel`), else the existing flow. It resolves the target (`null` → return `$failed`), reads `$this->linkWriter->existing($url)?->preview()`, and builds `ExtractionResultModel::ok(url: $url, title: card title if non-blank else $target->label, byline: null, siteName: card siteName, contentHtml: embedLinkHtml . (non-blank description ? '<p>' . htmlspecialchars(description) . '</p>' : ''), excerpt: description or null)`.
  - Update the class docblock's sentence on what opens: a video page opens as its provider's player.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Content/LinkCard/LinkArticleReaderTest.php tests/Service/Ingestion/Ingest/PlatformEntryRule/VideoPageEntryRuleTest.php`
Expected: OK. Then `composer cs` and `vendor/bin/phpstan analyse` on the four changed files; `vendor/bin/phpmd` codesize on the three `src` files is clean.

- [ ] **Step 5: Commit**

```bash
git add backend/src/Service/Content/Reader/Media/MediaMarkup.php backend/src/Service/Ingestion/Ingest/PlatformEntryRule/VideoPageEntryRule.php backend/src/Service/Content/LinkCard/LinkArticleReader.php backend/tests/Service/Content/LinkCard/LinkArticleReaderTest.php
git commit -m "fix(#2680): the link reader opens a video page as its player"
```

### Task 2: Live check

- [ ] **Step 1:** With the Docker stack on this branch, open `http://localhost:4200/?subscription=1762&q=Youtube%20`, press "Open in reader" on a YouTube card, then **Reload article** (the browser cache holds the old failure). Expected: the YouTube player (`iframe[src*="youtube-nocookie.com/embed/"]`) under the title, the description below, no "could not be read here" notice.
- [ ] **Step 2:** Scan today's dev log for errors around the `api_reader` request.
