# Image Lightbox Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Clicking a picture in an article (body, lead image, or a social post's still image in the article view) opens it in a PhotoSwipe 5 lightbox with zoom, prev/next and its caption underneath, loading the version that fits the screen.

**Architecture:** The backend keeps every version a source offered as an `<img data-srcset>` list: one shared collector service `Foundation/Html/ImageVersions` reads `srcset`/`data-srcset`/`data-lazy-srcset` and the `<picture>` sources; the reader writes it in `LazyImageSources` and resolves relative candidates after readability in a new body-cleaning step, ingestion writes and resolves it in a new step before `EntrySanitizer`, and a custom Symfony attribute sanitizer lets only absolute http(s) candidates through. The frontend has one root `ImageLightbox` service that wraps a dynamically imported PhotoSwipe; an `ArticleLightbox` service provided only in the article view (`provideArticlePage`) builds the galleries — lead image plus body pictures, or one post-media block — and its presence is what tells `app-post-media` it sits in the article view.

**Tech Stack:** Symfony 8.1 / PHP 8.5 (`Dom\HTMLDocument`, `Uri\WhatWg\Url`, symfony/html-sanitizer 8.1), Angular 20 standalone + signals, PhotoSwipe `^5.4.4`, Transloco (en, de, fr, es), Jest in the Docker `frontend` container, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-02-image-lightbox-design.md` (#2710; read the version at `bf8a2682b` or later — post media opens the lightbox in the article view only).

## Global Constraints

- Anti-goal: an inline article image keeps exactly the `src` it gets today and gains no `srcset`; `reader-fill` decisions stay the same. Versions travel only as `data-srcset` on `<img>`.
- A version URL crosses `EntrySanitizer` only as absolute `http`/`https` with a `w` or `x` descriptor; `data-srcset` is allowed on `img` only.
- A picture inside an `<a>` whose `href` points to a page keeps following that link. Image-file extensions: `jpg`, `jpeg`, `png`, `webp`, `avif`, `gif` (case-insensitive, query and hash ignored).
- Renderable `<source type>` values: `image/jpeg`, `image/png`, `image/gif`, `image/webp`, `image/avif`, `image/svg+xml`; a `<source>` without `type` counts as renderable. From a `<source>` only `w`-described candidates are taken.
- PhotoSwipe is imported with `import()` on the first open only, never statically. Options: `loop: false`, `counter: false` (own counter element), `wheelToZoom: true`, `returnFocus: false` (focus returns to the opening picture by our code), `bgOpacity: 1`, `mainClass: 'app-lightbox'`.
- Post media opens the lightbox only in the article view (reader-view, quoted-post, thread-replies, entry-comments under `provideArticlePage`). In the list/magazine (entry-media, entry-thread, entry-quoting) a tap keeps opening the article.
- Only one lightbox is open at a time; it closes when its article body re-renders or the article view is destroyed.
- New token `--lightbox-scrim: rgb(0 0 0 / 92%)` in `src/app/theme/tokens.scss`, one value for both themes. Caption text `--on-media-scrim`, at most 3 lines, scrolling beyond.
- New translation keys under a top-level `lightbox` object in `public/i18n/{en,de,fr,es}.json` (exact strings in Task 7); French uses the straight apostrophe as the rest of `fr.json` does.
- No hex colours, ad-hoc `px` spacing or media-query literals in `.scss` outside `src/app/theme/`, `src/styles/`, `src/styles.scss`; component styles in a sibling `.scss`.
- PHP: `final readonly` services, Support classes static with a private constructor, Clean Code naming table from `CLAUDE.md`, PHPMD-clean on every touched `src` file, no PHPStan ignores or rule edits.
- Commits: `feat(#2710): lower-case summary` (`test(#2710)`/`refactor(#2710)` where that fits). No attribution lines.
- Per task: only the tests named in the task plus `composer cs`/`composer stan` on the changed PHP files; frontend specs only via `docker compose exec -T frontend npx jest <path>`. No full suites, no `npm run check`, no `infection:diff` until Task 13.
- Foreground commands only; no background shells, no `sleep`/`until` loops. Other sessions may share the checkout: no `checkout`/`reset`/`stash`.

## Review Focus

1. A feed `<img src srcset>` keeps its exact `src` and loses its `srcset` while gaining `data-srcset` — Task 5 test `testKeepsTheFeedSrcAndCarriesItsSrcsetAsVersions`.
2. An image that only showed through the image proxy (`blob:` src) opens from the proxy's bytes with no versions, never a dead `blob:` or a direct load the host refused — Task 8 test `opens a proxied picture from its recovered bytes without versions`.
3. A picture inside a link to a page is neither marked nor intercepted; the click still follows the link — Task 9 test `leaves a picture that links to a page alone`.
4. Switching article (or Reader/Original) while the lightbox is open closes it — Task 9 test `closes the open lightbox when the body re-renders`.
5. A Cloudinary-style candidate with commas in its URL survives the sanitizer whole — Task 3 test `testKeepsACommaBearingVersionWhole`.

---

## File Structure

Backend (`backend/`):

| File | Responsibility |
|---|---|
| `src/Service/Foundation/Html/Model/SrcsetCandidateModel.php` (modify) | Knows whether its density was declared; renders its descriptor |
| `src/Service/Foundation/Html/Support/Srcset.php` (modify) | Gains `buildList()` |
| `src/Service/Foundation/Html/ImageVersions.php` (create) | Collect an `<img>`'s versions, resolve them against a base, write `data-srcset` — shared by reader and ingestion |
| `src/Service/Foundation/Sanitize/ImageVersionsAttributeSanitizer.php` (create) | Symfony `AttributeSanitizerInterface` for `img[data-srcset]` |
| `src/Service/Foundation/Sanitize/EntrySanitizer.php` (modify) | Allows `data-srcset` through the new sanitizer |
| `src/Service/Content/Reader/PageRepair/LazyImageSources.php` (modify) | Collects versions before promoting `src`, writes them before flattening `<picture>` |
| `src/Service/Content/Reader/BodyCleaning/Model/BodyCleaningInputModel.php` (modify) | Gains `?string $pageUrl` |
| `src/Service/Content/Reader/BodyCleaning/BodyCleaningStep/ImageVersionUrlResolver.php` (create) | Resolves relative `data-srcset` candidates against the page URL after readability |
| `src/Service/Content/Reader/ArticleExtractor/ArticleExtractor.php` (modify) | Passes `pageUrl` |
| `config/services.yaml` (modify) | Wires the new body-cleaning step |
| `src/Service/Ingestion/Ingest/FeedBodyImageVersions.php` (create) | Writes resolved `data-srcset` into a feed body before sanitising |
| `src/Service/Ingestion/Ingest/Factory/IngestedEntryFactory.php` (modify) | Calls it before `EntrySanitizer` |

Why `ImageVersions` sits in `Foundation/Html` (root, a service): both `Content/Reader` and `Ingestion/Ingest` need it, both already depend on `Foundation/Html` (where `Srcset` and `PictureSources` live), and putting it in `Reader` would make ingestion depend on reader internals for a DOM rule. It filters `<source>`s through the injected `DesktopViewport` (spec: only sources whose `media` the desktop viewport admits, as `PictureSources` does today — an art-directed crop would distort), so it is a `final readonly` root service like `PictureSources`, not a static `Support` helper; it resolves with PHP's native `Uri\WhatWg\Url`, so `Foundation` gains no dependency on `Outbound/Fetch`. The ingestion step is therefore a root service of `Ingestion/Ingest` (`FeedBodyImageVersions`, injecting `ImageVersions`), injected into `IngestedEntryFactory`. The attribute sanitizer is a root service of `Foundation/Sanitize`, built in `EntrySanitizer`'s constructor next to the `HtmlSanitizer` it configures (the class is "configured in code so tests need no container", and the 16 test sites stay untouched; `ServiceRoleRule` accepts a `new` inside a constructor).

Why the reader resolves in a body-cleaning step: `PageRepairInterface::repairIn(HTMLDocument)` carries no URL, and readability's `fixRelativeUris` absolutises `src`/`srcset` but not `data-srcset`. The first point after readability that can know the page URL is the body-cleaning pass, so `BodyCleaningInputModel` gains it.

Frontend (`frontend/`):

| File | Responsibility |
|---|---|
| `package.json`, `package-lock.json` (modify) | `photoswipe` `^5.4.4` |
| `src/app/shared/lightbox/lightbox-slide.ts` (create) | `LightboxSlide`, `LightboxGallery`, `LightboxCaption` types |
| `src/app/shared/lightbox/photoswipe-loader.ts` (create) | `PHOTOSWIPE_LOADER` token, default `() => import('photoswipe')` |
| `src/app/shared/lightbox/caption-placement.ts` (create) | Pure `placeCaption()` |
| `src/app/shared/lightbox/image-lightbox.service.ts` (create) | Root service: open/close PhotoSwipe, labels, counter, caption element, size correction, object URLs, focus return |
| `src/app/shared/proxied-image/image-proxy.service.ts` (modify) | Keeps recovered bytes per image |
| `src/app/theme/tokens.scss`, `src/styles/_lightbox.scss` (create), `src/styles.scss` (modify) | Token, PhotoSwipe stylesheet, overrides |
| `public/i18n/{en,de,fr,es}.json` (modify) | `lightbox.*` keys |
| `docs/design-language.md` (modify) | A "Lightbox (#2710)" section |
| `src/app/reader/article/lightbox/article-pictures.ts` (create) | Which body images are lightbox pictures |
| `src/app/reader/article/lightbox/picture-slide.ts` (create) | Body, lead and post-medium image → `LightboxSlide`, captions |
| `src/app/reader/article/lightbox/article-lightbox.service.ts` (create) | Article-view gallery owner (lead + body, post-media galleries) |
| `src/app/reader/article/article-content/article-body-pictures.ts` (create) | Mounted from `ArticleBody.render`: marks pictures, delegates clicks/keys |
| `src/app/reader/article/article-content/article-body.service.ts` (modify) | Mount/release the pictures |
| `src/app/reader/article/article-page/provide-article-page.ts` (modify) | Provides `ArticleLightbox` |
| `src/app/reader/article/article-page/article-page-source.ts`, `reader-view/entry-article-page.ts`, `link-reader/link-article-source.service.ts` (modify) | `leadVersions` |
| `src/app/reader/article/article-page/article-page.component.{ts,html}` (modify) | Lead image opens the lightbox |
| `src/app/reader/media/post-media/post-media.component.{ts,html}` (modify) | Still images open their block's gallery in the article view |
| `e2e/image-lightbox.spec.ts` (create) | Playwright smoke |

Note on the stylesheet: the spec says "`angular.json` styles"; `src/styles.scss` documents (#85) that global third-party CSS is `@use`d there instead "so every build gets it". Task 7 follows the repository convention; the effect the spec wants — imported once, globally — is the same.

---

### Task 1: Srcset candidates know their descriptor

**Files:**
- Modify: `backend/src/Service/Foundation/Html/Model/SrcsetCandidateModel.php`
- Modify: `backend/src/Service/Foundation/Html/Support/Srcset.php`
- Test: `backend/tests/Service/Foundation/Html/Support/SrcsetTest.php`

**Interfaces:**
- Produces: `SrcsetCandidateModel::__construct(string $url, ?int $width, ?float $density)` — `$density` is null when the candidate declares no readable density (bare, or an unreadable descriptor like `800wide`); comparisons treat null as `1.0`, so `outmeasures()`/`Srcset::widest()` behave exactly as today.
- Produces: `SrcsetCandidateModel::descriptor(): ?string` — `"{width}w"` when a width is declared, else `"{density}x"` when a density is declared (`2.0` → `2x`, `1.5` → `1.5x`), else null.
- Produces: `#[\NoDiscard] SrcsetCandidateModel::withUrl(string $url): self` — `clone($this, ['url' => $url])`.
- Produces: `Srcset::buildList(list<SrcsetCandidateModel> $candidates): ?string` — `"url descriptor"` per candidate (url alone when `descriptor()` is null), joined by `", "`; null for an empty list.

- [ ] **Step 1: Write the failing tests** in `SrcsetTest`

```php
public function testABareCandidateDeclaresNoDensity(): void
{
    $candidate = Srcset::candidates('a.jpg')[0];
    self::assertNull($candidate->density);
    self::assertNull($candidate->descriptor());
}

public function testAnUnreadableDescriptorDeclaresNothing(): void
{
    $candidate = Srcset::candidates('a.jpg 800wide')[0];
    self::assertNull($candidate->width);
    self::assertNull($candidate->descriptor());
}

public function testDescribesAWidthOrADensity(): void
{
    self::assertSame(['800w', '2x', '1.5x'], array_map(
        static fn (SrcsetCandidateModel $candidate): ?string => $candidate->descriptor(),
        Srcset::candidates('a.jpg 800w, b.jpg 2x, c.jpg 1.5x'),
    ));
}

public function testBuildsAListFromCandidates(): void
{
    self::assertSame(
        'https://x.test/w_800,c_limit/a.jpg 800w, b.jpg 2x',
        Srcset::buildList(Srcset::candidates('https://x.test/w_800,c_limit/a.jpg 800w, b.jpg 2x')),
    );
    self::assertNull(Srcset::buildList([]));
}

public function testReplacesACandidatesUrl(): void
{
    $moved = Srcset::candidates('a.jpg 800w')[0]->withUrl('https://x.test/a.jpg');
    self::assertSame('https://x.test/a.jpg', $moved->url);
    self::assertSame(800, $moved->width);
}
```

- [ ] **Step 2: Run, expect FAIL** — `cd backend && php bin/phpunit tests/Service/Foundation/Html/Support/SrcsetTest.php` → errors on `descriptor()`/`buildList()`/`withUrl()`, and `density` is `1.0` not null.

- [ ] **Step 3: Implement** the model change and `buildList()`. `Srcset::declaredDensity()` returns `?float`; `outmeasures()` compares effective densities (null → `1.0`). Keep every existing `SrcsetTest`, `ImageRenditionModelTest`, `LazyImageSourcesTest` and `DeclaredRenditions` behaviour.

- [ ] **Step 4: Run, expect PASS** — `php bin/phpunit tests/Service/Foundation/Html tests/Service/Content/Reader/PageRepair/LazyImageSourcesTest.php`; then `composer cs` and `vendor/bin/phpstan analyse src/Service/Foundation/Html tests/Service/Foundation/Html/Support/SrcsetTest.php`.

- [ ] **Step 5: Commit** — `git add` the three files; `git commit -m "feat(#2710): let a srcset candidate render its descriptor"`.

---

### Task 2: `ImageVersions` — collect, resolve, write

**Files:**
- Create: `backend/src/Service/Foundation/Html/ImageVersions.php`
- Test: `backend/tests/Service/Foundation/Html/ImageVersionsTest.php`

**Interfaces:**
- Consumes: Task 1 (`descriptor()`, `withUrl()`, `buildList()`), `ImageSourceUrl::isUsable()`, `AbsoluteHttpUrl::matches()`.
- Produces (`final readonly class ImageVersions`, constructor `__construct(private DesktopViewport $viewport)`; instance methods, called `$this->imageVersions->…` by consumers):
  - `collectFor(Element $image): list<SrcsetCandidateModel>` — union, in this order: the image's own `srcset`, `data-srcset`, `data-lazy-srcset`; then, when the image's parent is a `<picture>`, the `w`-described candidates of each `<source>` (its `srcset`, `data-srcset`, `data-lazy-srcset`) whose `type` is absent or in the renderable list (Global Constraints) **and whose `media` `DesktopViewport::admits()`**. Drops candidates `ImageSourceUrl::isUsable()` rejects and candidates without a descriptor; removes duplicate URLs keeping the first; then, if any candidate has a width, keeps only width candidates. Reads only — writes nothing.
  - `resolveAgainst(list<SrcsetCandidateModel> $candidates, ?string $baseUrl): list<SrcsetCandidateModel>` — an absolute http(s) URL stays verbatim; a relative one (path, `/root`, `//host`) is resolved with `Uri\WhatWg\Url::parse($url, Url::parse($baseUrl))` and kept only when the base has a host and the result's scheme is `http`/`https`; with a null or unparseable base every relative candidate is dropped.
  - `writeInto(Element $image, list<SrcsetCandidateModel> $candidates): void` — sets `data-srcset` to `Srcset::buildList($candidates)`, or removes the attribute when the list is empty.

- [ ] **Step 1: Write the failing tests** (`ImageVersionsTest`, use `App\Tests\Support\ParsesHtml` as `LazyImageSourcesTest` does; assert through `Srcset::buildList($this->imageVersions->collectFor($img))`):
  - `testCollectsTheImagesOwnListsInOrder`: `<img src="https://x.test/a.jpg" srcset="https://x.test/a-400.jpg 400w" data-srcset="https://x.test/a-800.jpg 800w" data-lazy-srcset="https://x.test/a-1600.jpg 1600w">` → `'https://x.test/a-400.jpg 400w, https://x.test/a-800.jpg 800w, https://x.test/a-1600.jpg 1600w'`.
  - `testAddsTheWidthCandidatesOfRenderablePictureSources`: `<picture><source type="image/webp" srcset="https://x.test/a-800.webp 800w, https://x.test/a-1600.webp 1600w"><img src="https://x.test/a.jpg" srcset="https://x.test/a-400.jpg 400w"></picture>` → `'https://x.test/a-400.jpg 400w, https://x.test/a-800.webp 800w, https://x.test/a-1600.webp 1600w'`.
  - `testSkipsASourceOfAnUnknownType`: an extra `<source type="image/jxl" srcset="https://x.test/a.jxl 2000w">` adds nothing.
  - `testTakesASourceWithoutAType`: `<source srcset="https://x.test/a-900.jpg 900w">` → included.
  - `testSkipsAnArtDirectedSourceTheDesktopViewportRejects`: an extra `<source media="(max-width: 600px)" srcset="https://x.test/square-1200.jpg 1200w">` adds nothing; a `<source media="(min-width: 1024px)" …>` is included.
  - `testTakesNoDensityCandidateFromASource`: `<source srcset="https://x.test/a@2x.jpg 2x">` beside an `<img srcset="https://x.test/a.jpg 1x">` → `'https://x.test/a.jpg 1x'`.
  - `testRemovesADuplicateUrlKeepingTheFirst`: `srcset="https://x.test/a.jpg 800w" data-srcset="https://x.test/a.jpg 1600w"` → `'https://x.test/a.jpg 800w'`.
  - `testDropsUnusableSchemesAndBareCandidates`: `srcset="data:image/png;base64,AAAA 10w, javascript:x 20w, https://x.test/b.jpg, https://x.test/c.jpg 2x"` → `'https://x.test/c.jpg 2x'`.
  - `testKeepsOnlyWidthCandidatesWhenTheListMixesKinds`: `srcset="https://x.test/a.jpg 1x, https://x.test/b.jpg 800w"` → `'https://x.test/b.jpg 800w'`.
  - `testCollectsNothingForAnImageWithoutLists`: `<img src="https://x.test/a.jpg">` → `[]`.
  - `testResolvesRelativeCandidatesAgainstTheBase`: candidates of `'/img/a.jpg 800w, //cdn.test/b.jpg 1600w, c.jpg 400w, https://x.test/d.jpg 2000w'`, base `'https://site.test/post/1'` → `'https://site.test/img/a.jpg 800w, https://cdn.test/b.jpg 1600w, https://site.test/post/c.jpg 400w, https://x.test/d.jpg 2000w'`.
  - `testDropsRelativeCandidatesWithoutABase`: base null → only `'https://x.test/d.jpg 2000w'`.
  - `testWritesTheListIntoDataSrcset` and `testRemovesDataSrcsetWhenNothingIsLeft` (an image carrying `data-srcset="javascript:x 1w"`, `writeInto($img, [])` → `hasAttribute('data-srcset')` false).

- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Foundation/Html/ImageVersionsTest.php` → class not found.

- [ ] **Step 3: Implement `ImageVersions`** with the three signatures above. The renderable types and the three list attributes are private constants; tests build it with `new ImageVersions(new DesktopViewport())`; keep each method a sentence (PHPMD codesize).

- [ ] **Step 4: Run, expect PASS** — same command; `composer cs`; `vendor/bin/phpstan analyse` on both files.

- [ ] **Step 5: Commit** — `feat(#2710): collect an image's versions from its lists and picture sources`.

---

### Task 3: `EntrySanitizer` lets `data-srcset` through, http(s) only

**Files:**
- Create: `backend/src/Service/Foundation/Sanitize/ImageVersionsAttributeSanitizer.php`
- Modify: `backend/src/Service/Foundation/Sanitize/EntrySanitizer.php`
- Test: `backend/tests/Service/Foundation/Sanitize/EntrySanitizerTest.php`

**Interfaces:**
- Consumes: `Srcset::candidates()`, `SrcsetCandidateModel::descriptor()`, `Srcset::buildList()`, `AbsoluteHttpUrl::matches()`.
- Produces: `final readonly class ImageVersionsAttributeSanitizer implements Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface` — `getSupportedElements(): ['img']`, `getSupportedAttributes(): ['data-srcset']`, `sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string` keeps candidates whose URL matches `AbsoluteHttpUrl` and whose `descriptor()` is not null, and returns `Srcset::buildList()` of them (null drops the attribute — `DomVisitor` skips an attribute whose sanitizer returns null).
- `EntrySanitizer`: `allowElement('img', [..., 'data-srcset'])` and `->withAttributeSanitizer(new ImageVersionsAttributeSanitizer())` in the constructor. Constructor signature unchanged. `srcset` stays disallowed.

- [ ] **Step 1: Write the failing tests**:
  - `testKeepsAValidImageVersionList`: `<img src="https://x.test/a.jpg" data-srcset="https://x.test/a-800.jpg 800w, https://x.test/a-1600.jpg 1600w">` → contains `data-srcset="https://x.test/a-800.jpg 800w, https://x.test/a-1600.jpg 1600w"`.
  - `testRebuildsAMixedVersionListFromItsHttpCandidates`: `data-srcset="javascript:alert(1) 800w, https://x.test/b.jpg 1600w, data:image/png;base64,AAAA 400w, /relative.jpg 1200w, http://x.test/c.jpg 2x, https://x.test/d.jpg"` → contains `data-srcset="https://x.test/b.jpg 1600w, http://x.test/c.jpg 2x"`, not `javascript:`, not `data:image`.
  - `testDropsAVersionListWithNothingUsable`: `data-srcset="javascript:alert(1) 800w, /relative.jpg 1200w"` → no `data-srcset`.
  - `testKeepsACommaBearingVersionWhole`: `data-srcset="https://cdn.test/w_800,c_limit,f_auto/a.jpg 800w"` → contains exactly that value.
  - `testStripsDataSrcsetFromOtherElements`: `<p data-srcset="https://x.test/a.jpg 800w">x</p><a href="https://x.test/" data-srcset="https://x.test/a.jpg 800w">y</a>` → no `data-srcset`.
  - `testStillStripsSrcsetFromAnImage` (pins the anti-goal): `<img src="https://x.test/a.jpg" srcset="https://x.test/a-800.jpg 800w">` → no ` srcset=`, `src="https://x.test/a.jpg"` kept.

- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Foundation/Sanitize/EntrySanitizerTest.php` → the keep/rebuild tests fail (`data-srcset` stripped today).

- [ ] **Step 3: Implement** the sanitizer class and the two `EntrySanitizer` config lines. Do not add a comment beyond what the existing class docblock already says, unless the `new` in the constructor would otherwise be "fixed" by a later reader — then one line: why it is built here.

- [ ] **Step 4: Run, expect PASS** — the sanitizer test, plus `php bin/phpunit tests/Service/Content/Reader/ArticleExtractor/ArticleExtractorTest.php` (uses the sanitizer); `composer cs`; phpstan on the three files.

- [ ] **Step 5: Commit** — `feat(#2710): let http(s) image versions cross the entry sanitizer`.

---

### Task 4: Reader view writes and resolves versions

**Files:**
- Modify: `backend/src/Service/Content/Reader/PageRepair/LazyImageSources.php`
- Modify: `backend/src/Service/Content/Reader/BodyCleaning/Model/BodyCleaningInputModel.php`
- Create: `backend/src/Service/Content/Reader/BodyCleaning/BodyCleaningStep/ImageVersionUrlResolver.php`
- Modify: `backend/src/Service/Content/Reader/ArticleExtractor/ArticleExtractor.php`
- Modify: `backend/config/services.yaml` (body-cleaning steps list, after `PastedTextBreakRestorer`)
- Modify: `backend/tests/Service/Content/Reader/ReaderBodyCleanerTest.php` (`steps()` gains the new step in the same position) and `backend/tests/Support/BodyCleaningInputs.php` (`withPageUrl(?string $pageUrl)`)
- Create: `backend/tests/Fixtures/reader/article-picture-versions.html` (copy of the fixture dir's `reader/article.html` shape — check where `fixture()` reads from — with the picture below and an `<img class="lazy-image" src="/img/b.jpg" data-srcset="/img/b-1200.jpg 1200w">`)
- Test: `backend/tests/Service/Content/Reader/PageRepair/LazyImageSourcesTest.php`, `backend/tests/Service/Content/Reader/BodyCleaning/BodyCleaningStep/ImageVersionUrlResolverTest.php`, `backend/tests/Service/Content/Reader/ArticleExtractor/ArticleExtractorTest.php`

**Interfaces:**
- Consumes: Task 2 `ImageVersions` (injected into `LazyImageSources` beside `PictureSources`, and into `ImageVersionUrlResolver`): `collectFor()/resolveAgainst()/writeInto()`.
- `LazyImageSources::resolveImage()` order: collect versions first (before `ensureUsableSource`, which reads `data-srcset` as a lazy attribute), then `ensureUsableSource` (unchanged), then `$this->imageVersions->writeInto()`, then `flattenEnclosingPicture()`. A removed image writes nothing.
- Produces: `BodyCleaningInputModel` gains `public ?string $pageUrl = null` as its last parameter; `ArticleExtractor::bodyCleaningInput()` passes `pageUrl: $articlePage->page->finalUrl`.
- Produces: `final readonly class ImageVersionUrlResolver implements BodyCleaningStepInterface` — `cleanIn(BodyCleaningPass $pass): void` rewrites each `img[data-srcset]` through `$this->imageVersions->resolveAgainst(Srcset::candidates(...), $pass->input->pageUrl)` and `writeInto()` (`ImageVersions` injected).

- [ ] **Step 1: Write the failing tests**
  - `LazyImageSourcesTest::testCarriesThePictureSourcesAsImageVersions`: the Task 2 picture HTML (`webp` 800w/1600w sources, `<img src="https://x.test/a.jpg" srcset="https://x.test/a-400.jpg 400w">`) → resulting `<img>` has `data-srcset` `'https://x.test/a-400.jpg 400w, https://x.test/a-800.webp 800w, https://x.test/a-1600.webp 1600w'`, the `<picture>` is gone, and `src` is `'https://x.test/a-1600.webp'` (what today's adoption already yields — assert it so a change to `src` shows).
  - `testReadsThePublishersDataSrcsetBeforeWritingVersions`: `<img data-srcset="https://x.test/a-400.jpg 400w, https://x.test/a-800.jpg 800w">` → `src` `'https://x.test/a-400.jpg'` (today's first-candidate rule), `data-srcset` `'https://x.test/a-400.jpg 400w, https://x.test/a-800.jpg 800w'`.
  - `testKeepsRelativeVersionsForTheBodyCleanerToResolve`: `<img src="/a.jpg" srcset="/a-800.jpg 800w">` → `data-srcset` `'/a-800.jpg 800w'`.
  - `testWritesNoVersionsForAnImageWithoutLists`: `<img src="https://x.test/a.jpg">` → no `data-srcset`.
  - Every existing `LazyImageSourcesTest` test passes unchanged (the `src` pin).
  - `ImageVersionUrlResolverTest::testResolvesRelativeVersionsAgainstThePage`: body `<img src="https://site.test/a.jpg" data-srcset="/a-800.jpg 800w, https://cdn.test/a-1600.jpg 1600w">`, input `BodyCleaningInputs::withPageUrl('https://site.test/post')` → `'https://site.test/a-800.jpg 800w, https://cdn.test/a-1600.jpg 1600w'`.
  - `testDropsRelativeVersionsWithoutAPageUrl`: `withPageUrl(null)` → `'https://cdn.test/a-1600.jpg 1600w'`; `testRemovesAListLeftEmpty`: only relative + null → no `data-srcset`.
  - `ArticleExtractorTest::testCarriesPictureVersionsResolvedAgainstThePage`: fixture above at `https://site.test/post` → `contentHtml` contains `data-srcset="https://site.test/img/a-800.webp 800w, https://site.test/img/a-1600.webp 1600w"` and no ` srcset=`.
  - `ArticleExtractorTest::testALazyClassImageKeepsTheSrcTheRepairsSettled` (readability's `fixLazyImages` copies attributes of a `lazy`-classed image): the `lazy-image` `<img>` keeps `src="https://site.test/img/b.jpg"` and carries `data-srcset="https://site.test/img/b-1200.jpg 1200w"`.

- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Content/Reader/PageRepair/LazyImageSourcesTest.php tests/Service/Content/Reader/BodyCleaning/BodyCleaningStep/ImageVersionUrlResolverTest.php tests/Service/Content/Reader/ArticleExtractor/ArticleExtractorTest.php`.

- [ ] **Step 3: Implement** the four source changes and the wiring. Fix the `LazyImageSources` class docblock where it says `EntrySanitizer` keeps none of those attributes (it now keeps `data-srcset` on `img`). If `services.yaml` order is pinned by a test (grep `BodyCleaningStep` under `tests/`), update it there too.

- [ ] **Step 4: Run, expect PASS** — the three test files plus `tests/Service/Content/Reader/ReaderBodyCleanerTest.php` and `tests/Service/Content/Reader/Slideshow/Model/SlideshowModelExtractionTest.php`; `composer cs`; phpstan on the changed files; `bin/console lint:container`.

- [ ] **Step 5: Commit** — `feat(#2710): carry picture and srcset versions through the reader view`.

---

### Task 5: Ingestion carries feed versions

**Files:**
- Create: `backend/src/Service/Ingestion/Ingest/FeedBodyImageVersions.php`
- Modify: `backend/src/Service/Ingestion/Ingest/Factory/IngestedEntryFactory.php` (`completeText()`)
- Test: `backend/tests/Service/Ingestion/Ingest/FeedBodyImageVersionsTest.php`, `backend/tests/Service/Ingestion/Ingest/Factory/IngestedEntryFactoryTest.php`

**Interfaces:**
- Consumes: Task 2, `HtmlDocumentParser::parseFragment()`.
- Produces: `final readonly class FeedBodyImageVersions` (`__construct(private ImageVersions $imageVersions)`), `addTo(?string $contentHtml, ?string $baseUrl): ?string` — null stays null; a body that does not contain `srcset` (case-insensitive substring; every input attribute name contains it) comes back as the identical string; otherwise parse the fragment, for each `<img>` `writeInto(resolveAgainst(collectFor()), $baseUrl)`, return `body->innerHTML`. `src` is never touched.
- `IngestedEntryFactory` gets `private FeedBodyImageVersions $feedBodyImageVersions` injected; `completeText()` sanitises `$this->feedBodyImageVersions->addTo($parsed->contentHtml, $entry->getUrl())`.

- [ ] **Step 1: Write the failing tests**
  - `FeedBodyImageVersionsTest::testReturnsABodyWithoutListsUnchanged`: `'<p>A &amp; B</p><img src="a.jpg">'` → `assertSame` the input; `testKeepsNull`.
  - `testWritesResolvedVersionsAndLeavesTheSrc`: `'<img src="https://example.com/a.jpg" srcset="https://example.com/a-800.jpg 800w, /a-1600.jpg 1600w">'`, base `'https://example.com/post'` → contains `src="https://example.com/a.jpg"` and `data-srcset="https://example.com/a-800.jpg 800w, https://example.com/a-1600.jpg 1600w"`.
  - `testReadsAFeedPicture`: `<picture><source type="image/avif" srcset="https://example.com/a.avif 1200w"><img src="https://example.com/a.jpg"></picture>` → `data-srcset="https://example.com/a.avif 1200w"`, `src` unchanged.
  - `testDropsRelativeVersionsWithoutAnEntryUrl`: base null, `srcset="/a-800.jpg 800w"` → no `data-srcset`.
  - `IngestedEntryFactoryTest::testKeepsTheFeedSrcAndCarriesItsSrcsetAsVersions`: item url `'https://example.com/post'`, `contentHtml` `'<p>Body</p><img src="https://example.com/a.jpg" srcset="https://example.com/a-800.jpg 800w, /a-1600.jpg 1600w">'` → stored content contains `src="https://example.com/a.jpg"`, `data-srcset="https://example.com/a-800.jpg 800w, https://example.com/a-1600.jpg 1600w"` and not ` srcset=`.

- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Ingestion/Ingest/FeedBodyImageVersionsTest.php tests/Service/Ingestion/Ingest/Factory/IngestedEntryFactoryTest.php`.

- [ ] **Step 3: Implement** `addTo()` and the one-line factory change.

- [ ] **Step 4: Run, expect PASS** — the two files plus `tests/Service/Ingestion/Ingest/EntryIngestorTest.php`; `composer cs`; phpstan on the changed files; `composer tramp` is not run here (Task 13), but keep `$baseUrl` read where it is passed.

- [ ] **Step 5: Commit** — `feat(#2710): carry feed image versions into stored entries`.

---

### Task 6: `ImageLightbox` — the PhotoSwipe wrapper

**Files:**
- Modify: `frontend/package.json`, `frontend/package-lock.json` — `docker compose exec -T frontend npm install photoswipe@^5.4.4` (then confirm `"photoswipe": "^5.4.4"` in `dependencies`; also run `npm install` natively if the native `node_modules` is used by `npm run build`)
- Create: `frontend/src/app/shared/lightbox/lightbox-slide.ts`, `photoswipe-loader.ts`, `caption-placement.ts`, `image-lightbox.service.ts`
- Test: `frontend/src/app/shared/lightbox/caption-placement.spec.ts`, `image-lightbox.service.spec.ts`

**Interfaces:**
- Produces (`lightbox-slide.ts`):
  ```ts
  export type LightboxCaption = string | DocumentFragment;
  export interface LightboxSlide {
    readonly src: string | Blob;          // Blob = image-proxy bytes; the service makes and revokes the object URL
    readonly srcset: string | null;
    readonly width: number;
    readonly height: number;
    readonly sizeKnown: boolean;          // false = placeholder size, corrected once PhotoSwipe loads it
    readonly alt: string;
    readonly caption: LightboxCaption | null;
    readonly origin: HTMLElement | null;  // the inline picture; focus returns here
  }
  export interface LightboxGallery { readonly slides: readonly LightboxSlide[]; readonly index: number; }
  export interface LightboxSession { close(): void; }
  ```
- Produces: `PHOTOSWIPE_LOADER: InjectionToken<() => Promise<typeof PhotoSwipe>>`, `providedIn: 'root'`, factory `() => () => import('photoswipe').then((module) => module.default)` (type-only import of `photoswipe` elsewhere).
- Produces: `placeCaption(view: CaptionView): CaptionPlacement` with `CaptionView { imageBottom: number; viewportHeight: number; captionHeight: number; zoomedPastFit: boolean }` and `CaptionPlacement = { kind: 'below'; top: number } | { kind: 'overlay' } | { kind: 'hidden' }`.
- Produces: `@Injectable({ providedIn: 'root' }) class ImageLightbox { open(gallery: LightboxGallery): Promise<LightboxSession> }`.
  - First call awaits the loader; later calls reuse the constructor. An open lightbox is closed before the next opens; a superseded session's `close()` does nothing.
  - Options: Global Constraints set, plus `dataSource` mapped `{ src, srcset (omitted when null), width, height, alt }`, `index`, titles from Transloco `lightbox.close|zoom|previous|next`, `errorMsg` from `lightbox.loadFailed`, `arrowPrevSVG`/`arrowNextSVG`/`closeSVG`/`zoomSVG` as `<span class="material-symbols-outlined" aria-hidden="true">chevron_left|chevron_right|close|zoom_in</span>`.
  - `uiRegister`: a `position` element (bar, order 5) with text `lightbox.position` (`{{current}} / {{total}}`) and `aria-label` `lightbox.positionLabel`, updated on `change`; a `caption` element (`appendTo: 'root'`, class `app-lightbox-caption`) filled from the current slide's caption (string → text, fragment → cloned nodes), positioned with `placeCaption()` from `pswp.currSlide.content.element.getBoundingClientRect().bottom`, `window.innerHeight`, its own `offsetHeight` and `currSlide.currZoomLevel > currSlide.zoomLevels.initial`, on `change`, `zoomPanUpdate`, `resize` and `loadComplete`; it sets `style.top` for `below` and toggles classes `overlay`/`hidden`.
  - `loadComplete` for a slide with `sizeKnown: false`, once per slide: with no `srcset` take the loaded element's `naturalWidth × naturalHeight`; with a `srcset` keep `width` and set `height = round(width × naturalHeight / naturalWidth)`; write into `pswp.options.dataSource[index]` and call `pswp.refreshSlideContent(index)`.
  - Blob sources: `URL.createObjectURL` on open, `URL.revokeObjectURL` on `destroy`.
  - On `destroy`: focus `gallery.slides[gallery.index].origin` with `{ preventScroll: true }`.

- [ ] **Step 1: Write the failing tests**
  - `caption-placement.spec.ts`: `places the caption right under the image` (`{imageBottom: 500, viewportHeight: 800, captionHeight: 60, zoomedPastFit: false}` → `{kind: 'below', top: 500}`); `still fits when it ends at the viewport edge` (740 + 60 = 800 → below at 740); `lays it over the bottom when there is no room` (760 → `{kind: 'overlay'}`); `hides it while zoomed past fit` (`zoomedPastFit: true` → `{kind: 'hidden'}`).
  - `image-lightbox.service.spec.ts`, with `PHOTOSWIPE_LOADER` overridden by a `jest.fn` resolving a fake class that records `options`, `on()` handlers, `init()`, `close()`, `refreshSlideContent()`, and exposes `ui.registerElement` capture; `provideTranslocoTesting()` for labels:
    - `loads PhotoSwipe only on the first open` (loader not called after construction; called once after two opens).
    - `hands PhotoSwipe the slides with loop and the stock counter off`: slide `{src: 'https://x.test/a.jpg', srcset: 'https://x.test/a-800.jpg 800w', width: 1600, height: 900, alt: 'A cat', ...}`, index 1 of 2 → `options.dataSource[0]` equals `{src: 'https://x.test/a.jpg', srcset: 'https://x.test/a-800.jpg 800w', width: 1600, height: 900, alt: 'A cat'}`, `index: 1`, `loop: false`, `counter: false`, `wheelToZoom: true`, `returnFocus: false`.
    - `labels its controls in the active language`: `closeTitle: 'Close'`, `arrowPrevTitle: 'Previous picture'`, `arrowNextTitle: 'Next picture'`, `zoomTitle: 'Zoom'` (en).
    - `shows the position as current / total`: after `change` to index 1 of 2 the position element reads `2 / 2` and its `aria-label` is `Picture 2 of 2`.
    - `opening a second gallery closes the first`; `a superseded session closes nothing`.
    - `turns proxy bytes into an object URL and revokes it on destroy` (spy `URL.createObjectURL` → `'blob:x'`; `dataSource[0].src === 'blob:x'`; `destroy` → `revokeObjectURL('blob:x')`).
    - `corrects a placeholder size once the slide loads`: slide `{sizeKnown: false, srcset: null, width: 800, height: 600}`, `loadComplete` with `content.element` `naturalWidth 1600, naturalHeight 900`, index 0 → dataSource `width 1600, height 900`, `refreshSlideContent(0)` once; a second `loadComplete` does not refresh again; with `srcset` and `width: 2000` → `height 1125`.
    - `returns focus to the opening picture on destroy` (origin `<img tabindex="0">` in the document → `document.activeElement` after `destroy`).
    - `renders a fragment caption with its link kept`: caption fragment `<a href="https://x.test/">Credit</a>` → caption element contains an `a[href="https://x.test/"]`.

- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/shared/lightbox`.

- [ ] **Step 3: Implement** the four files. Read `node_modules/photoswipe/dist/types/` for the exact event payloads (`loadComplete` → `{ content, slide }`) and the `uiRegister`/`registerElement` signature; keep the service methods short (extract the caption and position registration into private methods or functions in `caption-placement.ts`' sibling if it grows).

- [ ] **Step 4: Run, expect PASS** — same command; `docker compose exec -T frontend npx eslint src/app/shared/lightbox`.

- [ ] **Step 5: Commit** — `feat(#2710): add the photoswipe image lightbox service`.

---

### Task 7: The look — token, stylesheet, overrides, labels, docs

**Files:**
- Modify: `frontend/src/app/theme/tokens.scss` — `--lightbox-scrim: rgb(0 0 0 / 92%);` next to `--media-scrim`
- Create: `frontend/src/styles/_lightbox.scss`; Modify: `frontend/src/styles.scss` (`@use 'photoswipe/dist/photoswipe.css';` beside the CDK overlay `@use`, and `@use './styles/lightbox';`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (top-level `lightbox` object)
- Modify: `docs/design-language.md` — a `### Lightbox (#2710)` section after `### Overlay`, and `--lightbox-scrim` under "Media scrim"
- Test: `frontend/src/app/core/i18n/i18n-dictionaries.spec.ts` (existing; parity)

**Interfaces:**
- Consumes: classes from Task 6 (`.app-lightbox` main class, `.app-lightbox-caption` with `.overlay`/`.hidden`, position element).
- Produces: global `.lightbox-picture { cursor: zoom-in; }` used by Tasks 9–11.
- Strings (exact):

  | key | en | de | fr | es |
  |---|---|---|---|---|
  | `close` | Close | Schließen | Fermer | Cerrar |
  | `previous` | Previous picture | Vorheriges Bild | Image précédente | Imagen anterior |
  | `next` | Next picture | Nächstes Bild | Image suivante | Imagen siguiente |
  | `zoom` | Zoom | Zoomen | Zoomer | Ampliar |
  | `enlarge` | Enlarge image | Bild vergrößern | Agrandir l'image | Ampliar imagen |
  | `position` | {{current}} / {{total}} | {{current}} / {{total}} | {{current}} / {{total}} | {{current}} / {{total}} |
  | `positionLabel` | Picture {{current}} of {{total}} | Bild {{current}} von {{total}} | Image {{current}} sur {{total}} | Imagen {{current}} de {{total}} |
  | `loadFailed` | The picture could not be loaded. | Das Bild konnte nicht geladen werden. | Impossible de charger l'image. | No se pudo cargar la imagen. |

- Overrides in `_lightbox.scss` (tokens only): `.app-lightbox` sets `--pswp-bg: var(--lightbox-scrim)`; arrows vertically centred on the edges as round buttons on `--media-scrim` with `--on-media-scrim` glyphs at the app's icon size; arrows hidden on a single picture and on the first/last (check in `node_modules/photoswipe/dist/photoswipe.esm.js` which attribute or class PhotoSwipe sets on an edge arrow with `loop: false`, and hide that state); close top right; position top left; caption: centred under the image, max width of the image column, `--on-media-scrim` text, `max-height` three lines with `overflow-y: auto`, `.overlay` pins it to the viewport bottom over a `--media-scrim-strong` → transparent gradient, `.hidden` hides it.

- [ ] **Step 1: Add the four dictionaries' keys**, then run `docker compose exec -T frontend npx jest src/app/core/i18n/i18n-dictionaries.spec.ts` → PASS (it fails if a locale misses one).
- [ ] **Step 2: Add token, stylesheet and overrides**; run `docker compose exec -T frontend npx stylelint src/styles/_lightbox.scss src/app/theme/tokens.scss src/styles.scss` → no findings.
- [ ] **Step 3: Write the design-language section**: what opens the lightbox (body pictures marked `.lightbox-picture`, the lead image, article-view post media), the scrim token, caption rules, arrow/close/counter placement, and that the stylesheet is global.
- [ ] **Step 4: Commit** — `feat(#2710): style and label the image lightbox`.

---

### Task 8: Which body images are pictures, and how each becomes a slide

**Files:**
- Modify: `frontend/src/app/shared/proxied-image/image-proxy.service.ts`
- Create: `frontend/src/app/reader/article/lightbox/article-pictures.ts`, `picture-slide.ts`
- Test: `frontend/src/app/shared/proxied-image/image-proxy.service.spec.ts`, `frontend/src/app/reader/article/lightbox/article-pictures.spec.ts`, `picture-slide.spec.ts`

**Interfaces:**
- Produces: `ImageProxyService.recoveredBytes(image: HTMLImageElement): Blob | null` — the bytes `recover()` swapped in, kept in a `WeakMap` (the object URL itself is revoked on load, so a second `<img>` cannot reuse it).
- Produces (`article-pictures.ts`):
  - `LIGHTBOX_PICTURE = 'lightbox-picture'`
  - `isImageFileLink(anchor: HTMLAnchorElement): boolean` — extension rule from Global Constraints on the URL path.
  - `canEnlarge(image: HTMLImageElement): boolean` — has a `src` attribute, not `isInIsland()`, and its closest `a[href]` is absent or `isImageFileLink`.
  - `isLightboxPicture(image: HTMLImageElement): boolean` — `canEnlarge` and (a slideshow slide `.reader-slideshow li img`, or not loaded yet — `!complete || naturalWidth === 0` — or carries `reader-fill`).
  - `collectArticlePictures(host: HTMLElement): HTMLImageElement[]` — document order.
- Produces (`picture-slide.ts`, each returns `LightboxSlide`):
  - `bodyPictureSlide(image: HTMLImageElement, context: SlideContext): LightboxSlide`, `SlideContext { columnWidth: number; proxiedBytes: Blob | null }`:
    - `src`: `proxiedBytes` if any; else the linked image file when the image sits in an `isImageFileLink` anchor and has no `data-srcset`; else `image.src`.
    - `srcset`: trimmed `data-srcset`, or null (always null when proxied).
    - aspect: `naturalWidth/naturalHeight` when loaded, else the `width`/`height` attributes, else 4:3. `width`: `widestCandidateWidth(srcset)` ?? (loaded ? `naturalWidth` : attribute width ?? `columnWidth`); `height = round(width / aspect)`.
    - `sizeKnown`: loaded and the src is not the linked file.
    - `alt`: `image.alt`; `caption`: `pictureCaption(image)`; `origin`: `image`.
  - `leadSlide(image: HTMLImageElement, versions: readonly ImageRenditionDto[], proxiedBytes: Blob | null): LightboxSlide` — `srcset` `renditionSrcset(versions)` (from `reader/list/preview-image.ts`) unless proxied; `width` `widestRenditionWidth(versions)` ?? `naturalWidth` ?? attribute width; caption null.
  - `postMediumSlide(image: HTMLImageElement, medium: EntryMediumDto, proxiedBytes: Blob | null): LightboxSlide` — `src` `medium.url` (or bytes), `srcset` null, `width`/`height` the medium's when both are declared (`sizeKnown: true`), else the loaded natural size, else a 4:3 placeholder at the image's rendered width (`sizeKnown: false`); `alt` and `caption` from `medium.alt` (caption null when empty).
  - `widestCandidateWidth(srcset: string | null): number | null` — the largest `Nw` descriptor.
  - `pictureCaption(image: HTMLImageElement): LightboxCaption | null` — in a slideshow `li`: a clone of the `li`'s caption element (its `p` or `a` child, link kept), else the text of the slideshow `figure > figcaption`; otherwise the enclosing `figure`'s `figcaption` child nodes as a fragment; else a non-empty `title`; else null. Never `alt`.

- [ ] **Step 1: Write the failing tests** (build DOM with `document.createElement`/`innerHTML`; stub `naturalWidth`/`naturalHeight`/`complete` with `Object.defineProperty`):
  - proxy spec: `keeps the bytes of a recovered image` (after a successful `recover`, `recoveredBytes(img)` is the fetched Blob); `keeps nothing for a failed recovery`.
  - `article-pictures.spec.ts`: `picks a loaded picture marked to fill the column`; `skips a loaded picture that stays small` (loaded, no `reader-fill`); `keeps a picture that has not loaded yet`; `picks every slideshow slide, filled or not`; `skips a picture that links to a page` (`<a href="https://x.test/story"><img ...></a>`); `takes a picture linked to its image file` (`href="https://x.test/big.JPG?w=2"`); `skips a picture inside an island`; `skips an image without a src`; `collects in document order`.
  - `picture-slide.spec.ts`:
    - `sizes a loaded picture from its widest version`: natural 800×450, `data-srcset="https://x.test/a-800.jpg 800w, https://x.test/a-2000.jpg 2000w"` → `{width: 2000, height: 1125, srcset: <that list>, sizeKnown: true}`.
    - `falls back to the natural width without versions`: natural 800×600 → `{width: 800, height: 600, srcset: null}`.
    - `gives an unloaded picture a placeholder from its attributes`: `width="1200" height="800"`, not loaded, column 700 → `{width: 1200, height: 800, sizeKnown: false}`; without attributes → `{width: 700, height: 525}`.
    - `opens the linked image file when there are no versions`: `<a href="https://x.test/big.jpg"><img src="https://x.test/small.jpg"></a>` → `src: 'https://x.test/big.jpg'`, `sizeKnown: false`; `lets the versions win over the linked file`: same with `data-srcset` → `src: 'https://x.test/small.jpg'`, srcset kept.
    - `opens a proxied picture from its recovered bytes without versions`: bytes Blob given → `src` is that Blob, `srcset: null`.
    - captions: `takes the figure's figcaption`; `takes the title without a figcaption`; `never shows the alt`; `takes a slideshow slide's own caption with its link`; `falls back to the slideshow title`.
    - `leadSlide`: renditions `[{url: 'https://x.test/l-800.jpg', width: 800}, {url: 'https://x.test/l-1600.jpg', width: 1600}]`, natural 800×400 → `{srcset: 'https://x.test/l-800.jpg 800w, https://x.test/l-1600.jpg 1600w', width: 1600, height: 800, caption: null}`; no renditions → `srcset: null`, width natural.
    - `postMediumSlide`: medium `{url: 'https://x.test/p.jpg', kind: 'image', width: 1200, height: 900, alt: 'Two donkeys'}` → `{src: 'https://x.test/p.jpg', width: 1200, height: 900, sizeKnown: true, alt: 'Two donkeys', caption: 'Two donkeys'}`; without declared size and unloaded → `sizeKnown: false`, 4:3; empty alt → `caption: null`.

- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/article/lightbox src/app/shared/proxied-image/image-proxy.service.spec.ts`.
- [ ] **Step 3: Implement** the three files (`max-params` is 3: use the `SlideContext` object as specified).
- [ ] **Step 4: Run, expect PASS** — same command.
- [ ] **Step 5: Commit** — `feat(#2710): turn article pictures into lightbox slides`.

---

### Task 9: Article lightbox — body pictures open their gallery

**Files:**
- Create: `frontend/src/app/reader/article/lightbox/article-lightbox.service.ts`
- Create: `frontend/src/app/reader/article/article-content/article-body-pictures.ts`
- Modify: `frontend/src/app/reader/article/article-content/article-body.service.ts` (construct `ArticleBodyPictures`; `mount(host)` in `render()` inside `zone.run` beside `slideshows.mount`, after `decorateArticle` so `reader-fill` is set first; `release()` in `releaseRender()`)
- Modify: `frontend/src/app/reader/article/article-page/provide-article-page.ts` (add `ArticleLightbox`)
- Test: `frontend/src/app/reader/article/lightbox/article-lightbox.service.spec.ts`, `frontend/src/app/reader/article/article-content/article-body-pictures.spec.ts`, `frontend/src/app/reader/article/article-content/article-body.service.spec.ts` (provide `ArticleLightbox`), plus any spec that builds `ArticleBody`/`ArticleContentComponent` and now needs the provider

**Interfaces:**
- Consumes: Task 6 `ImageLightbox.open()`, Task 8 helpers, `ImageProxyService.recoveredBytes()`.
- Produces: `@Injectable() class ArticleLightbox` (one per article view, from `provideArticlePage`):
  - `showLead(image: HTMLImageElement | null, versions: readonly ImageRenditionDto[]): void`
  - `showBody(host: HTMLElement): void`; `forgetBody(host: HTMLElement): void` — forgets it and closes the article gallery if open.
  - `openArticleAt(picture: HTMLImageElement): Promise<void>` — gallery = lead (when shown and still connected) then `collectArticlePictures(host)`; index of `picture`; slides via `leadSlide`/`bodyPictureSlide` with `columnWidth: host.clientWidth`.
  - `openPostMedia(images: readonly HTMLImageElement[], media: readonly EntryMediumDto[], index: number): Promise<void>` — its own gallery of `postMediumSlide`s.
  - Keeps the last `LightboxSession`; closes it on `DestroyRef`.
- Produces: `class ArticleBodyPictures { constructor(lightbox: ArticleLightbox, enlargeLabel: () => string); mount(host: HTMLElement): void; release(): void }`:
  - mount: `showBody(host)`; every `canEnlarge` image that `isLightboxPicture` gets class `lightbox-picture`, `tabindex="0"`, `role="button"`, `aria-label` = `enlargeLabel()` (`lightbox.enlarge`); an image not loaded yet is re-checked on its `load` and unmarked if it proved small.
  - one delegated `click` and `keydown` listener on `host`: a marked image → `preventDefault()` (cancels an image-file link too) and `openArticleAt(image)`; `Enter` and `Space` the same.
  - release: remove the listeners, `forgetBody(host)`.

- [ ] **Step 1: Write the failing tests**
  - `article-lightbox.service.spec.ts` (fake `ImageLightbox` recording galleries and returning sessions with a `close` spy):
    - `opens the body gallery at the clicked picture with the lead first`: lead shown + two body pictures, open the second body picture → `slides.length === 3`, `index === 2`, `slides[0].caption === null`.
    - `opens at the body picture without a lead` → index 1 of 2.
    - `opens a post-media block as its own gallery`: two images/media, index 1 → gallery of two `postMediumSlide`s, index 1.
    - `closes the open lightbox when the body is forgotten`; `closes it when the article view goes` (destroy the injector).
  - `article-body-pictures.spec.ts`:
    - `marks a picture that fills the column` (class, `tabindex="0"`, `role="button"`, `aria-label="Enlarge image"`); `leaves a loaded small picture unmarked`; `unmarks a picture that proves small once it loads`.
    - `opens at the clicked picture and cancels the default` (`event.defaultPrevented` true, `openArticleAt` called with that image); `cancels a link to the image file`.
    - `leaves a picture that links to a page alone`: click on `<a href="https://x.test/story"><img></a>` → `defaultPrevented` false, `openArticleAt` not called.
    - `opens on Enter and on Space`.
    - `stops listening once released` (click after `release()` opens nothing; `forgetBody` called with host).
  - `article-body.service.spec.ts`: `closes the open lightbox when the body re-renders` — change `html`, flush; `forgetBody` was called with the old host (spy on the provided `ArticleLightbox`).

- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/article/lightbox src/app/reader/article/article-content`.
- [ ] **Step 3: Implement** the service, the mount class, the `ArticleBody` and `provideArticlePage` changes; fix the specs that build `ArticleBody` or `ArticleContentComponent` by providing `ArticleLightbox` (or a fake).
- [ ] **Step 4: Run, expect PASS** — same command plus `src/app/reader/article/reader-view src/app/reader/article/link-reader src/app/reader/article/article-page`.
- [ ] **Step 5: Commit** — `feat(#2710): open article body pictures in the lightbox`.

---

### Task 10: The lead image is slide 0, with the entry's renditions

**Files:**
- Modify: `frontend/src/app/reader/article/article-page/article-page-source.ts` — `readonly leadVersions: Signal<readonly ImageRenditionDto[]>;`
- Modify: `frontend/src/app/reader/article/reader-view/entry-article-page.ts` — `lead()?.url === entry().imageUrl ? entry().imageRenditions ?? [] : []`
- Modify: `frontend/src/app/reader/article/link-reader/link-article-source.service.ts` — `signal<readonly ImageRenditionDto[]>([]).asReadonly()`
- Modify: `frontend/src/app/reader/article/article-page/article-page.component.{ts,html}` — `#leadImage` on `img.lead-image`, plus `class="lead-image lightbox-picture"`, `tabindex="0"`, `role="button"`, `[attr.aria-label]="'lightbox.enlarge' | transloco"`, `(click)`/`(keydown.enter)`/`(keydown.space)` → `enlargeLead($event)`; an effect calls `lightbox.showLead(leadImage()?.nativeElement ?? null, source.leadVersions())`.
- Test: `frontend/src/app/reader/article/reader-view/entry-article-page.spec.ts` (create if absent, else extend), `frontend/src/app/reader/article/article-page/article-page.component.spec.ts`, and every fake `ArticlePageSource` in specs (add `leadVersions`)

**Interfaces:**
- Consumes: Task 9 `ArticleLightbox.showLead()` / `openArticleAt()`.
- Produces: `protected enlargeLead(event: Event): void` — `preventDefault()`, `openArticleAt(event.target as HTMLImageElement)`.

- [ ] **Step 1: Write the failing tests**
  - `entry-article-page`: `offers the entry's renditions for its own lead image` (hero url equals `entry.imageUrl`, renditions `[{url: 'https://x.test/l-800.jpg', width: 800}]` → `leadVersions()` equals them); `offers none for another lead image` → `[]`.
  - `article-page.component`: `registers the lead image with its versions` (spy `showLead` called with the `img.lead-image` element and the versions); `opens the lightbox from the lead image` (click → `openArticleAt` with that element); `opens it on Enter`.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/article/reader-view/entry-article-page.spec.ts src/app/reader/article/article-page`.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS** — same plus `src/app/reader/article/link-reader`.
- [ ] **Step 5: Commit** — `feat(#2710): open the lead image as the gallery's first picture`.

---

### Task 11: Post media opens its gallery in the article view only

**Files:**
- Modify: `frontend/src/app/reader/media/post-media/post-media.component.{ts,html}`
- Test: `frontend/src/app/reader/media/post-media/post-media.component.spec.ts`

**Interfaces:**
- Consumes: Task 9 `ArticleLightbox.openPostMedia()`.
- Mechanism (decided): `private readonly lightbox = inject(ArticleLightbox, { optional: true })`. `ArticleLightbox` exists only under `provideArticlePage` (reader-view, link-reader), which is the ancestor injector of reader-view's post media, quoted posts, thread replies and comments; the list/magazine blocks have none. This needs no input threaded through `quoted-post` (shared by `entry-quoting` and the article) and no template change in seven call sites.
- Produces: `protected readonly enlarges = this.lightbox !== null`; the still `<img class="item">` gets `[class.lightbox-picture]="enlarges"`, `[attr.tabindex]="enlarges ? 0 : null"`, `[attr.role]="enlarges ? 'button' : null"`, `[attr.aria-label]` (`lightbox.enlarge` when enlarges), and `(click)`/`(keydown.enter)`/`(keydown.space)` → `enlarge($event, medium)`.
- Produces: `protected enlarge(event: Event, medium: EntryMediumDto): void` — returns at once without a lightbox (the event propagates, so a list card still opens the article); otherwise `stopPropagation()`, `preventDefault()`, and `openPostMedia(stills, stillMedia, index)` where `stillMedia` = `media()` filtered to `kind === 'image' && !isGif`, `stills` = the host's `img.lightbox-picture` elements in order, `index` = position of `medium` in `stillMedia`.

- [ ] **Step 1: Write the failing tests** (the spec already hosts `<app-post-media>`; add a variant host component providing a fake `ArticleLightbox`, and a parent with a `(click)` spy):
  - `opens its block's stills at the clicked one in the article view`: media `[image A, gif, video, image B]` → clicking B calls `openPostMedia` with two images, `[A, B]`, index 1.
  - `keeps the click from the card underneath` (parent click spy not called) and `opens on Enter`.
  - `marks article-view stills as buttons` (`role="button"`, `tabindex="0"`, `aria-label="Enlarge image"`); `leaves GIFs and videos alone`.
  - `does nothing outside the article view` (negative, no provider): clicking an image → parent click spy called once, no `role`/`tabindex` on the image.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/media/post-media`.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS** — same plus `src/app/reader/list/magazine/blocks src/app/reader/quoted-post src/app/reader/article/entry-comments src/app/reader/article/thread-replies`.
- [ ] **Step 5: Commit** — `feat(#2710): open social post images in the lightbox in the article view`.

---

### Task 12: Playwright smoke

**Files:**
- Create: `frontend/e2e/image-lightbox.spec.ts`

**Interfaces:**
- Consumes: `signInWithLayout`, `entryWire`, `stubOneArticle` (`e2e/support/*`); the `stubEntries` pattern from `e2e/magazine-kicker-one-line.spec.ts` for the list case. The spec owns its data: images are `data:image/svg+xml` SVGs (as `body-islands.spec.ts` builds them), 1200×800 for pictures and 40×40 for an icon.

- [ ] **Step 1: Write the smoke** (desktop viewport 1280×800, `layout: 'list'` for the article tests):
  - Body: `<figure><img alt="" src="<svg 1200×800 red>"><figcaption>First caption</figcaption></figure><p>Text</p><img alt="" title="Second title" src="<svg 1200×800 blue>"><p><img alt="" src="<svg 40×40>"></p>`.
  - `opens a picture with its caption below it`: click the first body image → `.pswp` visible, position reads `1 / 2`, `.app-lightbox-caption` has text `First caption` and its top ≥ the bottom of `.pswp__img` of the current slide (bounding boxes).
  - `steps with next and previous`: next button → `2 / 2`, caption `Second title`, next arrow hidden; previous → `1 / 2`.
  - `Escape closes and focus returns to the picture`: `Escape` → `.pswp` gone; the first body image is focused (`toBeFocused()`).
  - `a post image in the magazine opens the article, not the lightbox` (negative): `signInWithLayout(page, 'magazine')`, stub one entry with `share: 'media'` and `media: [{url: <svg 1200×800>, kind: 'image', width: 1200, height: 800}]` (check `entry-media` renders it — `entryWire` overrides), click the image → no `.pswp`, `app-reader-view` becomes visible.
- [ ] **Step 2: Run** — with the Docker stack up, from the checkout that runs it: `cd frontend && npx playwright test e2e/image-lightbox.spec.ts` → 4 passed. Fix anything red before committing (failing e2e is fixed, never waved off).
- [ ] **Step 3: Commit** — `test(#2710): smoke the image lightbox`.

---

### Task 13: Full gates and live check (once, before the PR)

**Files:** none new; fixes go into the file a gate names.

- [ ] **Step 1: Run the gate set concurrently** (Jest never alongside the backend test legs; the native SQLite leg never alongside infection):
  - Backend (`backend/`): `composer cs`, `bin/console cache:warmup && composer stan`, `composer md` (every touched `src` file clean), `composer tramp` (print `composer show phptramp/phptramp` first), `php bin/phpunit`, `docker compose exec php composer test:parallel`, then `composer infection:diff`.
  - PhpStorm inspections (`mcp__phpstorm__lint_files`) on every changed PHP file: no ERROR or WARNING.
  - Frontend: `docker compose exec -T frontend npm run check`, then `cd frontend && npm run build` (catches template errors `check` misses; confirm PhotoSwipe is a lazy chunk, not in `main`).
  - Expected: all green. A red gate: fix, rerun that gate and the tests covering the fix only.
- [ ] **Step 2: Scan the dev log** — `ls -t backend/var/log/dev-*.log | head -1 | xargs tail -n 200 | jq 'select(.level_name != "DEBUG" and .level_name != "INFO")'` → no new deprecations or errors from this branch.
- [ ] **Step 3: Live check on desktop** (http://localhost:4200, built-in browser): a reader-view article with a `<picture>` (inspect `data-srcset` in the DOM and the inline `src` unchanged), a feed-content article with `srcset`, a link-reader article; open, zoom with wheel/trackpad, pan, prev/next, caption under the image and over the bottom for a tall image, a slideshow slide with its own caption, a post image in the article view, a post image in the magazine (opens the article), Reader/Original toggle while open (closes).
- [ ] **Step 4: Live check on the iPhone** (safaridriver, per the live-check memory): pinch-zoom, double-tap, swipe, caption placement in portrait and landscape, the srcset choice (Network: the fetched version fits the screen × DPR).
- [ ] **Step 5:** Hand over to `superpowers:finishing-a-development-branch`; the PR body says `Closes #2710`.
