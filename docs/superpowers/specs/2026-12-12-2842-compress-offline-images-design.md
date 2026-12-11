# #2842 Offline images: store compressed copies

## Intent

Phones have little space; the image cache now goes down to 10 MB (#2841). Lars wants an option
that stores compressed copies of offline images, so the same cache holds the images of many more
kept articles. The copies are shown only while offline; online reading shows the originals.

## Decided by Lars

- An option in Settings › Offline, **on by default**.
- Images already stored stay as they are when the option is switched on or off; the user can clear
  the cache by hand ("Delete offline copies").
- Online reading shows the original images.
- Optimise for small files; lower quality is acceptable.

## Goals

- **Setting:** a toggle "Compress images" in Settings › Offline, directly under "Download images",
  per device (`UserDeviceStorage`, key `offlineImageCompression`, `'off'` stored to switch it off;
  anything else, including nothing stored, reads as on). Disabled outside storing modes like the
  other image controls (`storingUnused`). Hint: "Saves small, lower-quality copies for offline
  reading. Online you see the originals. Images already saved stay as they are."
- **Compression** (*my call on the numbers*, aimed at small files): decode the fetched bytes,
  scale so the longer edge is at most **800 px** (never upscale), draw on a white background (JPEG
  has no alpha), and encode at quality **0.5**: WebP when the browser really encodes WebP (checked
  by the type of the produced blob, since Safari silently returns PNG), else JPEG. Keep the copy
  only when it is smaller than the original; otherwise store the original. GIF and SVG are stored
  as they come (animation and vectors).
- **Where:** `ImageDownload` compresses after a successful fetch and before the room check, so the
  cache cap counts compressed bytes. A failure to decode or encode stores the original.
- **Marking:** a compressed image's summary carries `compressed: true` (absent = original, so
  existing data needs no migration). `OfflineLibrary` exposes `compressedImageUrls`.
- **Online shows originals:** `StoredImages.urls` / `isStored` leave out compressed images unless
  the app is offline (`ConnectivityService.offline`), so `storedImageSource` and
  `deferStoredImages` fall through to the network URL online. Originals keep today's behaviour.

## Non-goals

- No re-compression of images already stored, no un-compression when switched off.
- No server-side compression.

## Anti-goals

- A compressed copy must never replace an image online.
- A copy larger than the original must never be stored.

## Constraints

- iOS Safari: WebP display yes, WebP canvas encoding unconfirmed (caniuse lists `convertToBlob`
  WebP unsupported through 26.4); JPEG encoding everywhere. `createImageBitmap` and
  `OffscreenCanvas` exist on current Safari; fall back to an `HTMLCanvasElement` when
  `OffscreenCanvas` is missing.
- jsdom has no canvas: the encoder sits behind an injectable service so specs double it.
- iOS-client constraint unaffected (client-only change).

## Approaches

1. **Canvas re-encode in the browser (picked).** No dependency, no server cost; quality settings
   are ours. Cost: main-thread decode/encode per image (small at 800 px).
2. **`browser-image-compression` npm package.** Same technique plus a worker; a dependency to keep
   current for ~30 lines of our own code. Not worth it.
3. **Server-side compression in the image proxy** (`?compress=1`, GD/Imagick). Strato CPU and a
   PHP extension per install, and the iOS client would not need it. Rejected.

## Framework check

**Installed:** Angular offers no image-encoding API; the setting uses the existing
`UserDeviceStorage` and the shared `toggle`/`settings-row`. **Not installed:**
`browser-image-compression` considered and rejected (approach 2); the platform's
`createImageBitmap`, `OffscreenCanvas.convertToBlob` and `HTMLCanvasElement.toBlob` do the job.

## Left to the builder

- Service and file names, the exact shape of the compressor's result.
- Copy in de/fr/es (vous/tú, loanwords per the project's glossary).
