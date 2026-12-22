# Video in Social Posts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Attach one mp4, mov or webm video of up to 60 MB to posts, replies and Bluesky quotes, on every install.

**Architecture:** The client sends the file in one raw-body request to our disk and gets a staged-media id. The video goes out inside the publish request, like a GIF today. Larger videos are #3159.

**Tech Stack:** Symfony 8.1 (http-client, mime `FormDataPart`, clock, uid), PHP 8.5, Angular 22 signals, Jest in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-22-3111-video-in-social-posts-design.md`

## Global Constraints

- Branch `feature/3111-video-in-social-posts`; commits `type(#3111): lower-case summary`; no Claude attribution.
- Video types, by the file's bytes, never the declared type: `video/mp4`, `video/quicktime`, `video/webm`.
- Our cap is 60,000,000 bytes on every install, stated once (`VideoStaging::MAX_BYTES`), apart from the networks' own limits.
- Open for larger videos (spec V6): the store does not know how bytes arrived; senders take a staged video by path, never a request; no code that only #3159 needs.
- Staged video: 24 hours, owner-bound, at most 1,000,000,000 bytes per user, at least 1,000,000,000 bytes left free on the disk.
- No code path reads a whole video into memory.
- Network limits: Bluesky 300,000,000 bytes, 600,000 ms, no pixel cap. Mastodon fallbacks: 103,809,024 bytes (99 MiB), 8,294,400 pixels, no duration.
- A video is the only attachment of a post. Lemmy, link posts and Mastodon quotes refuse it.
- `Service/*` knows no HTTP; queries live in `src/Repository`; no module cycle; every touched `src` file is PHPMD-clean. No change to `tests/PhpStan`.
- Endpoints: bearer auth, JSON or raw bytes in, `application/problem+json` for errors; no multipart from the client.
- Frontend: no hex colours or ad-hoc `px` in component `.scss`; styles in a sibling `.scss`; every string in en, de, fr (vous), es (tú).
- Gate cadence: per task the covering tests plus `composer cs`/`composer stan` on changed files, or the relevant Jest spec in the container. The full set runs once before each PR.

## Decisions the spec left open

- **A video is not a `StagedMediaModel`.** `StagedVideoModel` holds a path, and `PublicationModel` gets a nullable `video` beside `media`. The image and GIF code stays as it is, and "a video stands alone" is settled where the ids are resolved.
- **Disk layout:** `<CACHE_DIRECTORY>-social-videos/<userId>/<id>/` with `video` and, written last, `facts.json`. The user id in the path is the owner check, a video without facts does not exist, and a directory's age decides its expiry.
- **An upload needs its own time budget.** Symfony's idle `timeout` keeps running while a body is sent (only an answer counts as activity), so a single-request upload sets `timeout` and `max_duration` to the same transfer cap.

## Review Focus

- **A phone video this browser cannot decode** (HEVC `.mov` in Firefox): width, height, length and preview are unknown; it still uploads and posts, with a film icon and no `aspectRatio` (Tasks 5, 9).
- **A file with an `ftyp` box that is no video** (HEIC photo, AVIF, M4A audio): refused as an unsupported type, not posted as mp4 (Task 1).
- **Mastodon limits cached by the previous release**, without the video fields: read as absent, never an error in the first hour after an update (Task 4).

---

### Task 1: Recognise a video

**Files:**
- Create: `backend/src/Service/Social/Media/Support/VideoMagicBytes.php`
- Test: `backend/tests/Service/Social/Media/Support/VideoMagicBytesTest.php`

**Interfaces — produces:** `VideoMagicBytes::detectType(string $firstBytes): ?string` — needs the first 64 bytes. `ftyp` brand `qt  ` is quicktime; image and audio brands (`heic`, `heix`, `heim`, `heis`, `hevc`, `hevx`, `mif1`, `msf1`, `avif`, `avis`, `crx `, `M4A `, `M4B `, `M4P `) are null; any other `ftyp` is mp4; EBML `1A45DFA3` with DocType `webm` is webm.

- [x] Built in b487e739f together with the location blanking, which Lars dropped afterwards (spec V7).
- [ ] **Step 1: Remove the location blanking** and extend the brand list, with a test case per brand.
- [ ] **Step 2: Commit** — `refactor(#3111): leave a video's metadata as it is`

### Task 2: Take a video in one request

The chunked upload was built in a74f4bc56 and is replaced: 60 MB fits in one request on every install (spec V2).

**Files:**
- Create: `backend/src/Service/Social/Media/{VideoStaging,StagedVideoStore}.php`, `backend/src/Http/StagedVideoJson.php` (exists), `backend/src/Dto/Social/StageVideoQuery.php`
- Modify: `Controller/Api/SocialMediaController.php`, `SocialMediaProblems.php`, `PruneSocialCaches.php`, `config/services.yaml`
- Delete: `SocialVideoUploadController`, `StartVideoUploadRequest`, `VideoUploadJson`, `VideoUploads`, `VideoFiles`, `VideoSizeCap`, `VideoUploadModel`, `VideoUploadIncompleteException` and their tests; whatever of them still fits moves into the new classes
- Test: `backend/tests/Service/Social/Media/VideoStagingTest.php`, `SocialMediaControllerTest.php`, `PruneSocialCachesTest.php`

**Interfaces — produces:**
- `VideoStaging::MAX_BYTES = 60_000_000`; `VideoStaging::ACCEPTED_TYPES` (the three types)
- `VideoStaging::stageVideo(User $user, VideoFactsModel $facts, mixed $body): StagedVideoModel` — `$body` is a resource; `VideoFactsModel` holds only nullable `width`, `height`, `durationMs`
- `StagedVideoModel(string $id, int $ownerId, string $mimeType, string $path, int $sizeBytes, VideoFactsModel $facts)`
- `StagedVideoStore::findVideo(int $ownerId, string $id): ?StagedVideoModel` — null for an unknown, expired, foreign or non-UUID id
- `StagedVideoStore::pruneExpired(): int` — goes on past an entry that fails and throws an `IOException` at the end
- `POST /api/social/media/video?width=&height=&durationMs=`, raw body, `social_media_upload` limiter → 201 `StagedVideoJson`
- Problems: `social_video_too_large` 413, `social_video_storage_full` 507; no other new type

- [ ] **Step 1: Write the failing tests**

```php
public function testAVideoIsStagedWithItsBytesAndFacts(): void        // sha256 of the file, sizeBytes, type by bytes, facts, nullable facts
public function testTheCapIsSixtyMillionBytes(): void                 // 60_000_000 passes; 60_000_001 → VideoTooLargeException, nothing left on disk
public function testAFileThatIsNoVideoIsRefused(): void               // empty, and an M4A → MediaTypeUnsupportedException, nothing left on disk
public function testAFailingDiskIsNoRefusal(): void                   // a directory that cannot be written → IOException
public function testAUserKeepsAtMostOneGigabyte(): void               // limits injected small → VideoStorageFullException
public function testTheDiskKeepsFreeSpace(): void
public function testSomeoneElsesOrASidewaysIdIsAbsent(): void
public function testAVideoExpiresAfterADay(): void                    // absent before the prune, gone after it
public function testOneUnreadableEntryDoesNotStopThePruning(): void   // the later owner's expired video is gone, then IOException
public function testStagingDoesNotHoldTheFileInMemory(): void         // 30 MB: peak grows by less than 2 MB
// SocialMediaControllerTest: 201 shape; 413, 415, 507 as problem+json; width=0 → 422; 401 without a token; the limiter counts it
```

- [ ] **Step 2: Run, see them fail, implement; run the covering tests, cs, stan, md** — pass.
- [ ] **Step 3: Commit** — `refactor(#3111): take a video in one request`

### Task 3: Streamed bodies and long transfers

**Files:**
- Create: `backend/src/Service/Outbound/Fetch/Model/StreamedBodyModel.php`
- Modify: `Service/Outbound/Fetch/Model/ApiRequestModel.php`, `Model/ApiBudgetModel.php`, `GuardedApiClient.php`, `Pass/FailoverRequest.php`
- Test: `backend/tests/Service/Outbound/Fetch/GuardedApiClientTest.php`, `backend/tests/Service/Outbound/Fetch/Model/{ApiRequestModelTest,StreamedBodyModelTest}.php`

**Interfaces — produces:**
- `StreamedBodyModel::fromForm(FormDataPart $form): self` — `contentLength(): int` is the summed length of one pass over `bodyToIterable()`; `openBody(): iterable<string>` starts from the beginning every time.
- `ApiRequestModel::postStreamedForm(string $url, FormDataPart $form): self` — sets `Content-Type` with the boundary and `Content-Length`.
- `ApiRequestModel::transferringUpTo(float $seconds): self` — `timeout` and `max_duration` both become `$seconds`; `waitingUpTo()` keeps its meaning (twice the timeout).

- [ ] **Step 1: Write the failing tests**

```php
public function testAStreamedFormKnowsItsLength(): void
// a DataPart over a 3 MB file plus a description: Content-Length equals strlen of the joined body
public function testASecondAttemptSendsTheWholeBodyAgain(): void
// proxy refuses the connection, direct route answers: the direct attempt's body has the full length
public function testATransferBudgetSetsBothTimeouts(): void          // transferringUpTo(180): timeout 180.0, max_duration 180.0
public function testAnOrdinaryRequestKeepsItsBudget(): void          // waitingUpTo(30): 30.0 and 60.0
public function testAStreamedFileStaysOutOfMemory(): void            // 50 MB file: peak grows by less than 5 MB
```

- [ ] **Step 2: Run them and see them fail**, then implement; `FailoverRequest` turns a `StreamedBodyModel` into `openBody()` in `buildProxiedOptions()` and `buildPinnedOptions()`, so each attempt opens the file anew.
- [ ] **Step 3: Verify against the real curl client.** A throwaway script in the scratchpad posts a 20 MB streamed form to a local PHP server that reads it at about 1 MB/s, with `transferringUpTo(60)`: it arrives complete with `Content-Length` and no `Transfer-Encoding`. Quote the output in the task report.
- [ ] **Step 4: Run `php bin/phpunit tests/Service/Outbound/Fetch`, cs, stan** — pass.
- [ ] **Step 5: Commit** — `feat(#3111): stream request bodies from a file`

### Task 4: Video limits, and a video on a publication

**Files:**
- Create: `backend/src/Service/Social/Publishing/Model/{VideoLimitsModel,VideoAttachmentModel}.php`, `backend/src/Service/Social/Publishing/DraftMedia.php`
- Modify: `Publishing/Model/{MediaLimitsModel,PublicationModel}.php`, `Publishing/{PostWriting,ComposerContexts}.php`, `Bluesky/BlueskyComposerDefaults.php`, `Mastodon/MastodonInstanceConfiguration/{MastodonInstanceConfiguration,CachedMastodonInstanceConfiguration}.php`, `Lemmy/LemmyPostWriter.php`, `Http/ComposerContextJson.php`, `Dto/Social/PostDraftFields.php` (messages say "file", not "image")
- Test: the matching test classes, `backend/tests/Service/Social/Publishing/{DraftMediaTest,Model/VideoLimitsModelTest}.php`

**Interfaces:**
- Consumes: `StagedVideoStore::findVideo()`, `VideoStaging::{MAX_BYTES,ACCEPTED_TYPES}`.
- Produces:
  - `VideoLimitsModel(array $mimeTypes, int $maxBytes, ?int $maxDurationMs, ?int $maxPixels)`; `assertAllowsVideo(StagedVideoModel $video): void` throws `SocialMediaRefusedException` (an unknown width, height or length passes)
  - `MediaLimitsModel::$video` (`?VideoLimitsModel`, default null); `withVideo(?VideoLimitsModel): self`; `assertAllowsVideo(VideoAttachmentModel $video): void` — refuses when `$video` is null, and checks `maxAltText`.
  - `VideoAttachmentModel(StagedVideoModel $video, string $altText)`; `uploadKey(): string`, as `MediaAttachmentModel`
  - `PublicationModel::$video` (`?VideoAttachmentModel`); `withVideo(VideoAttachmentModel): self`
  - `DraftMedia::attachMedia(int $ownerId, PublicationModel $publication): PublicationModel` — replaces `PostWriting::resolveMedia()`: a staged video becomes `video`, anything else is looked up as before; a video beside another item throws `SocialMediaRefusedException('A video is posted on its own.')`.
  - Context JSON `media.video`: `{mimeTypes, maxBytes, maxDurationMs, maxPixels}` or null; `maxBytes` is the smaller of the network's limit and `VideoStaging::MAX_BYTES`, applied where the context is built. The writers check against the network's own limits.

- [ ] **Step 1: Write the failing tests**

```php
// VideoLimitsModelTest: type, bytes, duration, pixels, each just inside and just over; nulls pass
// DraftMediaTest: video alone → publication->video; video + image refused; two videos refused; expired → StagedMediaNotFoundException
// BlueskyComposerDefaultsTest: three types, 300_000_000, 600_000, null
// MastodonInstanceConfigurationTest:
//   declared video_size_limit 41943040, video_matrix_limit 2304000, supported ['image/png', 'video/mp4', 'video/ogg'] → exactly these, types ['video/mp4']
//   nothing declared → 103_809_024 and 8_294_400, three types; supported types without a video → video null
public function testLimitsCachedByAnEarlierReleaseAreReadAgain(): void
// CachedMastodonInstanceConfigurationTest: an item under the old key is ignored and the inner reader is asked once
// SocialTextPostControllerTest: media.video.maxBytes is 60000000 for Bluesky; the lemmy and link contexts carry no video
// LemmyPostWriterTest: a video is refused with SocialMediaRefusedException
```

- [ ] **Step 2: Run, see them fail, implement.** The cache key becomes `'v2.' . hash('xxh128', $serviceUrl)`; write why in one line there.
- [ ] **Step 3: Run `php bin/phpunit tests/Service/Social tests/Controller/Api/Social*`, cs, stan** — pass.
- [ ] **Step 4: Commit** — `feat(#3111): say what video each network takes`

### Task 5: Video on Bluesky

**Files:**
- Create: `Bluesky/VideoSource/{VideoSourceInterface,GifSource,FileVideoSource}.php`
- Modify: `Bluesky/{BlueskyVideoUploads,BlueskyPostWriter,BlueskyImageEmbeds}.php`, `Media/MediaProcessingWait.php` callers' messages ("the video", not "the animation")
- Test: `backend/tests/Service/Social/Bluesky/{BlueskyVideoUploadsTest,BlueskyPostWriterTest}.php`

**Interfaces:**
- Produces:
  - `VideoSourceInterface`: `uploadKey(): string`, `name(): string`, `mimeType(): string`, `sizeBytes(): int`, `dimensions(): ?array{width: int, height: int}`, `readPart(int $offset, int $length): string`
  - `BlueskyVideoUploads::uploadGif()` unchanged; `uploadVideo(SocialAccount $account, VideoAttachmentModel $video): array`

- [ ] **Step 1: Write the failing tests**

```php
public function testAVideoIsReadPartByPartFromItsFile(): void
// 25 MB file, partSizeBytes 10,000,000: three uploadPart bodies of 10, 10 and 5 MB, joined sha256 equals the file's
public function testAVideoWhosePartFailedStartsOver(): void           // the second call sends a new startUpload and every part
public function testAVideoOfUnknownSizeStatesNone(): void            // startUpload has no width/height
public function testAVideoPostEmbedsItsBlob(): void
// embed: app.bsky.embed.video, presentation 'default', alt, aspectRatio {width, height}
public function testAVideoOfUnknownSizeCarriesNoAspectRatio(): void
public function testAQuoteCarriesItsVideoBesideTheRecord(): void     // recordWithMedia
public function testAVideoOnALinkPostIsRefused(): void
// every existing GIF test stays green, unchanged
```

- [ ] **Step 2: Run, see them fail, implement.** What is remembered between two Sends stays as for GIFs: the finished upload's job, and the blob.
- [ ] **Step 3: Run `php bin/phpunit tests/Service/Social/Bluesky`, cs, stan** — pass.
- [ ] **Step 4: Commit** — `feat(#3111): post videos to bluesky`

### Task 6: Video on Mastodon

**Files:**
- Create: `backend/src/Service/Social/Mastodon/MastodonVideoUploads.php`
- Modify: `Mastodon/{MastodonPostWriter,MastodonMediaReadiness}.php`
- Test: `backend/tests/Service/Social/Mastodon/{MastodonVideoUploadsTest,MastodonPostWriterTest}.php`

**Interfaces — produces:**
- `MastodonVideoUploads::ensureUploaded(SocialAccount $account, VideoAttachmentModel $video): string` — the media id, ready to post; remembered 21,600 s; `forget(SocialAccount, VideoAttachmentModel): void`
- One streamed `POST /api/v2/media` with `file` and `description`, `transferringUpTo(180)`

- [ ] **Step 1: Write the failing tests**

```php
public function testAVideoIsStreamedWithItsLengthAndDescription(): void // file name 'video.mp4', type video/mp4, Content-Length set
public function testTheTransferMayTakeThreeMinutes(): void              // timeout and max_duration 180.0
public function testAProcessingVideoIsAwaitedBeforeThePost(): void      // 202, 206, 200, then media_ids holds the id
public function testAResentPostDoesNotUploadAgain(): void
public function testAQuoteRefusesAVideo(): void
public function testTheInstancesRefusalReachesTheUser(): void           // 422 {error: 'Frame rate …'} keeps that text
```

- [ ] **Step 2: Run, see them fail, implement; run the module's tests, cs, stan** — pass.
- [ ] **Step 3: Commit** — `feat(#3111): post videos to mastodon`

### Task 7: Time for the publish requests

**Files:**
- Modify: `docker/web/http.conf`, `docker/web/tls.conf`, `docker/nginx/default.conf`
- Test: `backend/tests/PublishTimeoutAgreementTest.php` (skips without the `docker/` tree, as `RequestBodyLimitAgreementTest` does)

- [ ] **Step 1: Write the failing test** — in both production files the location matching `/api/social/posts`, `/api/entries/7/social/replies` and `/api/entries/7/social/quotes` has `fastcgi_read_timeout 240s`; the location matching `/api/social/media` and `/api/entries` has `90s`; the dev file's timeout is at least 240 s.
- [ ] **Step 2: Implement** a `location ~ ^/api/(social/posts|entries/\d+/social/(replies|quotes))$` with the FastCGI lines of `/api/` in both files; the dev file goes from 180 s to 240 s.
- [ ] **Step 3: Check the syntax** — `docker run --rm` of the `web` image's nginx with the changed files, `nginx -t` → "syntax is ok". Do not restart a running container.
- [ ] **Step 4: Commit** — `feat(#3111): give publish requests 240 seconds`

### Task 8: Uploading a video from the composer

**Files (in `frontend/src/app/reader/social/composer/`):**
- Create: `video-facts.ts`
- Modify: `composer-media-api.ts`, `composer-dto.ts`, `composer-attachments.ts`
- Test: `video-facts.spec.ts`, `composer-attachments.spec.ts`, `composer-media-api.spec.ts`

**Interfaces — produces:**
- `MediaLimitsDto.video: VideoLimitsDto | null`; `StagedMediaDto` with `mediaType: 'image' | 'video'`, nullable `width`, `height`, `preview`, optional `durationMs`, `sizeBytes`
- `VideoFacts { width: number | null; height: number | null; durationMs: number | null; preview: string | null }`; `readVideoFacts(file: File): Promise<VideoFacts>` — draws one frame, 200 px wide at most; never rejects; gives up after 5 seconds with nulls; revokes its object URL
- `ComposerMediaApi.stageVideo(file: File, facts: VideoFacts): Observable<HttpEvent<StagedMediaDto>>` — raw body, upload progress events
- `Attachment` gains `kind: 'image' | 'video'`, `share: number | null`, `facts: VideoFacts | null`; `ComposerAttachments.addVideo(file: File): void`; `hasVideo: Signal<boolean>`

- [ ] **Step 1: Write the failing specs**

```ts
it('sends the file with its facts in one request', …)       // unknown facts are left out of the query
it('reports the share of the bytes sent', …)                // 12 of 20 MB → 0.6
it('shows the problem of a refused video', …)               // 413: the problem's text on the item
it('sends the whole file again on retry', …)
it('stops the upload when the attachment is removed', …)
it('stops the upload when the composer closes', …)
it('answers nulls for a file the browser cannot decode', …)
it('marks a lost video as failed and uploads it anew', …)   // markMissing() then retry
```

- [ ] **Step 2: Run them in the container and see them fail** — `docker compose exec -T frontend npx jest src/app/reader/social/composer`
- [ ] **Step 3: Implement; run again** — pass; `npx eslint` and `npx prettier --check` on the changed files pass.
- [ ] **Step 4: Commit** — `feat(#3111): upload videos from the composer`

### Task 9: Attaching a video in the composer

**Files:**
- Rename: `composer-image-intake.ts` → `composer-media-intake.ts` (`ComposerMediaIntake`)
- Modify: `composer-lane.ts`, `composer-lanes.ts`, `composer-attachments.component.{ts,html,scss}`, `composer-dialog.component.*`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `composer-attachments.component.spec.ts`, `composer-lanes.spec.ts`, `composer-dialog.component.spec.ts`

**Interfaces — produces:**
- `ACCEPTED_VIDEO_TYPES = 'video/mp4,video/quicktime,video/webm'`; the picker accepts them while an active lane has `media.video`; a file named `.mov`, `.mp4` or `.webm` with an empty type counts.
- `ComposerLanes.videoCap: Signal<number>` — the largest `maxBytes` of the active lanes, 0 without video.
- `ComposerMediaIntake.refusal: Signal<{key: string; params?: Record<string, number>} | null>` — why the last file was not taken; cleared by the next one.

New keys under `social.composer.media` (en; the others say the same, natively):

| Key | English |
|---|---|
| `attachWithVideo` | Add images or a video |
| `videoAlone` | A video can only be posted on its own. |
| `besideVideo` | A video is attached, so nothing else can join it. |
| `videoNone` | This network takes no video here — remove it or turn the network off. |
| `videoType` | This network does not take this kind of video. |
| `videoTooLarge` | This video is larger than this network takes ({{ megabytes }} MB). |
| `videoTooLong` | This video is longer than this network takes ({{ minutes }} minutes). |
| `videoTooManyPixels` | This video has more pixels than this network takes. |
| `videoOverCap` | Videos can be up to {{ megabytes }} MB. |
| `videoLabel` | Video, {{ length }} |
| `videoUploading` | Uploading video, {{ percent }} % |
| `videoAltPlaceholder` | Describe the video |

New problem texts: `social_video_too_large` "This video is too large. Videos can be up to 60 MB.", `social_video_storage_full` "There is no room for this video right now. Try again tomorrow." Reword in all four languages the texts that name an image or GIF but now cover a video: `social_media_unsupported`, `staged_media_not_found`, `social_media_processing`, `social_media_refused`, `social.composer.media.{none,expired,failedBlocks,drop,remove}`.

- [ ] **Step 1: Write the failing specs**

```ts
it('takes a video from the picker, a drop and the clipboard', …)
it('offers no video while no active lane takes one', …)          // a Lemmy lane alone: the accept list has no video type
it('refuses a video beside an image, and an image beside a video', …) // videoAlone, besideVideo; nothing is uploaded
it('refuses a file over every active lane cap before uploading', …)   // 60,000,001 bytes, both caps 60 MB → videoOverCap
it('warns only the lane whose cap the video exceeds', …)
it('warns about type, length and pixels per lane', …)            // unknown facts warn about nothing
it('shows the frame, the share while uploading and then the length', …) // progressbar aria-valuenow 60; then '0:42'
it('shows a film icon for a video the browser cannot draw', …)
it('cannot send while the video uploads', …)
```

- [ ] **Step 2: Run, see them fail, implement; run again** — pass. The bar uses the shared track style of `for-you-progress` through tokens; the length uses the app's existing duration formatter if there is one (`grep -rn "duration" frontend/src/app/shared`).
- [ ] **Step 3: Run `docker compose exec -T frontend npx stylelint` on the changed `.scss` and `npx ng build`** — pass (`npm run check` misses template errors).
- [ ] **Step 4: Look at it** on `localhost:4200`, wide and phone portrait, light and dark: uploading, ready, no preview, refused, warned. Send the screenshots to Lars.
- [ ] **Step 5: Commit** — `feat(#3111): attach a video in the composer`

### Task 10: Finish

- [ ] **Step 1: Docs** — `docs/features.md` (video up to 60 MB), `docs/architecture.md` §6 (the upload endpoint passes the iOS checklist) and §9 (`Social/Media` holds files). Commit `docs(#3111): describe video uploads`.
- [ ] **Step 2: Whole-branch review, then `/simplify`**, fixes committed.
- [ ] **Step 3: The full gate set of `CLAUDE.md` "Testing"**, once; quote the results.
- [ ] **Step 4: Live check** with the Bluesky and Mastodon test accounts: a phone `.mov` (post and reply), a webm, a Bluesky quote; the video plays on both networks. Scan the dev log.
- [ ] **Step 5: Pull request into `develop`**, with `Closes #3111`, naming #3159 for larger videos. Merge only on Lars's go.
