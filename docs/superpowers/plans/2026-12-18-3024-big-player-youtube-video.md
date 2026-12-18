# #3024 Big player YouTube video — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** For a YouTube track, the big player offers **Show video**, which shows the playing hidden provider frame over a 16:9 slot inside the unchanged artwork square, through CSS anchor positioning, only in browsers that support it.

**Architecture:** The provider frame never moves. The big player renders a slot with a fixed `anchor-name`; a directive on the slot puts the `.hidden-playback` host into a `shown` state (anchored, visible, above the CDK overlay container) while the video is ready, the slot is fully visible and no dialog sits above the big player. A new `playing` playback event tells the player service when the provider has really started the current track.

**Tech Stack:** Angular 20 (standalone, signals), Angular CDK 20.2 (`Dialog`, `OverlayContainer`, `CdkScrollable`), CSS anchor positioning, Jest (in the Docker `frontend` container), Transloco.

**Spec:** `docs/superpowers/specs/2026-12-18-3024-big-player-youtube-video-design.md`

## Global Constraints

- The provider iframe is never moved, re-parented, reloaded or given a new `src` by this feature.
- No script copies rects per frame; position and size come from CSS anchor positioning only.
- Support gate: `CSS.supports('position-anchor', '--a')` and `CSS.supports('width', 'anchor-size(width)')` — both true, else no button and no slot. No `position-visibility` anywhere: Safari 26 lacks `anchors-visible` and must be included (Lars).
- "Shown" lasts this opening only: `false` on every opening, reset on a switch to a non-YouTube track, kept across YouTube → YouTube.
- The square keeps exactly its current box on both layouts; the card's and sheet's height never change. The slot is 16:9, as wide as the square, vertically centred; the bands are the square's own background (surface colour, same radius and shadow).
- The video stays while paused; the poster returns when the video ends.
- `controls=0`, `playsinline=1`, `pointer-events: none` and `aria-hidden="true"` on the host stay.
- Copy (en): **Show video**, **Hide video**; de/fr/es translated; keys `reader.audioPlayer.showVideo`, `reader.audioPlayer.hideVideo`.
- Frontend rules from CLAUDE.md: no hex outside `theme/`/`styles/`, no ad-hoc `px` spacing, styles in sibling `.scss`, Jest only inside the Docker `frontend` container.
- Gate cadence: per task, the affected specs only (`docker compose exec -T frontend npx jest <paths>`); no `npm run check` per task.

## Review Focus

- **In-place YouTube switch:** after the next YouTube track loads, the old video's last picture must not show; the poster shows until the new video plays. → Task 2 test `resets started on every load, an in-place switch included`.
- **Play pressed, provider not yet playing:** `FramePlayback.play()` emits `play` at once; the video must wait for the provider's own report. → Task 1 test `emits playing only when the provider reports it`.
- **Last track ends:** the slot falls back to the poster, YouTube's end screen never shows. → Task 2 test `clears started when the track ends`.
- **A dialog opens over the big player** (URL drop zone, passkey offer): the video steps back and returns when it closes. → Task 3 test `steps back while a later dialog is open`.
- **Big player closes while shown** (minimise, swipe, track list emptied): the host leaves the shown state. → Task 3 test `hides the host when destroyed`.

---

### Task 1: Playback layer — `playing` event, video frame mark, host styles, support gate

**Files:**
- Modify: `frontend/src/app/reader/audio/playback/playback-element.ts` (add `'playing'` to `PlaybackEvent`)
- Modify: `frontend/src/app/reader/audio/playback/frame-playback.ts`
- Modify: `frontend/src/app/reader/audio/playback/youtube-playback.ts`
- Create: `frontend/src/app/reader/audio/playback/video-display.ts`
- Modify: `frontend/src/styles/_hidden-playback.scss`
- Modify: `frontend/src/app/reader/audio-player.service.ts` (deck handler `playing`, wired in Task 2; here only the `FRAME_PLAYBACK_FACTORY` change)
- Test: `frame-playback.spec.ts`, `youtube-playback.spec.ts`, `video-display.spec.ts` (new), `audio-deck.spec.ts` if it enumerates events

**Interfaces:**
- Produces: `PlaybackEvent` includes `'playing'` (the native `HTMLAudioElement` event of the same name needs no change).
- Produces: `FramePlayback` emits `'playing'` from `reportPlaying()` every time the provider reports playing.
- Produces: `protected showsVideo(): boolean` on `FramePlayback` (default `false`; `YouTubePlayback` returns `true`); `mountFrame()` sets `data-video` on the frame when it is `true`.
- Produces (`video-display.ts`):
  - `export function canShowPlaybackVideo(): boolean` — the support gate; `false` when `CSS` is undefined.
  - `export function showPlaybackVideo(shown: boolean): void` — toggles class `shown` on `hiddenPlaybackHost()`.
  - `export const PLAYBACK_VIDEO_SUPPORTED = new InjectionToken<boolean>(…, { providedIn: 'root', factory: canShowPlaybackVideo })`.
- `FRAME_PLAYBACK_FACTORY`'s factory calls `inject(OverlayContainer).getContainerElement()` before returning `providerPlayback`, with a one-line comment: the overlay container must precede the hidden host in tree order, or CSS refuses the slot as the host's anchor.

- [ ] **Step 1: Write the failing tests**
  - `frame-playback.spec.ts` › `emits playing only when the provider reports it`: `play()` on a stub subclass emits `play` but not `playing`; a later `reportPlaying()` emits `playing`; a second `reportPlaying()` emits `playing` again.
  - `youtube-playback.spec.ts` › `marks its frame as one that shows video`: after `play()`, `host.querySelector('iframe')!.hasAttribute('data-video')` is `true`; for `SoundCloudPlayback` it is `false`.
  - `video-display.spec.ts`:
    - `needs anchor positioning and anchor-size`: with `window.CSS = { supports: jest.fn((property, value) => …) }`, true only when both pairs above return true; either false → `false`; `CSS` undefined → `false`; `CSS.supports` is never asked about `position-visibility`.
    - `toggles the hidden host's shown state`: `showPlaybackVideo(true)` → `hiddenPlaybackHost().classList.contains('shown')`; `false` removes it.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/audio/playback` (missing exports / no `playing`).
- [ ] **Step 3: Implement** the interfaces above.
- [ ] **Step 4: Styles in `_hidden-playback.scss`:**
  - Frames stacked: `.hidden-playback iframe { position: absolute; inset: 0; }` (keep `width/height: 100%`, `border: 0`).
  - `.hidden-playback.shown`: `position-anchor: --playback-video; inset: auto; top: anchor(top); left: anchor(left); width: anchor-size(width); height: anchor-size(height); aspect-ratio: auto; opacity: 1; z-index: 1001;` with a one-line comment that 1001 is above `.cdk-overlay-container`'s 1000.
  - `.hidden-playback.shown iframe:not([data-video]) { opacity: 0; }`
  - `pointer-events: none` stays on the host in both states.
- [ ] **Step 5: Run, expect PASS** — same command; also `src/app/reader/audio/audio-deck.spec.ts`.
- [ ] **Step 6: Commit** — `feat(#3024): playing event, video frame mark and shown state for the hidden playback host`

### Task 2: `AudioPlayerService.started`

**Files:**
- Modify: `frontend/src/app/reader/audio-player.service.ts`
- Modify: `frontend/src/testing/big-player-audio-signals.ts` (add `started: signal(false)`)
- Test: `frontend/src/app/reader/audio-player.service.spec.ts`

**Interfaces:**
- Consumes: the `'playing'` event from Task 1.
- Produces: `readonly started: Signal<boolean>` — doc: "The current track's media has really played since it loaded and has not ended." Set `true` by the deck handler `playing`; set `false` in `load()`, `onEnded()` and `stop()`.

- [ ] **Step 1: Write the failing tests** (with the existing frame/audio stubs of this spec):
  - `sets started once the media reports playing`: `play(track)`; `started()` false after the `play` event alone; true after `playing`.
  - `resets started on every load, an in-place switch included`: started true on a YouTube track; `next()` to another YouTube track → `false` until its `playing`.
  - `clears started when the track ends`: last track, `ended` → `false`.
  - `keeps started while paused`: `playing` then `pause` → still `true`.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/audio-player.service.spec.ts`
- [ ] **Step 3: Implement** the signal and handler.
- [ ] **Step 4: Run, expect PASS** — same command plus `src/app/reader/shell/audio-player-bar`.
- [ ] **Step 5: Commit** — `feat(#3024): tell when the current track has really started`

### Task 3: `PlaybackVideoSlotDirective`

**Files:**
- Create: `frontend/src/app/reader/shell/audio-player-bar/big-player/playback-video-slot.directive.ts`
- Test: `…/big-player/playback-video-slot.directive.spec.ts`

**Interfaces:**
- Consumes: `showPlaybackVideo` (Task 1).
- Produces: `@Directive({ selector: '[appPlaybackVideoSlot]' })` `PlaybackVideoSlotDirective` with `readonly ready = input.required<boolean>()`. The anchor name itself is CSS only (Task 4's `.video-slot { anchor-name: --playback-video; }`, matching Task 1's `position-anchor`).
- Behaviour: `showPlaybackVideo(ready() && fullyVisible() && onTop())` in an effect; `showPlaybackVideo(false)` on destroy.
  - `fullyVisible`: `IntersectionObserver` on the host element, `root` = `inject(CdkScrollable).getElementRef().nativeElement`, `threshold: 1`; true when `intersectionRatio === 1`. Without `IntersectionObserver`, treat as visible.
  - `onTop`: `inject(Dialog).openDialogs.at(-1) === inject(DialogRef)`, recomputed on `Dialog.afterOpened` and on every opened dialog's `closed`.

- [ ] **Step 1: Write the failing tests** (host test component inside a `CdkScrollable`; `DialogRef` and `Dialog` stubs with `openDialogs` array and `afterOpened` `Subject`; a fake `IntersectionObserver` that captures its callback and options; `showPlaybackVideo` spied via `jest.spyOn` on the module or by reading `document.body.querySelector('.hidden-playback')?.classList`):
  - `shows the host once ready and fully visible`: ready true, ratio 1 → host has `shown`; options `{ root: <scrollable element>, threshold: 1 }`.
  - `keeps the host hidden until ready`: ready false → no `shown`.
  - `steps back while the slot is partly scrolled out`: ratio 0.6 → no `shown`; back to 1 → `shown`.
  - `steps back while a later dialog is open`: push another ref to `openDialogs`, emit `afterOpened` → no `shown`; pop it, emit its `closed` → `shown`.
  - `hides the host when destroyed`.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/shell/audio-player-bar/big-player/playback-video-slot`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#3024): slot that shows the hidden playback host over itself`

### Task 4: Big player video variant, buttons and copy

**Files:**
- Modify: `frontend/src/app/reader/shell/audio-player-bar/big-player/big-player.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`reader.audioPlayer`)

**Interfaces:**
- Consumes: `PLAYBACK_VIDEO_SUPPORTED` (Task 1), `AudioPlayerService.started` (Task 2), `PlaybackVideoSlotDirective` (Task 3), `playbackKindOf` (`reader/audio/playback/playback-kind.ts`).
- Produces (component): `protected readonly videoOffered = computed(() => supported && kind of current url === 'youtube')`; `protected readonly videoShown = linkedSignal({ source: this.videoOffered, computation: () => false })` — false on every opening, false again when the track stops being YouTube, kept from one YouTube track to the next; `protected showVideo(): void`, `protected hideVideo(): void`.

- [ ] **Step 1: Write the failing tests** in `big-player.component.spec.ts` (provide `{ provide: PLAYBACK_VIDEO_SUPPORTED, useValue: true|false }`; a YouTube track with `url: 'https://www.youtube.com/watch?v=abc123def45'`):
  - `offers Show video for a YouTube track`: `.show-video` present, text `reader.audioPlayer.showVideo` per the transloco testing setup.
  - `offers nothing for a file track or an unsupporting browser`: no `.show-video`, no `.video-slot`.
  - `swaps the artwork for the video slot on Show video, and back on Hide video`: click `.show-video` → `.video-slot` present, `.hide-video` present, `.show-video` absent; the poster `app-audio-artwork` is inside `.video-slot`; click `.hide-video` → square artwork back.
  - `passes started to the slot as ready`: `player.started.set(true)` → the directive's `ready` reads true (query the directive instance with `By.directive`).
  - `starts on the artwork on every opening`: a fresh render after showing → no `.video-slot`.
  - `drops the video on a switch to a non-YouTube track, keeps it on the next YouTube track`.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/shell/audio-player-bar/big-player`
- [ ] **Step 3: Template.** In `.art-box`, an element with class `art` (the existing square sizing, unchanged on both layouts) that holds either the square artwork with the `.show-video` button laid over its bottom centre, or — while `videoShown()` — a `.video-frame` square: the 16:9 `.video-slot` (`appPlaybackVideoSlot [ready]="player.started()"`, poster `app-audio-artwork` filling it, cover-fitted, `aria-hidden="true"`) vertically centred, and the `.hide-video` button centred in the bottom band. Both buttons: `type="button"`, icon `smart_display` (Show) / `hide_image` (Hide) plus the label.
- [ ] **Step 4: Styles.** `.art` keeps its current `inline-size`/`aspect-ratio`/radius/shadow rules (phone `min(80cqi, 100cqb)` included), gets `position: relative`; the square artwork fills it (`--artwork-size: 100%`). `.video-frame`: `background: var(--surface-2)` (the artwork's own fill), same radius, `display: grid; place-items: center`, `overflow: hidden`. `.video-slot`: `inline-size: 100%; aspect-ratio: 16 / 9; anchor-name: --playback-video` (the name `_hidden-playback.scss` anchors to). `.show-video` over the picture: pill (`--radius-pill`), `--media-scrim` background, `--on-media-scrim` text (design-language "Media scrim"), `position: absolute`, bottom-centred with `--space-3` inset. `.hide-video`: the same pill shape on the surface, `.ctrl`-style colours, centred horizontally and vertically in the bottom band (the square's area below the slot); it never overlaps the slot. Tokens only. If Stylelint rejects an anchor property as unknown, report it rather than disabling the rule.
- [ ] **Step 5: Copy** under `reader.audioPlayer`: en `"showVideo": "Show video"`, `"hideVideo": "Hide video"`; de `"Video zeigen"` / `"Video ausblenden"`; fr `"Afficher la vidéo"` / `"Masquer la vidéo"`; es `"Mostrar vídeo"` / `"Ocultar vídeo"`.
- [ ] **Step 6: Run, expect PASS** — same command.
- [ ] **Step 7: Commit** — `feat(#3024): show the youtube video in the big player`

### Task 5: Live check (controller, not a subagent)

- [ ] Chrome via the built-in browser on `localhost:4200`, desktop card and phone sheet (portrait): queue a YouTube video, open the big player, Show video before play (poster), play (video appears once it plays), pause (video stays), scroll the card so the slot is half out (poster), open the playlist, minimise and reopen (artwork), YouTube → podcast → YouTube (video gone, then artwork with the button), last track ends (poster). Measure that `.art`'s box is the same size before and after Show video.
- [ ] Firefox (Playwright firefox) on the card: same flow, short.
- [ ] iOS 26.5 simulator, phone sheet in portrait: the full Chrome flow above, plus Play again (#3019) with the video shown. If Safari 26 misplaces or fails to show the video, stop and report before narrowing the gate.
- [ ] Screenshots desktop + phone to Lars (SendUserFile) for sign-off before the PR.
