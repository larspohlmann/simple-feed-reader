# #3048 — iPhone Shortcut tutorial for iOS 26, with screenshots

## Intent

The Shortcut steps under Settings → Send to reader (iPhone and iPad) described an older Shortcuts app. On iOS 26 there is no ⓘ beside the name, and the share-sheet input is picked in a "Receive … from Share Sheet" block. The first action also renames the shortcut after itself. A reader following the steps could not finish them.

## Decisions (approved in chat)

- Eight steps, verified end to end on the iOS 26.5 simulator:
  1. Name the shortcut before adding any action.
  2. URL Encode.
  3. ⓘ → Show in Share Sheet.
  4. Only URLs.
  5. URL Encode takes the Shortcut Input.
  6. Text with the address and URL Encoded Text.
  7. Open URLs.
  8. Use it from Safari: ⋯ → Share → View More.
- The de/fr/es steps quote the iOS labels exactly as iOS 26.5 shows them in that language. They were read from the runtime's localisation tables and checked on the simulator in German.
- Seven English screenshots (WebP, 360 px wide, about 86 KB together) sit in `public/send-to-reader/`. They are shown once, below both shortcut groups, behind a closed `<app-disclosure>`.
  - They use the example address `reader.example.com`.
  - A note says they show the reading shortcut on an English iPhone.
  - Each image is captioned with its step and has a translated alt text.

## Approaches

- Screenshots per step, inline in the list: makes a long page longer, twice (once per group). Not chosen.
- One closed disclosure with a scrolling strip: costs nothing until opened, and serves both shortcuts. **Chosen.**
- Screenshots in each language: four times the assets and the upkeep. Lars chose English only.

## Framework check

**Installed:** `<app-disclosure>` (native `<details>`) for the toggle, and the `share-targets/` pattern for static assets in `public/`. Using both. Images use native `loading="lazy"`.

**Not installed:** nothing applies. NgOptimizedImage would add `srcset` handling for one fixed size and is not needed.
