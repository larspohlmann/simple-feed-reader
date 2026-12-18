# #3045 — Big player: cinema mode for the YouTube video

## Intent

Follow-up to #3024. While the YouTube video is shown in the big player, the listener can enlarge
it to the full width of the card and reduce it again, for a more comfortable view ("cinema
mode"). It matters most on the phone, where the square, and so the video, takes about 80% of the
width.

## Decisions (Lars)

- **Edge to edge.** The enlarged video runs to the card's edges: on the phone sheet the screen's
  edges (375 px wide on a 375 px phone), on the desktop card the card's edges (420 px), past the
  card's side padding.
- **The square disappears.** In cinema mode the rounded square, its bands and its shadow are gone;
  the video is a full-width strip, vertically centred in the space the square takes, with the
  card's own background above and below. **Nothing else moves**: the art box keeps its height,
  as in #3024 (the card's height never changes).

## Proposed, for approval with this doc

- **The control.** A second pill next to **Hide video**, same style: **Wider** (icon `fit_screen`)
  in the normal view, **Narrower** (icon `fullscreen_exit`) in cinema mode. Normal view: both pills
  centred in the square's bottom band, as Hide video is today. Cinema mode: both centred in the
  space just below the video.
- **Lifetime.** Like Show video: false on every opening; kept from one YouTube track to the next;
  Hide video, closing the player, or a non-YouTube track end it.
- **Focus.** Pressing Wider moves focus to Narrower and back, as Show/Hide video do (#3024 final
  review).
- Copy: en **Wider** / **Narrower**; de **Breiter** / **Schmaler**; fr **Plus large** /
  **Moins large**; es **Más ancho** / **Más estrecho**. Keys `reader.audioPlayer.widenVideo`,
  `reader.audioPlayer.narrowVideo`.

## Goals / non-goals / anti-goals

- Goal: a visibly larger video on every layout, one press away, with no change to the playback.
- Non-goal: true fullscreen (the Fullscreen API), landscape handling (an edge case by standing
  ruling), the mini bar.
- Anti-goal: the frame moving or reloading (it stays in the hidden host; only the slot changes
  size, and the host follows it through the anchor); the card or the sheet changing height.

## Approaches

1. **Only the slot changes** (picked). The `.art` box keeps its size and layout; in cinema mode its
   square styling is dropped and the slot breaks out sideways to the card's padding edges. The
   anchor-positioned host follows the slot's new size by itself.
2. Widen the whole art box (negative margins on `.art-box`): the phone's size container would
   change its `cqi`, which drives the square's height (#3022), so the art box's height would move.
   Rejected.

## Design

- `cinemaMode` is a component signal linked to `videoShown`: false whenever the video is hidden or
  the player opens.
- In cinema mode `.video-frame` loses its background, radius and shadow; `.video-slot` spans from
  the card's left padding edge to its right one (the sheet's or card's inline padding is
  `var(--space-4)`; stop at the padding box, not the border, so the slot stays inside the big
  player's scroll container and the 0.99 visibility check of #3024 still holds), keeps 16:9 and
  stays vertically centred in the unchanged art box.
- **Short windows:** where the edge-to-edge video would be taller than the art box (desktop windows
  below about 590 px), the video keeps the art box's height and is as wide as that allows, so
  the card still never grows. The pills then have no room below the video — an edge case, like
  #3024's hide pill on windows under 300 px; not built for.
- The host needs no change: `anchor-size()` follows the slot. The intersection observer and the
  dialog check stay as they are.

## Testing

- Jest: the Wider pill shows only with the video shown; Wider/Narrower toggle the cinema class and
  the labels; focus moves between them; cinema mode resets on Hide video and on a non-YouTube
  track, is kept YouTube → YouTube, starts false on every opening.
- Live: phone sheet and desktop card, measure that the art box's height is unchanged and the slot
  spans the padding box's full width, that the host sits exactly over it, and that a partial
  scroll-out still hides the video.

## Framework check

**Installed:** Angular signals (`linkedSignal`) for the state; CSS only for the layout; the CDK has
nothing for an inline video size toggle. **Not installed:** nothing applies — this is layout on an
existing component; the Fullscreen API is a platform feature and a non-goal.
