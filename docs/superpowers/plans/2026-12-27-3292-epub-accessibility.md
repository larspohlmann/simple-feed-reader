# EPUB Accessibility Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An exported EPUB tags each chapter with its own language, gives every image an `alt`, keeps a header cell's `scope`, and declares its accessibility in the package file.

**Architecture:** The chapter's language is read once, when the chapter is prepared (`EpubChapterReader`), and travels through `EpubChapterModel` → `EpubArticleModel` → the writer's Twig context. The body rules (`alt`, `scope`) live in `EpubBodyPass`, where every other element and attribute rule already is. Metadata and colours are template-only changes.

**Tech Stack:** PHP 8.5, Symfony 8.1, Twig, `Dom\XMLDocument`, PHPUnit 12. Backend only; no frontend, no migration, no new dependency.

**Spec:** https://github.com/larspohlmann/simple-feed-reader/issues/3292 (the issue's "What changes" and "Rulings" are the spec; read it before Task 1).

## Global Constraints

- No new dependency, no new translation string, no schema change.
- A language is a `App\Enum\FeedLanguage` (`de`, `en`, `fr`, `es`) or null. Null means "the account's language", exactly as today.
- No `dcterms:conformsTo`, no `schema:accessibilitySummary`, no `alternativeText` feature, no `headers`/`id` on cells, no MathML (issue, "Rulings").
- Every language attribute is written as the pair `xml:lang="…" lang="…"`, in that order, as `page.xhtml.twig` does today.
- CLAUDE.md applies in full: verb-first method names, no comments that restate code, every touched `src` file PHPMD-clean, commits as `type(#3292): lower-case summary`, no attribution lines.
- Gate cadence (CLAUDE.md "Testing"): per task run only the named test file plus `composer cs` and `composer stan` on the changed files. The full set runs once, in Task 5.
- All commands run from `backend/` unless a step says otherwise.

## Review Focus

- **A chapter file prepared before this change** has no `language` key: it must read back as a chapter with a null language, not as "no chapter" (which would refetch the page). Pinned in Task 1.
- **A stored language that is not one of the four** (`"it"`, `""`, a number): null, never an exception. Pinned in Task 1.
- **A post in another language than its feed** (an English post in a German account's feed): the entry's language wins over the feed's. Pinned in Task 1.
- **A book in one language only:** one `dc:language`, and no language attribute anywhere below `<html>`. Pinned in Task 2.
- **A poster image without a description inside a link to a video:** it gets the empty `alt` too, and the link keeps its word, so the link is never nameless. Pinned in Task 3.
- **A `scope` that is not a header's** (on a `td`, or a made-up value on a `th`): dropped, as either is invalid XHTML and fails EPUBCheck. Pinned in Task 3.

---

### Task 1: A chapter carries its language

**Files:**
- Modify: `backend/src/Service/Library/EpubExport/Model/EpubChapterModel.php`
- Modify: `backend/src/Service/Library/EpubExport/Model/EpubArticleModel.php`
- Modify: `backend/src/Service/Library/EpubExport/EpubChapterReader.php` (`buildChapter`)
- Modify: `backend/src/Service/Library/EpubExport/Factory/EpubBookFactory.php` (`buildArticle`)
- Test: `backend/tests/Service/Library/EpubExport/Model/EpubChapterModelTest.php`
- Test: `backend/tests/Service/Library/EpubExport/EpubChapterReaderTest.php`
- Test: `backend/tests/Service/Library/EpubExport/Factory/EpubBookFactoryTest.php`
- Touch: every other `new EpubChapterModel(` / `new EpubArticleModel(` (find them with `git grep -n 'new Epub\(Chapter\|Article\)Model('`)

**Interfaces:**
- Produces: `EpubChapterModel::__construct(string $title, string $feedTitle, ?string $author, \DateTimeImmutable $publishedAt, ?string $url, ?EpubNote $note, string $html, ?FeedLanguage $language)` with `public ?FeedLanguage $language`. The parameter is last and has no default.
- Produces: `EpubArticleModel::__construct(string $title, ?string $author, \DateTimeImmutable $publishedAt, ?string $url, ?EpubNote $note, string $bodyXhtml, ?FeedLanguage $language)` with `public ?FeedLanguage $language`. Last, no default.
- Produces: the stored chapter JSON gains the key `language`, holding the enum's value or null.

- [ ] **Step 1: Write the failing tests**

`EpubChapterModelTest`: pass `FeedLanguage::Spanish` as the new last argument of the `'all fields'` case and `null` in every other constructor call, then add:

```php
#[DataProvider('unknownLanguages')]
public function testAChapterWithoutAKnownLanguageStillReadsBack(string $entry): void
{
    $chapter = EpubChapterModel::parseStoreEntry($entry);

    self::assertNotNull($chapter);
    self::assertSame('Title', $chapter->title);
    self::assertNull($chapter->language);
}

/** @return iterable<string, array{string}> */
public static function unknownLanguages(): iterable
{
    $stored = ['title' => 'Title', 'feedTitle' => 'Feed', 'html' => '', 'publishedAt' => '2026-12-24T10:00:00+00:00'];

    yield 'prepared before chapters had one' => [json_encode($stored, \JSON_THROW_ON_ERROR)];
    yield 'not one of the four' => [json_encode([...$stored, 'language' => 'it'], \JSON_THROW_ON_ERROR)];
    yield 'empty' => [json_encode([...$stored, 'language' => ''], \JSON_THROW_ON_ERROR)];
    yield 'not text' => [json_encode([...$stored, 'language' => 7], \JSON_THROW_ON_ERROR)];
}
```

`EpubChapterReaderTest`:

```php
public function testAChapterTakesItsFeedsLanguage(): void
{
    $this->feed->recordTraits($this->feed->getTraits()->withLanguage(FeedLanguage::German));
    $entry = $this->persistArticle();

    self::assertSame(FeedLanguage::German, $this->chapters->readFeedText($this->findRow($entry), 'en')->language);
}

public function testAPostsOwnLanguageComesBeforeItsFeeds(): void
{
    $this->feed->recordTraits($this->feed->getTraits()->withLanguage(FeedLanguage::German));
    $post = $this->persistPost();
    $post->recordText(new EntryText(null, '<p>First</p>', FeedLanguage::English));

    self::assertSame(FeedLanguage::English, $this->chapters->readFeedText($this->findRow($post), 'de')->language);
}

public function testAChapterWithoutAKnownLanguageNamesNone(): void
{
    self::assertNull($this->chapters->readFeedText($this->findRow($this->persistArticle()), 'en')->language);
}
```

Also add `self::assertSame(FeedLanguage::German, $chapter->language);` to `testAPageThatCanBeReadGivesItsTextWithoutANote` after giving its feed German the same way, so the page path is pinned too.

`EpubBookFactoryTest::testAnArticleCarriesWhatItsChapterHolds`: build its chapter with `FeedLanguage::French` and assert `self::assertSame(FeedLanguage::French, $article->language);` beside the existing field assertions.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Library/EpubExport/Model/EpubChapterModelTest.php tests/Service/Library/EpubExport/EpubChapterReaderTest.php tests/Service/Library/EpubExport/Factory/EpubBookFactoryTest.php`
Expected: errors on the unknown eighth/seventh constructor argument and the undefined `language` property.

- [ ] **Step 3: Implement**

- `EpubChapterModel`: add the property; `toStoreEntry()` writes `'language' => $this->language?->value`; `parseStoreEntry()` reads it with `FeedLanguage::tryFrom($fields->text('language') ?? '')`. A missing or unknown language never makes the entry "no chapter".
- `EpubArticleModel`: add the property.
- `EpubChapterReader::buildChapter()`: pass `$entry->getText()->getLanguage() ?? $entry->getFeed()->getLanguage()`.
- `EpubBookFactory::buildArticle()`: pass `$chapter->language` through.
- Add `null` (or a language where a test needs one) at every other construction site the grep lists.

- [ ] **Step 4: Run the tests to verify they pass**

Run: the Step 2 command, then `php bin/phpunit tests/Service/Library/EpubExport`
Expected: PASS, no test in the folder left with an argument-count error.

- [ ] **Step 5: Lint and commit**

Run: `composer cs` and `composer stan` (after `bin/console cache:warmup`); both clean for the changed files.

```bash
git add backend/src/Service/Library/EpubExport backend/tests/Service/Library/EpubExport
git commit -m "feat(#3292): an epub chapter carries its language"
```

---

### Task 2: The book is tagged with each chapter's language

**Files:**
- Create: `backend/templates/epub/language.xhtml.twig` (one macro)
- Modify: `backend/templates/epub/page.xhtml.twig`
- Modify: `backend/templates/epub/article.xhtml.twig`
- Modify: `backend/templates/epub/nav.xhtml.twig`
- Modify: `backend/templates/epub/content.opf.twig`
- Modify: `backend/src/Service/Library/EpubExport/EpubWriter.php` (`renderTexts`, `buildContents`)
- Test: `backend/tests/Service/Library/EpubExport/EpubWriterTest.php`

**Interfaces:**
- Consumes: `EpubArticleModel::$language` (`?FeedLanguage`) from Task 1.
- Produces: each article array in the Twig context gains `language` (string): `$article->language?->value ?? $book->locale`, set in `buildContents()` beside `id`, `file` and `playOrder` (do not add a fourth parameter to `buildArticle()`).
- Produces: Twig context key `languages` (`list<string>`): the book's locale first, then every other article language once, in order of first appearance. Built by `private function collectLanguages(string $locale, array $sections): array` in `EpubWriter`, called from `renderTexts()` with the cleaned locale.
- Produces: Twig macro `mark(language, surrounding)` in `epub/language.xhtml.twig`: prints ` xml:lang="{{ language }}" lang="{{ language }}"` (leading space included) when `language != surrounding`, else nothing.

- [ ] **Step 1: Write the failing tests**

In `EpubWriterTest`, give the `buildArticle()` helper a last parameter `?FeedLanguage $language = null` that it passes to `EpubArticleModel`, pass `null` in the test's one direct `new EpubArticleModel(…)`, add the helper

```php
/** @return list<string> */
private function texts(string $xml, string $expression): array
{
    return array_map(
        static fn (\DOMElement $element): string => trim($element->textContent),
        $this->query($xml, $expression),
    );
}
```

and the test

```php
public function testAnArticleInAnotherLanguageIsTaggedWithIt(): void
{
    $entries = $this->write($this->buildBook(locale: 'de', sections: [new EpubSectionModel('Alpha', [
        $this->buildArticle('First', url: 'https://e.example/1', note: EpubNote::Preview, language: FeedLanguage::English),
        $this->buildArticle('Second', language: FeedLanguage::German),
        $this->buildArticle('Third'),
    ])]));

    $article = $entries['OEBPS/article-001.xhtml'];
    self::assertStringContainsString('xml:lang="en" lang="en">', $article);
    foreach (['//h:p[@class="original"]', '//h:p[@class="note"]', '//h:p[@class="meta"]/h:span'] as $own) {
        $element = $this->query($article, $own)[0];
        self::assertSame('de', $element->getAttribute('lang'), $own);
        self::assertSame('de', $element->getAttribute('xml:lang'), $own);
    }
    self::assertStringContainsString('24. Dezember 2026', $this->text($article, '//h:p[@class="meta"]/h:span'));

    foreach (['article-002.xhtml', 'article-003.xhtml'] as $page) {
        self::assertSame(1, substr_count($entries['OEBPS/' . $page], ' lang="'), $page);
        self::assertStringContainsString('xml:lang="de" lang="de">', $entries['OEBPS/' . $page], $page);
    }

    $links = $this->query($entries['OEBPS/nav.xhtml'], '//h:nav[@id="toc"]/h:ol/h:li/h:ol/h:li/h:a');
    self::assertSame(['en', '', ''], array_map(
        static fn (\DOMElement $link): string => $link->getAttribute('lang'),
        $links,
    ));
    self::assertSame('en', $links[0]->getAttribute('xml:lang'));
    self::assertSame(['de', 'en'], $this->texts($entries['OEBPS/content.opf'], '//dc:language'));
}
```

The existing `testTheLanguageAndTheHeadingsFollowTheAccount` stays as it is: it pins the one-language book (one `dc:language`, account language on every page).

- [ ] **Step 2: Run it to verify it fails**

Run: `php bin/phpunit tests/Service/Library/EpubExport/EpubWriterTest.php`
Expected: the new test FAILS on `xml:lang="en" lang="en">`; everything else passes.

- [ ] **Step 3: Implement**

- `language.xhtml.twig`: the `mark` macro above, nothing else.
- `page.xhtml.twig`: the root's two language attributes read a new block, `{% block language %}{{ locale }}{% endblock %}`, printed twice with `block('language')`.
- `article.xhtml.twig`: override `language` with `article.language`; import the macro; put `mark(locale, article.language)` on `p.original` and `p.note`; write the meta line as feed and author (each followed by ` · ` when not empty) and then the date in a `<span>` that carries `mark(locale, article.language)`. The line's visible text must not change.
- `nav.xhtml.twig`: `mark(article.language, locale)` on each article's `<a>`.
- `content.opf.twig`: one `<dc:language>` per entry of `languages`, replacing the single line.
- `EpubWriter`: the two context additions from the Interfaces block.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Library/EpubExport/EpubWriterTest.php`
Expected: PASS, including `testAllXmlIsWellFormed` and `testAnArticleShowsFeedAuthorDateAndOriginal` unchanged.

- [ ] **Step 5: Lint and commit**

Run: `composer cs`, `composer stan`, and `vendor/bin/phpmd src/Service/Library/EpubExport/EpubWriter.php text phpmd.xml.dist` (use the ruleset `composer md` names if it differs); all clean.

```bash
git add backend/templates/epub backend/src/Service/Library/EpubExport/EpubWriter.php backend/tests/Service/Library/EpubExport/EpubWriterTest.php
git commit -m "feat(#3292): an epub tags each article with its own language"
```

---

### Task 3: Every image has an alt, a header cell keeps its scope

**Files:**
- Modify: `backend/src/Service/Library/EpubExport/Pass/EpubBodyPass.php` (`KEPT_ATTRIBUTES`, `copyAttributes`, `appendImage`)
- Test: `backend/tests/Service/Library/EpubExport/EpubBodyConverterTest.php`

**Interfaces:**
- Consumes: nothing from earlier tasks.
- Produces: `EpubBodyPass::KEPT_ATTRIBUTES['th']` is `colspan`, `rowspan`, `scope`; `td` stays `colspan`, `rowspan`. `EpubPlacementPass::rename()` reads this constant, so a renamed `th` drops `scope` without a change there.

- [ ] **Step 1: Write the failing tests**

```php
public function testAnImageWithoutADescriptionHasAnEmptyOne(): void
{
    self::assertSame(
        '<p><img src="images/1.jpg" alt=""/></p>',
        $this->convert('<p><img src="' . self::PHOTO . '"></p>', [self::PHOTO => 'images/1.jpg']),
    );
}

public function testAPosterWithoutADescriptionLeavesTheLinkItsWord(): void
{
    $poster = 'https://i.example/poster.jpg';
    $xhtml = $this->convert(
        $this->buildEmbed('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $poster),
        [$poster => 'images/2.jpg'],
    );

    self::assertStringContainsString('<img src="images/2.jpg" alt=""/><br/>Video</a>', $xhtml);
}

public function testAHeaderCellKeepsAKnownScope(): void
{
    self::assertSame(
        '<table><tbody><tr><th scope="col">a</th><th scope="row">b</th><th>c</th><td>d</td></tr></tbody></table>',
        $this->convert(
            '<table><tr><th scope="COL">a</th><th scope=" row ">b</th><th scope="banana">c</th>'
            . '<td scope="row">d</td></tr></table>',
        ),
    );
}
```

Read `buildEmbed()` and the neighbouring poster tests first: if `buildEmbed()` already writes an `alt` on the poster or the fixture's address differs, adapt the second test's input so the poster has no `alt`, and keep the assertion.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Library/EpubExport/EpubBodyConverterTest.php`
Expected: all three new tests FAIL (no `alt`, no `scope`).

- [ ] **Step 3: Implement**

- `appendImage()`: an `img` that got no `alt` from its source gets `alt=""`.
- `KEPT_ATTRIBUTES['th']`: add `scope`.
- `copyAttributes()`: `scope` is copied trimmed and lower-cased, and only when it is `row`, `col`, `rowgroup` or `colgroup`; hold the four values in a class constant keyed by attribute name so the rule reads as data, not as a branch per attribute.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Library/EpubExport/EpubBodyConverterTest.php`
Expected: PASS. `testOnlyTheKeptAttributesSurvive` and `testAnImageWithAPathGetsIt` pass unchanged.

- [ ] **Step 5: Lint and commit**

Run: `composer cs`, `composer stan`, and PHPMD on `src/Service/Library/EpubExport/Pass/EpubBodyPass.php`. The class is already long: if PHPMD fires, fix the design it points at; do not move methods out to get under a count (CLAUDE.md, #2025).

```bash
git add backend/src/Service/Library/EpubExport/Pass/EpubBodyPass.php backend/tests/Service/Library/EpubExport/EpubBodyConverterTest.php
git commit -m "feat(#3292): every epub image has an alt and a header cell keeps its scope"
```

---

### Task 4: The package declares its accessibility, the stylesheet sets no colour

**Files:**
- Modify: `backend/templates/epub/content.opf.twig`
- Modify: `backend/templates/epub/style.css`
- Test: `backend/tests/Service/Library/EpubExport/EpubWriterTest.php`

**Interfaces:**
- Consumes: the `texts()` test helper from Task 2; the `images` context key the template already has.
- Produces: nothing later tasks use.

- [ ] **Step 1: Write the failing tests**

```php
public function testTheBookDeclaresItsAccessibility(): void
{
    $package = $this->write($this->buildBook())['OEBPS/content.opf'];

    self::assertSame(['textual', 'visual'], $this->texts($package, '//o:meta[@property="schema:accessMode"]'));
    self::assertSame('textual,visual', $this->text($package, '//o:meta[@property="schema:accessModeSufficient"]'));
    self::assertSame(
        ['tableOfContents', 'readingOrder', 'structuralNavigation', 'displayTransformability'],
        $this->texts($package, '//o:meta[@property="schema:accessibilityFeature"]'),
    );
    self::assertSame('none', $this->text($package, '//o:meta[@property="schema:accessibilityHazard"]'));
    self::assertSame([], $this->query($package, '//o:meta[@property="dcterms:conformsTo"]'));
}

public function testABookWithoutImagesIsReadAsTextAlone(): void
{
    $article = new EpubArticleModel('First', null, new \DateTimeImmutable('2026-12-24'), null, null, '<p>one</p>', null);
    $package = $this->write($this->buildBook(
        sections: [new EpubSectionModel('Alpha', [$article])],
        images: [],
    ))['OEBPS/content.opf'];

    self::assertSame(['textual'], $this->texts($package, '//o:meta[@property="schema:accessMode"]'));
    self::assertSame('textual', $this->text($package, '//o:meta[@property="schema:accessModeSufficient"]'));
}

public function testTheStylesheetSetsNoColour(): void
{
    self::assertDoesNotMatchRegularExpression('/color|#[0-9a-f]{3}/i', $this->write($this->buildBook())['OEBPS/style.css']);
}
```

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Library/EpubExport/EpubWriterTest.php`
Expected: all three FAIL (no such `meta`; `#666` in the stylesheet).

- [ ] **Step 3: Implement**

- `content.opf.twig`, after `dcterms:modified`: the `<meta property="schema:…">` lines the tests name, in that order; `visual` and the `,visual` suffix only when `images` is not empty.
- `style.css`: remove `color: #666` from both rules and `#999` from the note's border (`border: thin solid` takes the text colour). Sizes, margins and the border stay.

Before writing, check the property names and values against the current EPUB Accessibility 1.1 and schema.org accessibility vocabulary (Context7 or the W3C page). If one of them is not a valid value there, stop and report it; do not swap in another unasked.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Library/EpubExport/EpubWriterTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add backend/templates/epub backend/tests/Service/Library/EpubExport/EpubWriterTest.php
git commit -m "feat(#3292): an epub declares its accessibility and sets no colour"
```

---

### Task 5: A real book through the validators, docs, gates

**Files:**
- Modify: `docs/features.md` (the EPUB export entry, around line 28)
- No `src` change expected; a validator finding the writer causes is fixed in the task that owns the code, with a test.

- [ ] **Step 1: Docs.** Add to the EPUB entry of `docs/features.md`, in its style and in one sentence: each article is tagged with its own language, every image has an `alt`, and the book carries accessibility metadata. Check `docs/architecture.md` and `docs/homepage/index.html` for a description of the book's contents and leave them alone unless they contradict the change.

- [ ] **Step 2: Build a sample book.** With a scratch script outside the repository (session scratchpad), boot `App\Kernel('test', true)`, take `EpubBodyConverter` and `EpubWriter` from `test.service_container`, and write a German-locale book holding: an English article with an image that has no `alt`, a table with a `scope="row"` column, and a German article without images. Nothing of this is committed.

- [ ] **Step 3: Ask before downloading.** EPUBCheck and Ace by DAISY are not installed. Ask Lars once, naming each tool, its source and its download size, and wait for the answer. Do not download either without a yes. If the answer is no or does not come, report "not validated" in the PR and go on.

- [ ] **Step 4: Validate.** Run EPUBCheck on the sample: expected no ERROR the writer causes. Run Ace: expected no missing-`alt` and no missing-language violation. A missing `schema:accessibilitySummary` report is quoted in the PR body, not fixed (issue, "Rulings"). Quote both tools' summary lines in the PR.

- [ ] **Step 5: Commit the docs.**

```bash
git add docs/features.md
git commit -m "docs(#3292): the epub export's language tags and accessibility metadata"
```

- [ ] **Step 6: Pre-PR gates, once, backend only** (CLAUDE.md "Gate cadence"): `composer cs`, `composer stan`, `composer md`, `composer tramp`, the MySQL leg, `composer infection:pre-pr` (the SQLite leg and the mutation gate), `composer perf` (skips itself: no query changed). Commit the coverage map last. PhpStorm lint if the checkout allows it; say so if it does not.

- [ ] **Step 7: PR into `develop`** with `Closes #3292`, the validator output, and the one visible change (the meta line and captions take the reader's text colour) named for sign-off. Do not merge.
