# Video in social posts — design (#3111)

Follow-up to #2475 ([images and GIFs](2026-12-20-2475-social-post-images-design.md)), whose rulings hold
unless this document changes them.

## Intent

The composer posts images and animated GIFs to Bluesky and Mastodon, but no video. The user wants to attach
a video file the same way, as large as the install can handle: every install takes a short clip, and an
install with a background worker takes what the network takes.

## Goals

- One mp4, mov or webm video on new posts and replies on Bluesky and Mastodon, and on Bluesky quotes.
- Up to 60 MB on every install; up to the network's own limits when the worker runs.
- A progress bar for the upload to our server, and a status for a video the worker sends.
- A post handed to the worker goes out even after the composer or the browser is closed.
- The worker's other tasks, feed refreshes and recommendation runs included, wait for at most one video step at a
  time, apart from the one Mastodon exception below.

## Non-goals

- Captions, on either network (Mastodon has none; Bluesky takes `text/vtt`).
- Lemmy, link posts, and Mastodon quotes with video: refused as images are today.
- Transcoding, compressing or trimming; ffmpeg.
- A video from a pasted address. Files only: picker, drop, pasted file.
- Scheduled posts, and moving image or GIF posts to the worker.

## Rulings

"User" is the user's decision; "call" is ours, open to correction.

| # | Ruling | By |
|---|---|---|
| V1 | 60 MB (60,000,000 bytes) without a worker, the network's full limits with one. | User |
| V2 | No new container. | User |
| V3 | The video is on our disk first; the existing worker sends it, taking turns with its other work, recommendation runs included. | User |
| V4 | With a worker, a video of up to 60 MB is still posted in the request: it never waits behind an AI run. Only larger ones go to the worker. | Call |
| V5 | One upload protocol for every size: chunks to our server. | Call |
| V6 | A queued post that has not gone out after 2 hours fails and says so; it never surprises its author the next day. | Call |
| V7 | The location in a phone video's metadata is blanked, as images already lose theirs. | Call |
| V8 | The browser reads width, height, length and the preview frame; the server trusts none of them beyond a sanity check. | Call |
| V9 | A video is the only attachment, on both networks. | Issue |
| V10 | A video the worker sends shows on the admin's Background tasks page, and to its author like the progress of a recommendation run. | User |

## Approaches

For videos over 60 MB:

- **Existing worker, a scheduled task beside the others (chosen, from the user's two requests).** The scheduler runs each due
  task once per round, and a recommendation run advances one step per round, so a video step and a run step
  alternate. No new container, queue or compose change.
- **Existing worker, a message queue consumed last.** A video would get no turn until a recommendation run is
  finished, and the queue needs its own protection against lost and repeated messages.
- **Existing worker, whole video in one go.** Simpler, but holds up feed refreshes for minutes.
- **A second worker for videos.** Starts at once, but is one more container. Rejected by the user.
- **A detached process per video,** as the recommendation drainer. A restart or update kills it with no retry.

## Design

### Upload to our server

Bearer auth, JSON or raw bytes, no multipart, so an iOS client can use it.

- `POST /api/social/media/uploads` `{ sizeBytes, mimeType, width?, height?, durationMs? }`
  → `201 { id, chunkBytes, chunkCount }`. `chunkBytes` is 8,000,000: below every install's request limit.
- `PUT /api/social/media/uploads/{id}/chunks/{number}` (from 1), raw bytes → `204`. Sending a chunk again
  replaces it. A chunk whose length is wrong is refused.
- `POST /api/social/media/uploads/{id}/finish` → `201` with the existing staged-media shape: `mediaType: "video"`,
  `animated: false`, `preview: null`, `width`/`height` nullable, plus `durationMs` and `sizeBytes`. Repeating it answers the same.
- `DELETE /api/social/media/uploads/{id}` drops the upload and its file, when the user removes the attachment.
- The size is refused at the start: over 300,000,000 bytes, or over 60 MB with no worker running.
- The type is decided at finish from the first bytes (mp4/mov `ftyp` box, WebM's EBML header), never from
  the declared type.
- Files live in a directory beside the filesystem cache pools (`CACHE_DIRECTORY`), which the Docker volume
  shares with the worker and Strato keeps across releases. No code path reads a whole video into memory.
- Owner-bound like staged images: someone else's id reads as absent. Kept 24 hours, then pruned by
  `PruneSocialCaches` or a sibling task on every install, cron ones included.
- At most 1 GB of staged video per user; an upload that would exceed it, or leave the disk with less than
  1 GB free, is refused with its own problem type. Starting an upload counts against
  `social_media_upload`; chunks do not.

### Location metadata (V7)

At finish, an mp4 or mov has its location values overwritten in place with blanks of the same length: the
`©xyz` entry under `moov/udta`, and `com.apple.quicktime.location.*` under `moov/meta`. Sizes and offsets stay
as they are, so nothing is rewritten. A file whose boxes cannot be followed is refused as unreadable rather
than posted unblanked. Mastodon drops all metadata itself; Bluesky is not known to.

### Limits the composer sees

`MediaLimitsModel` and the composer context JSON gain a nullable `video`: `{ mimeTypes, maxBytes, maxDurationMs, maxPixels }`.

- Bluesky: mp4, mov, webm; 300,000,000 bytes; 10 minutes; no pixel cap.
- Mastodon, from the instance: supported types among those three; `video_size_limit` (fallback 99 MiB);
  `video_matrix_limit` (fallback 8,294,400); no duration. The frame rate cannot be read here, so the
  instance's refusal is shown.
- `maxBytes` is already the smaller of the network's cap and 60 MB when no worker runs.
- "A worker runs" means the persistent worker's heartbeat is fresh (`WorkerPresence`, 16 minutes). It is read
  through an interface that `Service/Social` may depend on without a module cycle.

### Sending in the request (60 MB or less)

As a GIF today: the lane's request uploads, waits up to 30 s for processing, posts. Pressing Send again resumes.

- Bluesky: `BlueskyVideoUploads` takes any video, reads each part from the file, and embeds with
  `presentation: default`. `aspectRatio` is left out when the size is unknown.
- Mastodon: the multipart body is streamed from the file with a known `Content-Length`; `202` is polled as now.
- The production nginx allows 90 s per API request, too short for 60 MB on a slow uplink plus processing. The
  publish routes get 240 s, the limit Strato has; every other route keeps 90 s. An uplink below about 2.5 Mbit/s
  still fails: Bluesky then resumes on the next Send, Mastodon starts over.
- A streamed body cannot be replayed from the middle: any second attempt by the failover sender opens the
  file anew.

### Sending by the worker (over 60 MB)

- The existing publish endpoints answer `202 { job }` instead of `201` when the draft carries a video over 60 MB.
  Validation that needs no upload (length, limits, allowed reply) still fails at once.
- A job is one row per lane: owner, account, post kind and target, the draft, state, progress, the problem type of a
  failure, the resulting post, timestamps. One job per user and idempotency key, so a double Send makes one.
- States: `waiting` → `uploading` → `processing` → `publishing` → `posted`, or `failed`, or `cancelled`.
- The row also holds what the network gave (Bluesky's upload id from `startUpload` on, the finished blob, Mastodon's media id),
  so a long wait or a restart never sends the video again. `MediaUploadMemory`'s 30 minutes do not apply to jobs.
- A periodic task in the worker's schedule, `SendSocialVideos`, fires every 10 seconds like `AdvanceRecommendationRuns`. A firing
  takes the unfinished job that has waited longest and does **one** step, so two lanes or two users take turns as well.
- Taking turns: a recommendation run is paused by at most one video step between two of its own. A video
  waits for one round of the other tasks: one step of every active run, usually seconds to a few minutes, up to
  about 15 minutes for a slow model's answer. With no other work due, steps follow each other without a pause.
- A step claims its job in one conditional `UPDATE` with an expiry of 15 minutes, longer than the longest step, so two worker
  processes never work on one job, and a step cut off by a restart is taken up again.
- Every step first checks that the job is neither cancelled nor older than 2 hours.
- The steps of a job:
  0. The reply or quote target is looked up before anything is sent, so a deleted post or a withdrawn permission fails
     the job early.
  1. Bluesky: send parts for at most about 20 seconds, then yield. What Bluesky already has comes from
     `getUploadStatus`, so a restarted worker continues.
  2. Processing is asked for once per firing, not by waiting.
  3. Once ready, the same step publishes the post through the service the endpoint uses, handing it the
     job's upload.
- **Mastodon exception:** its API takes a file in one request only, so that step holds the worker for the
  whole transfer: about 80 seconds for 99 MB at 10 Mbit/s. It is capped at 10 minutes, inside the heartbeat's
  freshness, and the heartbeat is marked right before it.
- A network that cannot be reached is retried with growing pauses (a "not before" time on the job) until the 2 hours of V6 are over; a refusal (type, length,
  daily limit, missing scope, unverified email) fails the job at once with today's problem types.
- **Never twice:** the post goes out under the composer's key. Bluesky is asked for that record first. Mastodon
  forgets a key after one hour (`post_status_service.rb`), so a Mastodon publish whose outcome is unknown is repeated only within 50
  minutes of its first attempt. After that the job fails with "may have been posted" and offers no Retry, only
  Discard and a link to the profile.
- A job whose target or local entry is gone fails with that reason and offers no Retry.

### Job endpoints

- `GET /api/social/video-posts`: the user's unfinished jobs, and finished ones not yet dismissed. A job past its 2 hours
  reads as failed here even when no worker is left to mark it.
- `POST /api/social/video-posts/{id}/retry`: a failed job starts again with a new 2 hours, while its file exists. The file of an
  unfinished job is never pruned; a retry keeps it for another 24 hours. A failure that cannot succeed answers 409.
- `DELETE /api/social/video-posts/{id}`: cancels an unfinished job or dismisses a finished one. A running step
  sees the cancel before its next part and before publishing. From `publishing` on it answers 409 "already being posted".
- Finished jobs are deleted after 7 days, all jobs with the account. They are not part of the account backup.

### Composer

- The attach button, drop and paste accept the three video types when an active lane takes video.
- The thumbnail shows a frame the browser drew, or a film icon when it cannot decode the file, with a
  progress bar while uploading, then the length. Remove stops the upload. A failed chunk is retried twice by itself;
  then Retry continues with the missing chunks.
- A video beside other media, or media beside a video, is refused with the reason, as for animated GIFs.
- A file over every active lane's cap is refused before the upload. Over one lane's cap, that lane warns.
- On an install without a worker the message for a large file says that this install takes videos up to 60 MB.

After Send, a lane the worker handles counts as sent. If another lane posted at once, the "posted" dialog opens
as today, with a line "Bluesky: your video is being sent". If every lane went to the worker, the composer just
closes and the progress display takes over.

### Progress for the author (V10)

As for a recommendation run, for every user, admin or not:

- **Wide layout:** in the reader header, where the recommendation progress sits.
- **Narrow layout:** the translucent toast pill, on every route. Closing it hides it; the header then offers it back.

```
  Sending your video to Bluesky · 68 %
  ███████████████░░░░░░░
```

- Phrases: waiting for its turn, sending with a percentage, processing by the network (no percentage). Mastodon's single
  request reports its percentage from the bytes sent, written to the job every few seconds.
- Several jobs show as one display: "Sending 2 videos", with the combined share.
- The toast has one slot, and a recommendation run can be active at the same time. One host component
  then stacks both displays in the pill and in the header, so neither service replaces the other's pill.
- Finished: a toast "Posted to Bluesky" with Open. Failed: a toast with the reason, Retry and Discard. A failure is shown
  again at the next app start until it is retried or discarded.
- Job status is polled every 4 seconds while a job is unfinished, and read once at start, as recommendation runs are.

### Admin: Background tasks (V10)

- `SendSocialVideos` is a planned task, `video_posts`, like the worker's other tasks. It also fails jobs older than 2 hours and
  deletes old finished ones.
- It has its row on the page like any other task, with a `video_posts` queue behind it: how many videos wait and since when.
  The wait counts from a job's last progress, so a long healthy upload is on time and videos that get no turn show as "piling up".
- The scheduler is its only driver, so an install without a worker does not show it, nor does one with nothing to do:
  the task is in use while a job is unfinished or a finished one is due for deletion (`FeatureUseInterface`).
- The page shows counts only, never whose video it is or its text.

## Error handling

New problem types: video too large for this install, storage full, unreadable video, upload incomplete.
Everything else maps to the types #2475 introduced, reworded where they say "image" or "GIF".

## Testing

- Chunk protocol: out of order, repeated, wrong length, missing at finish, someone else's id.
- Location blanking on real mp4 and mov fixtures: the value is gone, file size and media data are unchanged.
- Memory: staging and sending a file larger than the test's memory headroom does not raise the peak by its size.
- The limit with a fresh, a stale and no heartbeat.
- Job steps: resume after an interrupted upload, expiry after 2 hours, no second post after a retry, cancel in each state,
  two workers claiming one job, a worker that dies mid-step, a Mastodon outcome unknown within and after the hour.
- Taking turns: with a recommendation run and a video both unfinished, their steps alternate, through the real scheduler.
- A video job and a recommendation run at once: both visible, on both layouts.
- The Background tasks row: shown with a job, hidden without one and without a worker; "piling up" when jobs wait.
- Migration verified on SQLite and MySQL.
- Before merge: a real video to the Bluesky and Mastodon test accounts, one below and one above 60 MB.

## Delivery

One plan, two PRs, each shippable:

1. **Video up to 60 MB:** chunked upload, location blanking, limits, both networks in the request, composer.
   Every install caps at 60 MB.
2. **Large videos by the worker:** the scheduled task, jobs, endpoints, the progress display, the Background tasks row, the full limits.

## Left to the builder

- Module placement under `Service/Social/*`, and where `WorkerPresence` or its interface moves.
- How `StagedMediaModel` holds a file instead of bytes for a video.
- Poll intervals and retry pauses within the bounds above.

## Framework check

**Installed:** `symfony/scheduler`, using it: a round hands out each due task once (`MessageGenerator::getMessages()`), which is
what makes the steps alternate, and the worker already consumes this schedule. `symfony/messenger` with its own
transport does not fit: consumed last it starves behind a recommendation run, consumed first it starves the feeds.
`symfony/http-client` bodies from a resource or iterable, and `symfony/mime` `FormDataPart::bodyToIterable()`, for
streaming. `symfony/rate-limiter` and `symfony/uid`. `symfony/cache` does not fit the video files: a pool loads a
whole value into memory. Angular `HttpClient` upload progress events for the bar.

**Not installed:** a tus server package for resumable uploads does not fit: a dependency and its own protocol
for three small endpoints. Flysystem: only a local disk is used. `php-ffmpeg` or getID3 for media facts: the
browser and the networks read them. Nothing is proposed for installation.
