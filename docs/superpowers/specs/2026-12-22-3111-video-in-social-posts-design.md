# Video in social posts — design (#3111)

Follow-up to #2475 ([images and GIFs](2026-12-20-2475-social-post-images-design.md)), whose rulings hold
unless this document changes them. Videos over 60 MB were designed with this and then set aside: #3159.

## Intent

The composer posts images and animated GIFs to Bluesky and Mastodon, but no video. The user wants to attach
a video file the same way, on every install.

## Goals

- One mp4, mov or webm video of up to 60 MB on new posts and replies on Bluesky and Mastodon, and on Bluesky quotes.
- A progress bar for the upload to our server.

## Non-goals

- Videos over 60 MB, and sending by the background worker (#3159).
- Captions, on either network.
- Lemmy, link posts, and Mastodon quotes with video: refused as images are today.
- Transcoding, compressing or trimming; ffmpeg.
- Removing metadata, the recording location included (V3).
- A video from a pasted address. Files only: picker, drop, pasted file.

## Rulings

"User" is the user's decision; "call" is ours, open to correction.

| # | Ruling | By |
|---|---|---|
| V1 | 60 MB (60,000,000 bytes) on every install; larger videos are a proposal. | User |
| V2 | One request carries the whole file to our server, as for images. Chunks were built and dropped: every install takes 60 MB in one request (Docker 64 MB, Strato 128 MB). A broken upload starts over. | Call |
| V3 | A video goes out as it is, its metadata included. Blanking the location was built and dropped: too much code to maintain. | User |
| V4 | The browser reads width, height, length and the preview frame; the server trusts none of them beyond a sanity check. | Call |
| V5 | A video is the only attachment, on both networks. | Issue |
| V6 | The architecture stays open for larger videos (#3159), without code that only they need. | User |

## Approaches

- **One raw-body request, then the publish request sends the file on (chosen).** The way images and GIFs go.
- **Chunks to our server.** Survives a broken connection, but needs a protocol of three endpoints, markers and a
  finish step. Worth it only above the request limit.
- **A background job.** Only needed above 60 MB (#3159).

## Design

### Upload to our server

- `POST /api/social/media/video?width=&height=&durationMs=` (all optional), raw bytes, bearer auth → `201` with the staged-media
  shape: `mediaType: "video"`, `animated: false`, `preview: null`, nullable `width`/`height`, plus `durationMs` and `sizeBytes`.
- The body is copied to disk as a stream and refused once it passes 60,000,000 bytes.
- The type is decided from the first bytes (mp4/mov `ftyp` box, WebM's EBML header), never from the declared type.
- Files live in a directory beside the filesystem cache pools (`CACHE_DIRECTORY`), which Strato keeps across
  releases. No code path reads a whole video into memory.
- Owner-bound like staged images: someone else's id reads as absent. Kept 24 hours, then pruned by
  `PruneSocialCaches` on every install. One entry that cannot be read or removed does not stop the others.
- At most 1 GB of staged video per user; an upload that would exceed it, or leave the disk with less than
  1 GB free, is refused with its own problem type. An upload counts against `social_media_upload`.
- A read or write failure of ours is a server error, never "unsupported type".

### Metadata (V3)

Nothing is changed in the file, so a location a phone stored in it reaches Bluesky. Mastodon drops all metadata itself.

### Limits the composer sees

`MediaLimitsModel` and the composer context JSON gain a nullable `video`: `{ mimeTypes, maxBytes, maxDurationMs, maxPixels }`.

- `maxBytes` is the smaller of the network's own limit and our 60 MB.
- Bluesky: mp4, mov, webm; 300,000,000 bytes; 10 minutes; no pixel cap.
- Mastodon, from the instance: supported types among those three; `video_size_limit` (fallback 99 MiB);
  `video_matrix_limit` (fallback 8,294,400); no duration. The frame rate cannot be read here, so the
  instance's refusal is shown.

### Sending

As a GIF today: the lane's request uploads, waits up to 30 s for processing, posts. Pressing Send again uses a finished
upload again; an interrupted one starts over.

- Bluesky: `BlueskyVideoUploads` takes any video, reads each part from the file, and embeds with
  `presentation: default`. `aspectRatio` is left out when the size is unknown.
- Mastodon: the multipart body is streamed from the file with a known `Content-Length`; `202` is polled as now.
- The production nginx allows 90 s per API request, too short for 60 MB on a slow uplink plus processing. The
  publish routes get 240 s, the limit Strato has; every other route keeps 90 s. An uplink below about 2.5 Mbit/s
  still fails.
- A streamed body cannot be replayed from the middle: any second attempt by the failover sender opens the file anew.

### Composer

- The attach button, drop and paste accept the three video types when an active lane takes video.
- The thumbnail shows a frame the browser drew, or a film icon when it cannot decode the file, with a
  progress bar while uploading, then the length. Remove stops the upload; Retry starts it again.
- A video beside other media, or media beside a video, is refused with the reason, as for animated GIFs.
- A file over 60 MB is refused before the upload. Over one lane's cap, that lane warns.

### Open for larger videos (V6)

Seams that #3159 can build on, each needed today anyway:

- **Store apart from intake.** The store keeps a finished video by id and path; how the bytes arrived is the intake's
  business. Chunks can become a second intake beside the one request, with the same staged-media answer.
- **Sending apart from the request.** What sends a video takes the account and the staged video (a path, never bytes or a
  request), so a worker can call the same services.
- **Our cap apart from the networks' limits.** The networks' limits are stated as they are (Bluesky 300 MB, Mastodon's own);
  our 60 MB lives in one constant and is applied at the intake and in the composer context.
- **Bluesky's parts are read by offset** from the file, so sending can later be split over several steps.

## Error handling

New problem types: video too large, storage full. Everything else maps to the types #2475 introduced, reworded where they
say "image" or "GIF".

## Testing

- Upload: exactly 60 MB, one byte over, empty, not a video, someone else's id, expired; a failing disk.
- Memory: staging and sending a file larger than the test's memory headroom does not raise the peak by its size.
- Before merge: a real video to the Bluesky and Mastodon test accounts.

## Framework check

**Installed:** `symfony/http-client` bodies from a resource or iterable, and `symfony/mime` `FormDataPart::bodyToIterable()`, for
streaming. `symfony/filesystem`, `symfony/rate-limiter` and `symfony/uid`. `symfony/cache` does not fit the video files: a pool
loads a whole value into memory. Angular `HttpClient` upload progress events for the bar.

**Not installed:** a tus server package and Flysystem do not fit: one request to one local disk. `php-ffmpeg` or getID3
for media facts: the browser and the networks read them. Nothing is proposed for installation.
