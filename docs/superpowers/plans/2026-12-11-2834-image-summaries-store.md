# Image summaries store (#2834) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** App start, adding an owner to a shared image and eviction read no image bytes. To get there, owners and size move out of `images` into a new `imageSummaries` IndexedDB store.

**Architecture:** `sfr-offline` goes to version 2.
- `images` keeps `{url, bytes, type}`.
- `imageSummaries` keeps `{url, size, entryIds}`.
- Every write touching an image covers both stores in one transaction.
- `OfflineLibrary` reads only summaries, except in `findImage`, which serves the bytes for display.
- `ImageDownload` adds owners through one atomic library call and evicts in one ranked pass.

**Tech Stack:** Angular 20, native IndexedDB via `frontend/src/app/core/indexed-db.ts`, Jest + fake-indexeddb.

**Spec:** `docs/superpowers/specs/2026-12-11-2834-image-summaries-store-design.md`

## Global Constraints

- Frontend only. Run Jest inside Docker only: `docker compose exec -T frontend npx jest <path>` from the repo root.
- Gate cadence (CLAUDE.md): per task, run only the specs that cover the touched code. No `npm run check`, no full suite.
- Foreground commands only: no background shells, no `sleep`/`until` loops. Never dispatch subagents.
- Commit format: `type(#2834): lower-case summary`. No Claude attribution lines.
- Comments: default to none. One line where a future reader would otherwise get it wrong.
- `sfr-offline` **version 2**. The upgrade from v1 deletes `images` and creates `images` and `imageSummaries` (keyPath `url`) empty. `meta`, `items`, `bodies` and `articles` are untouched.
- There is no "stored-at" field.
- Eviction stays callable outside a download run, with the cap as an argument. #2836 will call it when the user lowers the cache size.

## Review Focus

1. **v1 upgrade:** a device holding v1 data opens v2 → items, bodies, articles and the owner survive; images are gone; stats show 0 image bytes. *(Task 1)*
2. **Owner added after the image was evicted:** another tab removed the summary, then `addImageOwner` runs → no summary is re-created without bytes. *(Task 1)*
3. **Same owner added twice:** the owner list holds it once. *(Task 1)*
4. **Orphan sweep:** it removes both records, so no unreachable bytes stay behind. *(Task 1)*
5. **Eviction when an image's owner is not in the stored items:** the image is kept. Images of one item are dropped together, never half. *(Task 2)*

---

### Task 1: Split owners and size into `imageSummaries`

**Files:**
- Modify: `frontend/src/app/core/indexed-db.ts` (`upgrade` receives the old version)
- Modify: `frontend/src/app/offline/library/offline-records.ts`
- Modify: `frontend/src/app/offline/library/stored-indexes.ts`
- Modify: `frontend/src/app/offline/library/offline-library.service.ts`
- Modify: `frontend/src/app/offline/images/image-download.service.ts` (call sites only: `downloadImage`, `addOwner`)
- Modify: `frontend/src/testing/fake-indexeddb-testing.ts` (read counter)
- Test: `frontend/src/app/offline/library/offline-library.service.spec.ts`
- Test: `frontend/src/app/offline/images/image-download.service.spec.ts`
- Test: `frontend/src/app/offline/images/stored-images.service.spec.ts`
- Test: `frontend/src/app/core/indexed-db.spec.ts`

**Interfaces:**
- Produces, in `offline-records.ts`:
  - `OfflineImage { url: string; bytes: ArrayBuffer; type: string }`. This is the `images` record. `size` and `entryIds` are removed from it.
  - `OfflineImageSummary { url: string; size: number; entryIds: number[] }`. This is the `imageSummaries` record; it gains `url`.
- Produces, in `core/indexed-db.ts`: `DatabaseSchema.upgrade(database: IDBDatabase, oldVersion: number): void`. `openDatabase` passes `event.oldVersion`. `reader-cache.service.ts` keeps its one-argument arrow unchanged.
- Produces, on `OfflineLibrary`:
  - `putImage(image: OfflineImage, entryIds: readonly number[]): Promise<void>` writes both records in one readwrite transaction over `['images', 'imageSummaries']`. The summary `size` is `image.bytes.byteLength`.
  - `addImageOwner(url: string, entryId: number): Promise<void>` runs one readwrite transaction over `imageSummaries` only. Inside it, `get(url)` then `put` with the owner appended. It does nothing when the summary is missing or already lists the owner. It updates the `imageSummaries` signal only after commit.
  - `findImage(url): Promise<OfflineImage | null>` is unchanged; it is the only reader of `images`.
  - `findImageSummary`, `listImageSummaries`, `stats`, `imageUrls`, `removeEntry`, `removeImage` and `wipe` keep their signatures. Internally they read only `imageSummaries` and delete from `images` by key alone.
- Produces, in `src/testing/fake-indexeddb-testing.ts`: `countValueReads(storeName: string): () => number`. It spies on `IDBObjectStore.prototype.get`, `getAll` and `openCursor`, and counts the calls whose `this.name === storeName`. The spies are restored by the spec's `jest.restoreAllMocks()`.

- [ ] **Step 1: Write the failing tests** in `offline-library.service.spec.ts`. Change the fixture to `image(url, size = 4): OfflineImage` and call `library.putImage(image(url, size), entryIds)`. Add these tests:

```ts
it('starts without reading a single image byte, the orphan sweep included', async () => {
  await library.putItem(item(1));
  await library.putImage(image('https://a.test/own.png'), [1]);
  await library.putImage(image('https://a.test/orphan.png'), [9]);
  TestBed.resetTestingModule();
  const imageReads = countValueReads('images');

  const reopened = TestBed.inject(OfflineLibrary);
  await reopened.ensureOpen();

  expect(imageReads()).toBe(0);
  expect(reopened.imageUrls()).toEqual(new Set(['https://a.test/own.png']));
  expect(await reopened.findImage('https://a.test/orphan.png')).toBeNull();
});

it('adds an owner by writing only the summary', async () => {
  await library.putImage(image('https://a.test/shared.png', 3), [1]);
  const imageReads = countValueReads('images');

  await library.addImageOwner('https://a.test/shared.png', 2);
  await library.addImageOwner('https://a.test/shared.png', 2);

  expect(imageReads()).toBe(0);
  expect(await library.findImageSummary('https://a.test/shared.png')).toEqual({
    url: 'https://a.test/shared.png', size: 3, entryIds: [1, 2],
  });
});

it('adds no owner to an image that is gone', async () => {
  await library.addImageOwner('https://a.test/gone.png', 2);
  expect(await library.findImageSummary('https://a.test/gone.png')).toBeNull();
  expect(library.imageUrls().size).toBe(0);
});

it('upgrades a v1 library: keeps the text, drops the images', async () => {
  // Build v1 by hand with indexedDB.open('sfr-offline', 1): stores meta/items/bodies/articles/images,
  // one item 1, one body 1, meta {key:'owner', userId: 7}, one v1 image {url, bytes, type, size: 4, entryIds: [1]}.
  TestBed.resetTestingModule();
  const upgraded = TestBed.inject(OfflineLibrary);

  expect(await upgraded.listItems()).toEqual([item(1)]);
  expect(await upgraded.findBody(1)).not.toBeNull();
  expect(await upgraded.findOwner()).toBe(7);
  expect(upgraded.imageUrls().size).toBe(0);
  expect(upgraded.stats().imageBytes).toBe(0);
});
```

Rewrite the existing assertions that read `findImage(...)?.entryIds` to read `findImageSummary(...)?.entryIds`. The test at about line 248 makes transactions over `images` throw; it now targets `imageSummaries`. In `indexed-db.spec.ts`, add a test that `upgrade` receives `0` on a fresh database and `1` when a v1 database is opened at version 2.

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/offline/library src/app/core/indexed-db.spec.ts`
Expected: FAIL. `countValueReads` and `addImageOwner` are not defined, and `putImage` has the wrong arity.

- [ ] **Step 3: Implement the change.**
  - `VERSION = 2`.
  - `upgrade(database, oldVersion)`:
    - creates `meta`, `items`, `bodies` and `articles` only when `oldVersion < 1`;
    - when `oldVersion < 2`, deletes `images` if present, then creates `images` and `imageSummaries` (both keyPath `url`).
  - `StoreName` gains `'imageSummaries'`.
  - `readIndexesDroppingOrphans` takes one transaction over `['items', 'imageSummaries', 'images']`. It cursors `imageSummaries`. For an orphan, it calls `cursor.delete()` and `images.delete(url)`.
  - `removeEntry` reads summaries in its transaction and `put`s or `delete`s them. When the last owner goes, it also calls `images.delete(url)`.
  - `removeImage` and `wipe` cover both stores.
  - `dropOwner` stays generic.
- In `image-download.service.ts`:
  - `downloadImage` calls `this.library.putImage({ url, ...fetched }, [entryId])`.
  - `addOwner` is deleted in favour of `this.library.addImageOwner(url, entryId)`.
- Adapt the fixtures in `image-download.service.spec.ts` and `stored-images.service.spec.ts` to the new `putImage`/`OfflineImage` shapes. Their assertions stay as they are, apart from those that read `entryIds`/`size` from `findImage`; those move to `findImageSummary`.

- [ ] **Step 4: Run the tests to see them pass**

Run: `docker compose exec -T frontend npx jest src/app/offline src/app/core/indexed-db.spec.ts src/app/reader/article/content/reader-cache.service.spec.ts`
Expected: PASS. Then run `docker compose exec -T frontend npx tsc -p tsconfig.spec.json --noEmit`. Expected: no errors.

- [ ] **Step 5: Commit**

```bash
git add frontend/src
git commit -m "feat(#2834): keep image owners and sizes in their own store so startup reads no image bytes"
```

---

### Task 2: One-pass eviction, callable outside a run

**Files:**
- Modify: `frontend/src/app/offline/library/offline-library.service.ts` (`removeImages`)
- Modify: `frontend/src/app/offline/images/image-download.service.ts`
- Test: `frontend/src/app/offline/images/image-download.service.spec.ts`
- Test: `frontend/src/app/offline/library/offline-library.service.spec.ts`

**Interfaces:**
- Consumes from Task 1: `OfflineImageSummary` with `url`, and `listImageSummaries()`.
- Produces on `OfflineLibrary`: `removeImages(urls: readonly string[]): Promise<void>`. It deletes the urls from both stores in one transaction and updates the signal once. `removeImage(url)` is deleted. Its callers and specs move to `removeImages([url])`.
- Produces on `ImageDownload`: `evictOverCap(cap: number, pass: ImagePass): Promise<void>`, which is public. It reads `library.listItems()` itself and sorts with `newestFirst`. `run()` calls `this.evictOverCap(this.cap, pass)`. The `ordered` parameter is gone.

- [ ] **Step 1: Write the failing tests** in `image-download.service.spec.ts`. The existing eviction tests at about lines 231–284 keep their assertions. Replace the `describe('stops evicting before the next removal')` block, because there is now only one removal:

```ts
describe('drops nothing when the pass stops before the drop', () => {
  // same beforeEach: items 1..3 (newest first), images first/second/third of 6 bytes each, CAP 10
  async function evictWhile(meanwhile: () => void): Promise<void> {
    const listItems = library.listItems.bind(library);
    jest.spyOn(library, 'listItems').mockImplementation(async () => {
      const listed = await listItems();
      meanwhile();
      return listed;
    });
    await download.evictOverCap(CAP, pass);
  }
  it('when the switch turns off', async () => {
    await evictWhile(() => setting.setEnabled(false));
    expect(library.imageUrls().size).toBe(3);
  });
  it('when another account signs in', async () => {
    await evictWhile(() => (interrupted = true));
    expect(library.imageUrls().size).toBe(3);
  });
});

it('evicts in one pass and one removal, oldest items first, a whole item at a time', async () => {
  // items 1 (newest) .. 3 (oldest); images: a [1] 4 bytes, b1 + b2 [2] 3 bytes each, c [3] 4 bytes => 14
  const removeImages = jest.spyOn(library, 'removeImages');
  await download.evictOverCap(CAP, pass);
  expect(removeImages).toHaveBeenCalledTimes(1);
  expect(removeImages).toHaveBeenCalledWith([url('c')]);
  // and with cap 5 instead: [c, b1, b2] in one call (b1 and b2 go together though dropping one would suffice)
});

it('never evicts an image one of whose owners is not stored', async () => {
  // image x owned by [3, 99], 99 not an item; x is the oldest by rank and the cap is exceeded
  await download.evictOverCap(0, pass);
  expect(library.imageUrls()).toEqual(new Set([url('x')]));
});

it('evicts down to a smaller cap outside a download run', async () => {
  // three 4-byte images on items 1..3; evictOverCap(4, pass) leaves only item 1's image; no http request made
});
```

In `offline-library.service.spec.ts`, add a test that `removeImages` with two urls leaves neither the summary nor the bytes of either, and that `imageUrls` drops both.

- [ ] **Step 2: Run them to see them fail**

Run: `docker compose exec -T frontend npx jest src/app/offline/images/image-download.service.spec.ts src/app/offline/library`
Expected: FAIL. `evictOverCap` is private with another signature, and `removeImages` is not defined.

- [ ] **Step 3: Implement `evictOverCap(cap, pass)`**

This is the algorithm. Its shape is binding; the names are yours.

```
items      = newest-first (library.listItems())
rankOf     = Map(entryId -> index in items)                  // 0 = newest
candidates = summaries whose every owner is in rankOf,
             each with rank = min(rankOf(owner))             // its newest owner
sort candidates by rank descending                          // oldest first
bytes = sum of all summary sizes; dropped = []
walk candidates in rank groups: while bytes > cap, drop the whole group (all images of that rank)
if dropped is non-empty and mayGoOn(pass): await library.removeImages(dropped)
```

It returns early when `!mayGoOn(pass)` at entry. It checks `mayGoOn(pass)` again right before the single `removeImages`.

- [ ] **Step 4: Run the tests to see them pass**

Run: `docker compose exec -T frontend npx jest src/app/offline`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src
git commit -m "feat(#2834): evict over the cap in one ranked pass and one removal"
```
