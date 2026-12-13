# Incremental Trending Builds Implementation Plan (#2906 step 5)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Store each entry's headline analysis once for all users, and add a 5-minute incremental day "tick" that links only newly arrived entries into the stored stories (join, create, bridge-merge), so full rebuilds can run hourly (day) and 3-hourly (week).

**Architecture:** A new `trending_entry_analysis` table holds, per entry, the canonical words of its four texts with their stems, plus the shared article's language, keyed by a versioned input hash. `HeadlineWindow` is fed from that analysis (fresh or stored) through one replay path, so window state is identical either way. `TrendingDayTick` (next to the snapshot builder, same per-user lock) collects the day window from the store, links the arrived entries (`StoryLinks::touching`), runs the existing `StoryGroups` seeded with the day window's placed stories, and writes merges, joins, new stories and placements in one transaction. `TrendingRebuild` runs a tick for each reader whose day window has news but no due full build. Ticks go first in a sweep.

**Tech Stack:** PHP 8.5, Symfony 8.1 (Lock, Scheduler), Doctrine DBAL/ORM, migrations for MySQL + SQLite, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-13-2906-trending-incremental-design.md` (as of 030c20ed0: ticks merge bridged stories; the analysis version moves only with its output)

## Global Constraints

- Both engines are production engines: every query and the migrations run on MySQL and SQLite. Upserts go through `DatabasePlatform::buildUpsertClause`.
- Queries live only in `src/Repository`. Services hold no SQL.
- `final readonly` by default. Per-pass state goes in `Pass/` (built with `new`), values in `Model/`, static helpers in `Support/`.
- Method verbs follow CLAUDE.md's table. No `of…`/`…Of` names. No boolean flag parameters. No abbreviations.
- The analysis version is a hand-maintained integer constant (`EntryAnalysisInput::VERSION`). Bump it **only** when a change to the analysis code alters its output. Never derive it from anything that changes on every deploy (git SHA, container build id, file mtimes, a hash of source files).
- Admission rules stay as they are: 14.0 shared weight, 0.30 share of the lighter, the window's gap, different feeds (`HeadlineLinks`, `SharedUrlLinks`, `TrendingRun::mayLink`).
- Join test: links to half (rounded up) of a story's 8 newest members. Merge test: half of the sample pairs link (`StoryGroups`).
- Rebuild intervals: day full 3600 s, week full 10 800 s. Tick cadence: every sweep with news (5 min, `TICK_SECONDS = 300` for `nextBuildDueAt`).
- Datetimes are naive UTC at second precision. A tick's `joined_at` is the tick's time.
- The API shape stays the same: `builtAt` and `nextBuildDueAt` keep their meaning ("last changed" and "may change next").
- Per task: run the covering tests plus `composer cs`/`composer stan` on the changed files. Full gates run once before the PR (CLAUDE.md "Gate cadence"). Every touched `src` file must be PHPMD-clean.
- Commit messages: `type(#2906): lower-case summary`, with no Claude attribution.

## Review Focus

Tests for each line below are added to the task that owns the code (marked **RF**).

1. **An entry deleted between the window read and the analysis save** (prune or feed removal mid-build) must not fail the build. The save skips rows whose entry is gone (Task 2).
2. **A stored payload that cannot be decoded** (truncated row, hand edit) is re-analysed and overwritten, never fatal (Task 3).
3. **A reader's own build must not make its analyses "new" for its next tick.** `analysed_at` is the build's `builtAt`, compared strictly, so a tick right after a full build with no news arrives at 0 entries (Task 3 and Task 8).
4. **A re-analysed entry that the day window already places** (late link card) stays in its story. A tick never moves a placed entry (Task 7).
5. **Two builds saving the same entry's analysis** (two readers sharing a feed) update rather than collide on the key (Task 2).

What the controller's lab replay (not a code task) must check on the Strato copy: a full day build at T, then ticks every 5 min for 3 h (entries cut by `created_at`), then a full build at T+3 h.
- Share of tick-placed entries that the full build places in the same story (target ≥ 95 %).
- Stories the full build merges or splits that the ticks did not.
- Bridge merges per hour made by ticks (spec expects 0–5), and whether any looks wrong.
- Tick duration and peak memory, and the analysis hit rate on the second and later passes (should be ~100 % except for arrivals).
- The week full build's duration with a warm store, against the 46 s baseline.

---

## File Structure

| File | Role |
|---|---|
| `src/Service/Curation/Trending/Model/EntryAnalysisModel.php` (new) | One entry's analysis: the four texts' canonical words with their stems, the article language, and when it was made. Converts to and from the stored payload. |
| `src/Service/Curation/Trending/Model/StoredEntryAnalysisModel.php` (new) | A store row: input hash, payload, analysed_at |
| `src/Service/Curation/Trending/Support/EntryAnalysisInput.php` (new) | `VERSION` and the input hash |
| `src/Service/Curation/Trending/Pass/HeadlineAnalyser.php` (new) | Per-pass analysis of entries, with a per-word stem memo |
| `src/Service/Curation/Trending/Pass/StoredAnalyses.php` (new) | Per-collect: reuse on hash match, otherwise analyse and queue the save |
| `src/Service/Curation/Trending/Pass/HeadlineWindow.php` | `add()` replays an analysis. `WordEquivalents` moves out. |
| `src/Service/Curation/Trending/Pass/TrendingRun.php` | `add()` takes the analysis. Adds arrivals, `pickNewest`, `buildStory`. |
| `src/Service/Curation/Trending/Pass/StoryGroups.php` | Adds `seed()`. Sample via `TrendingRun::pickNewest`. |
| `src/Entity/TrendingEntryAnalysis.php`, `src/Repository/TrendingEntryAnalysisRepository.php` (new) | Table mapping and upsert |
| `src/Repository/TrendingEntryRepository.php` | Window rows carry `created_at` and the stored analysis (LEFT JOIN) |
| `src/Service/Curation/Trending/StoryLinkSource/*`, `StoryLinks.php` | `linksTouching` / `touching` |
| `src/Service/Curation/Trending/StoryTickGrouping.php` (new) | The tick's grouping: arrived links, then seeded `StoryGroups`, then assignments and merges |
| `src/Service/Curation/Trending/TrendingDayTick.php` (new) | Lock, collect, group, title, and write in one transaction |
| `src/Service/Curation/Trending/Model/TrendingTickReportModel.php`, `DueTrendingWorkModel.php` (new) | Tick report, and a sweep's due ticks and builds |
| `src/Entity/TrendingSnapshot.php`, `src/Repository/TrendingSnapshotRepository.php`, `Model/TrendingLastBuildsModel.php` | `ticked_at`, `tick_duration_ms`, `recordTick`, latest-update reads |
| `src/Repository/TrendingStoryHistoryRepository.php` | `findPlacedStories` public, `placeUnplaced`, `unplaceOutside` |
| `src/Service/Curation/Trending/TrendingRebuild.php`, `src/Enum/TrendingWindow.php`, `TrendingStories.php`, `Model/TrendingRebuildReportModel.php` | Scheduling and intervals |
| `migrations/Version20261213100000.php`, `Version20261213110000.php` (new) | Analysis table, then the snapshot tick columns |

---

### Task 1: Analysis model, analyser, replay through `HeadlineWindow`, golden test

**Files:**
- Create: `backend/src/Service/Curation/Trending/Model/EntryAnalysisModel.php`, `backend/src/Service/Curation/Trending/Pass/HeadlineAnalyser.php`, `backend/src/Service/Curation/Trending/Support/EntryAnalysisInput.php`
- Modify: `backend/src/Service/Curation/Trending/Pass/HeadlineWindow.php`, `backend/src/Service/Curation/Trending/Pass/TrendingRun.php`, `backend/src/Service/Curation/Trending/TrendingGrouping.php` (call the analyser inline for now), `backend/tests/Support/TrendingRuns.php`, and every test that calls `TrendingRun::add` or `new HeadlineWindow(…)` (about 41 `add` call sites and 6 constructor sites)
- Test: `backend/tests/Service/Curation/Trending/Pass/HeadlineAnalyserTest.php` (new), `backend/tests/Service/Curation/Trending/Model/EntryAnalysisModelTest.php` (new), `backend/tests/Service/Curation/Trending/Support/EntryAnalysisInputTest.php` (new), `backend/tests/Service/Curation/Trending/Pass/HeadlineWindowTest.php`

**Interfaces:**
- Produces:
  - `EntryAnalysisModel` (final readonly):
    - `__construct(array $texts, ?FeedLanguage $articleLanguage, \DateTimeImmutable $analysedAt)`
      - `$texts` is `array{list<array{string, list<string>}>, list<…>, list<…>, list<…>}`, in the order entry title, article title, entry body, article body.
      - Each text is its distinct canonical words in first-seen order, each with `WordEquivalents::stemWordAndParts` output (the word's stem, then its parts' stems).
      - Seeds are **not** dropped here. `HeadlineWindow` drops them during replay, as today.
    - `toStoredPayload(): string` returns JSON `{"texts":[…],"articleLanguage":"de"|null}`. It holds lists of pairs, never word-keyed maps, because numeric words would turn into int keys.
    - `static fromStoredPayload(string $payload, \DateTimeImmutable $analysedAt): self` throws `\UnexpectedValueException` on JSON that is not this shape.
  - `HeadlineAnalyser` (Pass, final class):
    - `__construct(WordEquivalents $equivalents, \DateTimeImmutable $analysedAt)`
    - `analyse(WindowEntryModel $entry, ?SharedArticleModel $article): EntryAnalysisModel`
    - The body moves here from `TrendingRun::add`. Use `HeadlineBody::bodyAfterTitle` when `titleDerived`, otherwise `HeadlineBody::body`, with `BODY_LENGTH`.
    - It memoises stems by `language value + ' ' + word`, the key `HeadlineWindow` uses today.
  - `EntryAnalysisInput` (Support, static):
    - `public const int VERSION = 1;`
    - `static buildHash(WindowEntryModel $entry): string` returns 32 hex characters (`hash('xxh128', json_encode([...]))`).
    - Hash inputs: VERSION, title, titleDerived, summary, language value, and, from `$entry->links->storyCard()` (or null): url, title, description, language value, siteName.
  - `HeadlineWindow::__construct(HeadlineFiller $filler)`, which drops `WordEquivalents`.
  - `HeadlineWindow::add(WindowEntryModel $entry, EntryAnalysisModel $analysis): void`
    - Entries must still arrive in ascending id order.
    - Text languages: entry title and body use `$entry->language`. Article title and body use `$analysis->articleLanguage`.
  - `TrendingRun::add(WindowEntryModel $entry, array $urlHashes, EntryAnalysisModel $analysis): void`
  - Test helper `TrendingRuns::analyse(WindowEntryModel $entry, ?SharedArticleModel $article = null): EntryAnalysisModel`

- [ ] **Step 1: Write the failing tests**

`EntryAnalysisModelTest`:
```php
public function testThePayloadRoundTripsEveryWordStemAndTheArticleLanguage(): void
{
    $analysis = new EntryAnalysisModel(
        [[['hafenstreik', ['hafenstreik', 'hafen', 'streik']], ['2024', ['2024']]], [], [['lahm', ['lahm']]], []],
        FeedLanguage::German,
        self::at('2031-05-14 12:00:00'),
    );
    $restored = EntryAnalysisModel::fromStoredPayload($analysis->toStoredPayload(), self::at('2031-05-14 12:00:00'));
    self::assertEquals($analysis, $restored);
}

public function testAPayloadThatIsNotAnAnalysisIsRefused(): void
{
    $this->expectException(\UnexpectedValueException::class);
    EntryAnalysisModel::fromStoredPayload('{"texts":[[]]}', self::at('2031-05-14 12:00:00'));
}
```

`HeadlineAnalyserTest` is the golden test. Use one fixture set: a German compound headline with a seed word (`'Der Hafenstreik legt Hamburg lahm'`, German), an English entry whose body repeats the title (`titleDerived: true`), and a post whose story card has no language (the article language is guessed through `TrendingWiring::cardLanguage()`, built via `SharedArticles`). Pin the exact payloads:
```php
public function testTheAnalysisOfTheFixtureEntriesIsUnchanged(): void
{
    foreach (self::GOLDEN as $index => $expectedPayload) {
        self::assertSame(
            $expectedPayload,
            $this->analyse($index)->toStoredPayload(),
            'The entry analysis changed its output: bump EntryAnalysisInput::VERSION, then update this golden.',
        );
    }
}
```
Generate the `GOLDEN` strings once from the implementation and review them by eye before committing. The compound's parts must be present and the seed's stem kept (it is dropped later).

`EntryAnalysisInputTest`:
- `testTheHashIsStableForTheSameInputs`
- `testEachInputChangesTheHash` (a data provider varying title, titleDerived, summary, language, card title, card description, card language, card site name, card url, and card present or absent; each `assertNotSame` against the base)
- `testTheHashIsThirtyTwoHexCharacters`

`HeadlineWindowTest`:
- Keep every existing assertion and switch its `add` helper to `TrendingRuns::analyse`.
- Add `testAWindowFedStoredPayloadsMatchesOneFedFreshAnalyses`. It builds two windows over the same five entries: one from fresh analyses, one from `fromStoredPayload(toStoredPayload())`. For every entry it asserts equal `sharedWeightsWithEarlier`, `totalWeight` and `collectHeadlineStemIds`.

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending/Model/EntryAnalysisModelTest.php tests/Service/Curation/Trending/Pass/HeadlineAnalyserTest.php tests/Service/Curation/Trending/Support/EntryAnalysisInputTest.php`
Expected: FAIL (classes not found)

- [ ] **Step 3: Implement**

- Implement the three new classes.
- Split `HeadlineWindow::indexStemIds` into a replay `indexStemIds(list<array{string, list<string>}> $words, ?FeedLanguage $language)` that keeps `stemIdByWord` and calls `assignStemIds` unchanged. The first-seen key still wins, so stem ids, the seed drop and compound registration are identical to today.
- `TrendingRun::add` drops the body computation.
- `TrendingGrouping::collect` builds one `HeadlineAnalyser` per call (`analysedAt` = clock now) and passes its analysis.
- Update the test call sites mechanically: `$run->add($entry, $hashes, $article)` becomes `$run->add($entry, $hashes, TrendingRuns::analyse($entry, $article))`.

- [ ] **Step 4: Run the Trending tests**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending tests/Repository`
Expected: PASS, with every pre-existing Trending test green (no behaviour change)

- [ ] **Step 5: Lint and commit**

Run: `composer cs` and `composer stan` on the changed files, then
```bash
git commit -m "refactor(#2906): headline analysis as a value the window replays"
```

---

### Task 2: The `trending_entry_analysis` store

**Files:**
- Create: `backend/src/Entity/TrendingEntryAnalysis.php`, `backend/src/Repository/TrendingEntryAnalysisRepository.php`, `backend/src/Service/Curation/Trending/Model/StoredEntryAnalysisModel.php`, `backend/migrations/Version20261213100000.php`
- Modify: `backend/src/Repository/TrendingEntryRepository.php`, `backend/src/Service/Curation/Trending/Model/WindowEntryModel.php`
- Test: `backend/tests/Repository/TrendingEntryAnalysisRepositoryTest.php` (new), `backend/tests/Repository/TrendingEntryRepositoryTest.php`

**Interfaces:**
- Produces:
  - Table `trending_entry_analysis`:
    - `entry_id` INT PK, FK → `entry(id)` ON DELETE CASCADE
    - `input_hash` VARCHAR(32) NOT NULL
    - `payload` TEXT NOT NULL (MySQL `TEXT`, SQLite `CLOB`, which is what Doctrine maps `Types::TEXT` to)
    - `analysed_at` DATETIME NOT NULL
  - `TrendingEntryAnalysis` entity (final, `#[ORM\Table(name: 'trending_entry_analysis')]`, written through DBAL like `TrendingSnapshot`)
  - `StoredEntryAnalysisModel(string $inputHash, string $payload, \DateTimeImmutable $analysedAt)` (final readonly)
  - `TrendingEntryAnalysisRepository::saveAll(array $analysesByEntry): void`
    - The argument is `array<int, StoredEntryAnalysisModel>` keyed by entry id.
    - It upserts in batches of 120 with `DatabasePlatform::buildUpsertClause($connection, ['entry_id'], ['input_hash', 'payload', 'analysed_at'])`.
    - It skips entry ids that no longer exist in `entry`. Recommended: on `ForeignKeyConstraintViolationException` for a batch, retry it restricted to `SELECT id FROM entry WHERE id IN (…)`.
  - `WindowEntryModel` gains trailing `public ?\DateTimeImmutable $createdAt = null, public ?StoredEntryAnalysisModel $storedAnalysis = null`.
  - `TrendingEntryRepository::windowEntries` selects `e.created_at` and `LEFT JOIN trending_entry_analysis analysis ON analysis.entry_id = e.id` (`analysis.input_hash, analysis.payload, analysis.analysed_at`). This is one read for rows and store together. There is no separate IN-list load.

- [ ] **Step 1: Write the failing tests**

`TrendingEntryAnalysisRepositoryTest` (DbTestCase):
- `testASavedAnalysisIsReadBackWithTheWindowEntry` saves one, then asserts `windowEntries(...)` yields `storedAnalysis` with equal hash, payload and analysed_at (`assertEquals`).
- `testSavingAgainOverwritesTheRow` (**RF5**) saves twice with different hash and payload, then asserts one row holds the second.
- `testAnEntryDeletedBeforeTheSaveIsSkipped` (**RF1**) saves ids `[existing, existing + 999]`. No exception is thrown, and one row is written.
- `testDeletingTheEntryDeletesItsAnalysis` (cascade).

`TrendingEntryRepositoryTest`:
- `testAWindowEntryCarriesItsCreationTime`
- `testAWindowEntryWithoutAnAnalysisCarriesNone`

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Repository/TrendingEntryAnalysisRepositoryTest.php tests/Repository/TrendingEntryRepositoryTest.php`
Expected: FAIL

- [ ] **Step 3: Implement the entity, model, repository, row mapping and migration**

- The migration follows `Version20261212120000`: `skipIf` table exists, a MySQL branch (`DEFAULT CHARACTER SET utf8mb4`, FK constraint name as `doctrine:migrations:diff` generates it), a SQLite branch with an inline FK, `requireSqlite`, `isTransactional()` false on MySQL, and `down()` drops the table.
- The migration does not touch `entry`, so the FTS-trigger and partial-index gotchas do not apply.

- [ ] **Step 4: Run the tests and verify the migration on both engines**

Run: `cd backend && php bin/phpunit tests/Repository/TrendingEntryAnalysisRepositoryTest.php tests/Repository/TrendingEntryRepositoryTest.php`, which should PASS.

Run on SQLite: `cd backend && DATABASE_URL="sqlite:///$TMPDIR/m2906.db" bin/console doctrine:migrations:migrate -n && DATABASE_URL="sqlite:///$TMPDIR/m2906.db" bin/console doctrine:schema:validate`

Run on MySQL: `docker compose exec php bin/console doctrine:migrations:migrate -n && docker compose exec php bin/console doctrine:schema:validate`

Expected: "[OK] The database schema is in sync with the mapping files." on both

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2906): store each entry's headline analysis once for every reader"
```

---

### Task 3: `TrendingGrouping::collect` reads and fills the store

**Files:**
- Create: `backend/src/Service/Curation/Trending/Pass/StoredAnalyses.php`
- Modify: `backend/src/Service/Curation/Trending/TrendingGrouping.php`, `backend/src/Service/Curation/Trending/Pass/TrendingRun.php`, `backend/src/Service/Curation/Trending/Model/StoryBuildModel.php`, `backend/src/Service/Curation/Trending/SnapshotBuilder/TrendingSnapshotBuilder.php`, `backend/src/Service/Curation/Trending/TrendingExplainer.php`, `backend/tests/Support/TrendingWiring.php`
- Test: `backend/tests/Service/Curation/Trending/TrendingGroupingTest.php`, `backend/tests/Service/Curation/Trending/Pass/TrendingRunTest.php`

**Interfaces:**
- Consumes: Tasks 1–2.
- Produces:
  - `StoryBuildModel::fromBuiltAt(int $userId, TrendingWindow $window, \DateTimeImmutable $builtAt): self`, with since = `$window->startBefore($builtAt)`.
  - `TrendingGrouping::collect(StoryBuildModel $build): TrendingRun`
    - The constructor drops `NaiveUtcClock` and gains `TrendingEntryAnalysisRepository $analyses`.
    - The builder passes the `StoryBuildModel` it already makes. Build it before `collect`, from `$builtAt`.
    - `TrendingExplainer` gains `NaiveUtcClock` and builds one.
  - `StoredAnalyses` (Pass, final class):
    - `__construct(HeadlineAnalyser $analyser, SharedArticles $articles, TrendingEntryAnalysisRepository $store)`
    - `resolve(WindowEntryModel $entry): EntryAnalysisModel` reuses the stored analysis when `storedAnalysis->inputHash === EntryAnalysisInput::buildHash($entry)` and the payload decodes. Otherwise it analyses (article from `SharedArticles`, so the card-language guess runs only on a miss) and queues a save. It saves every 120 queued.
    - `saveQueued(): void`
    - The analyser's `analysedAt` is `$build->builtAt`, never wall-clock time (**RF3**).
  - `TrendingRun::add` records each entry's arrival = the later of `$entry->createdAt` and `$analysis->analysedAt` (`createdAt` null means `analysedAt`).
  - `TrendingRun::collectArrivedAfter(\DateTimeImmutable $after): list<int>` returns ascending entry ids that arrived strictly after `$after`.
  - `TrendingRun::pickNewest(array $entryIds, int $count): list<int>` uses the `StoryGroups::pickSample` order (effective time descending, then id descending). `StoryGroups` uses it.
  - `TrendingRun::buildStory(array $entryIds): TrendingStoryModel` moves from `TrendingGrouping::buildStory`.

- [ ] **Step 1: Write the failing tests**

`TrendingGroupingTest` (DbTestCase, fixtures: the three `PORT_STRIKE`-style German headlines across 3 feeds, one German compound headline, one post sharing a story card, one unrelated entry):
```php
public function testAWindowBuiltFromStoredAnalysesLinksAndGroupsLikeOneBuiltFromText(): void
{
    $fresh = $this->grouping->collect($this->build());          // store empty: every entry analysed and saved
    $stored = $this->grouping->collect($this->build());         // every analysis reused
    self::assertEquals(self::sortedLinks($fresh), self::sortedLinks($stored));
    self::assertEquals($this->grouping->groups($fresh), $this->grouping->groups($stored));
}

public function testAWindowMixingStoredAndFreshAnalysesGroupsLikeOneBuiltFromText(): void
{
    $fresh = $this->grouping->collect($this->build());
    $this->deleteAnalysesOfEveryOtherEntry();
    self::assertEquals($this->grouping->groups($fresh), $this->grouping->groups($this->grouping->collect($this->build())));
}
```
More tests:
- `testEveryWindowEntryIsStoredAfterACollect`: row count equals the entry count, and `analysed_at` equals the build's `builtAt`.
- `testAMatchingAnalysisIsNotRewritten`: a second collect at a later `builtAt` leaves `analysed_at` unchanged.
- `testAChangedTitleIsAnalysedAgain`: hash and `analysed_at` move, and `collectArrivedAfter(firstBuiltAt)` returns that entry.
- `testAStoredPayloadThatDoesNotDecodeIsAnalysedAgainAndOverwritten` (**RF2**): set `payload = 'x'` and collect. No exception is thrown and the row is valid JSON again.
- `testOnlyEntriesCreatedOrAnalysedAfterTheLastBuildArrive` (**RF3**): build at T, then add an entry created at T+60 and collect at T+120. `collectArrivedAfter(T)` is exactly `[newId]`.

`TrendingRunTest`:
- `testTheNewestComeFirstAndTiesGoToTheHigherId` for `pickNewest`.

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending/TrendingGroupingTest.php tests/Service/Curation/Trending/Pass/TrendingRunTest.php`
Expected: FAIL

- [ ] **Step 3: Implement**

`collect` builds `TrendingRun`, `HeadlineWindow`, and `StoredAnalyses(new HeadlineAnalyser($this->equivalents, $build->builtAt), new SharedArticles($this->cardLanguage), $this->analyses)`. It loops the window entries and calls `saveQueued()` at the end. Collect now also writes to the store: say so in the class docblock (one line).

- [ ] **Step 4: Run the Trending tests**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending tests/Command/TrendingRebuildCommandTest.php`
Expected: PASS, including `testABuildIsStampedWithTheMomentBeforeItCollectedTheWindow`

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2906): builds reuse stored analyses and analyse only what changed"
```

---

### Task 4: Links touching given entries, and seeded story groups

**Files:**
- Modify: `backend/src/Service/Curation/Trending/StoryLinkSource/StoryLinkSourceInterface.php`, `HeadlineLinks.php`, `SharedUrlLinks.php`, `backend/src/Service/Curation/Trending/StoryLinks.php`, `backend/src/Service/Curation/Trending/Pass/StoryGroups.php`
- Test: `backend/tests/Service/Curation/Trending/StoryLinkSource/HeadlineLinksTest.php`, `SharedUrlLinksTest.php`, `backend/tests/Service/Curation/Trending/StoryLinksTest.php`, `backend/tests/Service/Curation/Trending/Pass/StoryGroupsTest.php` (create any that are missing)

**Interfaces:**
- Produces:
  - `StoryLinkSourceInterface::linksTouching(TrendingRun $run, array $entryIds): array`
    - The argument is `list<int>` and the result is `list<StoryLinkModel>`.
    - It returns the links with one end in `$entryIds`. Headline links reach only lower ids (`sharedWeightsWithEarlier`). Shared-key links reach either side.
    - `links($run)` stays, and `HeadlineLinks::links` = `linksTouching($run, $run->entryIds())`.
  - `StoryLinks::touching(TrendingRun $run, array $entryIds): list<StoryLinkModel>` keeps every pair once at its strongest, like `between`.
  - `StoryGroups::seed(array $entryIds): void` takes a non-empty list of entry ids and opens a group holding them before any `consider()`.

- [ ] **Step 1: Write the failing tests**

- `HeadlineLinksTest::testLinksTouchingAnEntryAreItsLinksToEarlierEntries`: a 4-headline run. `linksTouching($run, [4])` equals the links of `links($run)` whose `secondEntryId === 4`.
- `SharedUrlLinksTest::testLinksTouchingAnEntryReachLaterEntriesSharingItsUrl`: entries 1, 2 and 3 share a URL. `linksTouching($run, [1])` pairs are `1:2` and `1:3`.
- `StoryLinksTest::testTouchingKeepsEachPairOnceAtItsStrongest`: a URL pair that also links by headline comes back once, at `URL_STRENGTH`.
- `StoryGroupsTest::testAnEntryJoinsASeededGroupItLinksToHalfOf`: seed `[1, 2, 3, 4]`. Entry 5 links to 1 and 2, so after `consider` the groups are `[[1, 2, 3, 4, 5]]`.
- `StoryGroupsTest::testAnEntryLinkingToFewerThanHalfOfASeededGroupStaysOut`: it links only to 1, so it is not joined.
- `StoryGroupsTest::testTwoSeededGroupsMergeWhenHalfTheirSamplePairsLink`.
- `StoryGroupsTest::testTwoSeededGroupsStayApartWhenFewerThanHalfTheirSamplePairsLink`.

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending`
Expected: FAIL on the new tests

- [ ] **Step 3: Implement** (`pickSample` delegates to `TrendingRun::pickNewest`)

- [ ] **Step 4: Run the tests**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending`
Expected: PASS

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2906): links touching chosen entries and story groups seeded from stored stories"
```

---

### Task 5: The snapshot records the tick apart from the full build

**Files:**
- Create: `backend/migrations/Version20261213110000.php`
- Modify: `backend/src/Entity/TrendingSnapshot.php`, `backend/src/Repository/TrendingSnapshotRepository.php`, `backend/src/Service/Curation/Trending/Model/TrendingLastBuildsModel.php`, `backend/src/Service/Curation/Trending/TrendingStories.php`
- Create: `backend/src/Service/Curation/Trending/Model/TrendingTickReportModel.php`
- Test: `backend/tests/Repository/TrendingSnapshotRepositoryTest.php`, `backend/tests/Service/Curation/Trending/Model/TrendingLastBuildsModelTest.php`, `backend/tests/Service/Curation/Trending/TrendingStoriesTest.php`

**Interfaces:**
- Produces:
  - Columns `trending_snapshot.ticked_at` DATETIME NULL and `tick_duration_ms` INT NULL. SQLite adds them in place with `ALTER TABLE … ADD COLUMN`. The entity gets nullable fields.
  - `TrendingTickReportModel` (final readonly):
    - `__construct(int $userId, \DateTimeImmutable $tickedAt, int $arrivedCount, StoryMatchModel $match, int $durationMilliseconds, int $peakMemoryBytes)`
    - `toLogContext(): array{userId:int, tickedAt:string, arrived:int, kept:int, created:int, merged:int, durationMs:int, peakMemoryBytes:int}`
    - `static nothingArrived(int $userId, \DateTimeImmutable $tickedAt): self`
  - `TrendingSnapshotRepository::recordTick(TrendingTickReportModel $report): void` runs `UPDATE trending_snapshot SET ticked_at, tick_duration_ms WHERE user_id AND time_window = 'day'`. `recordSnapshot` (DELETE and INSERT) resets both to NULL, so a full build is the latest update again.
  - `TrendingLastBuildsModel`:
    - The constructor gains a trailing `array $tickedAtByWindow = []`.
    - `public const int TICK_SECONDS = 300;` and `public const int FIRST_TICK_ESTIMATE_MILLISECONDS = 2_000;`
    - `findUpdatedAt(TrendingWindow $window): ?\DateTimeImmutable` returns the later of builtAt and tickedAt. It is null while the window was never built.
    - `expectedTickMilliseconds(): int` returns the last tick's duration, or the estimate. The constructor gains `array $tickDurationMillisecondsByWindow = []` for this.
    - `computeNextBuildDueAt()` is the earliest of `findUpdatedAt(Day) + TICK_SECONDS` and `computeDueAt(Week)`. It stays null while any window was never built.
    - `expectedDurationMilliseconds()` keeps reading only full builds.
  - `TrendingStories::forReader` reports `findUpdatedAt($window)` as `builtAt`.

- [ ] **Step 1: Write the failing tests**

`TrendingLastBuildsModelTest`:
- `testTheLatestUpdateIsTheTickWhenItCameAfterTheBuild` (built 10:00, ticked 10:25 → 10:25)
- `testTheLatestUpdateIsTheBuildWhenNoTickFollowedIt`
- `testTheNextChangeIsDueOneTickAfterTheDaysLatestUpdate` (ticked 10:25, week built 09:00 → 10:30)
- `testATicksDurationNeverBecomesTheFullBuildsEstimate` (tick 800 ms, build 5 000 ms → `expectedDurationMilliseconds(Day) === 5000`, `expectedTickMilliseconds() === 800`)
- `testATickNeverMeasuredIsEstimatedAtTwoSeconds`

`TrendingSnapshotRepositoryTest`:
- `testARecordedTickIsReadBackApartFromTheBuild`
- `testAFullBuildClearsTheTick`

`TrendingStoriesTest`:
- `testThePageReportsTheTickAsItsBuildTime`

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending/Model/TrendingLastBuildsModelTest.php tests/Repository/TrendingSnapshotRepositoryTest.php tests/Service/Curation/Trending/TrendingStoriesTest.php`
Expected: FAIL

- [ ] **Step 3: Implement, including the migration** (same shape as Task 2's, `down()` drops both columns)

- [ ] **Step 4: Run the tests and verify the migration on both engines** (the same commands as Task 2 Step 4)

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2906): the snapshot records the day tick apart from the full build"
```

---

### Task 6: Placement writes a tick needs

**Files:**
- Modify: `backend/src/Repository/TrendingStoryHistoryRepository.php`
- Test: `backend/tests/Repository/TrendingStoryHistoryRepositoryTest.php`

**Interfaces:**
- Produces:
  - `findPlacedStories(StoryBuildModel $build): array<int, int>` becomes public and returns entry id => story id, cast to int.
  - `placeUnplaced(StoryBuildModel $build, array $storyIdByEntry): int` inserts placements only for entries the window does not place yet. It never moves or deletes one, and returns the count inserted.
  - `unplaceOutside(StoryBuildModel $build): int` deletes the window's placements whose entry's `effective_date < $build->since`. Drive it from the user's placements with a correlated `EXISTS` on `entry.id`, not a scan of `entry` by date.

- [ ] **Step 1: Write the failing tests**

- `testPlacingUnplacedEntriesLeavesPlacedOnesWhereTheyAre`: entry A is placed in story 1. `placeUnplaced` is called with `{A: 2, B: 2}`. A stays in 1, B goes to 2, and the return is 1.
- `testUnplacingOutsideRemovesOnlyEntriesOlderThanTheWindow`: one placement before since and one at since. Only the older one goes, and the return is 1.
- `testUnplacingOutsideLeavesOtherReadersAndTheWeekAlone`.

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Repository/TrendingStoryHistoryRepositoryTest.php`
Expected: FAIL

- [ ] **Step 3: Implement** (inserts through `BulkInsert` like `place`)

- [ ] **Step 4: Run the tests**

Run: the same command. Expected: PASS

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2906): placement writes that add without reshaping a window"
```

---

### Task 7: `StoryTickGrouping`: join, create and bridge-merge from arrived entries

**Files:**
- Create: `backend/src/Service/Curation/Trending/StoryTickGrouping.php`
- Test: `backend/tests/Service/Curation/Trending/StoryTickGroupingTest.php` (TestCase, runs from `TrendingRuns`)

**Interfaces:**
- Consumes: `StoryLinks::touching`, `StoryGroups::seed`, `TrendingRun::pickNewest`, `TrendingRun::buildStory`, `LinkedPairs::fromLinks`.
- Produces:
  - `StoryTickGrouping::__construct(StoryLinks $storyLinks)`
  - `StoryTickGrouping::group(TrendingRun $run, array $arrivedEntryIds, array $placedStoryByEntry): StoryMatchModel`
    - `$arrivedEntryIds` is a `list<int>`. `$placedStoryByEntry` is `array<int, int>`: the day window's placements, which the method restricts to the run's entries.
    - It returns assignments and merges with `split` = 0.

Algorithm (decided here; the code follows it):
1. `arrived` = `$arrivedEntryIds` minus entries already placed (**RF4**). If it is empty, return no assignments.
2. `arrivedLinks` = `storyLinks->touching($run, arrived)`.
3. Candidate stories = the placed stories of every endpoint of `arrivedLinks`. Samples = `pickNewest(placed members, 8)` per candidate. `sampleLinks` = `storyLinks->touching($run, union of samples)`. These are the "sample pairs scored on demand from the run".
4. `pairs = LinkedPairs::fromLinks([...arrivedLinks, ...sampleLinks])`. `groups = new StoryGroups($run, $pairs)`. Seed every candidate story's placed members. `usort(arrivedLinks, StoryLinkModel::compare(...))`, then `consider` each. This gives the same join and merge tests as a full build. Only links touching an arrived entry are considered.
5. Keep groups that hold an arrived entry and either hold a placed entry or span `TrendingWindow::MULTIPLE_SOURCES` feeds.
6. Per kept group, the stored stories are the distinct placed stories among its members, in ascending order. The survivor is the lowest id (the older story). Each other one becomes `new StoryMergeModel($survivor, $other)`. The assignment is `new StoryAssignmentModel($run->buildStory($members), $survivor ?? null, placed members of those stories)`.

- [ ] **Step 1: Write the failing tests**

All use headlines from `TrendingRuns` with effective dates inside the day gap.
- `testAnArrivedEntryJoinsTheStoredStoryItLinksToHalfOf`: story 7 places 1, 2 and 3, and arrived entry 4 links to 2 of them. The result is one assignment with storyId 7, `storedEntryIds` [1, 2, 3], `joining()` ids [4], and no merges.
- `testAnArrivedEntryLinkingToTooFewOfAStoryStartsNothingWithIt`: 4 links to 1 of 4 members.
- `testTwoArrivedEntriesFromTwoFeedsStartAStory`: the assignment has storyId null and members [4, 5].
- `testAnArrivedEntryLinkedToAnUnplacedEntryOfAnotherFeedStartsAStoryWithIt`.
- `testAnArrivedEntryBridgingTwoStoriesWhoseSamplesLinkMergesThemIntoTheOlder`: stories 7 (1, 2) and 9 (3, 4) are about the same event and every cross pair links. Arrived entry 5 links to all four. The result has merges `[StoryMergeModel(7, 9)]` and one assignment with storyId 7, `storedEntryIds` [1, 2, 3, 4] and joining [5].
- `testANearBridgeWhoseSamplesDoNotLinkJoinsOneStoryAndMergesNothing`: stories 7 and 9 are on different topics. Entry 5 links to both (it shares stems with each) but fewer than half the cross pairs link. The result has no merges and 5 joins the story it links to more strongly (the first link considered).
- `testAReanalysedEntryAlreadyPlacedStaysWhereItIs` (**RF4**): 3 is arrived and placed in 7, and links strongly to story 9's members. The result has no assignment that joins 3 and no merges.
- `testNothingArrivedChangesNothing`.

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending/StoryTickGroupingTest.php`
Expected: FAIL (class not found)

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run the tests**

Run: the same command. Expected: PASS

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2906): the tick joins, starts and bridge-merges stories from arrived entries"
```

---

### Task 8: `TrendingDayTick`: the locked, transactional tick

**Files:**
- Create: `backend/src/Service/Curation/Trending/TrendingDayTick.php`
- Modify: `backend/tests/Support/TrendingWiring.php` (adds `dayTick(...)`), `backend/tests/Service/Curation/Trending/TrendingContainerWiringTest.php`
- Test: `backend/tests/Service/Curation/Trending/TrendingDayTickTest.php` (DbTestCase, `MockClock`, `InMemoryStore` locks, the `TrendingSnapshotBuilderTest` style)

**Interfaces:**
- Consumes: Tasks 3, 5, 6, 7, plus `FallbackTitles::titled` and `TrendingStoryHistoryRepository::{storedInWindow, merge, saveAll}`.
- Produces:
  - `TrendingDayTick::__construct(TrendingGrouping $grouping, StoryTickGrouping $tickGrouping, FallbackTitles $fallbackTitles, TrendingStoryHistoryRepository $history, TrendingSnapshotRepository $snapshots, EntityManagerInterface $entityManager, NaiveUtcClock $clock, LockFactory $lockFactory)`
  - `TrendingDayTick::tick(int $userId): TrendingTickReportModel`
    - It throws `TrendingBuildBusyException` while the lock `TrendingSnapshotBuilder::LOCK_NAME . '-' . $userId` is held.
    - It returns `nothingArrived` and writes nothing when the day window was never built.

Flow:
1. Take the lock, start a `BuildStopwatch`, and set `$tickedAt` = now. `$lastUpdate = snapshots->lastBuilds($userId)->findUpdatedAt(Day)`.
2. `$build = StoryBuildModel::fromBuiltAt($userId, Day, $tickedAt)`, then `$run = grouping->collect($build)`, then `$arrived = $run->collectArrivedAfter($lastUpdate)`.
3. Call `tickGrouping->group($run, $arrived, history->findPlacedStories($build))`. Then call `fallbackTitles->titled($run, $match, history->storedInWindow($userId, $build->since), static fn ($assignment, StoredStoryModel $story): bool => $story->titled)`, the day policy's rule.
4. Refresh the lock (as the builder does). In `wrapInTransaction`: run every `history->merge`, then `saveAll`, then `placeUnplaced($build, $storyIdByEntry)`, then `unplaceOutside($build)`, then `snapshots->recordTick($report)`. Cleanup and `recordTick` run even when nothing arrived.

- [ ] **Step 1: Write the failing tests**

Each starts from a full day build through `TrendingWiring::rebuild` at 12:00. The tick runs at 12:05.
- `testAnArticleArrivingAfterTheBuildJoinsItsStoryAndIsPlacedInTheDay`: the member row has `joined_at` = 12:05 and there is a day placement. The story id is unchanged and the week placement is untouched.
- `testTwoArrivingArticlesFromTwoFeedsBecomeANewStoryWithAFallbackTitle`: `fallback_title` is not null, and both are placed in the day window.
- `testAnArticleBridgingTwoStoriesMergesThemIntoTheOlder`: the younger story row is gone. Its follow moves to the survivor, and the survivor's `llm_title_member_count` is 0.
- `testANearBridgeMergesNothing`.
- `testATickRightAfterABuildWithNothingNewChangesNoStory` (**RF3**): `arrivedCount` is 0, member and placement row counts are unchanged, and `ticked_at` is recorded.
- `testADayPlacementWhoseEntryLeftTheWindowIsRemoved`.
- `testTheTickIsRecordedAndMovesTheLatestUpdate`: `findUpdatedAt(Day)` = 12:05 and `findBuiltAt(Day)` = 12:00.
- `testATickWhileABuildHoldsTheLockThrowsBusyAndWritesNothing`.
- `testAWindowNeverBuiltIsLeftToTheFullBuild`.

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending/TrendingDayTickTest.php`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run the tests**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending/TrendingDayTickTest.php tests/Service/Curation/Trending/TrendingContainerWiringTest.php`
Expected: PASS

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2906): a day tick that adds new entries to the stored stories"
```

---

### Task 9: Scheduling: ticks in the sweep, and rarer full builds

**Files:**
- Create: `backend/src/Service/Curation/Trending/Model/DueTrendingWorkModel.php`
- Modify: `backend/src/Service/Curation/Trending/TrendingRebuild.php`, `backend/src/Enum/TrendingWindow.php`, `backend/src/Service/Curation/Trending/Model/TrendingRebuildReportModel.php`, `backend/tests/Support/TrendingWiring.php`, `backend/tests/Performance/Scenario/BackgroundSweepScenarioTest.php`
- Test: `backend/tests/Service/Curation/Trending/TrendingRebuildTest.php`, `backend/tests/Enum/TrendingWindowTest.php`, `backend/tests/Service/Curation/Trending/Model/TrendingRebuildReportModelTest.php` (create if missing)

**Interfaces:**
- Consumes: `TrendingDayTick::tick`, `TrendingLastBuildsModel::{findUpdatedAt, expectedTickMilliseconds}`.
- Produces:
  - `TrendingWindow::rebuildIntervalSeconds()`: Day 3600, Week 10 800.
  - `DueTrendingWorkModel(array $ticks, array $builds)`, both `list<DueTrendingBuildModel>`. Ticks always have window Day.
  - `TrendingRebuild::__construct` gains `TrendingDayTick $dayTick`.
  - A tick is due for a reader when:
    - the day window was built,
    - the day full build is not due, and
    - `entries->hasEntriesCreatedAfter($userId, $lastBuilds->findUpdatedAt(Day))`.
  - One pass over the readers builds both lists. Ticks run first, then full builds stalest first.
  - `rebuildDueWhere(\Closure $mayStart)` takes `\Closure(int $expectedMilliseconds): bool`:
    - builds pass `expectedDurationMilliseconds($window)`;
    - ticks pass `expectedTickMilliseconds()`.
  - A busy or retryable tick is skipped and logged like a busy build.
  - `TrendingRebuildReportModel::__construct(array $builds, array $ticks = [])` takes `list<TrendingTickReportModel>` as `$ticks`. `toLogContext()` gains `'ticks' => list of tick contexts`.

- [ ] **Step 1: Write the failing tests**

`TrendingWindowTest`: day `3_600`, week `10_800`.

`TrendingRebuildTest` (update the interval-based tests to the new values):
- `testADayWithNewsButNoDueBuildIsTicked`: built at 12:00, entry created at 12:03, sweep at 12:05. The report has one tick and no builds.
- `testADayWithoutNewsSinceItsLastTickIsLeftAlone`: ticked at 12:05, no newer entry, sweep at 12:10. Nothing runs.
- `testADueFullDayBuildReplacesTheTick`: built at 11:00, sweep at 12:00 with news. One day build and no tick.
- `testTicksRunBeforeFullBuildsInASweep`.
- `testBeforeADeadlineATickStartsOnItsOwnLastDurationNotTheBuilds`: the tick took 800 ms and the build 5 000 ms, with 1 s left. The tick runs and the build waits.
- `testABusyTickLeavesTheReaderDueAndTheNextOneStillRuns`.

`TrendingRebuildReportModelTest`:
- `testTheLogContextListsTheTicks`

`BackgroundSweepScenarioTest` (perf): seed a day snapshot and three later entries, then run `rebuildDue()` so a tick runs. Pin `trending_entry_analysis` read by `PRIMARY` from the window query, and the `unplaceOutside` delete reading `trending_story_placement` by `PRIMARY`. It runs in the pre-PR `composer perf`, not per task.

- [ ] **Step 2: Run them and confirm they fail**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending/TrendingRebuildTest.php tests/Enum/TrendingWindowTest.php`
Expected: FAIL

- [ ] **Step 3: Implement**

- [ ] **Step 4: Run the tests and the touched callers**

Run: `cd backend && php bin/phpunit tests/Service/Curation/Trending tests/Service/Operations tests/Command/TrendingRebuildCommandTest.php tests/Enum/TrendingWindowTest.php`
Expected: PASS (`MaintenanceTickTest` and `RebuildDueTrendingStories` included)

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2906): sweeps tick the day window and rebuild hourly and three-hourly"
```

---

## Notes on calls the spec left open, or where the code argued otherwise

- **Payload = canonical words with their `stemWordAndParts` output, before the seed drop.** `HeadlineWindow` replays seeds and compounds through its existing `assignStemIds`, so "stored equals fresh" holds by construction. Within one window the first-seen word still wins.
- **The input hash also covers the card URL.** `StoryLinkRule::namesAStory` reads it to decide whether the card counts.
- **The store is read through a LEFT JOIN in the window query**, not a separate IN-list load. That keeps it one read and one chunked stream, with no extra memory.
- **`analysed_at` = the build's `builtAt`**, so a reader's own build never makes its analyses "new" for its next tick.
- **The tick reuses `StoryGroups`** (seeded, the same `consider`), so the join and merge tests are the full build's code. Merge sample pairs come from `StoryLinks::touching` over the candidate stories' 8-newest samples. The survivor is the lowest story id.
- **A tick is triggered by new `created_at` only.** A late link card on its own waits for the next tick that new entries trigger (every 5 minutes in practice), where it counts as arrived.
- **Tick bookkeeping uses snapshot columns, not a second row kind.** `nextBuildDueAt` for the day is the latest update + 300 s.
