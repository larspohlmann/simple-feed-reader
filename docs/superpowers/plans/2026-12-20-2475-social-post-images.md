# Images in Social Posts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Attach images (PR 1) and animated GIFs (PR 2) to new posts, replies and quotes on Bluesky and Mastodon from the composer.

**Architecture:** The client stages each image on our server (`POST /api/social/media`, raw bytes or `{url}`) and gets an id; the JSON publish request lists `media: [{id, altText}]`. `PostWriting` resolves the ids to the user's staged media and puts them on `PublicationModel::withMedia()`. Each network writer checks its media limits, fits every image to its caps with GD, uploads it once per account (reference cached), and builds its wire format.

**Tech Stack:** Symfony 8.1 (cache pools, rate limiter, http-client, mime `FormDataPart`, clock), PHP 8.5 GD + exif, Angular 22 signals, Jest in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-20-2475-social-post-images-design.md`

## Global Constraints

- Branch `feature/2475-images-in-social-posts`; commits `type(#2475): lower-case summary`; no Claude attribution.
- Accepted types (by magic bytes, never the header): `image/jpeg`, `image/png`, `image/webp`, `image/gif`.
- Staging caps: 20,000,000 bytes and 50,000,000 pixels per file; staged media lives 24 h, owner-bound.
- Bluesky: 4 images, 2,000,000 bytes per blob, no pixel cap, no alt-text limit, `aspectRatio` from stored width/height.
- Mastodon: limits from `/api/v2/instance` (`statuses.max_media_attachments`, `media_attachments.image_size_limit`, `image_matrix_limit`, `supported_mime_types`, `description_limit`); fallbacks 4, 16,777,216 bytes, 33,177,600 pixels, the four types above, 1500.
- Mastodon instance configuration cached about 1 h per instance, as a decorator over the uncached reader behind one interface.
- No images on link posts, on Lemmy, or on Mastodon quotes. A lane that cannot post its images fails; the text never goes out without them.
- Rate limiter `social_media_upload`: sliding window, 60 per hour, per user.
- Async processing (PR 2) polls about every second for at most 60 s inside the publish request.
- Domain code knows no HTTP; queries none here; Clean Code rules of `CLAUDE.md`; every touched `src` file PHPMD-clean.
- Frontend: hex colours and ad-hoc `px` forbidden in component `.scss`; styles in sibling `.scss`; strings in en, de, fr, es.
- Gate cadence: per task the covering tests plus `composer cs`/`composer stan` on changed files, or the relevant Jest spec in the container; the full set once before each PR.

## Deviations from the spec

- The composer does not reuse the `file-drop` box: it needs an attach button and a dialog-wide drop, so it reuses `matchesAccept` and leaves `file-drop` single-file.
- `ext-exif` joins the Docker images to read a JPEG's orientation (Strato and native PHP already have it).
- Pasted URLs used the downloader's 3 MB cap; `downloadUpTo()` lets staging allow its 20 MB.

## Review Focus

- **An image-only post (empty text)** — both networks accept it; the DTOs must stop requiring text when media is attached (Task 6).
- **A staged id that expired or belongs to someone else** at send — a `staged_media_not_found` problem, and the composer marks those thumbnails failed and asks to add them again (Tasks 6, 10).
- **A retry after one lane failed** must not upload the images to the successful network again, nor twice to the failed one when the upload itself had succeeded (Tasks 8, 9).
- **A small file with huge pixel dimensions** (decompression bomb) is refused from its header before GD decodes it (Tasks 1, 2).
- **A pasted URL that is not an image** stays as typed text, with no error banner (Tasks 3, 11).

---

# PR 1 — still images

### Task 1: Image fitting and JPEG normalising in `Outbound/Image`

**Files:**
- Create: `backend/src/Service/Outbound/Image/ImageFitter/ImageFitterInterface.php`, `backend/src/Service/Outbound/Image/ImageFitter/GdImageFitter.php`, `backend/src/Service/Outbound/Image/Model/ImageCapsModel.php`, `backend/src/Service/Outbound/Image/Support/GifFrames.php`
- Modify: `backend/composer.json` (`"ext-exif": "*"`), `docker/php/Dockerfile:18,34` (add `exif` to both `install-php-extensions` lines)
- Test: `backend/tests/Service/Outbound/Image/ImageFitter/GdImageFitterTest.php`, `backend/tests/Service/Outbound/Image/Support/GifFramesTest.php`

**Interfaces:**
- Produces:
  - `ImageCapsModel(int $maxBytes, ?int $maxPixels)`
  - `ImageFitterInterface::normalizeJpeg(string $bytes): string` — applies the EXIF orientation, re-encodes at quality 90, keeps no metadata.
  - `ImageFitterInterface::fitWithin(string $bytes, ImageCapsModel $caps): string` — returns the input unchanged when it already fits; otherwise scales down to the pixel cap, then steps JPEG quality 85 → 75 → 65 → 55 and halves the size until it fits; throws `ImageProcessingException` when it cannot. PNG/WebP/GIF that must shrink come out as JPEG unless they carry alpha, which stays PNG.
  - `ImageFitterInterface::buildPreview(string $bytes, int $maxWidth): string` — a JPEG at most `$maxWidth` wide (first frame of a GIF).
  - `ImageFitterInterface::readDimensions(string $bytes): ImageDimensionsModel` — from the header (`getimagesizefromstring`), no decode; throws `ImageProcessingException` on an unreadable header.
  - `GifFrames::isAnimated(string $bytes): bool` — counts Graphic Control Extension + image descriptor pairs; more than one means animated.

- [ ] **Step 1: Write the failing tests**

```php
public function testANormalizedJpegCarriesNoExifAndIsUpright(): void
// fixture: a 40x20 JPEG with EXIF Orientation=6 and a GPS block
// assert: exif_read_data on the result has no 'GPSLatitude' and no 'Orientation' ≠ 1; getimagesizefromstring gives [20, 40]

public function testAnImageWithinItsCapsComesBackUnchanged(): void
// assert: fitWithin($bytes, new ImageCapsModel(strlen($bytes), null)) === $bytes

public function testAnOversizedPhotoShrinksUnderTheByteCap(): void
// fixture: a 3000x2000 noisy JPEG over 2 MB; caps 2_000_000 / null
// assert: strlen(result) <= 2_000_000 and the result decodes

public function testThePixelCapScalesBeforeTheByteCap(): void
// caps PHP_INT_MAX / 1_000_000 on a 2000x1000 image; assert width*height <= 1_000_000

public function testAPngWithAlphaStaysPngWhenItShrinks(): void

public function testAPreviewIsAtMostTheGivenWidth(): void
// buildPreview($bytes, 200): getimagesizefromstring width <= 200, mime image/jpeg

public function testReadDimensionsDoesNotDecode(): void
// a header claiming 100000x100000: readDimensions returns it without memory error

public function testAOneFrameGifIsNotAnimatedAndATwoFrameGifIs(): void
```

- [ ] **Step 2: Run them and see them fail**

Run: `cd backend && php bin/phpunit tests/Service/Outbound/Image/ImageFitter tests/Service/Outbound/Image/Support/GifFramesTest.php`
Expected: FAIL, classes missing.

- [ ] **Step 3: Implement** `GdImageFitter` (autowired as the interface's only implementation), `ImageCapsModel`, `GifFrames`; reuse the decode guard idea of `GdImageResizer` (pixel check from the header before `imagecreatefromstring`). Add `ext-exif` to `composer.json` and both Dockerfile stages (`docker compose build php` to check it builds).

- [ ] **Step 4: Run the tests** — Expected: PASS. Then `composer cs` and `composer stan` on the new files.

- [ ] **Step 5: Commit** — `feat(#2475): fit, normalise and preview images with gd`

### Task 2: Staged media store and staging service (`Service/Social/Media`)

**Files:**
- Create: `backend/src/Service/Social/Media/Model/StagedMediaModel.php`, `Model/MediaType.php`, `StagedMediaStore.php`, `MediaStaging.php`, `Exception/StagedMediaNotFoundException.php`, `Exception/MediaTooLargeException.php`, `Exception/MediaTypeUnsupportedException.php`, `Exception/NotAnImageUrlException.php`
- Modify: `backend/config/packages/cache.yaml` (pool `social.staged_media.cache`, `cache.adapter.filesystem`, `default_lifetime: 86400`; array adapter in the `when@test` block beside `social.bluesky_post_keys.cache`), `backend/src/Service/Outbound/Image/GuardedImageDownloader/GuardedImageDownloaderInterface.php` + implementation (`downloadUpTo(string $imageUrl, int $maxBytes): DownloadedImageModel`; `download()` keeps `MAX_BYTES`)
- Test: `backend/tests/Service/Social/Media/MediaStagingTest.php`, `StagedMediaStoreTest.php`, `backend/tests/Service/Outbound/Image/GuardedImageDownloader/…` (one new case)

**Interfaces:**
- Consumes: Task 1 `ImageFitterInterface`, `GifFrames`; `ImageMagicBytes::detectType()`.
- Produces:
  - `enum MediaType: string { case Image = 'image'; }` (video joins in #3111)
  - `StagedMediaModel(string $id, int $ownerId, MediaType $type, string $mimeType, string $bytes, int $width, int $height, bool $animated, string $preview)` — `$preview` a `data:image/jpeg;base64,…` URI; `toCacheEntry()`/`fromCacheEntry()` if the pool needs a plain array.
  - `StagedMediaStore::saveMedia(StagedMediaModel $media): void`, `StagedMediaStore::requireOwned(int $ownerId, string $id): StagedMediaModel` (throws `StagedMediaNotFoundException` for an unknown, expired or foreign id).
  - `MediaStaging::stageBytes(User $user, string $bytes): StagedMediaModel`, `MediaStaging::stageUrl(User $user, string $url): StagedMediaModel`.
  - Constants on `MediaStaging`: `MAX_BYTES = 20_000_000`, `MAX_PIXELS = 24_000_000`, `PREVIEW_WIDTH = 200`, `ACCEPTED_TYPES`.

- [ ] **Step 1: Write the failing tests**

```php
public function testAJpegIsStagedNormalisedWithItsDimensionsAndPreview(): void
// stageBytes(jpeg with EXIF GPS) → mimeType 'image/jpeg', bytes without GPS, width/height after orientation,
// preview starts with 'data:image/jpeg;base64,', animated false, type MediaType::Image, ownerId = user id

public function testTheTypeComesFromTheBytesNotFromAClaim(): void
// PNG bytes → mimeType 'image/png'; random bytes → MediaTypeUnsupportedException; AVIF/HEIC → MediaTypeUnsupportedException

public function testOverTwentyMegabytesIsRefused(): void          // MediaTooLargeException
public function testOverTwentyFourMegapixelsIsRefusedBeforeDecoding(): void // header-only bomb fixture → MediaTooLargeException
public function testAnAnimatedGifIsRefusedUntilGifsArrive(): void  // MediaTypeUnsupportedException (lifted in Task 13)

public function testAUrlIsFetchedThroughTheGuardedDownloader(): void
// downloader double expects downloadUpTo($url, 20_000_000); result staged like bytes

public function testAUrlThatIsNotAnImageSaysSo(): void
// downloader throws GuardedImageRejectedException → NotAnImageUrlException

public function testAnotherUsersIdReadsAsAbsent(): void            // requireOwned(otherId, id) → StagedMediaNotFoundException
public function testAnUnknownIdReadsAsAbsent(): void
```

- [ ] **Step 2: Run them and see them fail** — `php bin/phpunit tests/Service/Social/Media` → FAIL, classes missing.
- [ ] **Step 3: Implement**; ids from `symfony/uid` (`Uuid::v7()`), the store keyed `staged_media.<id>`.
- [ ] **Step 4: Run the tests** — PASS; cs + stan on changed files.
- [ ] **Step 5: Commit** — `feat(#2475): stage social media per user for a day`

### Task 3: `POST /api/social/media`

**Files:**
- Create: `backend/src/Controller/Api/SocialMediaController.php`, `backend/src/Dto/Social/StageMediaUrlRequest.php`, `backend/src/Http/StagedMediaJson.php`, `backend/src/Http/Problem/ExceptionProblems/SocialMediaProblems.php`
- Modify: `backend/config/packages/rate_limiter.yaml` (`social_media_upload`, sliding window, 60, `'1 hour'`, `cache.rate_limiter`, one-line comment), `deploy/strato/README.md` (record `post_max_size` 128M / `upload_max_filesize` 128M as measured 2026-12-20)
- Test: `backend/tests/Controller/Api/SocialMediaControllerTest.php`

**Interfaces:**
- Consumes: Task 2 `MediaStaging`.
- Produces: two routes on two paths:
  - `api_social_media_bytes` — `POST /api/social/media`, the raw image bytes as the body (`Content-Type: image/*`), read with `$request->getContent()`.
  - `api_social_media_url` — `POST /api/social/media/url`, JSON `{url}` through `#[MapRequestPayload] StageMediaUrlRequest` (`#[Assert\NotBlank] #[Assert\Url] string $url`).
  - Both `201` with `StagedMediaJson::from(StagedMediaModel)`: `{id, mediaType, mimeType, width, height, animated, preview}`.
  - Problems: `MediaTooLargeException` → `social_media_too_large` 413; `MediaTypeUnsupportedException` → `social_media_unsupported` 415; `NotAnImageUrlException` → `social_media_not_an_image` 422; `StagedMediaNotFoundException` → `staged_media_not_found` 404 (all `MessageProblem`).

- [ ] **Step 1: Write the failing functional tests**

```php
public function testRawImageBytesAreStaged(): void
// POST with Content-Type image/png, bearer → 201, json has id, mediaType 'image', mimeType 'image/png', width, height, preview
public function testAUrlBodyIsStaged(): void                 // downloader double in the container → 201
public function testANonImageUrlAnswersNotAnImage(): void     // 422 type ends 'social_media_not_an_image'
public function testATooLargeBodyAnswers413(): void
public function testAnUnsupportedTypeAnswers415(): void
public function testAnonymousIsRefused(): void                // 401
public function testUploadsAreRateLimited(): void             // the 61st within the hour → 429
```

- [ ] **Step 2: Run** — FAIL (404 route).
- [ ] **Step 3: Implement** the controller (thin: read, delegate, respond), the JSON mapper, the problems mapper, the limiter. Run the `docs/architecture.md` §6 checklist: bearer, stateless, JSON or raw image in, problem+json out — note it in the commit body.
- [ ] **Step 4: Run** — PASS; cs + stan.
- [ ] **Step 5: Commit** — `feat(#2475): stage images over the api, raw bytes or a url`

### Task 4: Prune the filesystem social pools

**Files:**
- Create: `backend/src/Service/Operations/Worker/PruneSocialCaches.php`, `backend/src/Service/Operations/Maintenance/MaintenanceSweep/SocialCachesTickSweep.php`
- Modify: `backend/src/Enum/PlannedTask.php` (`case SocialCachePrune = 'social_cache_prune'`, frequency 3600, no sole driver), `backend/src/Service/Operations/PlannedTask/ScheduledPlannedTasks.php` (map the worker class)
- Test: `backend/tests/Service/Operations/Worker/PruneSocialCachesTest.php`, extend `WorkerScheduleWiringTest`

**Interfaces:**
- Produces: `PruneSocialCaches::__invoke(): VerdictReportInterface`, `#[AsPeriodicTask(frequency: '1 hour', schedule: 'worker')]`, prunes `social.staged_media.cache` and `social.bluesky_post_keys.cache` (Task 7 adds `social.media_uploads.cache`) through `PruneableInterface` (inject the pools by `#[Target]`); the tick sweep runs the same service, following `ListPagesTickSweep`, so Strato's external tick prunes too.

- [ ] **Step 1: Failing tests** — `testEveryPoolIsPruned()` (two `PruneableInterface` doubles each `expects($this->once())->method('prune')`), `testTheTickSweepNamesItsTask()` (`[PlannedTask::SocialCachePrune]`), wiring test entry.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS; cs + stan.
- [ ] **Step 5: Commit** — `feat(#2475): prune the filesystem social caches hourly`

### Task 5: Media limits in composer defaults; cached Mastodon instance configuration

**Files:**
- Create: `backend/src/Service/Social/Publishing/Model/MediaLimitsModel.php`, `backend/src/Service/Social/Publishing/Exception/SocialMediaRefusedException.php`, `backend/src/Service/Social/Mastodon/InstanceConfiguration/MastodonInstanceConfigurationInterface.php`, `…/InstanceConfiguration/MastodonInstanceConfiguration.php`, `…/InstanceConfiguration/CachedMastodonInstanceConfiguration.php`, `backend/src/Service/Social/Mastodon/Model/MastodonInstanceLimitsModel.php`
- Delete: `backend/src/Service/Social/Mastodon/MastodonStatusLimit.php` (its callers move to the new interface)
- Modify: `ComposerDefaultsModel` (+ `?MediaLimitsModel $media = null`, wither `withMedia()`), `BlueskyComposerDefaults`, `MastodonComposerDefaults`, `MastodonPostWriter::guardLength`, `LemmyComposerDefaults` (unchanged: null), `backend/src/Http/ComposerContextJson.php` (+ `media` row), `backend/config/packages/cache.yaml` (`social.mastodon_instance.cache`, 3600; array in test), `SocialProblems` or a new row for `SocialMediaRefusedException` → `social_media_refused` 422
- Test: `backend/tests/Service/Social/Publishing/Model/MediaLimitsModelTest.php`, `backend/tests/Service/Social/Mastodon/InstanceConfiguration/*Test.php`, the existing Bluesky/Mastodon composer-defaults tests, `ComposerContextJson` test

**Interfaces:**
- Produces:
  - `MediaLimitsModel(int $maxAttachments, list<string> $mimeTypes, int $maxBytes, ?int $maxPixels, ?int $maxAltText, bool $takesAnimatedGif)`; `assertAllowsMedia(list<MediaAttachmentModel> $media): void` throws `SocialMediaRefusedException` (too many, a type not taken, alt text over `$maxAltText`, an animated GIF when `!$takesAnimatedGif`); `toImageCaps(): ImageCapsModel`.
  - `MastodonInstanceLimitsModel(int $maxCharacters, MediaLimitsModel $media)`; `MastodonInstanceConfigurationInterface::readLimits(SocialAccount $account): MastodonInstanceLimitsModel` — never fails, falls back per Global Constraints; `findMaxCharacters` semantics of the old class (null = instance did not say) kept as `?int $declaredMaxCharacters` on the model for the writer's guard.
  - Cache key per instance host (`$account->getServiceUrl()`), lifetime 3600; decorator registered with `#[AsDecorator]`.
  - `ComposerContextJson` `media`: `null | {maxAttachments, mimeTypes, maxBytes, maxPixels, maxAltText, takesAnimatedGif}`.
  - Defaults: Bluesky `new MediaLimitsModel(4, ACCEPTED, 2_000_000, null, null, false)`; Mastodon from the instance; **null** for a link publication, a Mastodon quote, and Lemmy.

- [ ] **Step 1: Failing tests**

```php
// MediaLimitsModelTest
public function testFiveImagesAreTooManyForFour(): void
public function testAnAltTextOverTheLimitIsRefused(): void
public function testNoAltLimitTakesAnyLength(): void
// MastodonInstanceConfigurationTest
public function testLimitsAreReadFromTheInstance(): void   // fixture JSON with max_media_attachments 6, image_size_limit 10485760, description_limit 10000
public function testAMissingFieldFallsBack(): void          // {} → 4, 16_777_216, 33_177_600, 1500, 500 chars
public function testAnUnreachableInstanceFallsBack(): void
// CachedMastodonInstanceConfigurationTest
public function testASecondReadOnTheSameInstanceAsksOnce(): void
// composer defaults
public function testBlueskyOffersFourImagesOfTwoMegabytes(): void
public function testMastodonQuotesOfferNoMedia(): void
public function testLinkPostsOfferNoMedia(): void
// ComposerContextJson
public function testMediaLimitsAreCarried(): void
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement**; `MastodonComposerDefaults` and `MastodonPostWriter` read characters from the new interface.
- [ ] **Step 4: Run** — PASS, plus the existing `tests/Service/Social/Mastodon` and `Bluesky` composer/writer tests; cs + stan.
- [ ] **Step 5: Commit** — `feat(#2475): composer defaults carry media limits; mastodon instance read once an hour`

### Task 6: Media on the publication

**Files:**
- Create: `backend/src/Service/Social/Publishing/Model/MediaReferenceModel.php`, `…/Model/MediaAttachmentModel.php`
- Modify: `PostDraftModel` (+ `list<MediaReferenceModel> $media = []`), `PublicationModel` (+ `list<MediaAttachmentModel> $media = []`, `withMedia()`), `PostWriting::publish` (resolves references before dispatch), `backend/src/Dto/Social/PostDraftFields.php` (+ `media`), `PostDraftRequest`, `TextPostDraftRequest` (text may be blank when media is attached), `LinkPostDraftRequest` (media must be empty: `#[Assert\Count(max: 0)]` on an override, or a `#[Assert\Callback]`), `backend/src/Service/Social/Lemmy/LemmyPostWriter.php` (media → `SocialMediaRefusedException`)
- Test: `backend/tests/Service/Social/Publishing/PostWritingTest.php`, the DTO tests, `SocialTextPostControllerTest`, `EntrySocialPostControllerTest`, `LemmyPostWriterTest`

**Interfaces:**
- Consumes: Task 2 `StagedMediaStore::requireOwned`, Task 5 `SocialMediaRefusedException`.
- Produces:
  - `MediaReferenceModel(string $stagedId, string $altText)`
  - `MediaAttachmentModel(StagedMediaModel $media, string $altText)`
  - `PublicationModel::withMedia(list<MediaAttachmentModel> $media): self` (`#[\NoDiscard]`)
  - `PostWriting::publish()` unchanged signature; resolves `$publication->draft->media` for `$account->getUser()`; throws `StagedMediaNotFoundException`.
  - Request field: `media: list<{id: string (uuid), altText?: string}>`, `#[Assert\Count(max: 10)]` as a sanity bound (networks enforce their own), alt text `Length(max: 10000)`.

- [ ] **Step 1: Failing tests**

```php
public function testReferencesAreResolvedForTheAuthor(): void
// writer double receives a publication whose media[0]->media->id === staged id and altText kept
public function testAForeignStagedIdIsNotFound(): void        // StagedMediaNotFoundException, writer never called
public function testAnImageOnlyPostIsAccepted(): void         // POST /api/social/posts text '' + media → 201 (writer double)
public function testABlankPostWithoutMediaIsStillRefused(): void // 422
public function testALinkPostRefusesMedia(): void             // 422
public function testLemmyRefusesMedia(): void                 // SocialMediaRefusedException
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS; cs + stan.
- [ ] **Step 5: Commit** — `feat(#2475): publications carry the author's staged media`

### Task 7: Upload references cache (shared by both networks)

**Files:**
- Create: `backend/src/Service/Social/Media/MediaUploadMemory.php`
- Modify: `backend/config/packages/cache.yaml` (`social.media_uploads.cache`, filesystem, 86400; array in test), `PruneSocialCaches` and its test (prune this pool too)
- Test: `backend/tests/Service/Social/Media/MediaUploadMemoryTest.php`

**Interfaces:**
- Produces: `MediaUploadMemory::ensureUploaded(SocialAccount $account, string $uploadKey, \Closure $upload, int $keepSeconds): array` — `$upload(): array<string, mixed>` runs only when no reference is remembered for `account id + MediaAttachmentModel::uploadKey()` (staged id and alt text); `forget()` drops one once a Mastodon status holds it; the reference (Bluesky blob JSON, `['id' => mastodonMediaId]`) is returned and kept 24 h; a thrown upload remembers nothing.

- [ ] **Step 1: Failing tests** — `testASecondCallReusesTheReference()` (closure counter = 1), `testAFailedUploadIsTriedAgain()`, `testAnotherAccountUploadsItsOwn()`.
- [ ] **Step 2–4:** run FAIL, implement, run PASS; cs + stan.
- [ ] **Step 5: Commit** — `feat(#2475): remember each network upload of staged media`

### Task 8: Bluesky images

**Files:**
- Create: `backend/src/Service/Social/Bluesky/BlueskyImageEmbeds.php`
- Modify: `BlueskyPostWriter` (media guard before any upload; `buildEmbedField` gains images and `recordWithMedia`), `BlueskyComposerDefaults` (export the limits constant it uses so the writer and defaults share one value)
- Test: `backend/tests/Service/Social/Bluesky/BlueskyImageEmbedsTest.php`, `BlueskyPostWriterTest`

**Interfaces:**
- Consumes: Tasks 1, 5, 6, 7; `BlueskySessions::uploadAs`.
- Produces: `BlueskyImageEmbeds::prepareImages(SocialAccount $account, list<MediaAttachmentModel> $media): array` → `['$type' => 'app.bsky.embed.images', 'images' => [['image' => blob, 'alt' => alt, 'aspectRatio' => ['width' => w, 'height' => h]], …]]`. Each image `fitWithin($bytes, $limits->toImageCaps())` then `uploadAs(…, '/xrpc/com.atproto.repo.uploadBlob', $fitted, mime of the fitted bytes)` inside `MediaUploadMemory::ensureUploaded`. With a quote: `['$type' => 'app.bsky.embed.recordWithMedia', 'record' => ['$type' => 'app.bsky.embed.record', 'record' => strongRef], 'media' => images]`.

- [ ] **Step 1: Failing tests**

```php
public function testImagesBecomeAnImagesEmbedWithAltAndAspectRatio(): void
public function testAQuoteWithImagesBecomesRecordWithMedia(): void
public function testAnOversizedImageIsFittedUnderTwoMegabytes(): void  // fitter double receives caps maxBytes 2_000_000
public function testAResendThatFindsItsPostUploadsNothing(): void       // seenBefore + findPost hit → uploadAs never
public function testFiveImagesAreRefusedBeforeAnyUpload(): void          // SocialMediaRefusedException, uploadAs never
public function testAFailedUploadFailsThePost(): void                    // uploadAs throws → createPost never
```

- [ ] **Step 2–4:** FAIL, implement (uploads stay inside the lazy `$fields` closure), PASS; cs + stan + md on `BlueskyPostWriter.php`.
- [ ] **Step 5: Commit** — `feat(#2475): bluesky posts, replies and quotes carry images`

### Task 9: Mastodon media

**Files:**
- Create: `backend/src/Service/Social/Mastodon/MastodonMediaUploads.php`
- Modify: `backend/src/Service/Outbound/Fetch/Model/ApiRequestModel.php` (+ `postForm(string $url, FormDataPart $form, array $headers = []): self` — body `$form->bodyToString()`, headers from `$form->getPreparedHeaders()`), `MastodonAccountApi` (+ `MEDIA_SCOPE = 'write:media'`), `MastodonPostWriter` (media guard; `media_ids` in the payload; a quote with media refused), `frontend/public/i18n/{en,de,fr,es}.json:610` (`accessTokenHint` adds `write:media`), `docs/security.md:364-366`
- Test: `backend/tests/Service/Outbound/Fetch/Model/ApiRequestModelTest.php`, `backend/tests/Service/Social/Mastodon/MastodonMediaUploadsTest.php`, `MastodonPostWriterTest`

**Interfaces:**
- Consumes: Tasks 1, 5, 6, 7.
- Produces: `MastodonMediaUploads::uploadAll(SocialAccount $account, list<MediaAttachmentModel> $media, MediaLimitsModel $limits): list<string>` — media ids in order; each `POST /api/v2/media` form with `file` (fitted bytes, filename `image.<ext>`, its mime) and `description` (alt text, when not empty) through `writeAs(…, MEDIA_SCOPE)`, inside `MediaUploadMemory`. Payload gains `media_ids` as a list; `buildStatusPayload` keeps `array_filter` for strings and adds the list separately.

- [ ] **Step 1: Failing tests**

```php
public function testAFormRequestCarriesItsBoundary(): void            // headers['Content-Type'] starts 'multipart/form-data; boundary='
public function testEachImageIsUploadedWithItsDescription(): void
public function testTheStatusCarriesTheMediaIdsInOrder(): void
public function testAMissingMediaScopeNamesWriteMedia(): void        // 403 'outside the authorized scopes' → SocialTokenScopeMissingException scope 'write:media'
public function testAQuoteWithMediaIsRefused(): void                 // SocialMediaRefusedException, nothing uploaded
public function testAnImageOverTheInstanceCapIsFitted(): void
public function testARetryAfterAStatusFailureUploadsNothingAgain(): void
```

- [ ] **Step 2–4:** FAIL, implement, PASS; cs + stan + md on `MastodonPostWriter.php`.
- [ ] **Step 5: Commit** — `feat(#2475): mastodon posts and replies carry images; tokens need write:media`

### Task 10: Frontend — staging API and attachments state

**Files:**
- Create: `frontend/src/app/reader/social/composer/composer-media-api.ts`, `composer-attachments.ts`, specs beside them
- Modify: `composer-dto.ts` (`MediaLimitsDto`, `ComposerContextDto.media: MediaLimitsDto | null`, `StagedMediaDto`, `PostDraftDto.media?: { id: string; altText: string }[]`), `composer-lane.ts` (`mediaWarning: Signal<string | null>` from its context's limits against the attachments), `composer-lanes.ts` (provide `ComposerAttachments` per dialog)

**Interfaces:**
- Produces:
  - `ComposerMediaApi.stageFile(file: File): Observable<StagedMediaDto>` (raw body, `Content-Type: file.type`), `stageUrl(url: string): Observable<StagedMediaDto>`.
  - `Attachment = { key: string; status: 'uploading' | 'ready' | 'failed'; preview: string | null; staged: StagedMediaDto | null; altText: string; error: string | null; source: File | string }`
  - `ComposerAttachments`: `items: Signal<Attachment[]>`, `uploading: Signal<boolean>`, `addFiles(files: File[], limit: number): number` (returns how many were left out), `addUrl(url: string): Observable<boolean>` (false when not an image), `remove(key)`, `retry(key)`, `writeAlt(key, text)`, `markMissing(ids: string[])`, `references(): { id: string; altText: string }[]`.
  - `ComposerLane.mediaWarning`: i18n key when the lane's limits refuse the attachments (none allowed, too many, a type, byte cap of an animated GIF).
  - The dialog's attach limit = the largest `maxAttachments` among active lanes (0 hides the button).

- [ ] **Step 1: Failing specs** — `adds files up to the limit and reports the rest`, `a file shows uploading then ready with the staged preview`, `a failed upload keeps the file for retry`, `a url that is not an image resolves false and adds nothing` (problem `social_media_not_an_image`), `references carry ids and alt text in the order added`, `markMissing marks those items failed`, lane: `warns when a lane allows fewer images than attached`, `warns on a lane without media`.
- [ ] **Step 2: Run** — `docker compose exec -T frontend npx jest src/app/reader/social/composer/composer-attachments.spec.ts src/app/reader/social/composer/composer-media-api.spec.ts src/app/reader/social/composer/composer-lanes.spec.ts` → FAIL.
- [ ] **Step 3: Implement**; the lane's send body adds `media: attachments.references()` when not empty; a `staged_media_not_found` send failure calls `markMissing`.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** — `feat(#2475): composer stages attachments and checks them per lane`

### Task 11: Frontend — thumbnails, attach button, drop and paste

**Files:**
- Create: `frontend/src/app/reader/social/composer/composer-attachments.component.{ts,html,scss,spec.ts}`
- Modify: `composer-dialog.component.{ts,html,scss}` and its spec, `frontend/public/i18n/{en,de,fr,es}.json` (`social.composer.media.*`)

**Interfaces:**
- Consumes: Task 10.
- Produces: `<app-composer-attachments>` — thumbnail row with alt-text field (placeholder "Describe the image"), per-lane alt counter where a lane has `maxAltText`, remove button, spinner while uploading, error + retry when failed, "no description" marker when alt is empty. Dialog: attach button (hidden `<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple>`, reuse `matchesAccept`), drop anywhere on the dialog with an overlay while dragging, `(paste)` on the text field: files from `clipboardData.files` are added; a paste whose whole trimmed text is one `http(s)` URL is inserted as text, then `addUrl` — on `true` that exact text is removed again. Send stays disabled while `uploading()`. The text is optional when an attachment is ready (`textOptional`). Notes for "N images were left out" and per-lane `mediaWarning` show like the length counter.

- [ ] **Step 1: Failing specs** — `the attach button opens the picker and adds the chosen files`, `dropping files on the dialog adds them`, `pasting an image adds it`, `pasting one image url replaces the pasted text with the attachment`, `pasting a non-image url leaves the text`, `send is disabled while an image uploads`, `an empty text with a ready image can be sent`, `a missing alt text shows the marker and does not block send`, `the button hides when no active lane takes media`.
- [ ] **Step 2: Run** — FAIL (container Jest, the dialog spec and the new component spec).
- [ ] **Step 3: Implement**; tokens from `docs/design-language.md`, no hex, no ad-hoc px; i18n in all four files.
- [ ] **Step 4: Run** — PASS; `docker compose exec -T frontend npx ng build` once to catch template errors.
- [ ] **Step 5: Commit** — `feat(#2475): attach, drop and paste images in the composer`

### PR 1 gate

- [ ] Final whole-branch review, `/simplify`, then the full gate set once (CLAUDE.md "Gate cadence"), a live check of posting one image to the test accounts on Bluesky and Mastodon (only with Lars's go), and the PR (`Closes` nothing yet; "Part of #2475").

---

# PR 2 — animated GIFs

Starts after PR 1 merges: a new branch `feature/2475-animated-gifs` from a fresh `develop`, this plan carried over.

### Task 12: Staging takes animated GIFs; the only-attachment rule

**Files:**
- Modify: `MediaStaging` (accept animated GIF, `animated: true`), `MediaLimitsModel::assertAllowsMedia` (an animated GIF beside anything → `SocialMediaRefusedException`), Bluesky and Mastodon defaults `takesAnimatedGif: true`, `ImageFitterInterface` users (an animated GIF is never fitted: over the byte cap → `SocialMediaRefusedException`)
- Test: the Task 2 animated case flips to staged; `MediaLimitsModelTest`

- [ ] **Step 1: Failing tests** — `testAnAnimatedGifIsStagedAsAnimated()`, `testAnAnimatedGifBesideAnImageIsRefused()`, `testAnAnimatedGifOverTheCapIsRefusedNotShrunk()`.
- [ ] **Step 2–4:** FAIL, implement, PASS; cs + stan.
- [ ] **Step 5: Commit** — `feat(#2475): stage animated gifs, alone in a post`

### Task 13: Mastodon gifv polling

**Files:**
- Create: `backend/src/Service/Social/Media/Exception/MediaStillProcessingException.php`
- Modify: `MastodonMediaUploads` (202 → poll `GET /api/v1/media/{id}` with `write:media` until 200; 206 keeps waiting; 422 → `SocialMediaRefusedException`), `SocialMediaProblems` (`MediaStillProcessingException` → `social_media_processing` 503 with a retry hint)
- Test: `MastodonMediaUploadsTest`

**Interfaces:**
- Produces: polling through `ClockInterface::sleep(1)` (Symfony Clock, `MockClock` in tests), at most 60 attempts; on timeout `MediaStillProcessingException`; the media id is remembered before polling (Task 7), so a retry polls the same id.

- [ ] **Step 1: Failing tests** — `testAGifIsPolledUntilReady()` (202, 206, 200 → status posted with the id), `testStillProcessingAfterSixtySecondsFailsTheLane()`, `testARetryPollsTheSameMediaWithoutUploading()`.
- [ ] **Step 2–4:** FAIL, implement, PASS; cs + stan.
- [ ] **Step 5: Commit** — `feat(#2475): mastodon waits for its gif to become a gifv`

### Task 14: Bluesky video service for GIFs

**Files:**
- Create: `backend/src/Service/Social/Bluesky/BlueskyVideoUploads.php`, `backend/src/Service/Social/Bluesky/Exception/BlueskyVideoRefusedException.php`, `…/Exception/BlueskyVideoLimitReachedException.php`
- Modify: `BlueskyPostWriter` (an animated GIF → `app.bsky.embed.video` with `video` blob, `alt`, `aspectRatio`, `presentation: 'gif'`; inside `recordWithMedia` for a quote), `BlueskyProblems` (`BlueskyVideoLimitReachedException` → `bluesky_video_limit` 429; `BlueskyVideoRefusedException` → `bluesky_video_refused` 422 carrying Bluesky's message, which names an unverified email)
- Test: `backend/tests/Service/Social/Bluesky/BlueskyVideoUploadsTest.php`, `BlueskyPostWriterTest`

**Interfaces:**
- Produces: `BlueskyVideoUploads::uploadGif(SocialAccount $account, MediaAttachmentModel $gif): array` (the blob). Steps: `GET {pds}/xrpc/com.atproto.server.getServiceAuth?aud=did:web:{pds host}&lxm=com.atproto.repo.uploadBlob&exp={now+1800, integer}`; `POST https://video.bsky.app/xrpc/app.bsky.video.startUpload` `{sizeBytes, mimeType: 'image/gif', name, width, height}` → `{jobId, partSizeBytes, partCount}`; `uploadPart?jobId&partNumber` per part (`application/octet-stream`, exact length); `finishUpload {jobId}` → `completedJobId`; poll `getJobStatus?jobId` once a second up to 60 s until `jobStatus.blob` (also on `already_exists`). `startUpload` errors `DailyLimitExceeded`/`TooManyOpenUploads` → limit exception; `UploadForbidden`, `VideoTooLarge`, `UnsupportedContentType`, `failureCode` → refused exception; timeout → `MediaStillProcessingException`. The job id is remembered (Task 7) before polling, the blob once known.

- [ ] **Step 1: Failing tests** — `testAGifGoesThroughTheVideoServiceInParts()` (requests in order, service token as bearer to video.bsky.app), `testTheJobIsPolledUntilItHasABlob()`, `testAlreadyExistsStillYieldsTheBlob()`, `testTheDailyLimitIsItsOwnProblem()`, `testUploadForbiddenCarriesBlueskysMessage()`, `testAGifPostIsAVideoEmbedPresentedAsGif()`, `testARetryResumesTheJob()`.
- [ ] **Step 2–4:** FAIL, implement, PASS; cs + stan + md on `BlueskyPostWriter.php`.
- [ ] **Step 5: Commit** — `feat(#2475): bluesky posts animated gifs through its video service`

### Task 15: Frontend — animated GIFs

**Files:**
- Modify: `composer-attachments.ts` (an animated GIF beside other media, or media beside one, is refused with the reason), `composer-attachments.component.{html,scss}` ("GIF" badge), `composer-lane.ts` (`social_media_processing`, `bluesky_video_limit`, `bluesky_video_refused` messages), i18n in all four files
- Test: the Task 10/11 specs

- [ ] **Step 1: Failing specs** — `an animated gif cannot join other images`, `an image cannot join an animated gif`, `an animated gif shows its badge`, `still processing reads as retry later`.
- [ ] **Step 2–4:** FAIL, implement, PASS.
- [ ] **Step 5: Commit** — `feat(#2475): the composer takes one animated gif alone`

### PR 2 gate

- [ ] Final whole-branch review, `/simplify`, the full gate set once, a live GIF post on both test accounts (only with Lars's go), PR with `Closes #2475`.
