# #3024 — Big player: show the YouTube video instead of the artwork

## Intent

When the current track is a YouTube video, the listener can watch it in the big player, where
the artwork square is today. The video is already decoded and downloaded in the hidden provider
frame (#1815); this only makes it visible. Showing it is opt-in per opening: the artwork stays
until **Show video** is pressed. A side benefit: YouTube's API policies expect a visible
embedded player, and this moves the big player towards that.

## Goals

- For a YouTube track, the big player's artwork carries a **Show video** button. Pressing it
  shows the playing video in a 16:9 slot in place of the artwork.
- A **Hide video** button brings the artwork back.
- Playback never hiccups: opening, closing, showing, hiding, scrolling or switching tracks
  never moves, reloads or restarts the provider frame.
- Works the same for every user whose browser supports what the design needs; in any other
  browser the button never appears and the big player is exactly as today.

## Non-goals

- The mini bar: it keeps its artwork, and the frame stays hidden there.
- SoundCloud and Mixcloud: their widgets show the track artwork, which the square already covers.
- A remembered preference. "Shown" lasts for **this opening only** (Lars): every opening starts on
  the artwork, including after minimise.
- A fallback for browsers without CSS anchor positioning (no script that copies rects per frame).

## Anti-goals

- Moving the iframe into the dialog, a CDK portal holding it, or `Element.moveBefore()`: taking
  an iframe out of the document unloads its browsing context, and `moveBefore` is not widely
  supported.
- A second visible YouTube frame: it would play a second copy, out of sync.
- A tap reaching YouTube's UI: our transport stays the only control surface (`controls=0`,
  `pointer-events: none` on the frame and the host).
- Showing YouTube's own start screen (thumbnail with its play button) or a stale frame of the
  previous video in the slot.

## Constraints

- **Browser support (Dec 2026):** CSS anchor positioning ships in Chrome/Edge 125+, Firefox 147+
  and Safari 26+ (caniuse rates 26.x partial; its known gap, anchoring inside a transformed
  element, does not apply once the big player's open animation has finished). Safari 18 and
  older have none: the gate keeps the artwork there (Lars). `position-visibility:
  anchors-visible` is not used: Safari 26 lacks it, and the `IntersectionObserver` below already
  hides the video before the slot is fully clipped. The gate is a capability check, not a
  browser sniff.
- **Anchor acceptability:** the hidden host and the CDK overlay container are both
  `position: fixed` children of `body`, so they share a containing block. CSS accepts the slot
  (inside the overlay pane) as the host's anchor only if the overlay container precedes the host
  in tree order. Today that depends on which is created first.
- **Stacking:** `.cdk-overlay-container` has `z-index: 1000`. CDK 20 does not put overlays in
  the top layer (no popover), so a z-index above it does place the host over the dialog.
- **Clipping:** a fixed host is not clipped by the scrolling sheet (phone) or card (desktop).
  The `IntersectionObserver` below hides it as soon as the slot is not fully visible.
- **Shared host:** the one `.hidden-playback` host holds a frame per kind for the deck's life
  (#3020). Today each iframe is `width/height: 100%` in normal flow inside an `overflow: hidden`
  host, so a second frame sits below the first, out of view.
- iOS honours `referrerpolicy` only on a frame whose `src` precedes insertion (#1594): unchanged,
  the frame is never touched.

## Approaches

1. **CSS anchor positioning, feature gated** (picked by Lars). The slot names an anchor; the
   host, in a "shown" state, anchors to it for position and size. The browser tracks scroll and
   layout; no per-frame script. Unsupported browsers never see the button.
2. **Script-tracked overlay** — a `ResizeObserver` plus scroll listener writes the slot's rect
   and a clip onto the host. Works in every browser, but may lag a frame behind iOS momentum
   scroll, and is a hand-rolled version of what the platform now ships. Rejected.
3. **Anchor positioning with the script as fallback** — two mechanisms to build and test for the
   same result. Rejected.
4. A CDK overlay (`flexibleConnectedTo`) holding the host: attaching an overlay appends its
   element, which reloads the frame. Does not fit.

## Design

**Support gate.** A pure function reports whether the browser can show the video:
`CSS.supports('position-anchor', '--a')` and `CSS.supports('width', 'anchor-size(width)')`
both true. Without it the
big player renders no button and no slot.

**Overlay container first.** At app start the overlay container element is created
(`inject(OverlayContainer).getContainerElement()`) so it always precedes the hidden host,
which is created lazily on first frame playback. (`.cdk-overlay-container:empty` is
`display: none`; that does not affect tree order.)

**Big player state.** `videoShown` is a component signal, `false` on every opening. It resets
to `false` when the current track stops being YouTube (`playbackKindOf(track.url)`); moving
from one YouTube track to the next keeps it, since #3020 plays the next video in the same frame.

**Template, video variant.** While `videoShown()` and the track is YouTube, the square keeps
exactly its current box (`.art`'s size on both layouts, #3022 included), so **the card's and the
sheet's height never change** (Lars). Inside that square, a 16:9 slot as wide as the square sits
centred vertically, with padding above and below. The bands are the square's own background:
the same rounded square and shadow, filled with the surface colour (Lars). The slot shows the
poster artwork (cover-fitted) as its background, so the poster is what shows whenever the host
is not over it. Neither YouTube's 200×200 minimum nor any other size floor applies (Lars): the
slot is as wide as the square, on every layout.

**Host "shown" state.** The big player sets a class (e.g. `shown`) on the hidden host while the
slot exists and the video is ready to show (below); it removes it on hide, on close (component
destroy), on minimise and on a switch to a non-YouTube track. In the shown state:
- `position-anchor` names the slot's `anchor-name`; inset and size come from `anchor()` /
  `anchor-size()`.
- `z-index` above `.cdk-overlay-container`, `opacity: 1`, `pointer-events: none` kept.
- Only the YouTube frame shows: frames inside the host are stacked (`position: absolute;
  inset: 0`), and in the shown state every frame but the YouTube one stays transparent. The
  stacking also keeps every frame rendered at full size in the hidden state, which the existing
  "a frame that does not render gets throttled" rule wants.
- `aria-hidden` stays on the host: the video is decoration for the track already announced.

**When the video is ready to show.** The host goes into the shown state only once the YouTube
frame is playing the current track (it has reported playing at least once since the track was
set). When the video ends, the host leaves the shown state and the poster returns (Lars),
so YouTube's end screen never shows. Before that — first play, a rehydrated paused track whose frame does not exist, or the
moments after an in-place switch while the old video's last frame is still up — the slot shows
the poster. Once shown, pausing keeps the video's paused frame visible.

**Partial clipping.** An `IntersectionObserver` on the slot, rooted at the big player's scroll
container (the component host on both layouts), with threshold 0.99: while less than 99% of the
slot is visible, the host leaves the shown state, and the poster in the slot shows through. Not 1:
WebKit's fractional rects report a fully visible slot at 0.9986 (live check). It reacts to
visibility changes only, not every frame.

**Dialogs above the big player.** The host's z-index puts it over every CDK pane, so while any
dialog opened after the big player is up (URL drop zone, passkey offer, shortcuts), the host
leaves the shown state and returns when that dialog closes (`Dialog.openDialogs`: the big player
must be the last one). *(Builder's call, recorded: the video must never cover a dialog.)*

**Buttons** (Lars). **Show video** is a small pill with a play-video icon, over the bottom
centre of the artwork, styled like the player's existing glass buttons. **Hide video** is the
same pill, centred in the square's bottom band below the slot, which the host does not cover.
Both are buttons, translated en/de/fr/es, under `reader.audioPlayer`.

**What is unchanged.** `FramePlayback`, `YouTubePlayback` and `AudioDeck` keep the frame where it
is; `controls=0` and `playsinline=1` stay. #3019's blocked-start handling is unaffected: the
transport's Play again still drives the frame.

## Testing

- Jest: the support gate (with `CSS.supports` stubbed); the big player shows the button only for
  a YouTube track and a supporting browser; `videoShown` starts false on every opening and
  resets on a non-YouTube track; the host class is set and removed on show, hide, track switch
  and destroy; the poster shows until the frame has played the current track; the intersection
  observer toggles the shown state.
- Live: Chrome and Firefox desktop card, phone sheet in portrait (scroll the art box out and
  back, open the playlist, minimise and reopen mid-video, switch YouTube → podcast → YouTube).
  Safari 26.5 (iOS simulator): the same flow on the phone sheet; if it misbehaves, the gate
  needs a narrower check before the PR. Check a visible inline frame with `controls=0`/`playsinline=1` still
  plays and Play again still works (#3019).

## Framework check

**Installed:** Angular CDK 20.2 — `@angular/cdk/overlay` `FlexibleConnectedPositionStrategy`
could place an overlay over the slot, but attaching an overlay appends its host element, which
would reload the iframe, and a CDK portal moves DOM nodes, so neither can carry the frame; using
CDK's `OverlayContainer` only to create the container early, for tree order. `CdkScrollable`
already marks the big player's scroll container; its scroll stream is not needed, since the
browser tracks the anchor and the `IntersectionObserver` reacts to visibility.
**Not installed:** CSS anchor positioning is a platform feature, so no dependency; the
`@oddbird/css-anchor-positioning` polyfill was considered and does not fit: it recomputes
positions in script, the same per-frame cost as the rejected approach 2, and it is a dependency
to keep current.

## Left to the builder

- Names of the slot's `anchor-name`, the host class, and where the gate function lives.
- How "has played the current track" reaches the big player (a signal on `AudioPlayerService`
  or the playback), as long as it resets on every track change, in-place switches included.
- The exact z-index value (a token, not a literal, if the theme has one for layers).

## Decisions from review

Lars: shown lasts this opening only; the square keeps its box and height, the video is a 16:9
stripe at its width with surface-coloured bands; video stays while paused, artwork returns when it
ends; no minimum size; buttons as above. Builder's call: the video leaves the shown state while a
dialog sits above the big player.
