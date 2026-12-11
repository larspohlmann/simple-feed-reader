# #2841 Offline sync progress, own budgets, smaller image caches Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The Offline settings show a running sync's progress and ETA with a foreground notice, the sync spends its own larger server budgets, and the image cache offers None/10/25/50/100/300 MB.

**Architecture:** The backend picks `offline_reader` / `offline_image_proxy` limiters when a request carries `for=offline`. On the client a root `SyncProgress` service holds the phase, counts and rate; `OfflineSync` (texts, articles) and `ImageDownload` (images) report into it and wait out `429`s through one helper. The settings section renders a progress tile from `SyncProgress.view`.

**Tech Stack:** Symfony 8.1 rate limiter, PHPUnit 12; Angular 20 signals, Jest (in the Docker `frontend` container), Transloco.

**Spec:** `docs/superpowers/specs/2026-12-11-2841-offline-sync-progress-design.md`

## Global Constraints

- Sync budgets: `offline_reader` **300 per 5 minutes**, `offline_image_proxy` **1500 per 5 minutes**, `sliding_window`, `cache.rate_limiter`, per user.
- Client pacing: `READER_PER_WINDOW = 300`, `IMAGES_PER_WINDOW = 1500`, `PACE_WINDOW_MS` unchanged.
- `for` accepts only `offline`; anything else is `400` (`Response::HTTP_BAD_REQUEST`, never a literal).
- Ownership is checked before any limiter, as today.
- Image cap choices exactly `['0', '10', '25', '50', '100', '300']`, default `'100'`; `'0'` is labelled None.
- Phases `texts` → `articles` → `images`; a phase with nothing to do is skipped and never shown.
- ETA: none before two finished requests in the phase; minutes rounded up; under 60 s reads "Under 1 min left".
- Every new string in en, de, fr, es; plural pairs via `pluralKey` (`…One`/`…Other`) in every language.
- Jest only inside the container: `docker compose exec -T frontend npx jest <path>`.
- Per task: the touched tests plus `composer cs`/`composer stan` on changed PHP files only; no full gate runs.

## Review Focus

1. **App backgrounded during a `Retry-After` wait:** on return, an overdue wait ends at once (the wait compares `Date.now()` to its end time, never counts ticks). Test in Task 3.
2. **Mode leaves Automatic mid-phase:** the pass stops, `SyncProgress.view` is `null`, the tile disappears. Test in Task 4.
3. **A second pass queued during the first:** progress restarts at `texts` with fresh counts, no stale numbers from the earlier pass. Test in Task 4.
4. **Cap switched to None while images download:** no further image request goes out and the images phase ends. Test in Task 5.
5. **A `429` on a sync request leaves connectivity alone:** the app does not go offline (non-zero status counts as a reachable server). Test in Task 4.

---

### Task 1: Sync budgets on the server

**Files:**
- Modify: `backend/config/packages/rate_limiter.yaml` (after `reader` and after `image_proxy`)
- Modify: `backend/src/Controller/Api/EntryReaderController.php`
- Modify: `backend/src/Controller/Api/ImageProxyController.php`
- Modify: `backend/tests/Support/ReaderEndpointFixtures.php` (add `spendOfflineReaderBudget`)
- Test: `backend/tests/Controller/Api/EntryReaderControllerTest.php`, `backend/tests/Controller/Api/ImageProxyControllerTest.php`

**Interfaces:**
- Produces: `GET /api/entries/{id}/reader?for=offline` and `GET /api/image-proxy?url=…&for=offline`, spending `limiter.offline_reader` / `limiter.offline_image_proxy` instead of `reader` / `image_proxy`.

- [ ] **Step 1: Write the failing tests** in `EntryReaderControllerTest`:
  - `testTheOfflineSyncSpendsItsOwnBudget`: `spendReaderBudget($user)`; `GET …/reader?for=offline` → 2xx; then without `for` → 429.
  - `testTheOfflineBudgetLeavesTheReadersOwnAlone`: `spendOfflineReaderBudget($user)` (consumes 300 on `limiter.offline_reader`); `?for=offline` → 429 with header `Retry-After`; without `for` → 2xx.
  - `testAnUnknownPurposeIsABadRequest`: `?for=prefetch` → 400.
  - `testOwnershipIsCheckedBeforeTheOfflineBudget`: as `testOwnershipIsCheckedBeforeTheReaderBudget` with `spendOfflineReaderBudget` and `?for=offline` → 404.

  In `ImageProxyControllerTest`:
  - `testTheOfflineSyncSpendsItsOwnBudget`: 300 requests without `for` (as `testRateLimitsPerUser`), then one with `for=offline` → 2xx.
  - `testRateLimitsTheOfflineSyncPerUser`: consume 1500 on `limiter.offline_image_proxy` for the user; `for=offline` → 429; without `for` → 2xx.
  - `testAnUnknownPurposeIsABadRequest`: `for=prefetch` → 400.

- [ ] **Step 2: Run them to verify they fail**

Run: `cd backend && php bin/phpunit --filter 'Offline|UnknownPurpose' tests/Controller/Api/EntryReaderControllerTest.php tests/Controller/Api/ImageProxyControllerTest.php`
Expected: FAIL (unknown `for` ignored → 200 instead of 400; `limiter.offline_reader` service not found).

- [ ] **Step 3: Add the limiters and the parameter**

`rate_limiter.yaml`: `offline_reader` (limit 300, interval '5 minutes') and `offline_image_proxy` (limit 1500, interval '5 minutes'), each with a one-line comment: the offline sync's own per-user budget, so a sync never spends the reader's (#2841).

Both actions gain, as their last parameter:
```php
#[MapQueryParameter(
    filter: \FILTER_VALIDATE_REGEXP,
    options: ['regexp' => '/^offline$/'],
    validationFailedStatusCode: Response::HTTP_BAD_REQUEST,
)]
?string $for = null,
```
and pass `$for === null ? $this->readerLimiter : $this->offlineReaderLimiter` (resp. `imageProxyLimiter` / `offlineImageProxyLimiter`) to `enforceForUser`. New constructor properties `#[Target] private RateLimiterFactoryInterface $offlineReaderLimiter` / `$offlineImageProxyLimiter`. `EntryReaderController` keeps the limiter inside `if ($this->articleReader->hasPageToFetch($entry))`.

- [ ] **Step 4: Run the tests to verify they pass**

Run: the Step 2 command, then both whole test classes.
Expected: PASS.

- [ ] **Step 5: Lint the changed files**

Run: `cd backend && vendor/bin/phpcs <changed files> && vendor/bin/phpstan analyse <changed files>`
Expected: no errors.

- [ ] **Step 6: Commit**

```bash
git add backend/config/packages/rate_limiter.yaml backend/src/Controller/Api/EntryReaderController.php backend/src/Controller/Api/ImageProxyController.php backend/tests
git commit -m "feat(#2841): the offline sync spends its own reader and image-proxy budgets"
```

---

### Task 2: `SyncProgress`

**Files:**
- Create: `frontend/src/app/offline/sync/sync-progress.service.ts`
- Test: `frontend/src/app/offline/sync/sync-progress.service.spec.ts`

**Interfaces:**
- Produces:
```ts
export type SyncPhase = 'texts' | 'articles' | 'images';
export interface SyncProgressView {
  phase: SyncPhase;
  done: number;
  total: number;
  remainingMs: number | null;   // null: no estimate yet
  waitingUntil: number | null;  // epoch ms of a Retry-After wait's end
}
@Injectable({ providedIn: 'root' }) export class SyncProgress {
  readonly view: Signal<SyncProgressView | null>;
  startPhase(phase: SyncPhase, total: number, upcoming: Partial<Record<SyncPhase, number>>): void;
  stepDone(): void;
  limitRemaining(count: number): void;
  waitUntil(time: number | null): void;
  clear(): void;
}
```

Rules: `startPhase` resets `done` to 0, the step clock to now, and any limit; a step's duration is the time since the previous step (or phase start), excluding time spent in a wait (`waitUntil(null)` restarts the step clock). `remainingMs` = `min(total − done, limit) × average step of this phase` + Σ over `upcoming` of `size × the last average measured for that phase` (phases never measured in this app session are left out) + `max(0, waitingUntil − now)`; `null` while `done < 2`. The last average per phase survives `clear()` (it feeds the next pass's upcoming estimate).

- [ ] **Step 1: Write the failing tests** (jest fake timers, `jest.setSystemTime`):
  - `is null until a phase starts, and after clear`.
  - `counts steps within a phase` → `done` 0→1→2, `total` as given.
  - `gives no estimate before two finished steps`: after one `stepDone`, `remainingMs` null.
  - `estimates the rest of the phase from its average step`: total 10, steps after 1000 ms and 1000 ms → `remainingMs` 8000.
  - `adds later phases at their last measured rate`: a finished `articles` phase averaging 2000 ms, `clear()`, then `startPhase('texts', 4, { articles: 3 })`, two 500 ms steps → `remainingMs` 2×500 + 3×2000 = 7000.
  - `leaves out later phases never measured`: `startPhase('texts', 4, { images: 50 })`, two 500 ms steps → 1000.
  - `caps the remaining steps by the limit`: total 100, two 1000 ms steps, `limitRemaining(5)` → 5000.
  - `adds a running wait and leaves it out of the step average`: two 1000 ms steps, `waitUntil(now + 30_000)` → `remainingMs` includes 30 000 and `waitingUntil` is set; advance 30 s, `waitUntil(null)`, step after 1000 ms → average stays 1000.
  - `restarts at zero for a new phase`.

- [ ] **Step 2: Run to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/offline/sync/sync-progress.service.spec.ts`
Expected: FAIL (module not found).

- [ ] **Step 3: Implement `SyncProgress`** per the rules above; state in one `signal<SyncProgressView | null>`, with the per-phase averages in a private `Map<SyncPhase, number>`.

- [ ] **Step 4: Run to verify they pass** (same command). Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/offline/sync/sync-progress.service.ts frontend/src/app/offline/sync/sync-progress.service.spec.ts
git commit -m "feat(#2841): a sync progress model with a per-phase rate and an ETA"
```

---

### Task 3: Waiting out a `429`

**Files:**
- Create: `frontend/src/app/offline/sync/rate-limited.ts`
- Test: `frontend/src/app/offline/sync/rate-limited.spec.ts`

**Interfaces:**
- Produces:
```ts
export const DEFAULT_RETRY_AFTER_MS = 60_000;
export interface RateLimitWait {
  isInterrupted(): boolean;
  waitUntil(time: number | null): void;   // SyncProgress.waitUntil fits
}
export function parseRetryAfterMs(error: unknown): number | null;
export async function sendWhileRateLimited<T>(send: () => Promise<T>, wait: RateLimitWait): Promise<T>;
```
`parseRetryAfterMs`: an `HttpErrorResponse` with status 429 → its `Retry-After` seconds × 1000, or `DEFAULT_RETRY_AFTER_MS` when the header is missing or not a positive number; anything else → `null`. `sendWhileRateLimited`: calls `send`; on a 429 it reports `waitUntil(Date.now() + ms)`, sleeps in slices of at most 1000 ms until `Date.now()` reaches the end or `isInterrupted()`, reports `waitUntil(null)`, then sends again (as often as 429s come). Interrupted during a wait → rethrows the 429 error. Any other error is rethrown at once.

- [ ] **Step 1: Write the failing tests:**
  - `parseRetryAfterMs`: 429 with `Retry-After: 12` → 12000; 429 without header → 60000; 429 with `Retry-After: abc` → 60000; 503 → null; a plain `Error` → null.
  - `sends once when the first answer is fine` (send called 1×, `waitUntil` never).
  - `waits Retry-After, then sends again`: first send rejects 429 `Retry-After: 5`, second resolves `'ok'`; `waitUntil` called with `now + 5000`, then `null`; send not called again before 5 s of fake time, called at 5 s; result `'ok'`.
  - `keeps waiting through repeated 429s` (two 429s, then ok → 3 sends).
  - `ends an overdue wait at once when the clock jumps` (Review Focus 1): after the 429, `jest.setSystemTime(now + 10 * 60_000)` and advance only 1000 ms → send called again.
  - `rethrows when interrupted during the wait`: `isInterrupted` turns true after 2 s → rejects with the 429 error, send called once, `waitUntil(null)` reported.
  - `rethrows any other error at once`.

- [ ] **Step 2: Run to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/offline/sync/rate-limited.spec.ts`
Expected: FAIL (module not found).

- [ ] **Step 3: Implement** both functions in `rate-limited.ts`.

- [ ] **Step 4: Run to verify they pass.** Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/offline/sync/rate-limited.ts frontend/src/app/offline/sync/rate-limited.spec.ts
git commit -m "feat(#2841): the sync waits out a 429 for as long as Retry-After says"
```

---

### Task 4: `OfflineSync` reports texts and articles and uses its own budget

**Files:**
- Modify: `frontend/src/app/offline/sync/paced-queue.ts` (constants only)
- Modify: `frontend/src/app/reader/reader-api.ts` (add `offlineReaderContent`)
- Modify: `frontend/src/app/offline/sync/offline-sync.service.ts`
- Test: `frontend/src/app/offline/sync/offline-sync.service.spec.ts`, `frontend/src/app/reader/reader-api.spec.ts` (if it exists; else cover through the sync spec's request URLs)

**Interfaces:**
- Consumes: `SyncProgress` (Task 2), `sendWhileRateLimited`, `RateLimitWait` (Task 3).
- Produces: `ReaderApi.offlineReaderContent(entryId: number): Observable<ReaderContent>` → `GET {base}/api/entries/{id}/reader` with params `{ for: 'offline' }`. `OfflineSync` reports phases `texts` and `articles` to `SyncProgress` and calls `SyncProgress.clear()` when `runPasses` ends.

Changes in `OfflineSync`:
- `READER_PER_WINDOW = 300`, `IMAGES_PER_WINDOW = 1500` in `paced-queue.ts`.
- After `syncMembership`, plan both fetch phases before fetching: `planTexts(entries): Promise<EntryDto[]>` (wanted and no stored body) and `planArticles(entries): Promise<EntryDto[]>` (wanted, has `url`, not `isPost`, not `isCurrent` article, not `isKnownUnextractable`). Each phase with a non-empty plan calls `startPhase(phase, plan.length, { articles: articlesPlan.length })` (texts) or `startPhase('articles', plan.length, {})`, and `stepDone()` after each entry, success or failure.
- `syncBodies`/`syncArticles` iterate their plans instead of all entries; `storeBody`/`storeArticle` keep their own `isStillWanted` checks.
- The reader call becomes `sendWhileRateLimited(() => firstValueFrom(this.api.offlineReaderContent(entryId)), this.rateLimitWait)` where `rateLimitWait: RateLimitWait = { isInterrupted: () => this.isInterrupted(), waitUntil: (time) => this.progress.waitUntil(time) }`.
- `runPasses`' `finally` also calls `this.progress.clear()`.

- [ ] **Step 1: Write the failing tests** in `offline-sync.service.spec.ts` (inject `SyncProgress`, read `view()`; keep the spec's `requested`/server stub):
  - `asks the reader for the offline budget` → every reader request carries `for=offline`.
  - `shows the texts phase while bodies load`: 3 kept articles without bodies; at the first body request, `view()` is `{ phase: 'texts', done: 0, total: 3, … }`; after it answers, `done` 1.
  - `counts in the articles phase only entries that ask the reader`: kept = 2 articles + 1 post + 1 URL-less → at the first reader request `view()` has `phase: 'articles'`, `total: 2`.
  - `skips a phase with nothing to do`: all bodies stored → the first `view()` seen during the pass has `phase: 'articles'`.
  - `shows no progress after the pass` → `view()` null once `running()` is false.
  - `clears the progress when the mode leaves automatic mid-phase` (Review Focus 2) → `view()` null, `running()` false.
  - `starts a queued pass at the texts phase with fresh counts` (Review Focus 3): `requestPass()` during the articles phase; in the second pass the first view is `texts` (or `articles` if nothing to text) with `done: 0`.
  - `waits out a 429 on an extraction, then stores the article`: first reader answer 429 `Retry-After: 2` → `view().waitingUntil` set; after 2 s of fake time the request repeats and the article is stored.
  - `a 429 does not make the server unreachable` (Review Focus 5): with the real `ConnectivityService` and `connectivityInterceptor` provided, after a 429 answer `unreachable()` stays false.
  - Update `READER_PER_WINDOW`-based pacing tests to the new constant (they import it; check they still exercise the limit).

- [ ] **Step 2: Run to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/offline/sync/offline-sync.service.spec.ts`
Expected: the new tests FAIL; existing ones pass.

- [ ] **Step 3: Implement** the changes listed above.

- [ ] **Step 4: Run to verify they pass** (same command). Expected: PASS, all tests.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/offline/sync frontend/src/app/reader/reader-api.ts
git commit -m "feat(#2841): the sync reports its texts and articles phases and asks for the offline budget"
```

---

### Task 5: `ImageDownload` reports images and uses its own budget

**Files:**
- Modify: `frontend/src/app/offline/images/image-download.service.ts`
- Test: `frontend/src/app/offline/images/image-download.service.spec.ts`

**Interfaces:**
- Consumes: `SyncProgress`, `sendWhileRateLimited` and `RateLimitWait`. `ImagePass` gains `waitUntil(time: number | null): void` so it satisfies `RateLimitWait`; `OfflineSync.syncImages` passes `waitUntil: (time) => this.progress.waitUntil(time)` (update that call in `offline-sync.service.ts`).
- Removes: `ImageDownload.pendingImages` and its `pendingState` (Task 7 deletes the hint that read it).

Changes:
- `run()` returns at once when `this.settings.imageCapBytes() === 0` (None), before any planning or request.
- After `countMissing`, a non-zero count calls `progress.startPhase('images', missing, {})`. Each fetch attempt of a missing image calls `stepDone()`.
- After each stored image: `progress.limitRemaining(Math.floor((run.cap − run bytes) / average stored size))`, average over the images this run stored or counted. `DownloadRun` exposes `bytesUsed(): number` and `countedImages(): number` for this.
- `fetchImage` sends `params: { url, for: 'offline' }` through `sendWhileRateLimited(…, run.pass)`.
- `downloadImage` also stops when the cap was switched to None mid-run: `mayStore` checks `this.settings.imageCapBytes() > 0`.

- [ ] **Step 1: Write the failing tests:**
  - `asks the image proxy for the offline budget` → request params include `for=offline`.
  - `fetches nothing with the cache size None` → cap `'0'`: no request, no `startPhase`.
  - `shows the images phase with the missing count` → `view()` `{ phase: 'images', total: <missing>, done: 0 }` at the first request, `done` 1 after it.
  - `limits the remaining count by the room left`: cap 1 MB, each image 300 KB, 10 missing; after two stored → `limitRemaining` brings the estimate's step count to 1 (`floor((1 MB − 600 KB) / 300 KB)` = 1).
  - `stops when the cache size turns None mid-run` (Review Focus 4): set cap `'0'` after the first image answers → no second request.
  - `waits out a 429, then stores the image`.

- [ ] **Step 2: Run to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/offline/images/image-download.service.spec.ts src/app/offline/sync/offline-sync.service.spec.ts`
Expected: new tests FAIL.

- [ ] **Step 3: Implement** the changes above.

- [ ] **Step 4: Run to verify they pass** (same command). Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/offline/images frontend/src/app/offline/sync/offline-sync.service.ts
git commit -m "feat(#2841): image downloads report their phase, fit the room left and ask for the offline budget"
```

---

### Task 6: Smaller image cache sizes and None

**Files:**
- Modify: `frontend/src/app/offline/offline-settings.service.ts`
- Modify: `frontend/src/app/settings/offline/offline-section.component.ts` (`imageShare`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`settings.offline.imageCapOption`)
- Test: `frontend/src/app/offline/offline-settings.service.spec.ts`, `frontend/src/app/settings/offline/offline-section.component.spec.ts`

**Interfaces:**
- Produces: `IMAGE_CAP_CHOICES = ['0', '10', '25', '50', '100', '300'] as const`; `imageCapBytes()` is 0 for `'0'`.

Copy for `imageCapOption`: `"0"`: en "None", de "Keine", fr "Aucune", es "Ninguna"; `"10"`/`"25"`: "10 MB"/"25 MB" in every language.

- [ ] **Step 1: Write the failing tests:**
  - settings: `stores and reads every cache size` (each choice round-trips; `'0'` → 0 bytes, `'10'` → 10 × 1024 × 1024); `falls back to 100 MB for an unknown stored value`.
  - section: `offers None and the smaller sizes` (six options with labels None, 10 MB, 25 MB, 50 MB, 100 MB, 300 MB); `shows an empty meter with None` (`.meter-fill` width `0%`, no `NaN`); `lowering to None removes the stored images` (`shrinkImagesTo(0)` called).

- [ ] **Step 2: Run to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/offline/offline-settings.service.spec.ts src/app/settings/offline/offline-section.component.spec.ts`
Expected: new tests FAIL.

- [ ] **Step 3: Implement**: the new choices and copy; `imageShare` returns 0 when `imageCapBytes()` is 0.

- [ ] **Step 4: Run to verify they pass.** Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/offline/offline-settings.service.ts frontend/src/app/settings/offline frontend/public/i18n
git commit -m "feat(#2841): image cache sizes None, 10 MB and 25 MB"
```

---

### Task 7: The progress tile

**Files:**
- Modify: `frontend/src/app/settings/offline/offline-section.component.{ts,html,scss}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `frontend/src/app/settings/offline/offline-section.component.spec.ts`

**Interfaces:**
- Consumes: `SyncProgress.view` (Task 2), `OfflineSync.running`.
- Removes: the `.hint.downloading` paragraph, `downloadingKey`, and `downloadingOne`/`downloadingOther` in all four languages.

Layout (mockup B, the agreed spec): first child of `.tiles`, a `.tile.progress-tile` spanning the full row at every width (`grid-column: 1 / -1`, also inside the wide-screen media query). Inside, the image-space tile's structure: `.tile-value` = `{{done}} of {{total}}` + `<small>` unit; `.meter` / `.meter-fill` at `done / total`; a `.tile-label` line = time part + `" · "` + foreground part (time part left out when there is none). Shown only while `sync.running()` and `view()` is not null. The row description reads `syncing` while `sync.running()`.

Time part: `waitingUntil` in the future → `waiting{One,Other}` with minutes = ceil((waitingUntil − now) / 60 000); else `remainingMs` null → none; `< 60 000` → `underAMinute`; else `minutesLeft{One,Other}` with ceil(remainingMs / 60 000).

Copy (`settings.offline`):

| key | en | de | fr | es |
|---|---|---|---|---|
| `syncing` | Syncing now… | Synchronisiert gerade… | Synchronisation en cours… | Sincronizando… |
| `progressOf` | {{done}} of {{total}} | {{done}} von {{total}} | {{done}} sur {{total}} | {{done}} de {{total}} |
| `progressUnit.textsOne` / `Other` | text / texts | Text / Texte | texte / textes | texto / textos |
| `progressUnit.articlesOne` / `Other` | article / articles | Artikel / Artikel | article / articles | artículo / artículos |
| `progressUnit.imagesOne` / `Other` | image / images | Bild / Bilder | image / images | imagen / imágenes |
| `minutesLeftOne` / `Other` | About {{count}} min left | Noch etwa {{count}} Min. | Encore environ {{count}} min | Quedan unos {{count}} min |
| `underAMinute` | Under 1 min left | Noch unter 1 Min. | Moins d'1 min restante | Queda menos de 1 min |
| `waitingOne` / `Other` | Waiting, continues in {{count}} min | Wartet, weiter in {{count}} Min. | En attente, reprise dans {{count}} min | En espera, sigue en {{count}} min |
| `foreground` | keep the app open, syncing pauses in the background | App geöffnet lassen, im Hintergrund pausiert die Synchronisierung | gardez l'app ouverte, la synchronisation s'interrompt en arrière-plan | mantén la app abierta, la sincronización se pausa en segundo plano |

(The unit's plural follows `total`.)

- [ ] **Step 1: Write the failing tests** (provide a `SyncProgress` whose `view` is a writable signal, and `OfflineSync.running` true):
  - `shows the progress tile while a pass runs`: view `{ phase: 'articles', done: 30, total: 122, remainingMs: 120_000, waitingUntil: null }` → tile text contains `30 of 122`, `articles`, `About 2 min left · keep the app open, syncing pauses in the background`; `.progress-tile .meter-fill` width ≈ `24.59%`.
  - `leaves the time out before there is an estimate` → label is exactly the foreground part.
  - `says under a minute` (remainingMs 45 000).
  - `shows a wait` (waitingUntil = now + 90 000) → `Waiting, continues in 2 min`.
  - `hides the tile without a running pass` (running false or view null) and the row shows the last-sync text.
  - `reads Syncing now… in the row while a pass runs`.
  - `no longer shows a downloading hint` (no `.downloading`).

- [ ] **Step 2: Run to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/settings/offline/offline-section.component.spec.ts`
Expected: new tests FAIL.

- [ ] **Step 3: Implement** template, computed `progressValueKey`/`progressLine` (or equivalent) in the component, the scss rule, and the copy in all four files; delete the downloading hint and its keys.

- [ ] **Step 4: Run to verify they pass.** Expected: PASS.

- [ ] **Step 5: Real render.** With the Docker stack up, open `http://localhost:4200/settings/offline` at 390×844 and at desktop width with a stubbed running pass (set `SyncProgress` view through the dev console or a throwaway Playwright route stub), screenshot both, and compare against mockup B: tile first, full width, same tile style, bar under the value, one label line. Send the screenshots to Lars for sign-off; do not commit before his go.

- [ ] **Step 6: Commit**

```bash
git add frontend/src/app/settings/offline frontend/public/i18n
git commit -m "feat(#2841): the offline settings show the sync's progress, ETA and foreground notice"
```
