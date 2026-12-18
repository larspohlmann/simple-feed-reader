# Reuse the YouTube player — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A playlist carries on from one YouTube video to the next in Safari without a press, by
loading the next video into the YouTube player that has already played.

**Architecture:** `FramePlayback` gains a hook to switch source in place while its frame is
ready; `YouTubePlayback` implements it with `cueVideoById` and drops the outgoing video's last
messages. `AudioDeck` keeps one frame slot per `FrameKind` for its whole life and uses its two
audio slots for files only.

**Tech Stack:** Angular 20, TypeScript, Jest (jsdom) — run only in the Docker `frontend` container
or, from this worktree, with `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" <path>`.

**Spec:** `docs/superpowers/specs/2026-12-18-3020-reuse-youtube-player-design.md`

## Global Constraints

- Frontend only; no backend change, no new dependency.
- SoundCloud and Mixcloud keep a fresh frame per source (the hook's default).
- The very first YouTube start of a page still takes two presses; do not try to fix it here.
- A message from the outgoing video must never set the new track's time, duration, playing,
  paused or ended state.
- Comments: none unless a reader would get the code wrong without it; one line.
- Gate cadence: per task, only the specs of the touched files (plus `tsc` via the spec run).
  No `npm run check` per task. Foreground commands only; no background shells or sleep loops.

## Review Focus

1. **A cued video YouTube cannot play** (removed, private): `onError` must still reach
   `reportFailure` while stale messages are being dropped, or the playlist hangs on a dead
   track → Task 2 test "reports an error while waiting for the new video".
2. **The same video queued again after another kind** (YouTube A → podcast → A): the frame slot
   gets `src` = its current url; it must cue and play from the start, not keep its old state →
   Task 1 test "resets the track state on an in-place switch to the same source".
3. **Switching while the player was blocked and never started**: the in-place cue still runs and
   a later `onAutoplayBlocked` gives the button back as today → Task 2 test "reports a blocked
   start after an in-place switch".
4. **Rate across a switch**: a video cued in place plays at the deck's rate → Task 1 test
   "re-applies the rate after an in-place switch".
5. **Precaching a frame url** must neither create a frame slot nor touch standby → Task 3 test
   "caches nothing for a frame url".

---

### Task 1: `FramePlayback` switches source in place when the provider can

**Files:**
- Modify: `frontend/src/app/reader/audio/playback/frame-playback.ts`
- Test: `frontend/src/app/reader/audio/playback/frame-playback.spec.ts`

**Interfaces:**
- Produces: `protected cueInPlace(url: string): boolean` on `FramePlayback`, default `false`.
  Called from the `src` setter only while `ready` is true; `true` means the provider took the
  new source in its existing frame.

- [ ] **Step 1: Write the failing tests** in a new `describe('switching in place')`, using a
  `SwitchingPlayback extends TestPlayback` whose `cueInPlace(url)` pushes `cue:${url}` to
  `commands` and returns `true`:
  - `keeps the frame when the provider switches in place`: ready playback, `playback.src = OTHER_URL`
    → `frameOf(host)` is the same frame, `commands` contains `cue:${OTHER_URL}`, `playback.src === OTHER_URL`.
  - `resets the track state on an in-place switch`: after reporting time 30, duration 100,
    loaded 0.5 and playing, set `src` → `currentTime === 0`, `duration` is NaN, `buffered.length === 0`,
    `error === null`, and `events` gained nothing from the switch (paused is set silently; the
    deck has already paused the outgoing track).
  - `resets the track state on an in-place switch to the same source`: same as above with
    `src = MEDIA_URL` → `cue:${MEDIA_URL}` sent, `currentTime === 0`.
  - `starts the switched source on the next play without a new ready`: after switch,
    `await playback.play()` → `commands` ends with `start:null` and `events` ends with `'play'`.
  - `holds a seek after an in-place switch until the provider plays`: after switch,
    `playback.currentTime = 42; await playback.play()` → `commands` ends with `start:42`, no `seekTo:42`.
  - `re-applies the rate after an in-place switch`: `playbackRate = 1.5`, switch → `commands`
    contains `rate:1.5` after `cue:…`.
  - `drops the frame as before when the provider cannot switch`: `TestPlayback` (default hook),
    ready, set `src` → no frame in host (existing behaviour, pin it).
  - `drops the frame when not yet ready even if the provider could switch`: `SwitchingPlayback`
    loaded but not ready, set `src` → no frame, no `cue:` command.

- [ ] **Step 2: Run** `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/reader/audio/playback/frame-playback.spec.ts`
  from `frontend/`. Expected: the new tests FAIL (no `cueInPlace`), the rest pass.

- [ ] **Step 3: Implement.** In the `src` setter: when `ready` and `cueInPlace(url)` returns true,
  reset the per-track state only (time, length, loaded fraction, started, paused, failed,
  startAt, placeSentToStart) and call `applyRate()`; otherwise `resetState()` + `dropFrame()` as
  today. Split `resetState()` into the per-track reset and the frame flags (`loaded`, `ready`) so
  both paths share it. The reset happens before `cueInPlace` posts.

- [ ] **Step 4: Run** the same command. Expected: all PASS.

- [ ] **Step 5: Commit** `feat(#3020): let a frame playback switch its source in place`.

### Task 2: `YouTubePlayback` cues the next video in its started player

> Changed after review: the switch posts nothing and `play()` sends `loadVideoById`, then re-applies the rate (a `playVideo` after a cue was dropped live).

**Files:**
- Modify: `frontend/src/app/reader/audio/playback/youtube-playback.ts`
- Test: `frontend/src/app/reader/audio/playback/youtube-playback.spec.ts`

**Interfaces:**
- Consumes: `cueInPlace(url: string): boolean` from Task 1.
- Produces: nothing new for later tasks.

- [ ] **Step 1: Write the failing tests** in `describe('next video in the same player')`, from a
  ready playback of `WATCH_URL` (`dQw4w9WgXcQ`) and a second url `NEXT_URL =
  'https://www.youtube.com/watch?v=aqz-KE-bpKQ'`:
  - `cues the next video in the same frame`: `playback.src = NEXT_URL` → same frame, last posted
    message is `playerCommand('cueVideoById', [{ videoId: 'aqz-KE-bpKQ' }])`.
  - `plays the cued video on play`: then `await playback.play()` → last posted is `playerCommand('playVideo', [])`.
  - `ignores the outgoing video's last reports`: after the switch deliver
    `{event:'infoDelivery', info:{playerState:1, currentTime:5.4, duration:19, videoData:{video_id:'dQw4w9WgXcQ'}}}`,
    then `{event:'infoDelivery', info:{currentTime:5.43}}`, then `{event:'onStateChange', info:1}`
    → `currentTime === 0`, `duration` NaN, `events` has no `'play'`, `'timeupdate'` or `'loadedmetadata'`.
  - `reads reports again once one names the new video`: then deliver
    `{event:'infoDelivery', info:{playerState:2, currentTime:0, duration:635, videoData:{video_id:'aqz-KE-bpKQ'}}}`
    and `{event:'infoDelivery', info:{currentTime:1.5}}` → `duration === 635`, `currentTime === 1.5`.
  - `reports an error while waiting for the new video`: after the switch deliver `{event:'onError', info:150}`
    → `events` contains `'error'`, `playback.error?.code === 4`.
  - `reports a blocked start after an in-place switch`: after switch and `play()`, deliver
    `{event:'onAutoplayBlocked'}` → `events` ends with `'pause', 'blocked'`.
  - Existing `frame` tests stay: a fresh, non-ready playback still builds the embed URL as today.

- [ ] **Step 2: Run** `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/reader/audio/playback/youtube-playback.spec.ts`.
  Expected: the new tests FAIL.

- [ ] **Step 3: Implement** `protected override cueInPlace(url: string): boolean`: read the id
  with `youTubeVideoId(url)`; with no id return `false` (fresh frame as today). Otherwise post
  `cueVideoById` with `{ videoId }`, remember the id as awaited, return `true`. In `readMessage`,
  while an id is awaited: let `onError` and `onAutoplayBlocked` through; drop every other message
  unless it is a delivery whose `info.videoData.video_id` equals the awaited id, which clears the
  wait and is read normally. Read `videoData.video_id` with the existing `playerInfoOf`/`recordOf` helpers.

- [ ] **Step 4: Run** the same command. Expected: all PASS.

- [ ] **Step 5: Commit** `feat(#3020): cue the next youtube video in the player that already played`.

### Task 3: `AudioDeck` keeps one frame slot per kind

**Files:**
- Modify: `frontend/src/app/reader/audio/audio-deck.ts`
- Test: `frontend/src/app/reader/audio/audio-deck.spec.ts`
- Check: `frontend/src/app/reader/audio-player.service.spec.ts` (adjust only tests that pinned
  the old disposal of frame slots)

**Interfaces:**
- Consumes: nothing from Tasks 1–2 (the deck only sets `src`; the in-place switch is inside the playback).
- Produces: unchanged public API — `element`, `load(url): boolean`, `cacheNearTheEnd(url, duration, buffered)`,
  `setRate(rate)`, `release()`.

- [ ] **Step 1: Rewrite the `a track of another kind` and `release` tests** to the new model, then add:
  - `holds a youtube slot beside the file slots`: `load(WATCH_URL)` returns `false`; kinds
    `['file','file','youtube']`; no slot disposed; `deck.element` is the youtube element with `src === WATCH_URL`.
  - `pauses the file slot it leaves for a frame`: `load(EPISODE_URL)`, `load(WATCH_URL)` →
    `created[0].element.paused === true`.
  - `reuses the youtube slot for the next video`: `load(WATCH_URL)`, `load(OTHER_WATCH_URL)` →
    still three slots, `deck.element` is `created[2].element`, its `src === OTHER_WATCH_URL`.
  - `keeps the youtube slot across a file in between`: `load(WATCH_URL)`, `load(EPISODE_URL)`,
    `load(OTHER_WATCH_URL)` → three slots, none disposed, `deck.element === created[2].element`,
    `created[2].element.paused` was set when the file took over.
  - `holds one slot per frame kind`: `load(WATCH_URL)`, `load(WIDGET_URL)`, `load(OTHER_WATCH_URL)`
    → kinds `['file','file','youtube','soundcloud']`, `deck.element === created[2].element`.
  - `caches nothing for a frame url`: `load(EPISODE_URL)`, `cacheNext(WATCH_URL)` → two slots,
    standby `src` unchanged.
  - `still swaps into a cached file after a frame`: `load(WATCH_URL)`, `cacheNext(EPISODE_URL)`,
    `load(EPISODE_URL)` returns `true`, `deck.element` is the file slot that cached it.
  - `hears only the current slot`: after `load(WATCH_URL)` then `load(EPISODE_URL)`, a
    `timeupdate` fired on the youtube element is not heard.
  - `release` → `keeps the frame slots and forgets their urls`: `load(WATCH_URL)`, `release()`,
    `load(WATCH_URL)` → youtube slot not disposed and reused (`created[2]`), its `src` set again;
    `deck.element` after `release()` is a file slot.
  - Keep: rate on all slots (frame slots included), standby caching for files, preload `'auto'`.

- [ ] **Step 2: Run** `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/reader/audio/audio-deck.spec.ts`.
  Expected: the new tests FAIL.

- [ ] **Step 3: Implement.** Fields: `fileSlot` and `standby` (always `file`), `frames:
  Map<FrameKind, HeldSlot>` (created lazily with `hold(kind)`), `current: HeldSlot`. `load(url)`:
  a frame kind → that kind's slot becomes current (pause the previous current when it differs),
  set `url` and `src`, return `false`; a file → today's logic on `fileSlot`/`standby`, pausing a
  frame that was current. `cacheNearTheEnd` returns early when `playbackKindOf(url) !== 'file'`.
  `release()` clears urls, disposes and re-holds standby as today, makes `fileSlot` current, and
  keeps the frame slots. `fitted()` and the `kind` field on audio slots go if nothing needs them.
  `setRate` covers the frame slots too. The class doc comment is updated to the new model in one or two lines.

- [ ] **Step 4: Run** the deck spec and `src/app/reader/audio-player.service.spec.ts`. Expected:
  all PASS; adjust only service tests that asserted the old frame-slot disposal, saying which in the report.

- [ ] **Step 5: Commit** `feat(#3020): keep one player per media kind in the audio deck`.

### Task 4 (controller): live check in Playwright's WebKit

Not for a subagent. Serve the worktree frontend on :4201 against the Docker backend, play a
playlist YouTube → YouTube and YouTube → podcast → YouTube in Playwright WebKit with default
autoplay rules, and confirm the second and third videos start with no press, that positions
saved for each track are their own, and that Chromium behaves the same. Then offer Lars the
iPhone probe page.
