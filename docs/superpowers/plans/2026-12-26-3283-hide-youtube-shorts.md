# Hide YouTube Shorts in every list — Implementation Plan (#3283)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A switch in Settings → Preferences hides YouTube Shorts in every list, search and count, at once and both ways.

**Architecture:** `entry.is_short` is set where an entry is created and filled for stored rows by a migration.
`user_reading_settings.hide_shorts` holds the choice. The two shared mute conditions, `MutedEntryDql` and `MutedEntrySql`,
also leave out a marked entry while its reader's choice is on, so every query that respects mutes follows.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine ORM and Migrations, PHPUnit, Angular 22 signals, Transloco, Jest.

**Spec:** [2026-12-26-3283-hide-youtube-shorts-design.md](../specs/2026-12-26-3283-hide-youtube-shorts-design.md)

## Global Constraints

- A Short is an entry for which `YouTubeUrl::isShort($entry->getUrl())` holds; a post that links to one is not.
- Off by default, per account. Wire name `hideShorts`, columns `is_short` and `hide_shorts`.
- Exemptions are the mute's: favorited, kept, liked, shared, labelled by hand. A rule's label does not exempt.
- A rule's own list and count of hidden posts never include a Short that only the preference hides.
- Nothing is deleted or marked read. An entry opened by its own address still opens.
- `Entity` imports no service (`PersistenceKnowsNoServiceRule`). No `tests/PhpStan` change, no `@phpstan-ignore`.
- MySQL and SQLite both. Migrations read the table through `createSchemaManager()->introspectTable()`, never `$schema`:
  on `entry` that would diff the SQLite foreign keys and rebuild the table, dropping its search triggers.
- `CLAUDE.md` rules the code: method verbs, no abbreviations, no comment by default, PHPMD-clean files.
- Per task run only the named tests, plus `composer cs` and `composer stan` on the changed files. The full gates run once,
  before the PR. Commands run in the foreground, from `backend/` unless a step says otherwise.
- Commits: `type(#3283): lower-case summary`, without any Claude attribution. Do not push.

## Review Focus

1. A Short that sits in two followed feeds (channel and playlist), one copy favorited: the favorited copy stays (Task 3).
2. Turning the switch on while a cached first page exists: the next read shows no Short, and other readers keep their
   cached pages (Task 3).
3. Changing any other preference, the theme for one: no reader's cached pages are dropped (Task 3).
4. A migration broken off halfway on MySQL, which commits each statement: running it again completes it (Task 1).
5. A failed save of the switch: the banner shows and no list reloads as if it had worked (Task 6).

## Files

| File | Change |
|---|---|
| `src/Entity/EntryLocation.php`, `src/Entity/Entry.php` | hold the mark; the count index gains it |
| `IngestedEntryFactory`, `SavedPageFactory`, `EntryBatchInserter` | set the mark |
| `migrations/Version20261231090000.php` | new: `entry.is_short`, stored Shorts, index |
| `migrations/Version20261231100000.php` | new: `user_reading_settings.hide_shorts` |
| `ReadingSettings`, `ReadingSettingsChange`, `UpdatePreferencesRequest`, `MeJson`, backup files | carry the choice |
| `src/Repository/MutedEntryDql.php`, `MutedEntrySql.php` | the filter |
| `ListContentWrites`, `ReaderPreferencesController`, `AccountPreferencesWriter`, `MuteExemptionWrites` | list cache |
| `tests/Performance/Seed`, `CountsScenarioTest`, `EntryListScenarioTest` | query cost |
| `frontend/src/app/core/preferences`, `settings/preferences`, `reader/state/reader-list-reload.service.ts`, i18n | switch |
| `docs/features.md` | one line |

---

### Task 1: Mark each Short

**Files:**
- Modify: `src/Entity/EntryLocation.php`, `src/Entity/Entry.php` (index attribute only)
- Modify: `src/Service/Ingestion/Ingest/Factory/IngestedEntryFactory.php`,
  `src/Service/Library/SavedPage/Factory/SavedPageFactory.php`, `src/Repository/EntryBatchInserter.php`
- Create: `migrations/Version20261231090000.php`
- Test: `tests/Migrations/Version20261231090000Test.php`, `IngestedEntryFactoryTest`, `SavedPageFactoryTest` (new),
  `EntryBatchInserterTest`, `tests/Service/Operations/Backup/Support/BackupSchemaCoverageTest.php`

**Interfaces:**
- Produces: `EntryLocation::isShort(): bool`, `EntryLocation::markShort(): void`; DQL path `<entry>.location.isShort`;
  column `entry.is_short`; index `idx_entry_feed_root (feed_id, parent_id, effective_date, canonical_item_id, is_short)`.

- [ ] **Step 1: Write the failing entry tests**

In `IngestedEntryFactoryTest`, `EntryBatchInserterTest` and a new
`tests/Service/Library/SavedPage/Factory/SavedPageFactoryTest.php` (no test names that factory yet), one data provider:

```php
yield 'a Short' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ', true];
yield 'a regular video' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', false];
yield 'an article' => ['https://example.com/shorts/dQw4w9WgXcQ', false];
// assertion
self::assertSame($isShort, $entry->getLocation()->isShort());
```

`EntryBatchInserterTest` inserts an `EntryLine` with that `url` and reads the stored entry back.

- [ ] **Step 2: Run them.** `php bin/phpunit --filter 'IngestedEntryFactory|SavedPageFactory|EntryBatchInserter'`
  Expected: FAIL, `isShort()` is undefined.

- [ ] **Step 3: Implement the mark**

`EntryLocation` gets `#[ORM\Column(name: 'is_short', options: ['default' => false])] private bool $isShort = false;` and
the two methods. Both factories call `markShort()` when `YouTubeUrl::isShort($entry->getUrl())`. `EntryBatchInserter`
adds `'is_short'` to `COLUMNS` after `'url_hash'` and computes it from `$line->url`, never from the file. The index
attribute on `Entry` gains `is_short` as its last column. `ContinuationEntryFactory` stays as it is: a reply is no Short.

In `BackupSchemaCoverageTest`, list `location.isShort` beside `location.urlHash` as derived from `location.url`.

- [ ] **Step 4: Write the failing migration test**

Model it on `Version20261224180000Test`: in-memory SQLite with an `entry` table (`id`, `feed_id`, `url`, `parent_id`,
`effective_date`, `canonical_item_id`) and the old four-column index. Seed and expect:

```php
private const array SHORTS = [
    'https://www.youtube.com/shorts/dQw4w9WgXcQ',
    'https://youtube.com/shorts/dQw4w9WgXcQ/',
    'http://m.youtube.com/shorts/dQw4w9WgXcQ?feature=share',
];
private const array OTHERS = [
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
    'https://www.youtube.com/shorts/',
    'https://example.com/?to=https://www.youtube.com/shorts/dQw4w9WgXcQ',
    null,
];
```

Tests: `testUpMarksStoredShortsOnly`, `testUpAddsTheMarkToTheCountIndex` (the five columns in order),
`testUpSkipsWhenAlreadyApplied`, `testDownRestoresTheOldTable`, `testUpFinishesARunBrokenOffAfterAnyStatement`.
Run: `php bin/phpunit tests/Migrations/Version20261231090000Test.php`. Expected: FAIL, the class is missing.

- [ ] **Step 5: Write the migration**

Order: add the column, mark the rows, replace the index last. The index with `is_short` is the sign that the migration
is complete; the column alone is not, so a rerun marks the rows again. Column type `TINYINT(1)` on MySQL, `BOOLEAN` on
SQLite, `DEFAULT 0 NOT NULL`. MySQL drops and adds the index in one `ALTER TABLE`; SQLite uses `DROP INDEX` and
`CREATE INDEX`, so the table is not rebuilt. Mark with one `UPDATE entry SET is_short = 1 WHERE …`, an `OR` of
`url LIKE '<prefix>___________%'` for `http://` and `https://` on `www.youtube.com`, `youtube.com` and
`m.youtube.com`, each followed by `/shorts/` (eleven underscores are the video id). `isTransactional()` is false on MySQL.

- [ ] **Step 6: Run the tests of Steps 1 and 4 and `BackupSchemaCoverageTest`.** Expected: PASS.

- [ ] **Step 7: Check the migration on both engines**

On an empty SQLite file and an empty MySQL schema, as the CI migration leg in `.github/workflows` does: migrate, then
`bin/console doctrine:schema:validate`. Expected: mapping and database in sync. Then migrate the dev database:
`docker compose exec php bin/console doctrine:migrations:migrate --no-interaction`, and compare
`SELECT COUNT(*) FROM entry WHERE is_short = 1` with `… WHERE url LIKE 'https://www.youtube.com/shorts/%'`: equal.

- [ ] **Step 8: Commit** `feat(#3283): mark each entry that is a youtube short`

---

### Task 2: Store and serve the choice

**Files:**
- Modify: `src/Entity/ReadingSettings.php`, `src/Entity/ReadingSettingsChange.php`,
  `src/Dto/Me/UpdatePreferencesRequest.php`, `src/Http/MeJson.php`
- Modify: `src/Service/Operations/Backup/Model/ReadingSettingsLineModel.php`, `AccountLineNormalizer.php`,
  `Pass/RestoreLoadPass.php`, `tests/Support/BackupFieldDeclarations.php`
- Create: `migrations/Version20261231100000.php`
- Test: `tests/Entity/ReadingSettingsTest.php`, `tests/Controller/Api/ReaderPreferencesControllerTest.php`,
  `tests/Controller/Api/MeControllerTest.php`, the backup tests that name `articleLinkMenu`

**Interfaces:**
- Produces: `ReadingSettings::isHidingShorts(): bool`, `ReadingSettings::setHidingShorts(bool $hiding): void` on property
  `$hidingShorts` (column `hide_shorts`); `ReadingSettingsChange::$hideShorts` and
  `UpdatePreferencesRequest::$hideShorts` (`?bool`, last parameter); JSON key `hideShorts` after `articleLinkMenu`.

- [ ] **Step 1: Write the failing tests.** Follow every place that names `articleLinkMenu` in those files:

```php
yield 'hiding Shorts' => ['hideShorts', true];                    // changed alone
yield 'a string for hiding Shorts' => ['{"hideShorts":"true"}'];  // refused
self::assertFalse($line->reading->hideShorts);                    // a backup without the key
```

  Defaults read `'hideShorts' => false`. The golden backup lines carry `"hideShorts":true` in the first and `false` in
  the second, right after `articleLinkMenu`.

- [ ] **Step 2: Run them.** `php bin/phpunit --filter 'ReadingSettings|ReaderPreferences|MeController|Backup'`
  Expected: FAIL on the missing key.

- [ ] **Step 3: Implement** along `articleLinkMenu`, `isEmpty()` and `apply()` included. The migration copies
  `Version20261221120000` with the new column name and `(#3283)` in its description.

- [ ] **Step 4: Run the tests of Step 2, then migrate the dev database.** Expected: PASS, and
  `composer md` reports nothing for the changed files.

- [ ] **Step 5: Commit** `feat(#3283): add the preference that hides youtube shorts`

---

### Task 3: Leave Shorts out of every list and count

**Files:**
- Modify: `src/Repository/MutedEntryDql.php`, `src/Repository/MutedEntrySql.php`
- Modify: `src/Service/Library/ListCache/ListContentWrites.php`, `src/Controller/Api/ReaderPreferencesController.php`,
  `src/Service/Identity/Account/AccountPreferencesWriter.php`
- Create: `tests/Support/HidesShorts.php`, `tests/Repository/HiddenShortReadsTest.php`
- Test: `tests/Service/Identity/Account/AccountPreferencesWriterTest.php`,
  `tests/Repository/MutedEntryPredicateParityTest.php`, `tests/Controller/Api/EntryControllerMutedTest.php`,
  `tests/Service/Library/ListCache/ListContentWritesTest.php`, `tests/Controller/Api/ListCacheWriteEffectsTest.php`

**Interfaces:**
- Consumes: `<entry>.location.isShort`, `ReadingSettings::$hidingShorts`, `EntryLocation::markShort()`.
- Produces: `MutedEntryDql::buildNotMuted()`, `restrict()` and `MutedEntrySql::buildNotMuted()` with unchanged
  signatures, now true only for an entry neither a rule nor the preference hides, or an exempt one. Test trait
  `HidesShorts` with `hideShorts(User $user): void` and `persistShort(Feed $feed, string $title): Entry`.

- [ ] **Step 1: Write the failing parity test.** In `MutedEntryPredicateParityTest`, new tests
  with Shorts no rule mutes: a plain one and one per exemption (starred, kept, local like, network like, up-vote, shared,
  labelled by hand), one labelled by a rule, one starred by the other user. With the switch on, DQL and SQL both show
  the exempt ones and neither the plain, the rule-labelled nor the other user's pick. With it off, both show all.
  `testTheMutedOnlyDql…` gains: with the switch on, `buildMutedOnly()` returns no Short that has no `muted_entry` row.

- [ ] **Step 2: Run it.** `php bin/phpunit tests/Repository/MutedEntryPredicateParityTest.php`
  Expected: FAIL, the plain Short is still visible.

- [ ] **Step 3: Implement the condition.** `buildNotMuted()` becomes
  `((NOT EXISTS (<muted row>) AND NOT <hidden Short>) OR <exempt>)`, where the hidden Short is

```text
DQL  (<entry>.location.isShort = true AND EXISTS (SELECT 1 FROM ReadingSettings <alias>
      WHERE <alias>.user = :user AND <alias>.hidingShorts = true))
SQL  (<entry>.is_short = 1 AND EXISTS (SELECT 1 FROM user_reading_settings <alias>
      WHERE <alias>.user_id = <userColumn> AND <alias>.hide_shorts = 1))
```

  The alias carries the entry alias, as the others do. `buildMutedOnly()` and `buildMutedByRule()` stay about rules.
  Both class docblocks say that the preference hides an entry too, with the same exemptions.

- [ ] **Step 4: Write `HiddenShortReadsTest`**, one test per surface, each with a Short and a regular video in a followed
  feed, asserting the Short is gone with the switch on, back with it off, and present for a second reader who follows
  the same feed: All items, Unread, a tag, search, `rowsByIds`, a saved search, a label set by a rule, Viewed, For you,
  Your stream, a Trending story's list and source count, related stories, `UnreadCountRepository::perSubscription()`,
  `SubscriptionEntryCountRepository::forUser()`, and the label and saved-search digest sources. Take the setups from the
  `MutedEntry*ReadsTest` files. Also:
  - `testAFavoritedCopyOfAHiddenShortStays`: the same Short in two followed feeds, one favorited, All items shows it.
  - `testAnUnreadShortComesBackUnread`: switch on, then off, and the unread count is what it was.

  In `EntryControllerMutedTest`: a deep link to a hidden Short answers 200, and the muted list and its rule's count
  leave it out.

- [ ] **Step 5: Run Steps 1 and 4.** Expected: PASS. A surface that still shows the Short reads around the shared
  condition: report it, with the query's name, before changing that query.

- [ ] **Step 6: Write the failing cache tests** in `ListCacheWriteEffectsTest`:

```php
testHidingShortsDropsTheReadersCachedPages    // first page cached, PATCH hideShorts true: next page has no Short
testHidingShortsLeavesTheContentTokenUnset    // self::assertNull($this->marks()->findUnseenContentToken())
testAfterAThemeChangeTheListIsServedFromTheCache          // X-List-Source is 'cache'
testRepeatingTheStoredChoiceIsServedFromTheCache          // PATCH hideShorts false while it is off
```

  Run: `php bin/phpunit tests/Controller/Api/ListCacheWriteEffectsTest.php tests/Service/Library/ListCache/ListContentWritesTest.php`
  Expected: FAIL; `ListContentWritesTest` names `user_reading_settings` as an unwatched table.

- [ ] **Step 7: Implement the invalidation.** Add `'user_reading_settings'` to `READER_TABLES`. Declare
  `updatePreferences()` as `ListCacheWriteEffect::RecordedByService`; with `None`, the watched table would make every
  theme change stale for all readers. `AccountPreferencesWriter::changeReadingSettings()` takes `ReaderWrites` as a
  collaborator and calls `recordReaderWide()` after the flush, only when `isHidingShorts()` changed.

- [ ] **Step 8: Run Step 6's tests and `composer stan`.** Expected: PASS, no `ServiceModuleCycleRule` finding.

- [ ] **Step 9: Commit** `feat(#3283): leave youtube shorts out of every list and count`

---

### Task 4: Refresh cached lists when a hidden Short is picked

**Files:**
- Modify: `src/Service/Library/ListCache/MuteExemptionWrites.php`, `src/Repository/ReadingSettingsRepository.php`,
  `src/Repository/EntryLabelRepository.php`
- Test: `tests/Service/Library/ListCache/MuteExemptionWritesTest.php`

**Interfaces:**
- Consumes: the trait `HidesShorts`, `EntryLocation::isShort()`.
- Produces: `ReadingSettingsRepository::isHidingShorts(int $userId): bool`;
  `EntryLabelRepository::hasShortLabeledByHand(int $labelId): bool`. The methods of `MuteExemptionWrites` keep their
  signatures.

- [ ] **Step 1: Write the failing tests**

```php
testAnExemptionChangeOnAHiddenShortRecordsReaderWide        // [UserChangeKind::ReaderWide]
testAnExemptionChangeOnAShortRecordsNothingWhileShortsShow  // findSince(...)->isEmpty()
testAHandLabelOnAHiddenShortExemptsIt                       // hasExemptingLabel() is true
testAHandLabelOnAShortExemptsNothingWhileShortsShow         // false
testARuleLabelOnAHiddenShortExemptsNothing                  // false
```

- [ ] **Step 2: Run them.** `php bin/phpunit tests/Service/Library/ListCache/MuteExemptionWritesTest.php`
  Expected: the first and third FAIL.

- [ ] **Step 3: Implement.** `recordExemptionChange()` also records when the entry is a Short and the reader hides
  Shorts; ask the entry first, so other entries cost no query. `hasExemptingLabel()` is also true when the reader hides
  Shorts and the label sits on one by hand. Reword the class docblock to name both.

- [ ] **Step 4: Run Step 2's command with `tests/Service/Library/Reading`, `tests/Service/Library/Label` and
  `tests/Service/Social/Social/EntryLikingTest.php`.** Expected: PASS.

- [ ] **Step 5: Commit** `fix(#3283): refresh cached lists when a hidden short is picked`

---

### Task 5: Hold the query cost

**Files:**
- Modify: `tests/Performance/Seed/` (the entry and reading-settings seeds),
  `tests/Performance/Scenario/CountsScenarioTest.php`, `tests/Performance/Scenario/EntryListScenarioTest.php`
- Modify only if a plan needs it: `src/Entity/Entry.php` and `migrations/Version20261231090000.php`, together

**Interfaces:** consumes Tasks 1 to 3; produces no code others use.

- [ ] **Step 1: Seed.** About 2 % of the seeded entries carry `is_short = 1` and a `/shorts/` address, and the main user
  has `hide_shorts = 1`. The seed marker hashes the seeders, so the dataset
  rebuilds itself.

- [ ] **Step 2: Run** `composer perf -- --force`. Expected: PASS with the existing pins, `idx_entry_feed_root` for both
  count queries included. Do not move a pin or add an allow-list entry to get there.

- [ ] **Step 3: Check that the counts still read only the index.** `EXPLAIN FORMAT=TREE` of
  `UnreadCountRepository::perSubscription()` on the dev MySQL says `Covering index lookup on … idx_entry_feed_root`, as
  it did on develop. `EXPLAIN QUERY PLAN` on SQLite says `USING COVERING INDEX idx_entry_feed_root`, if develop did.

- [ ] **Step 4: Measure** the counts, All items, Unread and Your stream: median of ten runs, on develop, on the branch
  with the switch off, and with it on. On MySQL use the dev database. On SQLite use a copy of a real install's file,
  migrated and with the `ANALYZE` that follows a migration; never the live file. Without such a copy, stop and ask.
  Write the table into the task report for the PR.

- [ ] **Step 5: Judge.** Within 10 % of develop, or under 5 ms apart: done. Otherwise report the plan of the slow query
  and the index you propose before adding it.

- [ ] **Step 6: Commit** `test(#3283): hold the plans of the counts and lists with shorts hidden`

---

### Task 6: The switch in Preferences

**Files (from `frontend/`):**
- Modify: `src/app/core/auth/auth.service.ts`, `src/app/core/preferences/preferences-writer.ts`,
  `src/app/core/preferences/preferences.service.ts`
- Create: `src/app/reader/state/reader-list-reload.service.ts` and its spec
- Modify: `src/app/settings/rules/rules.store.ts`, `src/app/settings/preferences/preferences-section.component.ts`, `.html`
- Modify: `public/i18n/en.json`, `de.json`, `fr.json`, `es.json`, and `../docs/features.md`
- Test: `preferences.service.spec.ts`, `preferences-section.component.spec.ts`, `rules.store.spec.ts`

**Interfaces:**
- Consumes: JSON key `hideShorts` in `GET /api/me` and `PATCH /api/me/preferences`.
- Produces: `PreferencesService.hideShorts: Signal<boolean>`, `hideShortsSaveFailed: WritableSignal<boolean>`,
  `saveHideShorts(hide: boolean): Observable<boolean>`; `ReaderListReload.reload(): void`.

- [ ] **Step 1: Write the failing specs**

  `preferences.service.spec.ts`, along "the article link menu": off by default; `saveHideShorts(true)` sets the signal
  at once and writes `[{ hideShorts: true }]`; a failed write keeps the value, sets `hideShortsSaveFailed` and emits
  `false`; adopts the account's value; off when an older server sends none; off after `reset()`.

  `preferences-section.component.spec.ts`: the toggle order gains `'hide-shorts-toggle'` between
  `'list-autoplay-toggle'` and `'scrape-fallback-toggle'`; the row shows `en.settings.hideShortsHint`; toggling with a
  successful write calls `ReaderListReload.reload()` once, after the write answered and not before; with a failed write
  the banner shows `en.settings.hideShortsSaveFailed` and `reload()` is not called.

  `reader-list-reload.service.spec.ts`: `reload()` calls `EntriesStore.reload()`,
  `ReadingCounts.reloadWithLabels()` and `TrendingCountStore.load()` once each.

- [ ] **Step 2: Run them.** From the repo root:
  `docker compose exec -T frontend npx jest preferences reader-list-reload rules.store`. Expected: FAIL.

- [ ] **Step 3: Implement.** Specs that build a full `UserPreferences` gain `hideShorts: false`.
  `ReaderListReload` takes over the three calls of `RulesStore.reloadLists()`, which then uses
  it. The component's handler subscribes to `saveHideShorts()` and reloads on `true`; it does not end with the
  component, so leaving Settings early still reloads. The row follows the article link menu's, without the badge.

  Texts under `settings`:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `hideShorts` | Hide YouTube Shorts | YouTube-Shorts ausblenden | Masquer les Shorts YouTube | Ocultar los Shorts de YouTube |
| `hideShortsHint` | Leaves Shorts out of every list, search and unread count. Favorites, kept, liked, shared and labelled ones stay. | Lässt Shorts in allen Listen, in der Suche und in den Ungelesen-Zahlen weg. Favoriten sowie gemerkte, gelikte, geteilte und von dir mit einem Label versehene bleiben. | Retire les Shorts de toutes les listes, de la recherche et des compteurs de non lus. Les favoris et ceux que vous avez mis de côté, aimés, partagés ou munis d'un libellé restent visibles. | Quita los Shorts de todas las listas, de la búsqueda y de los contadores de no leídos. Se mantienen los favoritos y los que hayas conservado, marcado con me gusta, compartido o rotulado. |
| `hideShortsSaveFailed` | The Shorts setting changed on this device, but could not be saved to your account. | Die Shorts-Einstellung wurde auf diesem Gerät geändert, konnte aber nicht in deinem Konto gespeichert werden. | Le paramètre des Shorts a été changé sur cet appareil, mais n'a pas pu être enregistré dans votre compte. | El ajuste de los Shorts cambió en este dispositivo, pero no se pudo guardar en tu cuenta. |

  `docs/features.md`, after the line on Shorts in the YouTube part: "A switch in the preferences hides Shorts in every
  list, search and count; favorites, kept, liked, shared and labelled ones stay."

- [ ] **Step 4: Run Step 2's command, then `npm run build`.** Expected: PASS, and no template error.

- [ ] **Step 5: Check it live** on `http://localhost:4200` with the dev account: switch on, the "Youtube" tag and All
  items show no Short and their counts drop without a page reload; switch off, both are back. A Short favorited before
  stays throughout. Check the row at phone width in German. Leave the account's setting as it was found.

- [ ] **Step 6: Commit** `feat(#3283): switch in preferences that hides youtube shorts`

---

## Before the PR

Whole-branch review, `/simplify`, then the pre-PR gate set from `CLAUDE.md` once, coverage map committed last. The PR
body says `Closes #3283` and carries the table from Task 5.
