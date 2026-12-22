# Video in Social Posts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Attach one mp4, mov or webm video to posts, replies and Bluesky quotes: up to 60 MB on every install (PR 1), up to the network's limits when the worker runs (PR 2).

**Architecture:** The client sends the file in 8 MB chunks to our disk and gets a staged-media id. A video of up to 60 MB goes out inside the publish request, like a GIF today. A larger one becomes a `SocialVideoPost` row that a ten-second scheduled task advances one step at a time, in turn with the worker's other tasks; the author sees it like a recommendation run.

**Tech Stack:** Symfony 8.1 (scheduler, http-client, mime `FormDataPart`, clock, uid), PHP 8.5, Doctrine on MySQL and SQLite, Angular 22 signals, Jest in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-22-3111-video-in-social-posts-design.md`

## Global Constraints

- Branch `feature/3111-video-in-social-posts` for PR 1, `feature/3111-large-videos-by-worker` for PR 2; commits `type(#3111): lower-case summary`; no Claude attribution.
- Video types, by the file's bytes, never the declared type: `video/mp4`, `video/quicktime`, `video/webm`.
- 60 MB is 60,000,000 bytes; the absolute cap is 300,000,000 bytes; a chunk is 8,000,000 bytes.
- Staged video: 24 hours, owner-bound, at most 1,000,000,000 bytes per user, at least 1,000,000,000 bytes left free on the disk.
- No code path reads a whole video into memory.
- Bluesky: 300,000,000 bytes, 600,000 ms, no pixel cap. Mastodon fallbacks: 103,809,024 bytes (99 MiB), 8,294,400 pixels, no duration.
- A video is the only attachment of a post. Lemmy, link posts and Mastodon quotes refuse it.
- A job lives 2 hours, a claim 15 minutes, a finished job 7 days; a Mastodon publish with an unknown outcome is repeated for 50 minutes at most.
- `Service/*` knows no HTTP; queries live in `src/Repository`; no module cycle; every touched `src` file is PHPMD-clean. No change to `tests/PhpStan`.
- Endpoints: bearer auth, JSON or raw bytes in, `application/problem+json` for errors; no multipart from the client.
- Frontend: no hex colours or ad-hoc `px` in component `.scss`; styles in a sibling `.scss`; every string in en, de, fr (vous), es (tú).
- Gate cadence: per task the covering tests plus `composer cs`/`composer stan` on changed files, or the relevant Jest spec in the container. The full set runs once before each PR.

## Decisions the spec left open

- **A video is not a `StagedMediaModel`.** `StagedVideoModel` holds a path, and `PublicationModel` gets a nullable `video` beside `media`. The image and GIF code stays as it is, and "a video stands alone" is settled where the ids are resolved.
- **Disk layout:** `<CACHE_DIRECTORY>-social-videos/<userId>/<uploadId>/` with `facts.json`, `video` (chunks written at their offset) and `chunks/<n>` markers. The user id in the path is the owner check, and the quota is a walk of one directory.
- **An unfinished job protects its file** by moving the file's expiry to 24 hours after queueing and after each retry; a job lives 2 hours, so the pruning needs to know nothing about jobs.
- **New module `Social/VideoPost`** on top of `Publishing` and `Media`. It owns `VideoTransferInterface`, which `Bluesky` and `Mastodon` implement, and `VideoPostFailureNamerInterface`, which `src/Http/Problem` implements (the service stores a problem type without knowing HTTP).
- **Worker presence:** `Foundation/WorkerPresence/PersistentWorker/PersistentWorkerInterface`, implemented by `Curation`'s `WorkerPresence`.
- **An upload needs its own time budget.** Symfony's idle `timeout` keeps running while a body is sent (only an answer counts as activity), so a single-request upload sets `timeout` and `max_duration` to the same transfer cap.

## Review Focus

- **A phone video this browser cannot decode** (HEVC `.mov` in Firefox): width, height, length and preview are unknown; it still uploads and posts, with a film icon and no `aspectRatio` (Tasks 5, 9).
- **A file with an `ftyp` box that is no video** (HEIC photo, AVIF, M4A audio): refused as an unsupported type, not posted as mp4 (Task 1).
- **Mastodon limits cached by the previous release**, without the video fields: read as absent, never an error in the first hour after an update (Task 4).
- **The account needs a reconnect, or is disconnected, while its video waits:** the job fails with that reason, or goes with the account; the next job still runs (Task 14).
- **Signing out while a video is being sent:** the next user on that browser sees no progress of it (Task 18).

---

# PR 1 — video up to 60 MB

### Task 1: Recognise a video and blank its location

**Files:**
- Create: `backend/src/Service/Social/Media/Support/VideoMagicBytes.php`, `backend/src/Service/Social/Media/VideoLocationBlanking.php`, `backend/src/Service/Social/Media/Support/Mp4Boxes.php`, `backend/src/Service/Social/Media/Model/Mp4BoxModel.php`, `backend/src/Service/Social/Media/Exception/VideoUnreadableException.php`
- Test: `backend/tests/Service/Social/Media/Support/VideoMagicBytesTest.php`, `backend/tests/Service/Social/Media/VideoLocationBlankingTest.php`, `backend/tests/Support/Mp4Files.php` (builds box trees), `backend/tests/fixtures/social/video-with-location.mp4` and `.mov` (a second of video each, made once with a local ffmpeg; under 50 KB)

**Interfaces — produces:**
- `VideoMagicBytes::detectType(string $firstBytes): ?string` — needs the first 64 bytes. `ftyp` brand `qt  ` is quicktime; image and audio brands (`heic`, `heix`, `mif1`, `msf1`, `avif`, `avis`, `M4A `, `M4B `) are null; any other `ftyp` is mp4; EBML `1A45DFA3` with DocType `webm` is webm.
- `Mp4BoxModel(string $type, int $contentOffset, int $contentLength)`
- `Mp4Boxes::readBoxes(mixed $file, int $offset, int $length): list<Mp4BoxModel>` — seeks over contents; understands 64-bit sizes and size 0 (to the end); throws `VideoUnreadableException` when a size is below its header or past the parent.
- `VideoLocationBlanking::blankLocation(string $path, string $mimeType): void` — webm: nothing to do. Overwrites with spaces, same length: the text of every `©xyz` under `moov/udta` (after its 2-byte length and 2-byte language), and the `data` payload (after its 8-byte type and locale) of each `ilst` entry whose `keys` name starts with `com.apple.quicktime.location.`, in `moov/meta` and `moov/trak/meta`. `meta` is a full box in mp4 (4 extra bytes) and a plain one in mov; tell them apart by whether `hdlr` follows at once.

- [ ] **Step 1: Write the failing tests**

```php
#[DataProvider('files')]
public function testTheTypeComesFromTheFirstBytes(string $firstBytes, ?string $type): void
// 'ftypisom' → video/mp4; 'ftypqt  ' → video/quicktime; EBML + 'webm' → video/webm; EBML + 'matroska' → null
// 'ftypheic', 'ftypavif', 'ftypM4A ' → null; PNG header → null; '' → null

#[DataProvider('realFiles')] // the mp4 and mov fixtures
public function testTheLocationIsGoneAndNothingElseMoved(string $fixture): void
// before: the bytes contain '+52.5200+013.4050/'
// after:  they do not; filesize is unchanged; the mdat content's sha256 is unchanged

public function testAppleKeysAreBlankedAndOtherKeysStay(): void
// keys location.ISO6709 and location.accuracy.horizontal → spaces; com.apple.quicktime.make still 'Apple'

public function testMetadataAfterA64BitMediaBoxIsFound(): void      // ftyp, mdat with a 64-bit size, moov
public function testAFileWithoutLocationIsLeftByteForByte(): void
public function testABoxThatEndsPastItsParentIsUnreadable(): void    // VideoUnreadableException
public function testAFileWithoutAMovieBoxIsUnreadable(): void
public function testMediaDataIsNeverRead(): void
// a sparse 200 MB mdat: memory_get_peak_usage() grows by less than 2 MB
```

- [ ] **Step 2: Run them and see them fail** — `php bin/phpunit tests/Service/Social/Media` → errors "Class … not found".
- [ ] **Step 3: Implement the four classes** as declared above.
- [ ] **Step 4: Run the tests, `composer cs` and `composer stan` on the new files** — all pass.
- [ ] **Step 5: Commit** — `feat(#3111): recognise videos and blank their location`

### Task 2: Chunked upload to our disk

**Files:**
- Create in `backend/src/Service/Social/Media/`: `VideoUploads.php`, `VideoFiles.php`, `VideoSizeCap.php`, `Model/VideoFactsModel.php`, `Model/VideoUploadModel.php`, `Model/StagedVideoModel.php`, `Model/VideoStorageLimitsModel.php`, `Exception/{VideoTooLargeException,VideoStorageFullException,VideoUploadIncompleteException}.php`
- Create: `backend/src/Controller/Api/SocialVideoUploadController.php`, `backend/src/Dto/Social/StartVideoUploadRequest.php`, `backend/src/Http/VideoUploadJson.php`, `backend/src/Http/StagedVideoJson.php`
- Modify: `Service/Social/Media/Model/MediaType.php` (`case Video = 'video'`), `Http/Problem/ExceptionProblems/SocialMediaProblems.php`, `Service/Operations/Worker/PruneSocialCaches.php`, `config/services.yaml` (parameter `social_video_directory: '%env(resolve:CACHE_DIRECTORY)%-social-videos'` in every environment: `/app/var/cache-pools/app-social-videos` on the Docker volume, `shared/var/cache-pools-social-videos` on Strato, per `TEST_TOKEN` in tests)
- Test: `backend/tests/Service/Social/Media/VideoUploadsTest.php`, `backend/tests/Controller/Api/SocialVideoUploadControllerTest.php`, `backend/tests/Service/Operations/Worker/PruneSocialCachesTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces:
  - `VideoFactsModel(int $sizeBytes, ?int $width, ?int $height, ?int $durationMs)`
  - `VideoUploadModel(string $id, int $ownerId, VideoFactsModel $facts, \DateTimeImmutable $expiresAt, ?string $mimeType)` — `mimeType` is null until finished; `CHUNK_BYTES = 8_000_000`; `countChunks(): int`; `expectedChunkBytes(int $number): int`
  - `StagedVideoModel(string $id, int $ownerId, string $mimeType, string $path, VideoFactsModel $facts)`
  - `VideoStorageLimitsModel(int $maxBytesPerUser = 1_000_000_000, int $minFreeBytes = 1_000_000_000)`
  - `VideoSizeCap::IN_REQUEST_BYTES = 60_000_000`; `VideoSizeCap::readMaxBytes(): int` — returns that constant until Task 11.
  - `VideoUploads::startUpload(User $user, VideoFactsModel $facts): VideoUploadModel`, `saveChunk(User $user, string $id, int $number, mixed $body): void` (`$body` is a stream), `finishUpload(User $user, string $id): StagedVideoModel`, `removeUpload(User $user, string $id): void`, `findVideo(int $ownerId, string $id): ?StagedVideoModel`, `keepForAnotherDay(int $ownerId, string $id): void`, `pruneExpired(): int`
  - `StartVideoUploadRequest`: `sizeBytes`, `mimeType`, `?width`, `?height`, `?durationMs`. A declared type outside the three is refused at once (`social_media_unsupported`); at finish only the bytes count.
  - Routes under `/api/social/media/uploads`, `{id}` limited to a UUID: `POST ''`, `PUT /{id}/chunks/{number}`, `POST /{id}/finish`, `DELETE /{id}`; all `ListCacheWriteEffect::None`.
  - Problem types: `social_video_too_large` 413, `social_video_storage_full` 507, `social_video_unreadable` 422, `social_video_upload_incomplete` 409. A wrong type at finish is `social_media_unsupported`; an unknown, expired or foreign id is `staged_media_not_found`.

- [ ] **Step 1: Write the failing service tests** (temporary directory, `MockClock`)

```php
public function testChunksInAnyOrderBecomeTheFile(): void
// 20,000,000 bytes: countChunks() is 3, chunk 3 holds 4,000,000; save 3, 1, 2, finish → sha256 equals the source's
public function testAChunkSentTwiceReplacesTheFirst(): void
#[DataProvider('wrongChunks')] // one byte short, one byte long, number 0, number 4 of 3
public function testAWrongChunkIsRefusedAndNotCounted(…): void       // VideoUploadIncompleteException, then finish refuses too
public function testFinishingWithAMissingChunkIsRefused(): void
public function testFinishingTwiceAnswersTheSame(): void
public function testTheTypeIsReadFromTheFileNotTheRequest(): void
public function testFinishingBlanksTheLocation(): void               // Task 1's mp4 fixture
public function testAFinishedFileThatIsNoVideoIsRefusedAndRemoved(): void
public function testAnotherUsersUploadReadsAsAbsent(): void          // saveChunk, finishUpload, removeUpload, findVideo
#[DataProvider('sizes')] // 60_000_000 starts; 60_000_001 throws VideoTooLargeException
public function testTheSizeIsRefusedAtTheStart(int $sizeBytes, bool $starts): void
public function testTheUsersQuotaCountsUnfinishedUploads(): void      // maxBytesPerUser 100: 60 starts, 41 more is refused
public function testAnUploadThatWouldFillTheDiskIsRefused(): void     // minFreeBytes PHP_INT_MAX
public function testAnUploadExpiresAfterADayAndIsPruned(): void       // +24 h +1 s: findVideo null; pruneExpired() === 1; directory gone
public function testKeepingAVideoMovesItsExpiry(): void
public function testStagingDoesNotHoldTheFileInMemory(): void         // 60 MB in chunks: peak grows by less than 12 MB
```

- [ ] **Step 2: Write the failing controller tests**

```php
public function testAVideoIsUploadedInChunks(): void
// start: 201, body exactly {id, chunkBytes: 8000000, chunkCount: 1}; PUT chunk 1: 204
// finish: 201, mediaType 'video', mimeType 'video/mp4', animated false, preview null, width, height, durationMs, sizeBytes
public function testUnknownDimensionsAnswerNull(): void
public function testATooLargeVideoAnswersItsProblem(): void           // 413 social_video_too_large
public function testOnlyTheStartCountsAgainstTheUploadLimit(): void   // 60 starts pass, the 61st is 429, a chunk still answers 204
public function testRemovingAnUploadDropsIt(): void                   // 204, then finish is 404 staged_media_not_found
#[DataProvider('invalidStarts')] // sizeBytes 0, width 0, durationMs -1, missing sizeBytes → 422
```

- [ ] **Step 3: Extend `PruneSocialCachesTest`** — one expired and one fresh upload: only the expired one goes; a directory that cannot be read gives `RunVerdict::Failed` and a warning.
- [ ] **Step 4: Run them and see them fail**, then implement. The controller passes `$request->getContent(true)`. A chunk is written at its offset with its marker removed first and set last, so an interrupted write never counts. `disk_free_space()` answering false does not refuse.
- [ ] **Step 5: Run the tests, cs, stan on the changed files** — pass.
- [ ] **Step 6: Commit** — `feat(#3111): take video uploads in chunks`

### Task 3: Streamed bodies and long transfers

**Files:**
- Create: `backend/src/Service/Outbound/Fetch/Model/StreamedBodyModel.php`
- Modify: `Service/Outbound/Fetch/Model/ApiRequestModel.php`, `Model/ApiBudgetModel.php`, `GuardedApiClient.php`, `Pass/FailoverRequest.php`
- Test: `backend/tests/Service/Outbound/Fetch/GuardedApiClientTest.php`, `backend/tests/Service/Outbound/Fetch/Model/{ApiRequestModelTest,StreamedBodyModelTest}.php`

**Interfaces — produces:**
- `StreamedBodyModel::fromForm(FormDataPart $form): self` — `contentLength(): int` is the summed length of one pass over `bodyToIterable()`; `openBody(): iterable<string>` starts from the beginning every time.
- `ApiRequestModel::postStreamedForm(string $url, FormDataPart $form): self` — sets `Content-Type` with the boundary and `Content-Length`.
- `ApiRequestModel::transferringUpTo(float $seconds): self` — `timeout` and `max_duration` both become `$seconds`; `waitingUpTo()` keeps its meaning (twice the timeout).
- `ApiRequestModel::reportingUpload(\Closure(int $sentBytes): void $onSent): self` — called from `on_progress` with `size_upload`; what it throws ends the request and reaches the caller unwrapped.

- [ ] **Step 1: Write the failing tests**

```php
public function testAStreamedFormKnowsItsLength(): void
// a DataPart over a 3 MB file plus a description: Content-Length equals strlen of the joined body
public function testASecondAttemptSendsTheWholeBodyAgain(): void
// proxy refuses the connection, direct route answers: the direct attempt's body has the full length
public function testATransferBudgetSetsBothTimeouts(): void          // transferringUpTo(180): timeout 180.0, max_duration 180.0
public function testAnOrdinaryRequestKeepsItsBudget(): void          // waitingUpTo(30): 30.0 and 60.0
public function testTheSenderHearsHowMuchWasSent(): void
public function testAnExceptionFromTheReportEndsTheRequest(): void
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
- Consumes: `VideoUploads::findVideo()`, `VideoSizeCap::readMaxBytes()`.
- Produces:
  - `VideoLimitsModel(array $mimeTypes, int $maxBytes, ?int $maxDurationMs, ?int $maxPixels)`; `assertAllowsVideo(StagedVideoModel $video): void` throws `SocialMediaRefusedException` (an unknown width, height or length passes); `withMaxBytes(int): self`
  - `MediaLimitsModel::$video` (`?VideoLimitsModel`, default null); `withVideo(?VideoLimitsModel): self`; `assertAllowsVideo(VideoAttachmentModel $video): void` — refuses when `$video` is null, and checks `maxAltText`.
  - `VideoAttachmentModel(StagedVideoModel $video, string $altText)`; `uploadKey(): string`, as `MediaAttachmentModel`
  - `PublicationModel::$video` (`?VideoAttachmentModel`); `withVideo(VideoAttachmentModel): self`
  - `DraftMedia::attachMedia(int $ownerId, PublicationModel $publication): PublicationModel` — replaces `PostWriting::resolveMedia()`: a staged video becomes `video`, anything else is looked up as before; a video beside another item throws `SocialMediaRefusedException('A video is posted on its own.')`.
  - Context JSON `media.video`: `{mimeTypes, maxBytes, maxDurationMs, maxPixels}` or null, `maxBytes` capped by `readMaxBytes()`. The writers check against the network's own limits; the install's cap applies at upload start.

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
- Create: `backend/src/Service/Social/Bluesky/BlueskyVideoService.php` (the protocol, taken out of `BlueskyVideoUploads`), `Bluesky/VideoSource/{VideoSourceInterface,GifSource,FileVideoSource}.php`
- Modify: `Bluesky/{BlueskyVideoUploads,BlueskyPostWriter,BlueskyImageEmbeds}.php`, `Media/MediaProcessingWait.php` callers' messages ("the video", not "the animation")
- Test: `backend/tests/Service/Social/Bluesky/{BlueskyVideoServiceTest,BlueskyVideoUploadsTest,BlueskyPostWriterTest}.php`

**Interfaces:**
- Produces:
  - `VideoSourceInterface`: `uploadKey(): string`, `name(): string`, `mimeType(): string`, `sizeBytes(): int`, `dimensions(): ?array{width: int, height: int}`, `readPart(int $offset, int $length): string`
  - `BlueskyVideoService::fetchServiceToken(SocialAccount): string`, `startUpload(string $token, VideoSourceInterface $source): BlueskyVideoUploadModel` (in `Bluesky/Model/`: `jobId`, `partSizeBytes`, `partCount`; `toReference(): array` and `parseReference(array $reference): ?self` for storing it), `sendPart(string $token, BlueskyVideoUploadModel $upload, VideoSourceInterface $source, int $part): void`, `fetchReceivedParts(string $token, string $jobId): list<int>` (`getUploadStatus`), `finishUpload(string $token, string $jobId): string`, `findBlob(string $token, string $jobId): ?array`
  - `BlueskyVideoUploads::uploadGif()` unchanged; `uploadVideo(SocialAccount $account, VideoAttachmentModel $video): array`

- [ ] **Step 1: Write the failing tests**

```php
public function testAVideoIsReadPartByPartFromItsFile(): void
// 25 MB file, partSizeBytes 10,000,000: three uploadPart bodies of 10, 10 and 5 MB, joined sha256 equals the file's
public function testAnInterruptedVideoContinuesWithTheMissingParts(): void
// part 2 fails; the second call asks getUploadStatus (receivedParts [1]) and sends only 2 and 3; one startUpload in all
public function testAVideoOfUnknownSizeStatesNone(): void            // startUpload has no width/height
public function testAVideoPostEmbedsItsBlob(): void
// embed: app.bsky.embed.video, presentation 'default', alt, aspectRatio {width, height}
public function testAVideoOfUnknownSizeCarriesNoAspectRatio(): void
public function testAQuoteCarriesItsVideoBesideTheRecord(): void     // recordWithMedia
public function testAVideoOnALinkPostIsRefused(): void
// every existing GIF test stays green, unchanged
```

- [ ] **Step 2: Run, see them fail, implement.** The upload reference is remembered under the source's key as soon as `startUpload` answers, for the 1800 s of today.
- [ ] **Step 3: Run `php bin/phpunit tests/Service/Social/Bluesky`, cs, stan** — pass.
- [ ] **Step 4: Commit** — `feat(#3111): post videos to bluesky`

### Task 6: Video on Mastodon

**Files:**
- Create: `backend/src/Service/Social/Mastodon/MastodonVideoUploads.php`
- Modify: `Mastodon/{MastodonPostWriter,MastodonMediaReadiness}.php`
- Test: `backend/tests/Service/Social/Mastodon/{MastodonVideoUploadsTest,MastodonPostWriterTest}.php`

**Interfaces — produces:**
- `MastodonVideoUploads::ensureUploaded(SocialAccount $account, VideoAttachmentModel $video): string` — the media id, ready to post; remembered 21,600 s; `forget(SocialAccount, VideoAttachmentModel): void`
- `MastodonVideoUploads::sendVideo(SocialAccount $account, VideoAttachmentModel $video, float $transferSeconds, ?\Closure $onSent = null): array{id: string, processing: bool}` — one streamed `POST /api/v2/media` with `file` and `description`
- `MastodonMediaReadiness::isReady(SocialAccount $account, string $mediaId): bool` — one question; `awaitReady()` uses it.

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
- Create: `video-upload.service.ts`, `video-facts.ts`
- Modify: `composer-media-api.ts`, `composer-dto.ts`, `composer-attachments.ts`
- Test: `video-upload.service.spec.ts`, `video-facts.spec.ts`, `composer-attachments.spec.ts`, `composer-media-api.spec.ts`

**Interfaces — produces:**
- `MediaLimitsDto.video: VideoLimitsDto | null`; `StagedMediaDto` with `mediaType: 'image' | 'video'`, nullable `width`, `height`, `preview`, optional `durationMs`, `sizeBytes`
- `VideoFacts { width: number | null; height: number | null; durationMs: number | null; preview: string | null }`; `readVideoFacts(file: File): Promise<VideoFacts>` — draws one frame, 200 px wide at most; never rejects; gives up after 5 seconds with nulls; revokes its object URL
- `ComposerMediaApi.startVideo(…)`, `sendChunk(id, number, blob)` (upload progress events), `finishVideo(id)`, `removeVideo(id)`
- `VideoUploads.upload(file: File, facts: VideoFacts, resume: VideoUploadHandle | null): Observable<VideoUploadEvent>` — `{kind: 'started', handle}`, `{kind: 'progress', share: number}`, `{kind: 'staged', media: StagedMediaDto}`; `VideoUploadHandle { id: string; chunkBytes: number; sent: ReadonlySet<number> }`
- `Attachment` gains `kind: 'image' | 'video'`, `share: number | null`, `facts: VideoFacts | null`; `ComposerAttachments.addVideo(file: File): void`; `hasVideo: Signal<boolean>`

- [ ] **Step 1: Write the failing specs**

```ts
it('sends the file in chunks, one after the other', …)      // 20 MB → three PUTs of 8, 8 and 4 MB, then finish
it('reports the share of all bytes sent', …)                // halfway through chunk 2 of 20 MB → 0.6
it('repeats a failed chunk twice by itself', …)             // two 503 then 204: no failure surfaces
it('gives up on a refusal at once', …)                      // 413 at start: one request, the problem's text on the item
it('continues with the missing chunks on retry', …)         // chunk 2 failed three times; retry: no new start, no chunk 1
it('starts over when the server no longer knows the upload', …) // staged_media_not_found on retry → a new start
it('drops the upload when the attachment is removed', …)    // unsubscribes and sends DELETE
it('drops an unfinished upload when the composer closes', …)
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
| `videoOverInstall` | This installation takes videos of up to {{ megabytes }} MB. |
| `videoLabel` | Video, {{ length }} |
| `videoUploading` | Uploading video, {{ percent }} % |
| `videoAltPlaceholder` | Describe the video |

New problem texts: `social_video_too_large` "This video is too large for this installation.", `social_video_storage_full` "There is no room for this video right now. Try again tomorrow.", `social_video_unreadable` "This video file cannot be read.", `social_video_upload_incomplete` "The video did not arrive completely. Try again." Reword in all four languages the texts that name an image or GIF but now cover a video: `social_media_unsupported`, `staged_media_not_found`, `social_media_processing`, `social_media_refused`, `social.composer.media.{none,expired,failedBlocks,drop,remove}`.

- [ ] **Step 1: Write the failing specs**

```ts
it('takes a video from the picker, a drop and the clipboard', …)
it('offers no video while no active lane takes one', …)          // a Lemmy lane alone: the accept list has no video type
it('refuses a video beside an image, and an image beside a video', …) // videoAlone, besideVideo; nothing is uploaded
it('refuses a file over every active lane cap before uploading', …)   // 60,000,001 bytes, both caps 60 MB → videoOverInstall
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

### Task 10: Finish PR 1

- [ ] **Step 1: Docs** — `docs/features.md` (video up to 60 MB), `docs/architecture.md` §6 (the upload endpoints pass the iOS checklist) and §9 (`Social/Media` holds files). Commit `docs(#3111): describe video uploads`.
- [ ] **Step 2: Whole-branch review, then `/simplify`**, fixes committed.
- [ ] **Step 3: The full gate set of `CLAUDE.md` "Testing"**, once; quote the results.
- [ ] **Step 4: Live check** with the Bluesky and Mastodon test accounts: a phone `.mov` with a location (post and reply), a webm, a Bluesky quote; the video plays on both networks. Scan the dev log.
- [ ] **Step 5: Pull request into `develop`**, naming the issue without closing it (`Part of #3111`). Merge only on Lars's go. PR 2 starts from fresh `develop` afterwards.

---

# PR 2 — large videos by the worker

### Task 11: Know whether the worker runs

**Files:**
- Create: `backend/src/Service/Foundation/WorkerPresence/PersistentWorker/PersistentWorkerInterface.php`
- Modify: `Service/Curation/Recommendation/Run/WorkerPresence.php` and the callers of `hasPersistentRecommendationWorker()`, `Service/Social/Media/{VideoSizeCap,VideoUploads}.php`
- Test: `WorkerPresenceTest.php`, `backend/tests/Service/Social/Media/VideoSizeCapTest.php`, `SocialTextPostControllerTest.php`

**Interfaces — produces:**
- `PersistentWorkerInterface::isPersistentWorkerRunning(): bool` (replaces `hasPersistentRecommendationWorker()`), `markPersistentWorker(): void`
- `VideoSizeCap::MAX_BYTES = 300_000_000`; `readMaxBytes(): int` — 300,000,000 with a running worker, else 60,000,000

- [ ] **Step 1: Write the failing tests** — heartbeat 960 s old → 300,000,000; 961 s → 60,000,000; none → 60,000,000; only an on-demand drainer → 60,000,000. The context answers `media.video.maxBytes` 300000000 for Bluesky and the instance's 41943040 for Mastodon with a fresh heartbeat. A start of 300,000,001 bytes is refused with a worker.
- [ ] **Step 2: Run, see them fail, implement; `composer stan` reports no module cycle** — pass.
- [ ] **Step 3: Commit** — `feat(#3111): allow full video sizes with a worker`

Until Task 15 a video over 60 MB would be posted in the request, so Tasks 11 to 15 ship together.

### Task 12: The job row

**Files:**
- Create: `backend/src/Entity/{SocialVideoPost,SocialVideoPostDraft,SocialVideoPostProgress,SocialVideoPostOutcome}.php` (the last three embeddables), `backend/src/Enum/{SocialVideoPostState,SocialVideoPostKind}.php`, `backend/src/Repository/SocialVideoPostRepository.php`, `backend/migrations/Version20261222120000.php`
- Modify: `backend/tests/…/BackupSchemaCoverageTest.php` (listed as never backed up)
- Test: `backend/tests/Repository/SocialVideoPostRepositoryTest.php`, `backend/tests/Entity/SocialVideoPostTest.php`

**Interfaces — produces:**
- `SocialVideoPostState`: `waiting, uploading, processing, publishing, posted, failed, cancelled`; `isFinished(): bool`. `SocialVideoPostKind`: `post, reply, quote`.
- Table `social_video_post`: `user_id` and `social_account_id` (cascade), `kind`, `entry_id` (nullable, set null), `target_address`; draft: `upload_id`, `size_bytes`, `text`, `alt_text`, `visibility`, `content_warning`, `language`, `idempotency_key`; progress: `state`, `percent`, `network_upload` (JSON), `progressed_at`, `not_before`, `attempts`, `claimed_until`, `publish_started_at`; outcome: `problem_type`, `retryable`, `posted_address`, `posted_url`, `finished_at`; `created_at`, `expires_at`. Unique `(user_id, idempotency_key)`; indexes `(state, progressed_at)` and `(finished_at)`.
- Entity methods: `restart(\DateTimeImmutable $now)`, `finishPosted(string $address, ?string $url, \DateTimeImmutable $now)`, `fail(string $problemType, bool $retryable, \DateTimeImmutable $now)`, `postpone(\DateTimeImmutable $notBefore)`
- Repository, each write one conditional statement: `claimNext(\DateTimeImmutable $now): ?SocialVideoPost`, `release(SocialVideoPost)`, `cancel(int $id, \DateTimeImmutable $now): bool` (false from `publishing` on), `beginPublishing(int $id, \DateTimeImmutable $now): bool` (false once cancelled; keeps an earlier `publish_started_at`), `recordProgress(int $id, SocialVideoPostState $state, int $percent, \DateTimeImmutable $now): bool` (false once cancelled), `rememberUpload(int $id, array $networkUpload): void`, `findExpired(\DateTimeImmutable $now): list<SocialVideoPost>`, `deleteFinishedBefore(\DateTimeImmutable $cutoff): int`, `hasWork(\DateTimeImmutable $finishedCutoff): bool`, `backlog(): QueueBacklogModel`, `findVisibleForUser(User): list<SocialVideoPost>`, `findOneForUser(User, int $id): ?SocialVideoPost`, `findByKey(User, string $key): ?SocialVideoPost`

- [ ] **Step 1: Write the failing tests**

```php
public function testTheLongestWaitingJobIsClaimedFirst(): void
public function testAClaimedJobIsNotClaimedAgain(): void            // two calls, one job: the second answers null
public function testAnAbandonedClaimIsTakenUpAfterFifteenMinutes(): void // +900 s null, +901 s the job
public function testAPostponedOrFinishedJobIsNotClaimed(): void
public function testTwoJobsTakeTurns(): void                         // claim A, progress, release, claim → B
public function testACancelledJobTakesNoProgressAndNeverPublishes(): void
public function testAJobBeingPublishedCannotBeCancelled(): void
public function testOneKeyMakesOneJobPerUser(): void                 // unique violation; another user may use the key
public function testTheBacklogCountsFromTheLastProgress(): void
public function testDeletingAnEntryKeepsTheJobAndTheAccountTakesItAlong(): void
```

- [ ] **Step 2: Run, see them fail, implement.** Read the clock through `NaiveUtcClock`, as its neighbours do.
- [ ] **Step 3: Verify the migration** from empty on SQLite and on a scratch MySQL database, up, down and up, then `doctrine:schema:validate` → in sync; then migrate the dev database.
- [ ] **Step 4: Run the tests on SQLite and MySQL (`docker compose exec php php bin/phpunit tests/Repository/SocialVideoPostRepositoryTest.php`), cs, stan** — pass.
- [ ] **Step 5: Commit** — `feat(#3111): store videos that wait for the worker`

### Task 13: Sending in steps, per network

**Files:**
- Create: `backend/src/Service/Social/VideoPost/VideoTransfer/VideoTransferInterface.php`, `VideoPost/VideoTransferProgress/VideoTransferProgressInterface.php`, `VideoPost/Model/VideoTransferModel.php`, `VideoPost/Exception/VideoPostCancelledException.php`, `Bluesky/BlueskyVideoTransfer.php`, `Mastodon/MastodonVideoTransfer.php`
- Modify: `Publishing/Model/{VideoAttachmentModel,MediaReferenceModel}.php`, `Publishing/DraftMedia.php`, `Bluesky/BlueskyPostWriter.php`, `Mastodon/MastodonPostWriter.php`
- Test: `backend/tests/Service/Social/Bluesky/BlueskyVideoTransferTest.php`, `backend/tests/Service/Social/Mastodon/MastodonVideoTransferTest.php`, the two writer tests

**Interfaces:**
- Consumes: `BlueskyVideoService` (Task 5), `MastodonVideoUploads::sendVideo()`, `MastodonMediaReadiness::isReady()` (Task 6), `markPersistentWorker()` (Task 11).
- Produces:

```php
#[AutoconfigureTag('app.social_video_transfer')]
interface VideoTransferInterface
{
    /** @param array<mixed> $networkUpload what earlier steps remembered; empty at first */
    public function advance(
        SocialAccount $account,
        VideoAttachmentModel $video,
        array $networkUpload,
        VideoTransferProgressInterface $progress,
    ): VideoTransferModel;

    /** How long an unanswered publish may be repeated; null when the network tells a repeat apart for good. */
    public function repeatablePublishSeconds(): ?int; // Bluesky null, Mastodon 3000
}

interface VideoTransferProgressInterface
{
    /** @param array<mixed> $networkUpload */
    public function rememberUpload(array $networkUpload): void;

    /** @throws VideoPostCancelledException */
    public function reportSent(int $sentBytes): void;
}
```

  - `VideoTransferModel::sending()`, `::processing()`, `::ready(array $networkUpload)`; `state: SocialVideoPostState`, `networkUpload: ?array`
  - `VideoAttachmentModel::$networkUpload` and `MediaReferenceModel::$networkUpload` (`?array`, default null): a writer that finds it embeds that upload and calls no upload code and no `MediaUploadMemory`.

- [ ] **Step 1: Write the failing tests**

```php
// Bluesky (MockClock; each part takes 6 s)
public function testAStepSendsPartsForAboutTwentySeconds(): void      // 10 parts: 4 sent, state uploading
public function testTheUploadIsRememberedBeforeTheFirstPart(): void   // rememberUpload() precedes uploadPart
public function testTheNextStepSendsOnlyWhatIsMissing(): void         // getUploadStatus receivedParts [1,2,3,4] → starts at 5
public function testProcessingIsAskedForOnce(): void                  // one getJobStatus, no sleep, state processing
public function testAFinishedBlobIsReady(): void
public function testAnUploadBlueskyForgotStartsAnew(): void           // getUploadStatus not found → a new startUpload
public function testACancelStopsBeforeTheNextPart(): void
// Mastodon
public function testTheWholeFileGoesInOneRequestOfAtMostTenMinutes(): void // timeout and max_duration 600.0
public function testTheHeartbeatIsMarkedRightBefore(): void
public function testProgressIsReportedEveryFewSeconds(): void         // reports at least 3 s apart, and the last one
public function testARememberedMediaIdIsNotSentAgain(): void
// Writers
public function testAPostUsesTheUploadItIsHanded(): void              // both networks: no upload request at all
```

- [ ] **Step 2: Run, see them fail, implement; run both modules' tests, cs, stan** — pass, no module cycle.
- [ ] **Step 3: Commit** — `feat(#3111): send a video to a network in steps`

### Task 14: One step of a job

**Files:**
- Create in `backend/src/Service/Social/VideoPost/`: `VideoPostSweep.php`, `VideoPostStep.php`, `VideoPostPublishing.php`, `VideoTransferProgress/StoredTransferProgress.php`, `VideoPostFailureNamer/VideoPostFailureNamerInterface.php`, `Model/{VideoPostFailureModel,VideoPostSweepReportModel}.php`, `Exception/{VideoPostMayBePostedException,VideoPostTargetGoneException,VideoPostExpiredException}.php`; `backend/src/Http/Problem/ProblemVideoPostFailureNamer.php`; `backend/src/Http/Problem/ExceptionProblems/SocialVideoPostProblems.php`
- Modify: `Publishing/{PostWriting,TextPosts,SocialResponses}.php`, `Publishing/PostWriter/PostWriterInterface.php` and its three implementers
- Test: `backend/tests/Service/Social/VideoPost/{VideoPostStepTest,VideoPostSweepTest,VideoPostPublishingTest}.php`

**Interfaces:**
- Produces:
  - `PostWriterInterface::assertPublishable(SocialAccount, PublicationModel): void` — the length and media checks `publish()` makes today, which now calls it. `PostWriting`, `TextPosts` and `SocialResponses` each get `assertPublishable(…)` with the arguments of their publish method, `SocialResponses` with its target lookup; no upload, no post.
  - `VideoPostPublishing::assertPublishable(SocialVideoPost): void`, `publish(SocialVideoPost): PublishedPostModel` — rebuilds draft and target from the row and calls `TextPosts` or `SocialResponses`; no entry left, or a reply target the network no longer has, throws `VideoPostTargetGoneException`.
  - `VideoPostStep::advance(SocialVideoPost): void`; `VideoPostSweep::sweep(): VideoPostSweepReportModel` (a `VerdictReportInterface`) — fails expired jobs, deletes finished ones older than 7 days, claims one job, advances it, releases it.
  - `VideoPostFailureNamerInterface::nameFailure(\Throwable): VideoPostFailureModel` (`problemType`), implemented on `ProblemCatalog::resolve()`.
  - Problem types: `social_video_may_have_posted`, `social_video_target_gone`, `social_video_expired`. Not retryable: the first two, and `staged_media_not_found`. Retryable: everything else that fails.

Rules of a step, in order:

| Situation | What happens |
|---|---|
| Cancelled, or `expires_at` passed | stop; expired fails with `social_video_expired`, or `social_video_may_have_posted` when it was already `publishing` |
| `waiting` | `assertPublishable`; then the first transfer step |
| `uploading`, `processing` | `advance()`; ready → publish in the same step |
| `publishing` (an earlier step was cut off or unanswered) | within `repeatablePublishSeconds()` of `publish_started_at`, or null: publish again; later: `social_video_may_have_posted` |
| Unreachable, throttled, still processing | `postpone()` by 30 s, 60 s, 120 s … at most 600 s; state unchanged |
| Outcome unknown while publishing | stays `publishing`, postponed likewise |
| Any other failure | `fail()`; a definite refusal of the publish also clears `publish_started_at` |

- [ ] **Step 1: Write the failing tests** (fake transfer, `MockClock`, real repository)

```php
public function testAJobGoesFromWaitingToPosted(): void                // address and url stored, finished_at set
public function testADeletedTargetFailsBeforeAnythingIsSent(): void    // no transfer call, not retryable
public function testAnUnreachableNetworkIsRetriedWithGrowingPauses(): void // 30, 60, 120, 240, 480, 600, 600
public function testAJobFailsAfterTwoHours(): void
public function testARefusalFailsAtOnceWithItsProblemType(): void      // BlueskyVideoRefusedException → today's type, retryable
public function testACancelBeforePublishingPostsNothing(): void        // cancelled during the transfer, and right before publishing
public function testAnUnansweredMastodonPostIsRepeatedWithinFiftyMinutes(): void // +2999 s: same key, posted once
public function testAnUnansweredMastodonPostIsNotRepeatedLater(): void // +3001 s: may_have_posted, not retryable, no request
public function testAnUnansweredBlueskyPostIsLookedUpAtAnyTime(): void // the record exists → posted, one createRecord in all
public function testAStepCutOffWhilePublishingIsTakenUpAgain(): void
public function testAnAccountThatNeedsAReconnectFailsItsJobOnly(): void // the next sweep advances the other user's job
public function testAnUnexpectedErrorFailsTheJobAndIsLogged(): void    // a LogicException: failed, error logged, claim released
public function testFinishedJobsGoAfterSevenDays(): void
```

- [ ] **Step 2: Run, see them fail, implement; run `php bin/phpunit tests/Service/Social tests/Http`, cs, stan** — pass.
- [ ] **Step 3: Commit** — `feat(#3111): advance a waiting video one step at a time`

### Task 15: Queue from the publish endpoints, and the job endpoints

**Files:**
- Create: `backend/src/Service/Social/VideoPost/{PostDispatch,VideoPosts}.php`, `VideoPost/Factory/SocialVideoPostFactory.php`, `VideoPost/Model/{DispatchedPostModel,VideoPostStatusModel}.php`, `VideoPost/Exception/{VideoPostNotFoundException,VideoPostNotRetryableException,VideoPostBeingPostedException}.php`, `backend/src/Controller/Api/SocialVideoPostController.php`, `backend/src/Http/{VideoPostJson,DispatchedPostResponse}.php`
- Modify: `Controller/Api/{SocialTextPostController,EntrySocialPostController}.php`, `SocialVideoPostProblems.php`
- Test: `backend/tests/Controller/Api/{SocialVideoPostControllerTest,SocialTextPostControllerTest,EntrySocialPostControllerTest}.php`, `backend/tests/Service/Social/VideoPost/PostDispatchTest.php`

**Interfaces — produces:**
- `PostDispatch::publishText(User, TextPostTargetModel, PublicationModel): DispatchedPostModel`, `respond(User, ResponseTargetModel, ComposerKind, PublicationModel): DispatchedPostModel` — a video over `VideoSizeCap::IN_REQUEST_BYTES` is checked with `assertPublishable`, stored and kept for another day; anything else goes to `TextPosts` or `SocialResponses` as today. `DispatchedPostModel` holds either `published` or `job`.
- `VideoPosts::findAll(User): list<VideoPostStatusModel>`, `retry(User, int $id): VideoPostStatusModel`, `remove(User, int $id): void`
- `GET /api/social/video-posts` → `{jobs: [Job]}`; `POST /{id}/retry` → `200 Job`; `DELETE /{id}` → `204`. `Job`: `{id, network, accountHandle, state, percent, problemType, canRetry, url, profileUrl}`; `percent` is null outside `uploading`; `profileUrl` through the network's existing profile address helper.
- `202 {job: Job}` from the three publish endpoints. Problem types: `social_video_not_retryable` 409, `social_video_being_posted` 409, `social_video_post_not_found` 404.

- [ ] **Step 1: Write the failing tests**

```php
public function testAVideoOfSixtyMegabytesIsPostedAtOnceEvenWithAWorker(): void // 201, no job row
public function testALargerVideoIsHandedToTheWorker(): void           // 60,000,001 bytes: 202, state waiting, no request to the network's media API
public function testReplyAndQuoteAreHandedOverToo(): void
public function testADoubleSendMakesOneJob(): void                     // same key: both 202 with the same id
public function testATooLongTextFailsAtOnce(): void                    // today's 422, no job row
public function testAJobPastItsTwoHoursReadsAsFailedWithoutAWorker(): void // state failed, social_video_expired, row untouched
public function testRetryGivesTwoNewHoursAndKeepsTheFile(): void
public function testRetryWithoutAFileOrAfterMaybePostedIsRefused(): void // 409
public function testDeletingCancelsAnUnfinishedJobAndDropsAFinishedOne(): void
public function testAJobBeingPostedCannotBeDeleted(): void             // 409 social_video_being_posted
public function testAnotherUsersJobIsNotFound(): void
```

- [ ] **Step 2: Run, see them fail, implement.** A concurrent double Send ends in the unique index: catch the violation and read the row by its key. Test files of 60 MB are sparse, with a valid header.
- [ ] **Step 3: Run the tests on both engines, cs, stan** — pass.
- [ ] **Step 4: Commit** — `feat(#3111): hand large videos to the worker`

### Task 16: The scheduled task and its Background tasks row

**Files:**
- Create: `backend/src/Service/Operations/Worker/SendSocialVideos.php`, `backend/src/Service/Social/VideoPost/FeatureUse/VideoPostsInUse.php`
- Modify: `Enum/PlannedTask.php` (`VideoPosts = 'video_posts'`, 10 s, sole driver Scheduler), `Operations/PlannedTask/{ScheduledPlannedTasks,PlannedTaskBacklogs}.php`, `Operations/Queue/Model/QueueName.php` (`VideoPosts = 'video_posts'`, its oldest is a wait), `Operations/Queue/QueueDepthList/QueueDepths.php`, `frontend/src/app/admin/admin.models.ts`, the four i18n files (`settings.tasks.name.video_posts` "Large videos in posts", `settings.tasks.queue.video_posts` "Videos waiting to be sent")
- Test: `backend/tests/Service/Operations/Worker/{SendSocialVideosTest,WorkerScheduleWiringTest,TakingTurnsTest}.php`, `PlannedTaskTest`, `QueueDepthsTest`, the planned-task overview test, `tasks-section.component.spec.ts`

- [ ] **Step 1: Write the failing tests**

```php
// TakingTurnsTest: the container's 'worker' schedule through Symfony's MessageGenerator with a MockClock;
// a two-step recommendation run and a three-step video, both unfinished, each message handled as it is taken
public function testVideoAndRecommendationStepsAlternate(): void
// recorded order holds 'run' and 'video' in turn until one of them is finished; no two 'video' without a 'run' between
// SendSocialVideosTest: one job advances one step per firing; the report is NothingDue without work
// VideoPostsInUse: false with no rows; true with an unfinished job; true with a job finished 7 days ago; false with one finished today
// Overview: no row without the scheduler as driver, and none while not in use; the row carries the queue's count and wait
// Overview: jobs whose last progress is 10 s old → on time; an hour old → piling up
```

- [ ] **Step 2: Run, see them fail, implement.** `#[AsPeriodicTask(frequency: '10 seconds', schedule: 'worker')]`; no maintenance-tick sweep.
- [ ] **Step 3: Run the backend tests, cs, stan, and `tasks-section.component.spec.ts` in the container** — pass.
- [ ] **Step 4: Commit** — `feat(#3111): send waiting videos on the worker's schedule`

### Task 17: The composer hands over

**Files (in `frontend/src/app/reader/social/`):**
- Modify: `composer/{composer-dto,composer-api,composer-lane,composer-lanes,composed-post,composer.service}.ts`, `composer/composer-dialog.component.*`, `composer/post-sent-dialog.component.*`, `text-post-composer.service.ts`, every other caller of `Composer.open()` and `announce()` (`grep -rn "composer\.\(open\|announce\)" frontend/src/app`), the i18n files
- Create: `video-posts/{video-posts-api,video-post-dto}.ts`
- Test: the matching specs

**Interfaces — produces:**
- `VideoPostDto { id; network; accountHandle; state; percent: number | null; problemType: string | null; canRetry: boolean; url: string | null; profileUrl: string | null }`
- `ComposerApi.send(): Observable<PublishedPostDto | { job: VideoPostDto }>`
- `ComposerLane.queued: Signal<VideoPostDto | null>`; a queued lane is no longer pending.
- `ComposerResult { posts: SentPost[]; queued: VideoPostDto[] }`, what `Composer.open()` emits and `announce()` takes; `announce()` opens no dialog when `posts` is empty.
- `VideoPostsApi.list()`, `retry(id)`, `remove(id)`
- Key `social.posted.videoQueued`: "{{ network }}: your video is being sent"

- [ ] **Step 1: Write the failing specs**

```ts
it('counts a lane the worker took as done', …)               // Bluesky 202, Mastodon fails: resend goes to Mastodon alone
it('says which networks still get the video', …)             // one 201, one 202 → the dialog with one videoQueued line
it('just closes when the worker took every lane', …)         // no dialog
it('leaves the comments alone for a queued reply', …)        // callers insert only what is in posts
```

- [ ] **Step 2: Run in the container, see them fail, implement, run again, `npx ng build`** — pass.
- [ ] **Step 3: Commit** — `feat(#3111): show when a video is handed over`

### Task 18: Progress for the author

**Files:**
- Create in `frontend/src/app/reader/`: `social/video-posts/video-posts.service.ts`, `social/video-posts/video-post-progress.component.{ts,html,scss}`, `state/progress-pill.service.ts`, `shell/run-progress/run-progress.component.{ts,html,scss}`
- Modify: `state/recommendations.service.ts`, `shell/header/reader-header.component.{ts,html}`, `shell/reader-shell.component.html` (line 411), `shell/reader-boot-loads.service.ts`, `text-post-composer.service.ts` and the callers of Task 17, the i18n files
- Test: a spec beside each new file, `recommendations.service.spec.ts`, `reader-header.component.spec.ts`

**Interfaces — produces:**
- `VideoPostsService.adopt(jobs: VideoPostDto[]): void` (after a send), `load(): void` (at boot), `unfinished: Signal<VideoPostDto[]>`, `running: Signal<boolean>`, `share: Signal<number | null>`; polls every 4000 ms while `running()`, stops on sign-out and clears its jobs.
- `ProgressPill.begin(source: 'recommendations' | 'videos')`, `end(source)`, `show()`, `hidden: Signal<boolean>`, `announce(toast: ToastData)` — the only owner of the pill: it shows `RunProgressComponent` on a narrow layout while a source is active, follows a layout change as `RecommendationsService` does today, and raises the pill again after an announcement when a source is still active. `RecommendationsService` loses `showRunPill()`, `pillHidden` and its layout effect to it.
- `RunProgressComponent` (`app-run-progress`) stacks `app-for-you-progress` and `app-video-post-progress`; the header and the pill both use it.
- On a narrow layout with `pill.hidden()`, the reader header shows a button that calls `pill.show()`.

Texts (`social.videoPosts.*`, en):

| Key | English |
|---|---|
| `waiting` | Your video for {{ network }} is waiting for its turn |
| `sending` | Sending your video to {{ network }} · {{ percent }} % |
| `processing` | {{ network }} is processing your video |
| `several` | Sending {{ count }} videos · {{ percent }} % |
| `posted` / `open` | Posted to {{ network }} / Open |
| `failed` | Your video was not posted to {{ network }}: {{ reason }} |
| `retry` / `discard` / `profile` | Retry / Discard / Open profile |
| `show` | Show progress |

`problem.social_video_may_have_posted` "The post may already be out. Check your profile.", `problem.social_video_target_gone` "The post you answered is gone.", `problem.social_video_expired` "It could not be sent within two hours.", `problem.social_video_being_posted` "It is already being posted.", `problem.social_video_not_retryable` "This video cannot be sent again. Add it to a new post."

- [ ] **Step 1: Write the failing specs**

```ts
it('shows the job, then the toast with Open, and dismisses it on the server', …) // posted → toast, DELETE, no second toast on reload
it('shows a failure with its reason, Retry and Discard', …)     // canRetry false → no Retry; may_have_posted → Open profile
it('shows an open failure again at the next start', …)
it('combines several jobs into one share', …)                   // 68 % and waiting → 'Sending 2 videos', 34
it('polls every four seconds and stops when nothing is left', …)
it('keeps polling through a failed poll', …)
it('forgets the jobs on sign-out', …)
it('stacks both displays, in the pill and in the header', …)    // run and video at once, narrow and wide
it('keeps the pill for the video when the run finishes', …)     // ready toast first, then the pill again
it('offers the closed pill back in the header', …)
it('announces only the phrase, not each percent', …)            // the percentage is aria-hidden, as the estimate is today
```

- [ ] **Step 2: Extend the shared toast.** It has one action, and a failure needs two: `ToastData` gains an optional second action, shown as a ghost button, with its spec.
- [ ] **Step 3: Run in the container, see them fail, implement, run again, `npx ng build`** — pass; the existing recommendation specs stay green apart from the moved members.
- [ ] **Step 4: Look at it**, wide and phone portrait, light and dark: video alone, video and run together, processing, finished, failed. Send the screenshots to Lars.
- [ ] **Step 5: Commit** — `feat(#3111): show the author how the video is doing`

### Task 19: Finish PR 2

- [ ] **Step 1: Docs** — `docs/features.md` (sizes with and without a worker), `docs/architecture.md` §9 (`Social/VideoPost`, `Foundation/WorkerPresence`), `docs/docker-production.md` (up to 1 GB of staged video per user; the worker's part). Commit `docs(#3111): describe large videos`.
- [ ] **Step 2: Whole-branch review, then `/simplify`**, fixes committed.
- [ ] **Step 3: The full gate set**, once, with `composer perf` (new queries); quote the results.
- [ ] **Step 4: Live check** with the test accounts on the Docker stack: a video over 60 MB to Bluesky and Mastodon together while a recommendation run is active; both progress lines move, the Background tasks row appears and goes, both posts play. Close the browser during one upload to a network. Cancel one. The worker has to run the new code: ask Lars before restarting its container.
- [ ] **Step 5: Pull request into `develop`** with `Closes #3111`. Merge only on Lars's go; afterwards check that the issue closed.
