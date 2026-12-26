# Digest images from the server — Implementation Plan (#3269)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Each account chooses whether its HTML digest carries its images or loads them from the app server, which keeps
them for 90 days.

**Architecture:** One service downloads and shrinks the images as today. Then one of two services takes them: the embedded
one makes mail parts, the linked one stores them in a cache pool and returns their addresses. Both return a
`DigestImageSetModel` that knows the `src` of every image, so the templates do not care which one ran. The links start with the account's image address. A public endpoint
reads the pool, and a daily planned task prunes it.

**Tech Stack:** PHP 8.5, Symfony 8.1 (Cache, Scheduler, Mime), Doctrine ORM, Twig, PHPUnit; Angular 22, Transloco, Jest.

**Spec:** [2026-12-26-3269-digest-images-from-server-design.md](../specs/2026-12-26-3269-digest-images-from-server-design.md)

## Global Constraints

- Default `embedded`; nobody's digest changes. `imageDelivery` (`embedded` | `linked`) is required in the `PATCH`.
- Stored images live 90 days (7,776,000 s). Storing the same picture again renews them.
- An image's name is the first 128 bits of the SHA-256 of its bytes, base64url without padding: 22 characters.
- The HTML of a full mail stays below Gmail's clip in both modes. The limits stay 60 per mail and 20 per section.
- The brand logo stays embedded in both modes. The text format is unchanged.
- Texts in en, de, fr and es exactly as in the spec's tables.
- No PHPStan rule changes or ignores, no new dependency. `composer cs`, `stan` and `md` clean on touched files.
- Per task: only the covering tests plus cs/stan on the changed files. The full gates run once, in Task 8.
- Commits: `type(#3269): lower-case summary`, no attribution lines.

## Review Focus

1. A picture sent on day 1 and again on day 80 must still show on day 100 (Task 2).
2. The disk refuses to store an image: the mail still goes out, without that image (Task 4).
3. A plain-text digest with `linked` chosen neither downloads nor stores images (Task 4).
4. A damaged or foreign cache entry answers `404`, never `500` (Task 2).
5. The last user switches the digest off: stored images still expire and are removed (Task 5).
6. The check must not be a way to probe the server's own network, and must not call the address wrong when the user has
   already typed another one (Tasks 6 and 7).
7. The image address with a path, a trailing slash or nothing in it still gives working links (Task 3).

---

### Task 1: The setting in the backend

**Files:**
- Create: `backend/src/Enum/DigestImageDelivery.php`, `backend/migrations/Version20261230090000.php`
- Modify: `backend/src/Entity/DigestSettings.php`, `backend/src/Dto/Me/UpdateDigestRequest.php`,
  `backend/src/Service/Outbound/Mail/Digest/Model/DigestConfigurationModel.php`,
  `backend/src/Service/Outbound/Mail/Digest/DigestEnablement.php`, `backend/src/Http/MeJson.php`,
  `docs/backup.md` (the `DigestSettings` row also names the images choice)
- Test: `backend/tests/Entity/DigestSettingsTest.php`, `tests/Dto/Me/UpdateDigestRequestTest.php`,
  `tests/Controller/Api/MeDigestControllerTest.php`, `tests/Http/MeJsonTest.php`,
  `tests/Service/Outbound/Mail/Digest/DigestEnablementTest.php`, and every other fixture that builds the configuration

**Interfaces:**
- Produces: `enum App\Enum\DigestImageDelivery: string { Embedded = 'embedded'; Linked = 'linked' }`;
  `DigestSettings::getImageDelivery(): DigestImageDelivery`, `setImageDelivery(DigestImageDelivery $imageDelivery): void`;
  `DigestConfigurationModel::$imageDelivery` and `UpdateDigestRequest::$imageDelivery`, both last.
- JSON: `preferences.digest.imageDelivery`, directly after `format`.

- [ ] **Step 1: Write the failing tests**
  - `DigestSettingsTest::testImagesAreEmbeddedByDefault`: `assertSame(DigestImageDelivery::Embedded, …->getImageDelivery())`.
  - `DigestEnablementTest`: applying a configuration with `Linked` sets `Linked`.
  - `MeDigestControllerTest`: the update test sends `'imageDelivery' => 'linked'` and expects it after `format` in
    `preferences.digest`; reloaded from the database it is `Linked`.
  - `MeDigestControllerTest::testAMissingOrUnknownImageDeliveryIsRejected` (data provider: key absent, `'imageDelivery' => 'ftp'`):
    `422` with `application/problem+json`.
  - Existing payloads in this class gain `'imageDelivery' => 'embedded'`.
- [ ] **Step 2: Run them, expect failures**

  `cd backend && php bin/phpunit tests/Entity/DigestSettingsTest.php tests/Dto/Me tests/Controller/Api/MeDigestControllerTest.php tests/Http/MeJsonTest.php tests/Service/Outbound/Mail/Digest/DigestEnablementTest.php`
- [ ] **Step 3: Implement** the enum, the column `image_delivery` (`length: 10`, `options: ['default' => 'embedded']`, like
  `format`), the DTO, model, enablement and JSON.
- [ ] **Step 4: Write the migration.** `ALTER TABLE user_digest_settings ADD image_delivery VARCHAR(10) DEFAULT 'embedded' NOT NULL`,
  the same on both engines; `down()` drops the column. Skip when the column exists, refuse other platforms, and set
  `isTransactional()` as `Version20261229090000` does.
- [ ] **Step 5: Run the tests again, expect green.** Then prove the migration, which no test runs: on a scratch SQLite file
  and a scratch MySQL database (never the dev one), migrate from empty and run `bin/console doctrine:schema:validate`.
  Expected: mapping and schema in sync on both. Afterwards migrate the dev database forward.
- [ ] **Step 6: Commit** `feat(#3269): the digest settings hold where images come from`

### Task 2: Stored images and their public address

**Files:**
- Create in `backend/src/Service/Outbound/Mail/Digest/`: `DigestImageStore.php`, `Model/DigestImageModel.php`,
  `Exception/DigestImageNotStoredException.php`, `Exception/DigestImageNotFoundException.php`
- Create: `backend/src/Controller/Api/DigestImageController.php`, `backend/src/Http/DigestImageResponse.php`
- Modify: `backend/config/packages/cache.yaml`, `backend/config/packages/security.yaml`,
  `backend/src/Http/Problem/ExceptionProblems/MailProblems.php`, `docs/security.md`
- Test: `backend/tests/Service/Outbound/Mail/Digest/DigestImageStoreTest.php`,
  `backend/tests/Controller/Api/DigestImageControllerTest.php`

**Interfaces:**
- Produces:
  - `DigestImageModel(string $bytes, string $contentType)` with `toCacheEntry(): array{contentType: string, bytes: string}` and
    `static fromCacheEntryOrNull(mixed $stored): ?self` (the `CachedCommentsModel` pattern: a plain array, so a later class
    rename does not empty old mails).
  - `DigestImageStore::__construct(#[Target('digest.image.cache')] CacheItemPoolInterface $digestImages)`,
    `saveImage(DigestImageModel $image): string` (the name; throws `DigestImageNotStoredException` when the pool's `save()`
    returns false), `requireImage(string $name): DigestImageModel` (throws `DigestImageNotFoundException`). Key: `image.<name>`.
  - Pool `digest.image.cache`: `cache.adapter.filesystem`, `default_lifetime: 7776000`; `cache.adapter.array` under `when@test`.
  - Route `GET /api/digest-images/{name}`, name `api_digest_image`, requirement `[A-Za-z0-9_-]{22}`.

- [ ] **Step 1: Write the failing store tests** on `new ArrayAdapter(defaultLifetime: 7776000, clock: $clock)`
  - `testAnImageIsNamedByItsContent`: the name equals
    `rtrim(strtr(base64_encode(substr(hash('sha256', 'JPEG', true), 0, 16)), '+/', '-_'), '=')` and has 22 characters.
  - `testAStoredImageIsReadBack`: same bytes and content type.
  - `testAnImageIsGoneAfterNinetyDays`: there at `+89 days`, `DigestImageNotFoundException` at `+91 days`.
  - `testStoringAnImageAgainRenewsIt`: saved on day 0 and day 80, there on day 100, gone on day 171.
  - `testAnEntryThatIsNoImageReadsAsAbsent` (provider: a string, an array without `bytes`): `DigestImageNotFoundException`.
  - `testARefusedSaveThrows`: a pool stub whose `save()` returns false → `DigestImageNotStoredException`.
- [ ] **Step 2: Write the failing HTTP tests**, all without an `Authorization` header
  - `testAStoredImageIsServedWithoutALogin`: `200`, body and `Content-Type: image/jpeg`,
    `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, and `Cache-Control` with
    `public`, `max-age=2592000` and `immutable`.
  - `testAnUnknownImageIsAProblem`: 22 valid characters → `404`, `application/problem+json`, type `digest_image_not_found`.
  - `testANameOfTheWrongShapeIsNotFound`: `404`.
- [ ] **Step 3: Run both, expect failures**

  `php bin/phpunit tests/Service/Outbound/Mail/Digest/DigestImageStoreTest.php tests/Controller/Api/DigestImageControllerTest.php`
- [ ] **Step 4: Implement.** The access rule `{ path: ^/api/digest-images/, roles: PUBLIC_ACCESS }` stands above `^/api/`. The
  problem is a `MessageProblem('digest_image_not_found', 'The image is no longer stored', 404)`, with `Response::HTTP_NOT_FOUND`.
  No rate limiter. `docs/security.md` gets a short section: why the address is public, why the name cannot be guessed, why
  there is no limiter (Gmail fetches for many people from shared addresses).
- [ ] **Step 5: Run again, expect green, and commit** `feat(#3269): digest images are stored for 90 days and served by name`

### Task 3: The image address in the backend

**Files:**
- Create: `backend/migrations/Version20261230100000.php`
- Modify: `backend/src/Entity/DigestSettings.php`, `backend/src/Dto/Me/UpdateDigestRequest.php`,
  `backend/src/Controller/Api/DigestSettingsController.php`,
  `backend/src/Service/Outbound/Mail/Digest/Model/DigestConfigurationModel.php`,
  `backend/src/Service/Outbound/Mail/Digest/DigestEnablement.php`, `backend/src/Http/MeJson.php` and what feeds it the
  timezone, `backend/src/Service/Outbound/Mail/Digest/DigestLinkBuilder.php`, `docs/backup.md`
- Test: `MeDigestControllerTest`, `UpdateDigestRequestTest`, `DigestSettingsTest`, `DigestEnablementTest`, `MeJsonTest`,
  `DigestLinkBuilderTest`, and the fixtures that build the configuration

**Interfaces:**
- Produces: `DigestSettings::getImageBaseUrl(): ?string`, `setImageBaseUrl(?string $imageBaseUrl): void`;
  `$imageBaseUrl` last in `DigestConfigurationModel` and `UpdateDigestRequest`;
  `DigestLinkBuilder::imageUrl(string $name, ?string $imageBaseUrl): string` →
  `<imageBaseUrl or public base URL>/api/digest-images/<name>`, one slash between them.
- JSON: `imageBaseUrl` (string or null) and the read-only `imageBaseUrlDefault` (`PublicBaseUrlInterface::get()`), in this order
  directly after `imageDelivery`.
- Rules: `#[Assert\Url(requireTld: false)]` (http and https only) and `#[Assert\Length(max: 255)]`. An empty string is stored as
  null, a trailing slash is dropped. The route maps with `FullReplacePayload::CONTEXT`, so a missing key is a `422`, not null.

- [ ] **Step 1: Write the failing tests**
  - `MeDigestControllerTest`: `https://images.example.com/reader/` is stored and answered as
    `https://images.example.com/reader`; `''` and `null` answer `null`; the default is answered beside it. A `422` for the
    missing key, `images.example.com`, `ftp://example.com`, `javascript:alert(1)` and 256 characters (data provider).
  - `DigestLinkBuilderTest`: `imageUrl('abc', null)` with the base `https://example.com/reader` →
    `https://example.com/reader/api/digest-images/abc`; `imageUrl('abc', 'https://images.example.com')` →
    `https://images.example.com/api/digest-images/abc`; `entryUrl(1)` still uses the public base URL.
- [ ] **Step 2: Run them, expect failures.**
- [ ] **Step 3: Implement.** Column `image_base_url VARCHAR(255) DEFAULT NULL`; the migration follows
  `Version20261230090000`. The `DigestSettings` row in `docs/backup.md` also names the address.
- [ ] **Step 4: Run again, expect green, and prove the migration** as in Task 1, Step 5.
- [ ] **Step 5: Commit** `feat(#3269): an account can name the address its digest images load from`

### Task 4: The mail links or carries its images

**Files:**
- Rename: `DigestImageEmbedder/` → `DigestImagePreparer/` (`DigestImagePreparerInterface`, `DigestImagePreparer`), with its test
- Create in `backend/src/Service/Outbound/Mail/Digest/`: `EmbeddedDigestImages.php`, `LinkedDigestImages.php`
- Modify: `Model/DigestImageSetModel.php`, `DigestHtmlRenderer.php`, `Factory/DigestMailFactory.php`,
  `backend/templates/emails/digest/*.twig`
- Test: the preparer, `DigestHtmlRendererTest`, `DigestMailFactoryTest`, `DigestMailerTest`, `SendTestDigestTest`, and one test
  each for the two new services

**Interfaces:**
- Consumes: `DigestSettings::getImageDelivery()` (Task 1); `DigestImageModel`, `DigestImageStore` (Task 2);
  `DigestSettings::getImageBaseUrl()`, `DigestLinkBuilder::imageUrl()` (Task 3).
- Produces:
  - `DigestImagePreparerInterface::prepareImages(DigestModel $model, DigestSettings $settings): DigestImageSetModel`
  - `EmbeddedDigestImages::attachImages(array $images): DigestImageSetModel` and
    `LinkedDigestImages::linkImages(array $images, ?string $imageBaseUrl): DigestImageSetModel`, both with
    `@param array<string, DigestImageModel> $images` by source URL
  - `DigestImageSetModel(list<EmbeddedImageModel> $images, array<string, string> $sourceByUrl)` with
    `findSource(?string $url): ?string`, replacing `findCid()`

The preparer downloads and shrinks as today, skipping an image that fails, then a `match` on the
account's delivery hands the results to one of the two services. `EmbeddedDigestImages` keeps the `img` + 16 hex characters of `xxh128` cid; its source is
`cid:<cid>`. `LinkedDigestImages` stores each image, returns no parts, and on `DigestImageNotStoredException` logs a warning with
the URL and goes on. The template context keys become `imageSource` and `faviconSource`, used as the whole `src`.

- [ ] **Step 1: Write the failing tests**
  - `EmbeddedDigestImagesTest`: one part per image; source `'cid:img' . substr(hash('xxh128', $url), 0, 16)`.
  - `LinkedDigestImagesTest::testEveryImageIsStoredAndLinked`: no parts; source
    `https://reader.example/api/digest-images/<name>` without an image address, below the image address with one;
    `requireImage(<name>)` returns the bytes.
  - `LinkedDigestImagesTest::testAPictureUsedByTwoArticlesIsStoredOnce`: two URLs with equal bytes share one source.
  - `LinkedDigestImagesTest::testAnImageThatCannotBeStoredIsLeftOut`: its source is null, the next image's is not, one warning.
  - `DigestImagePreparerTest`: today's cases move over; the delivery decides which service gets the images (data provider).
  - `DigestMailFactoryTest::testALinkedMailCarriesOnlyTheLogo`: one attachment, `digestlogo`; the HTML holds the link.
  - `DigestMailFactoryTest`: the text format with `Linked` never calls the preparer (`$this->never()`).
  - `DigestHtmlRendererTest::testAFullMailStaysBelowGmailsClip` runs for both kinds of source with a data provider, the
    linked one as `https://reader.example/api/digest-images/` + 22 characters, 120 different ones. It asserts
    `assertLessThan(100 * 1024, \strlen($html))`: 2 KB under the clip leaves room for a longer server address.
- [ ] **Step 2: Run, expect failures.** `php bin/phpunit tests/Service/Outbound/Mail/Digest`. Quote the clip test's size for
  links; about 105,800 bytes is expected.
- [ ] **Step 3: Implement the two services, preparer, set model, renderer and factory.**
- [ ] **Step 4: Get the clip test green** with Twig whitespace control (`{%-`, `-%}`) in `_card.html.twig` and `_group.html.twig`.
  If that is not enough, drop `class` attributes that the inliner has already turned into styles and no media query uses
  (`card-title` stays: a test counts it). Text, styles and article limits do not change.
- [ ] **Step 5: Run again, expect green, and commit** `feat(#3269): a digest can link its images instead of carrying them`

### Task 5: The daily clean-up

**Files:**
- Create: `backend/src/Service/Operations/Worker/PruneDigestImages.php`,
  `backend/src/Service/Operations/Maintenance/MaintenanceSweep/DigestImagesTickSweep.php`
- Modify: `backend/src/Enum/PlannedTask.php`, `backend/src/Service/Operations/PlannedTask/ScheduledPlannedTasks.php`,
  `EpubExportsTickSweep.php` (priority `0` → `-1`, it must stay last), `backend/tests/Support/PruneableCachePool.php` (optional
  second parameter `?ClockInterface $clock = null`, passed to the parent)
- Modify: `frontend/src/app/admin/admin.models.ts`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `PruneDigestImagesTest`, `DigestImagesTickSweepTest`, `PlannedTaskTest`, `MaintenanceSweepWiringTest`,
  `WorkerScheduleWiringTest`, `MaintenanceControllerTest`

**Interfaces:**
- Consumes: pool `digest.image.cache` (Task 2).
- Produces: `PlannedTask::DigestImagePrune = 'digest_image_prune'`, 86,400 s; `PruneDigestImages::__invoke(): RunVerdict`,
  `#[AsPeriodicTask(frequency: '1 day', schedule: 'worker')]`; sweep `digestImages`, priority `0`, report `RunVerdict`.

No `FeatureUseInterface` names the task, so it is always active. The sweep follows `PlannerStatisticsTickSweep`: a key `pruned`
in the pool itself, saved for 86,400 s before the prune, so a failed run also waits a day.

- [ ] **Step 1: Write the failing tests**
  - `PruneDigestImagesTest`: a prunable pool → `Worked` and one prune; `prunesCleanly: false` → `Failed` and one warning; an
    `ArrayAdapter` → `NothingDue`.
  - `DigestImagesTickSweepTest`: the first tick prunes (`Worked`); `+23 hours` → `NothingDue` and still one prune;
    `+1 day +1 second` → two prunes; a deadline already reached → `OutOfTime`, no prune, and the next tick prunes.
  - `PlannedTaskTest`: 86,400 s. The wiring tests list `digestImages` between `listPages` and `epubExports`, and
    `PruneDigestImages` as `every 1 day`.
  - `PlannedTaskActivityWiringTest` stays as it is and green: on an empty database it lists every inactive task, and
    `DigestImagePrune` must not become one. That pins the clean-up running with no digest on.
- [ ] **Step 2: Run, expect failures.** `php bin/phpunit tests/Enum/PlannedTaskTest.php tests/Service/Operations tests/Controller/MaintenanceControllerTest.php`
- [ ] **Step 3: Implement**, with the task's label beside `social_cache_prune` in the four dictionaries: en "Digest image
  cleanup", de "Digest-Bilder aufräumen", fr "Nettoyage des images du récapitulatif", es "Limpieza de imágenes del
  resumen"; `'digest_image_prune'` joins `PlannedTaskNameDto`.
- [ ] **Step 4: Run again, expect green, and commit** `feat(#3269): expired digest images are removed once a day`

### Task 6: The check of the image address

**Files:**
- Create in `backend/src/Service/Outbound/Mail/Digest/`: `DigestImageAddressCheck.php`, `Model/DigestImageAddressVerdict.php`
- Create: `backend/src/Controller/Api/DigestImageCheckController.php`, `backend/src/Dto/Me/CheckDigestImageAddressRequest.php`
- Modify: `backend/config/packages/rate_limiter.yaml`
- Test: `backend/tests/Service/Outbound/Mail/Digest/DigestImageAddressCheckTest.php`,
  `backend/tests/Controller/Api/DigestImageCheckControllerTest.php`

**Interfaces:**
- Consumes: `DigestImageStore::saveImage()`, `DigestImageModel` (Task 2); `DigestLinkBuilder::imageUrl()` and the address rules
  (Task 3); `DigestBrandLogo`; `GuardedImageDownloaderInterface::download()`.
- Produces:
  - `enum DigestImageAddressVerdict: string { Works = 'works'; NotPublic = 'not_public'; NoAnswer = 'no_answer'; WrongAnswer = 'wrong_answer' }`
  - `DigestImageAddressCheck::checkAddress(?string $imageBaseUrl): DigestImageAddressVerdict`
  - `POST /api/me/digest/image-check`, body `{"imageBaseUrl": string|null}` under the rules of the `PATCH`, answer
    `{"result": "<verdict>"}`; limiter `digest_image_check`: `sliding_window`, 20 per 15 minutes, per user.

The test picture is the brand logo followed by 16 random bytes: still a PNG, with a new name on every check. Any image that
comes back from its address counts as `Works`; the name alone proves it is this install, and a CDN may recompress it. A
failed download is read from the exception chain: `SsrfBlockedException` → `NotPublic`, an
unresolvable host included, as a Tailscale name is not in public DNS; a redirect loop or a bad redirect → `WrongAnswer`; any
other cause → `NoAnswer`; no cause (a status or a type that is no image) → `WrongAnswer`. Nothing but the verdict goes to
the client.

- [ ] **Step 1: Write the failing service tests** over the real `GuardedImageDownloader` with a `MockHttpClient` and a stubbed DNS
  resolver, as the downloader's own test builds it
  - an image answer → `Works`, and the requested URL is the address + `/api/digest-images/` + the name of a stored image
  - two checks request two different names
  - `null` checks the public base URL
  - `http://localhost:3333`, a host resolving to `192.168.1.5` one resolving to `100.100.1.1` and an
    unresolvable one → `NotPublic`, no request
  - a transport error → `NoAnswer`
  - `404`, `403`, `502` and a `200` with `text/html` → `WrongAnswer`
- [ ] **Step 2: Write the failing HTTP tests**: `200` with `{"result": "not_public"}` for `http://localhost:3333`; `422` for
  `images.example.com` and for a missing key; `401` without a token; `429` on the 21st call.
- [ ] **Step 3: Run both, expect failures.**
- [ ] **Step 4: Implement**, run again, expect green.
- [ ] **Step 5: Commit** `feat(#3269): the server checks whether digest images load from an address`

### Task 7: The rows and the explanation

**Files:**
- Create in `frontend/src/app/settings/email-digest/`: `digest-image-explanation.component.{ts,html,scss,spec.ts}`
- Modify: `digest-schedule.component.{ts,html,spec.ts}`, `email-digest-section.component.{ts,html,spec.ts}`,
  `frontend/src/app/core/preferences/digest-writer.ts`, `digest.service.{ts,spec.ts}`, `frontend/e2e/support/auth.ts`,
  `frontend/public/i18n/{en,de,fr,es}.json`, every spec fixture `tsc` names, `docs/features.md`

**Interfaces:**
- Consumes: `preferences.digest.imageDelivery` (Task 1), `imageBaseUrl` and `imageBaseUrlDefault` (Task 3);
  `POST /api/me/digest/image-check` (Task 6).
- Produces: `DigestConfig.imageDelivery: 'embedded' | 'linked'` and `imageBaseUrl: string | null`; read-only
  `UserDigestPreferences.imageBaseUrlDefault: string`, handled like `timezone`; `DigestService.imageDelivery` (signal, default `'embedded'`) and
  `setImageDelivery(imageDelivery)`; signals `imageBaseUrl`, `imageBaseUrlDefault` and `setImageBaseUrl(imageBaseUrl)`;
  `DigestWriter.checkImageAddress(imageBaseUrl: string | null): Observable<DigestImageCheckResult>`, which never errors, with
  `DigestImageCheckResult = 'works' | 'not_public' | 'no_answer' | 'wrong_answer' | 'failed'` (`failed`: 429 or any error);
  `<app-digest-image-explanation />`.
- Dictionary keys under `settings.emailDigest`: `images`, `imagesEmbedded`, `imagesLinked`, `explainImagesEmbedded`,
  `explainImagesLinked`, `imageAddress`, `imageAddressHint`, `imageAddressInvalid`, and
  `imageCheck.{running,works,not_public,no_answer,wrong_answer,failed}`, with the spec's texts verbatim.

- [ ] **Step 1: Write the failing tests**
  - `digest.service.spec.ts`: the default is `embedded`; `setImageDelivery('linked')` writes the whole configuration with
    `imageDelivery: 'linked'`; `adopt()` takes it, and falls back to `embedded` when the field is missing.
  - `digest-schedule.component.spec.ts`: `[data-testid="digest-images"]` directly follows the format row for HTML, is absent
    for `text`, writes `linked` on change, and is disabled while the address is unverified. Switching HTML → text → HTML
    keeps `linked`.
  - `digest-schedule.component.spec.ts`: `[data-testid="digest-image-address"]` directly follows the images row, only for HTML with
    `linked`; its placeholder is the default address. Leaving the field with `https://images.example.com` writes it, leaving it
    empty writes `null`, an unchanged value writes nothing. `images.example.com`, `ftp://example.com`,
    `https://example.com/?view=all`, `https://example.com/#x` and `https://user:pass@example.com` show the error on the row and write nothing; correcting the value clears the error.
  - `digest-schedule.component.spec.ts`, the check: saving a new address and choosing "From the server" each run it once with
    the current address (`null` when empty); opening the page, an invalid and an unchanged value run none. While it runs the
    row shows `running`, then the text of each result (`it.each` over the five). A result that arrives after a newer check
    has started is dropped. Choosing "In the email" removes the result.
  - `email-digest-section.component.spec.ts`: the explanation is the last group of the page for HTML, and absent for `text` and
    while mail is disabled.
  - `digest-image-explanation.component.spec.ts`: two `dt` and two `dd` with the English texts.
- [ ] **Step 2: Run, expect failures.** `docker compose exec -T frontend npm test -- email-digest digest.service`
- [ ] **Step 3: Implement.** The row is a stackable `app-settings-row` with a `select`, like Format; the
  address is a stackable row with a text input that saves on `change`, with the check's
  status below it (`role="status"`; a check mark for `works`, the info callout for the others). The explanation is a
  `dl` in `<app-settings-group headless>` at the end of the section, styled with `theme/_explanation.scss` like
  `offline-explanation.component.scss`. `docs/features.md` adds one sentence to the email digest item: images travel in the
  mail or load from the server, which keeps them for 90 days, at an address of their own if you set one.
- [ ] **Step 4: Run again, expect green; also `npm run typecheck:app`, `typecheck:spec` and
  `typecheck:e2e` in the container**
- [ ] **Step 5: Commit** `feat(#3269): settings choose and explain where digest images come from`

### Task 8: Check the real thing, then the gates

- [ ] **Step 1: Send both mails for real.** With the dev stack, send one test digest per choice to Mailpit only (one-off
  process with `MAILER_FORCE_FALLBACK=1`), and restore the account's digest settings afterwards. Check: the linked mail shows
  its images; its source has one inline part, the logo; every image address answers `200` without a login.
  Repeat the linked one with an image address set: only the image links use it. Run the check
  against `http://localhost:4200` (not reachable) and a public address that is not this install (wrong answer). Quote the raw size
  of both mails.
- [ ] **Step 2: Compare the two mails by eye**, desktop and 375 px wide. The trimmed markup must look like the mail before
  this branch.
- [ ] **Step 3: Screenshot Settings → Email digest**, desktop and 375 px portrait, in English and German, and show Lars. Wait
  for a go on the look before the PR.
- [ ] **Step 4: Scan today's dev log** for deprecations and errors from the new code.
- [ ] **Step 5: Whole-branch review, then `/simplify`.**
- [ ] **Step 6: Run the full gates once**, as CLAUDE.md "Gate cadence" lists them for a branch that changes both sides, and
  commit the coverage map last.
- [ ] **Step 7: Open the PR** into `develop` with `Closes #3269`.
