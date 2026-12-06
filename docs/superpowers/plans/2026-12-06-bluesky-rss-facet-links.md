# Bluesky RSS Facet Links Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Bluesky post read from a profile RSS feed shows its hashtags and @mentions linked, built from the post's facets the AppView enrichment already fetches.

**Architecture:** `EntryEmbedWriter` rebuilds the body from `record.text` + `record.facets` with `BlueskyRichText::asHtml` whenever any facet resolves to a link (link, mention or tag), on the text path (`fillFromText`) and the embed path (`fill` → `sharedBody`). On the embed path a link facet pointing at a URL a card replaces stays unlinked, so `TrailingUrl` strips it as today.

**Tech Stack:** PHP 8.5, Symfony 8.1, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-06-bluesky-rss-facet-links-design.md` (issue #2749)

## Global Constraints

- Destinations as for account-sourced posts: tags → `https://bsky.app/hashtag/<rawurlencoded tag>`, mentions → `BlueskyWeb::profileUrl($did)` (already in `BlueskyRichText::resolveHref`).
- No backfill of stored entries; Mastodon untouched; no frontend change.
- A post that shares no web page keeps returning `FillOutcome::Unfilled` with share kind `null`; only its stored body changes.
- Everything stored passes through `EntrySanitizer::sanitize()`, as today.
- Gate cadence (CLAUDE.md "Testing"): per task run the tests below plus `composer cs` and `composer stan` on changed files only; foreground commands only, no background shells or `sleep`/`until` loops.
- Worktree: `/Users/lars/Documents/work/eigenes/simple-feed-reader/.claude/worktrees/2749-bluesky-rss-facet-links`, branch `feature/2749-bluesky-rss-facet-links`. Run backend commands from its `backend/`. Commit format `feat(#2749): lower-case summary`, no attribution lines.

## Review Focus

- A post whose facets are all unusable (`javascript:` link, range past the text) → RSS body kept unchanged, not replaced by an unlinked copy of the record text.
- A post whose record text is empty but the RSS body is not → RSS body kept (`asHtml` returns null).
- A post with a bare URL in its text and only a mention facet → the URL is still linked by `SharedLinks` and still awaits its card.
- An embed post whose card URL sits in the text as a link facet → no duplicate link next to the card; the text is stripped exactly as before.
- A tag with non-ASCII letters (`#Bücher`) → href percent-encoded, text intact (already covered in `BlueskyRichTextTest`; no new test).

---

### Task 1: Text path links every facet

**Files:**
- Modify: `backend/src/Service/Social/BlueskyPost/Support/BlueskyRichText.php`
- Modify: `backend/src/Service/Social/BlueskyPost/EntryEmbedWriter/EntryEmbedWriter.php` (`fillFromText`, `buildTextBody`)
- Test: `backend/tests/Service/Social/BlueskyPost/Support/BlueskyRichTextTest.php`
- Test: `backend/tests/Service/Social/BlueskyPost/EntryEmbedWriter/EntryEmbedWriterTest.php`

**Interfaces:**
- Produces: `BlueskyRichText::hasLinkingFacet(list<JsonNodeModel> $facets): bool` — true when any facet's first feature resolves to an href (the same rule `resolveHref` applies; no range check needed). `linksAWebPage()` stays (it decides share vs not).
- Produces: `EntryEmbedWriter::buildTextBody(Entry, JsonNodeModel): string` now returns the facet HTML whenever `hasLinkingFacet` is true and `asHtml` is non-null; otherwise the RSS body.

- [ ] **Step 1: Write the failing tests**

In `BlueskyRichTextTest`:

```php
public function testAMentionOrTagFacetLinksSomethingButAnUnsafeLinkDoesNot(): void
{
    $mention = ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did:plc:alice'];
    $tag = ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'rss'];
    $unsafe = self::link('javascript:alert(1)');

    self::assertTrue(BlueskyRichText::hasLinkingFacet([self::facet(0, 3, $mention)]));
    self::assertTrue(BlueskyRichText::hasLinkingFacet([self::facet(0, 3, $unsafe), self::facet(3, 6, $tag)]));
    self::assertFalse(BlueskyRichText::hasLinkingFacet([self::facet(0, 3, $unsafe)]));
    self::assertFalse(BlueskyRichText::hasLinkingFacet([]));
}
```

In `EntryEmbedWriterTest`, a helper `postWithFacets(string $text, array $facets): JsonNodeModel` (same `uri` as `postWithLinkFacet`, `record` = text + facets) and:

```php
public function testAnRssPostWithATagAndAMentionIsStoredLinkedAndSharesNothing(): void
{
    $text = 'Ask @bob.bsky.social about #socialspec';
    $entry = $this->entry($text);
    $post = self::postWithFacets($text, [
        [4, 20, ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did:plc:bob']],
        [27, 38, ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'socialspec']],
    ]);

    self::assertSame(FillOutcome::Unfilled, $this->writer()->fill($entry, $post));

    self::assertNull($entry->getShareKind());
    $html = (string) $entry->getText()->getContentHtml();
    self::assertStringContainsString('<a href="https://bsky.app/profile/did:plc:bob"', $html);
    self::assertStringContainsString('>@bob.bsky.social</a>', $html);
    self::assertStringContainsString('<a href="https://bsky.app/hashtag/socialspec"', $html);
    self::assertStringContainsString('>#socialspec</a>', $html);
}

public function testAnRssPostWhoseOnlyFacetIsUnusableKeepsItsBody(): void
{
    $entry = $this->entry('<p>v0.69.0 github.com/webx-ui/mod…</p>');

    $this->writer()->fill($entry, self::postWithLinkFacet('javascript:alert(1)'));

    self::assertSame('<p>v0.69.0 github.com/webx-ui/mod…</p>', $entry->getText()->getContentHtml());
}
```

Rewrite `testAPostWhoseFacetsLinkNoWebPageKeepsTheRssBodyAndItsLink` (its fixture's record text no longer matches its RSS body, which real posts never do) as `testABareUrlBesideAMentionIsStillLinkedAndAwaitsItsCard`: RSS body and record text both `Read @bob https://example.com/a`, one mention facet over bytes 5–9; assert `AwaitingLinkCards`, `ShareKind::Link`, and the stored HTML contains both `<a href="https://bsky.app/profile/did:plc:bob"` and `<a href="https://example.com/a"`.

(The mention href comes from `BlueskyWeb::profileUrl`; if it differs from `https://bsky.app/profile/<did>`, assert what it returns.)

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Social/BlueskyPost/Support/BlueskyRichTextTest.php tests/Service/Social/BlueskyPost/EntryEmbedWriter/EntryEmbedWriterTest.php`
Expected: FAIL — `hasLinkingFacet` undefined; the tag/mention test finds no `<a`.

- [ ] **Step 3: Implement**

`BlueskyRichText::hasLinkingFacet()` reuses `resolveHref`. In `EntryEmbedWriter`, `buildTextBody` switches its guard from `linksAWebPage` to `hasLinkingFacet`. `fillFromText` stores the linked body (sanitized) when it differs from the stored one even when `$pages === []`, then still returns `Unfilled`; summary stays untouched in that branch (the text is the same).

- [ ] **Step 4: Run the tests to verify they pass**

Same command. Expected: PASS, all of both files.

- [ ] **Step 5: cs, stan, commit**

```bash
composer cs -- src/Service/Social/BlueskyPost tests/Service/Social/BlueskyPost
vendor/bin/phpstan analyse --memory-limit=512M src/Service/Social/BlueskyPost tests/Service/Social/BlueskyPost
git add -A src/Service/Social/BlueskyPost tests/Service/Social/BlueskyPost
git commit -m "feat(#2749): link the facets of every rss bluesky post without an embed"
```

---

### Task 2: Embed path links every facet

**Files:**
- Modify: `backend/src/Service/Social/BlueskyPost/EntryEmbedWriter/EntryEmbedWriter.php` (`fill`, `sharedBody`)
- Test: `backend/tests/Service/Social/BlueskyPost/EntryEmbedWriter/EntryEmbedWriterTest.php`

**Interfaces:**
- Consumes: `BlueskyRichText::hasLinkingFacet()`, the Task 1 `buildTextBody` and `postWithFacets` test helper.
- Produces: `sharedBody` starts from the facet body. Before rendering, link facets whose `uri` equals a card's URL (compared with `TrackingFreeUrl::stripTracking` on both sides) are left out, so that text stays plain for `TrailingUrl::stripTrailingUrl`. Where the filter lives (a private static in `EntryEmbedWriter` or a `BlueskyRichText` method) is the implementer's call; keep `EntryEmbedWriter` PHPMD-clean.

- [ ] **Step 1: Write the failing tests**

Fixture: `Bluesky::post('images')` with its `record` replaced (decode → change `record` → `JsonNodeModel::fromValue`; add a helper `imagesPostWithFacets(string $text, array $facets)` alongside `postWithFacets`).

```php
public function testAnImagePostLinksItsTagsAndStaysAMediaShare(): void
{
    $text = 'Apple event #apple';
    $entry = $this->entry($text);
    $post = self::imagesPostWithFacets($text, [
        [12, 18, ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'apple']],
    ]);

    self::assertSame(FillOutcome::Filled, $this->writer()->fill($entry, $post));

    self::assertSame(ShareKind::Media, $entry->getShareKind());
    self::assertStringContainsString(
        '<a href="https://bsky.app/hashtag/apple"',
        (string) $entry->getText()->getContentHtml(),
    );
}
```

And with `Bluesky::post('external')`'s record replaced by text `'Read this. ' . Bluesky::CARD` and one link facet over that URL's bytes pointing at `Bluesky::CARD`: `testACardedLinkFacetIsStrippedLikeItsBareUrl` — RSS body `'<p>Read this. ' . Bluesky::CARD . '</p>'`; assert `Filled` and content HTML `'<p>Read this.</p>'` (identical to `testALinkCardLeavesTheBodyAndIsStoredAsACard`).

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Social/BlueskyPost/EntryEmbedWriter/EntryEmbedWriterTest.php`
Expected: the image-post test FAILS (no `<a`); the carded-facet test passes before and must still pass after.

- [ ] **Step 3: Implement** as in Interfaces.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Social/BlueskyPost tests/Service/Social/Completion`
Expected: PASS.

- [ ] **Step 5: cs, stan, md, commit**

```bash
composer cs -- src/Service/Social/BlueskyPost tests/Service/Social/BlueskyPost
vendor/bin/phpstan analyse --memory-limit=512M src/Service/Social/BlueskyPost tests/Service/Social/BlueskyPost
vendor/bin/phpmd analyze src/Service/Social/BlueskyPost --no-progress
git add -A src/Service/Social/BlueskyPost tests/Service/Social/BlueskyPost
git commit -m "feat(#2749): link the facets of rss bluesky posts with an embed"
```
