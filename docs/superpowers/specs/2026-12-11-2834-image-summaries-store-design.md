# #2834 Image summaries in their own store — design

Approved by Lars on 2026-12-11. Follow-up to #2830.

## Intent

App start, adding an owner to a shared image, and eviction should never read image bytes.
Today each `images` record in the `sfr-offline` IndexedDB database holds the bytes, the type, the
size and the owning entries. Reading the owners or the size therefore reads the bytes too.
`load()` deserialises every stored image on each start, up to the 300 MB cap.

## Goals

- App start, which includes the orphan sweep and a reload after another tab's sync, reads no image bytes.
- Adding an owner to a shared image writes only its summary, atomically.
- Eviction is one pass over the summaries.

## Non-goals

- A "stored-at" field. The issue proposed one, but nothing reads it.
- Any settings UI. That belongs to #2836.

## Approaches

1. **Owners and size only in a new `imageSummaries` store**, with `images` reduced to the bytes.
   One owner list, so nothing can drift. **Picked.**
2. Keep `entryIds` and `size` in `images` as well as in a summary. This means two copies to keep in
   step, and every owner change still rewrites the bytes, so it does not meet the goals.
3. Keep one store but read it with a key cursor and an index. IndexedDB indexes return whole
   records, so this still reads the bytes.

## Design

- `sfr-offline` goes to **version 2**.
  - `images` holds `{url, bytes, type}`.
  - `imageSummaries` (keyPath `url`) holds `{url, size, entryIds}`.
- **Upgrade from v1:** delete the `images` store and create both stores empty. Items, bodies,
  articles and meta are untouched, and the next sync downloads the images again at the existing
  pace. This is unreleased data that exists only on develop and Strato, so no migration is needed.
- **Transactions:**
  - Storing an image writes both stores in one transaction.
  - Removing an image, or an entry's ownership of one, also covers both stores in one transaction.
  - `wipe()` clears both stores.
- **`load()` and the orphan sweep** take one transaction over `items` and `imageSummaries`. A cursor
  reads the summaries. An orphan's summary is deleted through the cursor, and its image is deleted
  from `images` by key, which needs no read.
- **Adding an owner:** a library method that reads and writes the summary inside one readwrite
  transaction. It is atomic, and it never opens `images`.
- **`removeEntry`:** the same switch. It reads only the summaries in its transaction and deletes
  the image by key when the last owner goes.
- **Eviction in one pass.**
  - Each summary is ranked by the position of its newest owner in the newest-first item list.
  - Summaries are dropped from oldest to newest rank until the stored bytes are at or under the cap.
  - The drop is one transaction across both stores.
  - An image that has an owner outside the list is never evicted, which is today's rule.
- **Room for #2836.** That issue adds a configurable cache size and needs lowering the size to
  evict at once. So eviction is callable on its own, outside a download run, with the cap as an
  argument. It reads the item list from the library itself when no sync pass supplies one.

## Framework check

**Installed:** native IndexedDB through the shared `core/indexed-db.ts` helper (`openDatabase`,
`settled`, `whenTransactionEnds`). Using it.

**Not installed:** the `idb` promise wrapper. It would change the call style but not the store
layout or the transactions, so it does not fit the cost of a new dependency.

## Proof

- A spec double that counts reads on the `images` store, which must stay at zero for:
  - app start (`load()`, including the orphan sweep);
  - adding an owner.
- Eviction drops the right images in rank order, in one pass.

## Left to the builder

Method names, how the read count is wired into fake-indexeddb, and the exact ranking code.
