# #3048 — Illustrated phone tutorials for Send to reader

## Intent

The Shortcut steps under Settings → Send to reader (iPhone and iPad) described an older Shortcuts app. On iOS 26 there is no ⓘ beside the name, and the share-sheet input is picked in a "Receive … from Share Sheet" block. The first action also renames the shortcut after itself. A reader following the steps could not finish them.

While this was being fixed, Lars also asked for these changes:
- show the phone instructions on desktop too;
- turn the text into a tutorial that is easy to follow, each step beside its screenshot;
- let a screenshot enlarge on click;
- give Android the same kind of tutorial.

## Decisions (approved in chat)

- **iPhone:** ten short steps, verified end to end on the iOS 26.5 simulator:
  1. Name the shortcut before adding any action.
  2. URL Encode.
  3. ⓘ → Show in Share Sheet.
  4. Only URLs.
  5. URL Encode takes the Shortcut Input.
  6. Text with the address and URL Encoded Text.
  7. Open URLs.
  8. Use it from Safari: ⋯ → Share → View More.

  The ten text steps split some of these in two. One tutorial serves both shortcuts. A "Your shortcuts" box above it lists each shortcut's name and address with a Copy button.
- **Android:** six steps, verified on a Pixel 9 emulator (Android 17, Chrome 159):
  1. ⋮ → "Install and create shortcut".
  2. Choose "Install", not "Create shortcut": only the installed app (a WebAPK) appears in the share sheet.
  3. Confirm "Install".
  4. To share a page: ⋮ → "Share…".
  5. Pick "Feed Reader", swiping the sheet up if needed.
  6. The reader's choice dialog.
- **Localisation:** the de/fr/es steps quote the system labels exactly as they appear in that language.
  - iOS labels: read from the iOS 26.5 runtime's localisation tables and checked on the simulator in German.
  - Chrome labels: read from Chrome 159 on the emulator in each language.
- **Screenshots:** English only. Each step has its screenshot beside it (`app-illustrated-steps`), wrapping below the text on narrow screens.
  - Clicking a screenshot opens the shared `ImageLightbox` with all the steps of that tutorial. Each slide shows the step text as its caption and uses a version at twice the size (`-large.webp`).
  - Thumbnails are 360 px wide; everything lives in `public/send-to-reader/`.
  - Example addresses (`reader.example.com`, `localhost`) are painted out or never shown.
- **Desktop** shows all three blocks: bookmarklets, then Android, then iPhone. The phone blocks carry the captions "On Android" and "On iPhone and iPad". Only the bookmarklet block carries the Experimental chip, so desktop shows one.

## Approaches

- Screenshots behind a closed disclosure, in a sideways strip: first version. Lars found the strip awkward and the text a wall. Replaced.
- Each step beside its own screenshot, in one shared component for both platforms. **Chosen.**
- Screenshots in each language: four times the assets and the upkeep. Lars chose English only.

## Framework check

**Installed:**
- `ImageLightbox` (PhotoSwipe) for enlarging, as the reader already uses it.
- The `share-targets/` pattern for static assets in `public/`.
- Native `loading="lazy"`.

**Not installed:** nothing applies. NgOptimizedImage would add `srcset` handling for one fixed size and is not needed.
