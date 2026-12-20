# Images in social posts — design (#2475)

Grilled 2026-12-20. Video is #3111.

## Intent

The composer can write a post, reply or quote, but cannot attach a picture. People want to post
screenshots, photos and animated GIFs to Bluesky and Mastodon from the reader, the way their
networks' own apps let them.

## Goals

- Images on **new posts, replies and quotes**, on **Bluesky and Mastodon**.
- Three ways in: an attach button (the phone's photo picker), drag & drop onto the composer dialog,
  and paste — clipboard image data, or a pasted text that is one URL pointing at an image.
- JPEG, PNG, WebP and GIF, **animated GIF included**.
- Alt text per image, optional, with a quiet "no description" marker when empty.
- Each network gets its own upload; a failure on one network never blocks the others.
- Limits come from the network: Bluesky's constants, Mastodon's from the instance.

## Non-goals

- Link posts with images (on Bluesky the card and the images share one embed).
- Images on a **Mastodon quote**: the API accepts it, but Mastodon's own composer refuses
  ("Quoting is not allowed with media attachments"); we follow the composer.
- Lemmy: with images attached its lane is disabled with a reason, never posted without them.
- Video files, upload progress bars, captions: #3111.
- Reordering attachments; Bluesky `embed.gallery` (more than 4).
- ffmpeg or any server-side transcoding.

## Rulings

| # | Ruling |
|---|---|
| Q1 | Posts, replies, quotes; not link posts. |
| Q2 | Lemmy disabled with a reason when media is attached. |
| Q3 | Button, drop and paste; a pasted single URL is checked server-side and becomes an attachment if it is an image. |
| Q4 | Alt text optional, marker when missing, never blocks Send. |
| Q5, Q21 | JPEG, PNG, WebP, GIF incl. animated. No ffmpeg: Bluesky's video service transcodes the GIF itself. |
| Q6 | A failed upload fails that lane's post entirely; the text never goes out without its images. |
| Q7 | Order added, remove per thumbnail, no reordering. |
| Q8 | Staged upload: `POST /api/social/media`, then the JSON publish request references ids. |
| Q9 | Server fits each image to each network's caps at publish time, with GD. |
| Q10 | JPEGs re-encoded once at staging: orientation applied, all metadata (GPS) dropped. |
| Q12 | Mastodon needs `write:media`; hint and docs gain it; a missing scope maps to `social_token_scope_missing`. |
| Q13 | One cached Mastodon instance-configuration reader serves both the character and the media limits. |
| Q14 | The composer allows the largest limit among active lanes; an over-limit lane warns like the length counter. |
| Q15 | `MediaAttachmentModel` carries a media type; only images accepted now. |
| Q17 | Staged media is owner-bound, 24 h, 20 MB and 24 MP max, type by magic bytes, own rate limiter. |
| Q18 | Only a paste whose whole text is one URL is checked. |
| Q19 | The per-network upload reference is cached per account and staged media. |
| Q20 | The staging response carries a small preview data URI. |
| Q22 | An animated GIF is the only attachment, on both networks; the composer enforces it. |
| Q23 | Async processing polled inside the publish request, at most 30 s, resumable on retry. |
| Q24 | Bluesky `embed.images`, max 4. |
| Q25 | No images on Mastodon quotes. |
| Q26 | Alt-text limit from the Mastodon instance (fallback 1500), per-lane like the length counter. |
| Q27 | Fit to byte and pixel caps; Bluesky gets `aspectRatio`. |
| Q29 | Staged bytes in their own filesystem cache pool, never Redis or the database. |
| Q30 | One spec and plan, two PRs: still images, then animated GIFs. |

## Design

### Staging endpoint (iOS-friendly)

- Two paths, bearer auth, both answering the same shape:
  - `POST /api/social/media` takes the raw image bytes as the body, with `Content-Type: image/*`
    (no multipart, no form fields);
  - `POST /api/social/media/url` takes `application/json` `{ "url": "…" }`, fetched through
    `GuardedImageDownloaderInterface` (the SSRF boundary; no new fetch path).
- The type is decided by `ImageMagicBytes`, never by the header. Accepted: JPEG, PNG, WebP, GIF.
  Over 20 MB or 24 MP → a typed exception and a problem type. 24 MP keeps the GD bitmap of the
  largest image inside prod Docker's 256M `memory_limit`.
- A JPEG is re-encoded once (orientation from EXIF applied, metadata dropped). PNG/WebP/GIF keep
  their pixels; metadata chunks are dropped where that is possible without re-encoding — the plan
  names what GD can and cannot do here.
- Response `201`: `{ id, mediaType: "image", mimeType, width, height, animated, preview }`, the
  preview a data URI about 200 px wide (a still frame for a GIF).
- Rate limit: a new `socialMediaUploadLimiter` (about 60 per hour per user).
- Not an image URL → a problem type the client reads as "paste as text".

### Staged media store

- `StagedMediaModel` (bytes, mime type, width, height, animated, owner id) in a new
  `social.staged_media.cache` pool, `cache.adapter.filesystem`, 24 h; array adapter in test.
- Read only by its owner: another user's id reads as absent.
- Not deleted after a post: another lane may still retry with it.
- Nothing prunes filesystem pools today (`social.bluesky_post_keys.cache` grows too). A planned
  maintenance task prunes both pools (`PruneableInterface`).

### Publication

- `MediaAttachmentModel` (`MediaType` enum with `Image` only, staged id, alt text) and
  `PublicationModel::withMedia(list<MediaAttachmentModel>)`, separate from the single embed slot, so
  a reply or a Bluesky quote carries media without a combined embed type.
- `PostDraftFields` gains `media: list<{id, altText}>`; the controllers resolve the ids to staged
  media for the current user (unknown or expired id → problem type) and hand the service a
  `Publishing` value, never the DTO.
- Link posts reject media; a Mastodon quote with media is rejected by the Mastodon writer and its
  composer defaults allow none.

### Composer defaults

- `ComposerDefaultsModel` gains a media-limits value: max attachments, accepted mime types, byte
  cap, pixel cap, alt-text limit (nullable = none), and whether animated GIF is allowed.
- Bluesky: 4, 2,000,000 bytes per image, no pixel cap, no alt limit; an animated GIF goes through the video
  service, so its byte cap is the 20,000,000-byte staging cap. Mastodon's animated cap is its image limit.
- Mastodon: from `/api/v2/instance` — `statuses.max_media_attachments`,
  `media_attachments.image_size_limit`, `image_matrix_limit`, `supported_mime_types`,
  `description_limit` (fallback 1500). One reader replaces `MastodonStatusLimit`'s fetch and serves
  both limits, behind a cache decorator (about 1 h per instance; the uncached reader behind the
  interface).
- Lemmy, link posts, Mastodon quotes: no media.
- The composer context JSON carries the limits.

### Network upload at publish time

- A per-network uploader fits the staged image to that network's caps (scale down, step JPEG
  quality; an animated GIF is never resized, so over the cap it fails that lane up front),
  uploads it, and caches the reference by account + staged id for the staged lifetime. Writers
  build the post from the references.
- **Bluesky**: `uploadBlob` per image → `app.bsky.embed.images` (`image`, `alt`, `aspectRatio`);
  with a quote → `app.bsky.embed.recordWithMedia`. Upload stays inside the lazy `$fields` closure,
  so a resend that finds its post uploads nothing.
- **Mastodon**: `POST /api/v2/media` (multipart `file` + `description`) → `media_ids[]` on
  `/api/v1/statuses`. `ApiRequestModel` gains a multipart request (the HTTP client's form-data
  part); scope failures map to `SocialTokenScopeMissingException`.
- The length guard and the media checks run before any upload.

### Animated GIF (second PR)

- Animated means more than one frame; staging records it.
- **Bluesky**: the video service, multipart flow — service auth (`getServiceAuth`,
  `aud = did:web:<PDS host>`, `lxm = com.atproto.repo.uploadBlob`), `app.bsky.video.startUpload`
  with `mimeType: image/gif`, `uploadPart`, `finishUpload`, then `getJobStatus` until a blob comes
  back (`already_exists` also returns it). The post is `app.bsky.embed.video` with
  `presentation: "gif"`, alt and `aspectRatio`; with a quote, inside `recordWithMedia`.
- **Mastodon**: `POST /api/v2/media` answers 202 (gifv); poll `GET /api/v1/media/:id` until 200.
- Both poll about once a second, at most 30 s (a wall-clock deadline), inside the publish request. Still processing →
  typed "still processing" failure for that lane; the cached job or media id lets the retry resume.
- Bluesky refusals (`DailyLimitExceeded`, `UploadForbidden` — unverified email, `VideoTooLarge`,
  `failureCode`s) become typed exceptions and problem types; no `getUploadLimits` preflight.

### Frontend composer

- A thumbnail row under the text: each thumbnail has an alt-text field (per-lane counter where a
  lane has a limit), a remove button, an "animated" badge, a "no description" marker when empty.
- Uploading thumbnails show a spinner; Send is disabled until all finished. A failed upload shows
  its error with retry and remove.
- The whole dialog is a drop target with an overlay while dragging; `url-drop-zone` already stands
  down while a dialog is open. The shared `file-drop` component learns to emit several files.
- Paste: image data → staged; a text that is one URL → pasted as text, sent to staging as
  `{url}`, and replaced by the attachment if it is an image.
- More than the allowed count → adds up to the limit and says how many were left out. An animated
  GIF beside other media, or media beside one, is refused with the reason.
- Lane warnings, as the length counter does: over the lane's count or byte cap, a type the lane
  cannot take, Lemmy with media, Mastodon quote with media. Unticking the lane lets the others send.
- The send body carries `media: [{id, altText}]`; `ComposerLane` retry semantics are unchanged.

### Mastodon token hint

- `write:media` joins the token hint in every shipped language and `docs/security.md`. Existing
  tokens without it fail the Mastodon lane with `social_token_scope_missing`, whose message names
  `write:media`.

## Delivery

- **PR 1 — still images:** staging endpoint and store, prune task, `withMedia`, composer limits
  and cached instance reader, Bluesky images and Mastodon media upload, the composer UI, the token
  hint.
- **PR 2 — animated GIF:** the Bluesky video-service flow, Mastodon gifv polling, the
  "only attachment" rule, its problem types. Until it lands, staging refuses animated GIFs.

## Left to the builder

- The module for the staging service and the per-network uploaders: under `Service/Social/*`,
  settled from the module graph (`ServiceModuleCycleRule`).
- The prune task's cadence and how it slots into `PlannedTask`.
- Strato's `post_max_size` is undocumented; check it is at least 20 MB, and record it in
  `deploy/strato/README.md`.
- The exact quality steps and floor for fitting under a byte cap.

## Framework check

**Installed:** `symfony/cache` (filesystem pool for staged media and upload references,
`PruneableInterface` for pruning), `symfony/rate-limiter` (upload limiter), `symfony/http-client`
(multipart form-data via `FormDataPart` from `symfony/mime` for Mastodon's media upload),
`symfony/mime` (`MimeTypes` where a mime type is guessed), `symfony/uid` (staged ids), ext-gd and
the existing `ImageResizerInterface`/`ImageMagicBytes`/`GuardedImageDownloaderInterface`; using
those. `#[MapUploadedFile]` does not fit: the endpoint takes a raw body so an iOS client needs no
multipart.

**Not installed:** ffmpeg (via `symfony/process`) considered for GIF→video and dropped — Bluesky's
video service accepts a raw GIF; intervention/image or imagick considered for metadata stripping
and quality stepping — GD covers re-encoding, so no new dependency; Flysystem considered for
staging — a cache pool with a TTL does the job.
