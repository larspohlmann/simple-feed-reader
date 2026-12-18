# #3045 Big player cinema mode — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** While the YouTube video is shown in the big player, a Wider/Narrower toggle widens the video slot edge to edge across the card (cinema mode) and back, with the square gone and the art box's height unchanged.

**Architecture:** Only the slot changes size. `.art` keeps its box; in cinema mode it drops its square styling and the slot breaks out sideways to the card's padding edges. The anchor-positioned hidden host (#3024) follows the slot by itself. One toggle button with `aria-pressed`.

**Tech Stack:** Angular 20 (signals, `linkedSignal`), SCSS with container units, Jest in the Docker `frontend` container, Transloco.

**Spec:** `docs/superpowers/specs/2026-12-18-3045-big-player-cinema-mode-design.md`

## Global Constraints

- The art box's height never changes between artwork, video and cinema mode, on both layouts.
- Cinema slot: 16:9, from the card's left padding edge to its right one (inline padding `var(--space-4)` each side), vertically centred in the unchanged art box; never taller than the art box (then as wide as that allows).
- Cinema mode: no square background, radius or shadow around the video.
- `cinemaMode`: false on every opening and whenever the video is hidden; kept from one YouTube track to the next.
- Copy: en **Wider** / **Narrower**; de **Breiter** / **Schmaler**; fr **Plus large** / **Moins large**; es **Más ancho** / **Más estrecho**; keys `reader.audioPlayer.widenVideo`, `reader.audioPlayer.narrowVideo`. Icons `fit_screen` / `fullscreen_exit`.
- Frontend rules (CLAUDE.md): tokens only, no hex, no ad-hoc px; comments default none, one line max. Jest only in the Docker container.

## Review Focus

- **Phone sheet height:** the phone's art box is a size container whose `cqb` drives the square (#3022); cinema mode must not change the art box's size. → Task 1 live measurement, and the shared `--art-size` keeps one formula.
- **Slot inside the scroll container:** the slot must stop at the padding box so the 0.99 visibility check still sees it fully visible. → Task 2 live check (host shown in cinema mode).
- **Two pills in the square's bottom band** (normal view, narrow phone, French/German labels) must not overlap the slot. → Task 2 live check with `fr`.
- **Hide video from cinema mode** resets cinema mode; Show video again starts normal. → Task 1 test.

---

### Task 1: Cinema mode toggle, layout and copy

**Files:**
- Modify: `frontend/src/app/reader/shell/audio-player-bar/big-player/big-player.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`reader.audioPlayer`)

**Interfaces:**
- Consumes: `videoShown` (existing `linkedSignal` on `videoOffered`), `hideVideo()`, the `#videoToggle` focus ref (stays on Show/Hide video).
- Produces: `protected readonly cinemaMode = linkedSignal({ source: this.videoShown, computation: () => false })`; `protected toggleCinemaMode(): void`.

- [ ] **Step 1: Failing tests** in `big-player.component.spec.ts` (YouTube track, `PLAYBACK_VIDEO_SUPPORTED` true):
  - `offers Wider only while the video is shown`: no `.cinema-toggle` before Show video; present after, text `reader.audioPlayer.widenVideo`, `aria-pressed="false"`.
  - `widens and narrows the video`: click `.cinema-toggle` → `.art` has class `cinema`, label `narrowVideo`, `aria-pressed="true"`, focus stays on `.cinema-toggle`; click again → no `cinema`, label `widenVideo`.
  - `drops cinema mode on Hide video`: widen, Hide video, Show video → no `cinema`.
  - `keeps cinema mode from one YouTube track to the next, drops it on a file track`.
  - `starts without cinema mode on every opening`.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/shell/audio-player-bar/big-player` (repo root).
- [ ] **Step 3: Template.** In the video branch, `.art` gets `[class.cinema]="cinemaMode()"`. Replace the lone Hide video button with a `.video-actions` row (grid row 3, centred, `gap: var(--space-2)`, no wrap) holding Hide video (keeps `#videoToggle`) and the `.cinema-toggle` button: `type="button"`, `[attr.aria-pressed]="cinemaMode()"`, icon `fit_screen` + `widenVideo` when off, `fullscreen_exit` + `narrowVideo` when on, same pill style as Hide video (reuse the `.video-toggle` + hide-video look; rename the shared look if `hide-video` no longer fits both).
- [ ] **Step 4: Styles.**
  - One square formula: `.art-box { --art-size: min(100cqi, 40dvh); container-type: inline-size; }`, phone media block `--art-size: min(80cqi, 100cqb)` (keeps `container-type: size` there); `.art { inline-size: var(--art-size); }` in both — replacing the two literal formulas. Verify the square's size is unchanged on both layouts.
  - `.art.cinema`: `inline-size: 100%; block-size: var(--art-size); aspect-ratio: auto; overflow: visible; background: none; border-radius: 0; box-shadow: none;`.
  - `.cinema .video-slot`: `inline-size: min(100% + 2 * var(--space-4), var(--art-size) * 16 / 9); justify-self: center;` (stays 16:9, so it is never taller than the art box).
  - The video-actions row in cinema mode sits centred just below the slot (grid row 3, top-aligned in the band).
- [ ] **Step 5: Copy** as in Global Constraints, four locales.
- [ ] **Step 6: Run, expect PASS** — same command; eslint/prettier/stylelint on the changed files in the container.
- [ ] **Step 7: Commit** — `feat(#3045): cinema mode for the big player's video`

### Task 2: Live check (controller)

- [ ] Chrome built-in browser, desktop card and phone sheet (375×812, and 375×600): measure `.art-box` height before/after Show video and after Wider (equal); `.video-slot` width = card width − 2 × padding-box inset (phone: 375; card: card's padding-box width); host rect equals slot rect after the next frame; host `shown` in cinema mode (0.99 check); partial scroll-out hides it.
- [ ] Language `fr` on the phone: both pills fit the square's bottom band without overlapping the slot.
- [ ] Playwright WebKit (iPhone 13 profile): cinema mode shown and placed.
- [ ] Screenshots (phone + card, normal and cinema) to Lars before the PR.
