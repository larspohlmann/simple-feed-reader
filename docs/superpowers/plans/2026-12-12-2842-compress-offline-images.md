# #2842 Compressed offline images Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** With "Compress images" on (default), offline image downloads are stored as small compressed copies that show only while offline.

**Architecture:** An injectable `ImageCompressor` re-encodes fetched bytes on a canvas; `ImageDownload` uses it before the room check and stores the copy with `compressed: true` on its summary; `StoredImages` hides compressed images while online; a toggle in Settings › Offline drives a per-device setting.

**Tech Stack:** Angular 20 signals, Jest in the Docker `frontend` container, Transloco.

**Spec:** `docs/superpowers/specs/2026-12-12-2842-compress-offline-images-design.md`

## Global Constraints

- Setting key `offlineImageCompression` in `UserDeviceStorage`; `'off'` = off, anything else (incl. absent) = on.
- Longer edge ≤ **800 px**, never upscaled; quality **0.5**; WebP only when the produced blob's type is `image/webp`, else JPEG (`image/jpeg`); white background.
- Keep the copy only when strictly smaller than the original; GIF (`image/gif`) and SVG (`image/svg+xml`) are never compressed.
- Compressed summaries carry `compressed: true`; summaries without it are originals (no migration).
- Online (`ConnectivityService.offline()` false) compressed images are not offered by `StoredImages`.
- New copy in en, de, fr, es. Jest only inside the container. ESLint max-lines 300 per file.

## Review Focus

1. **Decode failure** (corrupt bytes, unsupported type): the original is stored, the pass goes on. Test in Task 1 and Task 2.
2. **Going offline after load:** an article already open online with compressed images switches to the stored copies once `offline()` turns true (signals, no reload). Test in Task 2.
3. **Option switched off mid-pass:** images fetched afterwards are stored as originals. Test in Task 2.
4. **A transparent PNG:** drawn on white, not black. Test in Task 1 (fill style before draw).
5. **Copy not smaller:** the original is stored without the flag. Test in Task 1.

---

### Task 1: `ImageCompressor`

**Files:**
- Create: `frontend/src/app/offline/images/image-compressor.service.ts`
- Test: `frontend/src/app/offline/images/image-compressor.service.spec.ts`

**Interfaces:**
- Produces:
```ts
export interface ImageBytes { bytes: ArrayBuffer; type: string; }
export const COMPRESSED_MAX_EDGE = 800;
export const COMPRESSED_QUALITY = 0.5;
@Injectable({ providedIn: 'root' }) export class ImageCompressor {
  /** The smaller copy, or null when the image is kept as it is. */
  compress(image: ImageBytes): Promise<ImageBytes | null>;
}
```
Steps inside `compress`: GIF/SVG → null; `createImageBitmap(new Blob([bytes], { type }))` (failure → null); target size = scale so `max(width, height) ≤ 800`, never above 1; canvas = `OffscreenCanvas` when defined, else `document.createElement('canvas')`; fill `#fff`, draw; encode `image/webp` at 0.5 — if the blob's type is not `image/webp`, encode `image/jpeg` at 0.5; result null unless smaller than the original. Close the bitmap.

- [ ] **Step 1: Write the failing tests** (stub `createImageBitmap` and a fake `OffscreenCanvas` on `globalThis` with a recording 2D context and a `convertToBlob` returning a blob of chosen type/size):
  - `keeps a GIF and an SVG as they are` → null, no decode.
  - `scales the longer edge down to 800 px` (1600×1200 → canvas 800×600) and `never upscales` (400×300 → 400×300).
  - `paints white under the image` (fillStyle `#fff`, fillRect before drawImage).
  - `encodes WebP when the browser does` (convertToBlob for webp returns type `image/webp` → result type `image/webp`, quality 0.5 passed).
  - `falls back to JPEG when WebP comes back as PNG` (webp request returns `image/png` → second call `image/jpeg` at 0.5; result type `image/jpeg`).
  - `keeps the original when the copy is not smaller` → null.
  - `keeps the original when the bytes do not decode` (createImageBitmap rejects) → null.
  - `uses a canvas element without OffscreenCanvas` (delete it; stub `document.createElement('canvas')` with `toBlob`).
- [ ] **Step 2: Run, expect FAIL:** `docker compose exec -T frontend npx jest src/app/offline/images/image-compressor.service.spec.ts`
- [ ] **Step 3: Implement** per the Interfaces block.
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(#2842): an image compressor that re-encodes small, low-quality copies`

---

### Task 2: Store compressed copies, show them only offline

**Files:**
- Modify: `frontend/src/app/offline/offline-settings.service.ts` (`compressImages`, `setCompressImages`)
- Modify: `frontend/src/app/offline/library/offline-records.ts` (`OfflineImageSummary.compressed?: true`), `frontend/src/app/offline/library/offline-library.service.ts` (`putImage(image, entryIds, compressed)` → see below, `compressedImageUrls`)
- Modify: `frontend/src/app/offline/images/image-download.service.ts`
- Modify: `frontend/src/app/offline/images/stored-images.service.ts`
- Tests: the matching `*.spec.ts`

**Interfaces:**
- Consumes: `ImageCompressor.compress` (Task 1).
- Produces: `OfflineSettings.compressImages: Signal<boolean>`, `setCompressImages(on: boolean): void`; `OfflineLibrary.compressedImageUrls: Signal<ReadonlySet<string>>`; `OfflineLibrary.putImage(image: OfflineImage & { compressed?: true }, entryIds)` — the flag rides on the image argument and lands on the summary only (no boolean parameter); `StoredImages.urls` = stored URLs minus compressed ones while online.

- [ ] **Step 1: Write the failing tests:**
  - settings: `compresses by default`, `stores off and on`.
  - library: `marks a compressed image's summary` (`compressedImageUrls` has it; an original does not); flag survives `reload()`.
  - download: `stores the compressed copy with the option on` (compressor double returns smaller bytes → stored bytes are the copy, summary `compressed: true`); `stores the original with the option off` (compressor not called); `stores the original when the compressor keeps it` (null → original, no flag); `counts the compressed size against the cap`; `stores originals once the option turns off mid-pass` (Review Focus 3).
  - stored images: `offers a compressed image only while offline`; `offers an original online and offline`; `switches an open view to the copy when the app goes offline` (flip the offline signal → `urls()` gains it) (Review Focus 2).
- [ ] **Step 2: Run, expect FAIL:** `docker compose exec -T frontend npx jest src/app/offline`
- [ ] **Step 3: Implement.** `ImageDownload` calls the compressor only when `settings.compressImages()`; a compressor rejection is treated as null (Review Focus 1). `StoredImages` injects `ConnectivityService` and derives `urls` as a computed.
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(#2842): offline images are stored compressed and shown only while offline`

---

### Task 3: The setting in Settings › Offline

**Files:**
- Modify: `frontend/src/app/settings/offline/offline-section.component.{ts,html}`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `frontend/src/app/settings/offline/offline-section.component.spec.ts`

Row directly under "Download images": `app-settings-row` with title `settings.offline.compress`, description `settings.offline.compressHint`, `app-toggle` (`inputId="offline-compress-toggle"`, checked `settings.compressImages()`, disabled `storingUnused()`, describedBy `storingUnusedNote()`, toggled → `settings.setCompressImages($event)`).

Copy:

| key | en | de | fr | es |
|---|---|---|---|---|
| `compress` | Compress images | Bilder komprimieren | Compresser les images | Comprimir imágenes |
| `compressHint` | Saves small, lower-quality copies for offline reading. Online you see the originals. Images already saved stay as they are. | Speichert kleine Kopien in geringerer Qualität für das Offline-Lesen. Online siehst du die Originale. Bereits gespeicherte Bilder bleiben, wie sie sind. | Enregistre des copies légères, de moindre qualité, pour la lecture hors ligne. En ligne, vous voyez les originaux. Les images déjà enregistrées restent telles quelles. | Guarda copias pequeñas y de menor calidad para leer sin conexión. Con conexión ves los originales. Las imágenes ya guardadas se quedan como están. |

(Check the de file's existing address form — `du` vs `Sie` — and match it.)

- [ ] **Step 1: Failing tests:** `shows the compress toggle on by default`; `switches compression off and on`; `greys the toggle out in Off mode`; the row sits right after the images row.
- [ ] **Step 2: Run, expect FAIL:** `docker compose exec -T frontend npx jest src/app/settings/offline`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** `feat(#2842): a compress-images switch in the offline settings, on by default`
