# #3020 — Reuse the YouTube player so a playlist carries on in Safari

## Intent

In Safari and the iPhone home screen app, a playlist stops when the next track is a YouTube
video: each video gets a new hidden iframe, and WebKit only lets a player make sound if a press
started it. An automatic track change has no press. Keep the YouTube player that has already
played and load the next video into it.

## Findings (Playwright WebKit, default autoplay rules, 2026-12-18)

- A new YouTube iframe started without a press: `onAutoplayBlocked`.
- The same, already-started player, given the next video with no press: plays. Tried right after
  the video ended (`loadVideoById`), after a 20 s pause (`loadVideoById`), and with
  `cueVideoById` followed by `playVideo` 1.5 s later.
- After a cue/load, the player still sends one or two messages from the **old** video (state 1,
  its `currentTime`, its `video_id`), then a message naming the new `video_id`.
- In the live app, a `playVideo` sent right after `cueVideoById` was dropped (the player stayed
  cued), so the switch loads on play instead.
- SoundCloud blocks the same way (`play` then `pause`, playing only on a second press), and
  the app already shows Play again. A `load` message to a started widget did not switch tracks.
  Out of scope here.
- Mixcloud: not checked (the demo show sent no messages).
- Not yet checked on a real iPhone.

## Goals

- A playlist goes from one YouTube video to the next without a press, once a YouTube video has
  played in this page.
- The same holds when other kinds of media sit in between (YouTube → podcast → YouTube).
- Playing another video by hand takes one press while that player exists.

## Non-goals

- The very first YouTube video of a page load still takes two presses (#3019).
- iPhone Safari pausing an embedded player when the screen locks (#1815).
- Reusing SoundCloud or Mixcloud widgets; they keep a new iframe per track.

## Anti-goals

- A message from the outgoing video must never move the new track's position, duration or
  playing state; a wrong saved place is worse than a press.

## Approaches

1. **One player per kind** (picked by Lars). `AudioDeck` keeps one slot per frame kind
   (`youtube`, `soundcloud`, `mixcloud`) for the life of the deck, and its two audio slots
   carry files only. The YouTube playback switches videos in place.
2. **YouTube to YouTube only.** The in-place switch alone, plus no pre-caching of frame kinds.
   Smaller, but a podcast in between, or a standby swap, drops the started player.

## Design

**`AudioDeck`**
- Two audio slots, always `file` kind: the one last used for a file and a standby that caches
  the next file as today.
- A map of frame slots, one per `FrameKind`, created on first use and reused afterwards.
- `load(url)`: a frame kind points the current slot at that kind's frame slot and sets its
  `src`; a file goes through the audio slots exactly as today (swap when standby holds it).
  The outgoing slot is paused when the current slot changes.
- `cacheNearTheEnd` only caches file URLs: a frame player loads nothing before it plays, so a
  standby frame only ever handed over a player that had not started.
- Events are heard only from the current slot's element, as today.
- `release()` stops the audio slots as today and keeps the frame slots, paused, so a started
  YouTube player outlives closing the player bar. *(Builder's call, recorded: the issue wants
  the second video by hand to take one press "as long as that player is still there".)*

**`FramePlayback`**
- Setting `src` while the frame is ready asks the subclass to switch in place; a subclass that
  cannot (the default) drops the frame as today.
- An in-place switch resets the per-track state (time, length, loaded fraction, started,
  paused, failed, held start) and keeps the frame, `loaded` and `ready`.

**`YouTubePlayback`**
- At the switch it records the new video id and posts nothing; the next `play()` sends
  `loadVideoById` with the held start position, then re-applies the rate (a load resets it to 1).
- Messages are dropped until one names the new `videoData.video_id`, except `onError` and
  `onAutoplayBlocked`, so the old video's last reports are ignored.

## Framework check

**Installed:** Angular 20.3 and the CDK offer nothing for embedded media playback; the existing
`youtube-player-protocol.ts` already speaks the IFrame API's postMessage protocol, and
`cueVideoById`/`loadVideoById` are commands of that same API.
**Not installed:** `@angular/youtube-player` was considered. It renders a visible player
component and loads `www.youtube.com/iframe_api`; it does not fit because playback runs in a
hidden frame owned by `FramePlayback` on the nocookie origin, and the component would not change
WebKit's rule about presses.

## Left to the builder

- Where the "ignore until the new id" state lives in `YouTubePlayback`.
- Test layout, following the existing `audio-deck`/`*-playback` specs.
