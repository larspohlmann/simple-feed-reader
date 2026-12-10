# Backup lines through the Serializer Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every backup line kind read and write through Symfony's Serializer instead of `LineField` and hand-built arrays, with schema v3 output byte-identical.

**Architecture:** A marker `BackupLineInterface` carries a `#[DiscriminatorMap]` on `kind`; one `BackupLineSerializer` service formats and parses those lines and is the single place that turns Serializer exceptions into `InvalidBackupException`. Read-only policy (refusals, trimming, dropping) stays on the line behind a restore-gate interface. `AccountLine` and `EntryLine` go through custom normalizers that carry their current read and write code.

**Tech Stack:** PHP 8.5, Symfony 8.1 Serializer (`ObjectNormalizer`, `DateTimeNormalizer`, `BackedEnumNormalizer`), PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-10-2812-backup-lines-serializer-design.md`

## Global Constraints

- Schema v3 output byte-identical: key order, nulls written, ATOM dates in UTC, `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE` via `BackupLineFormat::encode()`.
- Reading as strict as `LineField`: no juggling (`"1"` is not an int), missing required field fails, missing nullable is `null`, absent defaulted field takes its default.
- `BackupSchema::VERSION` stays 3. No fixture under `tests/Fixtures/backup/` changes.
- `AccountLine` and `EntryLine` read and write through `AccountLineNormalizer`/`EntryLineNormalizer`, whose bodies are today's `fromLine()`/`toBackupLine()` (Lars: "we want to unify the approaches").
- `parseLine()` denormalizes to the **concrete** class resolved from `kind` via `ClassDiscriminatorResolverInterface`: denormalizing to the interface builds the class directly and never reaches a custom normalizer (probed).
- Message wording kept: `Field "<path>" is missing or not a <string|integer|boolean|…>.`, `Field "<path>" is not a valid date.`, `Field "<name>" is missing.`
- House rules from CLAUDE.md apply: `final readonly`, verb-first names, no comments unless a reader would get it wrong, PHPMD-clean touched files, `ServiceRoleRule` decides folders.
- Gate cadence: per task run only the tests named in the task plus `composer cs`/`composer stan` on changed files. Foreground commands only; no background shells, no `sleep`/`until` loops.

## Review Focus

1. A nullable date or enum present but `null` (e.g. `markedReadUntil: null`, `language: null`) must read as `null`, not fail — Task 1 golden variants and Task 2 serializer test.
2. A date with a non-UTC offset (`+02:00`) must read as the same instant in UTC and write back as `+00:00` — Task 2.
3. A tag/subscription line from a file older than Your stream (no `includeInYourStream`) must copy `includeInForYou`, including `false` — Task 4.
4. An unknown feed `language` string must read as `null`, not refuse the file — Task 5.
5. An `entryState` line with no `labels` key must read as `[]`; a non-string label must refuse with `Field "labels[…]"…` — Task 5.

---

### Task 1: Golden bytes for every line kind

**Files:**
- Create: `backend/tests/Service/Operations/Backup/Dto/BackupLineGoldenTest.php`

**Interfaces:**
- Produces: data provider `lines(): iterable<string, array{object, string}>` — a constructed line and its exact JSON. Task 6 swaps the call from `->toBackupLine()` to `BackupLineSerializer::formatLine()`.

- [ ] **Step 1: Write the test** — one `#[DataProvider('lines')]` test `testTheLineWritesTheseExactBytes(object $line, string $expected)` asserting `assertSame($expected, $line->toBackupLine())`. Lines are built with their constructors and fixed values (instants as `new \DateTimeImmutable('2026-03-04T05:06:07+02:00')` so UTC conversion is pinned). Cases, each named:
  - `header foundation` (parts 3, totals 10/4), `header entry part` (parts/totals null, sourceUrl/sourceEmail null)
  - `footer` from `FooterLine::fromCounts([BackupSchema::KIND_TAG => 2])`
  - `tag with parent, inclusions mixed` (forYou false, yourStream true, others mixed), `tag top level, color/icon null`
  - `label styled`, `label unstyled`
  - `saved search`
  - `feed with language`, `feed all optionals null`
  - `subscription with tags and markedReadUntil`, `subscription no tags, markedReadUntil null, customTitle null`
  - `entry state all dates set, two labels`, `entry state all dates null, no labels`
  - `entry share`
  - `account full` (every reading enum non-default, hidden share targets, directory scope, networks per surface, two muted terms), `account defaults`
  - `entry full` (quote with nested quote and link card, link cards, origin, chapters, categories, language, renditions, media), `entry minimal` (every optional null or empty)
- [ ] **Step 2: Fill the expected strings from the current code** — run once with an empty expected, copy the actual bytes from the failure diff, then confirm by reading each against the class's `toBackupLine()` key list.
- [ ] **Step 3: Run** `php bin/phpunit tests/Service/Operations/Backup/Dto/BackupLineGoldenTest.php` — Expected: all PASS on unchanged code.
- [ ] **Step 4: Commit** `test(#2812): pin the bytes of every plain backup line kind`

### Task 2: `BackupLineSerializer`, saved search and entry share

**Files:**
- Create: `backend/src/Service/Operations/Backup/BackupLineSerializer.php`
- Create: `BackupLineInterface` in the folder `ServiceRoleRule` names (expected `src/Service/Operations/Backup/Dto/BackupLine/BackupLineInterface.php`, moving the implementing line classes in with it as later tasks convert them — follow the rule's message)
- Modify: `Dto/SavedSearchLine.php`, `Dto/EntryShareLine.php`, `BackupReader.php`, `AccountBackupExporter.php`, `Pass/BackupPartWalk.php`, `Factory/BackupPartWalkFactory.php`
- Test: `backend/tests/Service/Operations/Backup/BackupLineSerializerTest.php` (KernelTestCase, service from the container), `Dto/SavedSearchLineTest.php`, `Dto/EntryShareLineTest.php`, `BackupReaderTest.php`

**Interfaces:**
- Produces:
  - `interface BackupLineInterface` — empty, `#[DiscriminatorMap(typeProperty: 'kind', mapping: [BackupSchema::KIND_SAVED_SEARCH => SavedSearchLine::class, BackupSchema::KIND_ENTRY_SHARE => EntryShareLine::class])]`; later tasks add their kinds.
  - `interface RestoreGateInterface { public function requireRestorable(): static; }` (`#[\NoDiscard]` on implementations), same folder rules.
  - `final readonly class BackupLineSerializer(SerializerInterface&NormalizerInterface&DenormalizerInterface $serializer)`:
    - `formatLine(BackupLineInterface $line): string`
    - `parseLine(array $decoded): BackupLineInterface` — `@param array<string, mixed> $decoded`; `@throws InvalidBackupException`; resolves the class with `ClassDiscriminatorResolverInterface::getMappingForClass(BackupLineInterface::class)->getClassForType($kind)` (an unknown kind refuses), then `denormalize($decoded, $class, null, $context)`; an `InvalidBackupException` thrown inside passes through unchanged
  - The constructor takes `ClassDiscriminatorResolverInterface $discriminators` as its second collaborator.
  - `BackupReader::__construct(BackupLineSerializer $lines, int $maxInflatedBytes = self::MAX_INFLATED_BYTES)`; `BackupPartWalk` and `BackupPartWalkFactory` gain `BackupLineSerializer $lines`.
- Context both ways: `DateTimeNormalizer::FORMAT_KEY => \DateTimeInterface::ATOM`, `TIMEZONE_KEY => 'UTC'`, `FORCE_TIMEZONE_KEY => true`; parse adds `BackedEnumNormalizer::ALLOW_INVALID_VALUES => true`. `parseLine` calls `requireRestorable()` when the line implements `RestoreGateInterface`.

- [ ] **Step 1: Write failing `BackupLineSerializerTest`** (saved search and entry share as subjects):
  - `testItParsesASavedSearchLine` — `{"kind":"savedSearch","term":"t","wholeWord":true,"phrase":false,"position":2}` → `assertEquals(new SavedSearchLine('t', true, false, 2), …)`
  - `testItReadsAnOffsetDateAsUtc` — entry share `sharedAt` `2026-03-04T05:06:07+02:00` → `format(ATOM) === '2026-03-04T03:06:07+00:00'`
  - `testItRefusesAStringForAnInteger` — `position: "2"` → `InvalidBackupException`, message `Field "position" is missing or not a integer.` adjusted to the article the builder picks; pin the exact string
  - `testItRefusesAMissingField` — no `term` → message `Field "term" is missing.`
  - `testItRefusesAnEmptyDate` — `sharedAt: ""` → `Field "sharedAt" is not a valid date.`
  - `testItRefusesAnUnknownKind` — `kind: "bogus"` → `InvalidBackupException`
  - `testItWritesASavedSearchLine` — `formatLine(new SavedSearchLine('climate', true, false, 4))` same bytes as the golden case
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Operations/Backup/BackupLineSerializerTest.php` — Expected: FAIL, class not found.
- [ ] **Step 3: Implement** the two interfaces and `BackupLineSerializer`; convert `SavedSearchLine` and `EntryShareLine` (implement the interface, drop `fromLine()`/`toBackupLine()`); route their kinds in `BackupReader::toDto()` to `parseLine()` and their writes in `BackupPartWalk`/`AccountBackupExporter` to `formatLine()`; inject through the factory. `new BackupReader()` in tests becomes `new BackupReader(self::lines())` with the container's service (or the test becomes a KernelTestCase).
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Operations/Backup` — Expected: PASS, golden test included.
- [ ] **Step 5: Commit** `refactor(#2812): saved search and entry share lines through the serializer`

### Task 3: Header, totals and footer

**Files:**
- Modify: `Dto/BackupHeader.php`, `Dto/BackupTotals.php`, `Dto/FooterLine.php`, `BackupReader.php`, `AccountBackupExporter.php`, `Pass/BackupPartWalk.php`, `BackupLineInterface` mapping
- Test: `Dto/BackupHeaderTest.php`, `Dto/FooterLineTest.php`, `BackupLineSerializerTest.php`, `BackupReaderTest.php`

**Interfaces:**
- Consumes: `BackupLineSerializer` (Task 2).
- Produces: `BackupHeader` and `FooterLine` implement `BackupLineInterface`; `BackupHeader::isFoundation()` carries `#[Ignore]`; `BackupTotals::fromHeaderLine()`, `toBackupFields()`, `BackupHeader::fromLine()`, `FooterLine::fromLine()`, all `toBackupLine()` go. `FooterLine::$counts` is `array<string, int>`. The reader parses header and footer through `parseLine()` and asserts the result type (`BackupHeader`/`FooterLine`) before use.

- [ ] **Step 1: Write failing tests** in `BackupLineSerializerTest`:
  - `testItParsesAFoundationHeaderWithTotals` — totals `{"entries":10,"entryStates":4}` → `assertEquals(new BackupTotals(10, 4), $header->totals)`
  - `testItParsesAnEntryPartHeaderWithoutTotals` — `totals: null`, `parts: null` → both null
  - `testItRefusesANonIntegerFooterCount` — `counts: {"tag":"3"}` → `InvalidBackupException` naming `counts[tag]`
  - `testItDoesNotWriteIsFoundation` — formatted header contains no `foundation` key (covered by golden bytes too)
- [ ] **Step 2: Run** them — Expected: FAIL (kinds not mapped).
- [ ] **Step 3: Implement**; keep `requireCoherent()` and the reader's `assertKnownSchemaVersion()` order (version checked on the raw array before parsing).
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Operations/Backup` — Expected: PASS.
- [ ] **Step 5: Commit** `refactor(#2812): header and footer lines through the serializer`

### Task 4: Tag and subscription lines, inclusions as constructor fields

**Files:**
- Modify: `Dto/TagLine.php`, `Dto/SubscriptionLine.php`, `Dto/SubscriptionTagReference.php`, `Factory/RestoredFoundationFactory.php`, `BackupReader.php`, `AccountBackupExporter.php`
- Delete: `Support/BackupInclusions.php`
- Test: `Dto/TagLineTest.php`, `Dto/SubscriptionLineTest.php`, `BackupReaderTest.php:166`, `BackupLineSerializerTest.php`

**Interfaces:**
- Produces:
  - `TagLine(string $name, ?string $color, ?string $icon, int $position, ?string $parent = null, bool $includeInAllItems = true, bool $includeInForYou = true, bool $includeInSavedSearches = true, bool $includeInTrending = true, ?bool $includeInYourStream = null)`; the last is not promoted: `public bool $includeInYourStream` is assigned `$includeInYourStream ?? $includeInForYou`.
  - `SubscriptionLine(string $feedUrl, ?string $customTitle, int $position, ?\DateTimeImmutable $markedReadUntil, \DateTimeImmutable $createdAt, list<SubscriptionTagReference> $tags, <same five includeIn… parameters>)`.
  - Both: `inclusions(): InclusionSwitches` (consumers `RestoredFoundationFactory`, tests switch from `->inclusions` to `->inclusions()`); `fromTag()`/`fromSubscription()` keep their signatures and spread the switches into the five booleans.
  - `SubscriptionTagReference` loses `fromLine()` and `toBackupFields()`.

- [ ] **Step 1: Write failing tests** in `BackupLineSerializerTest`:
  - `testAnOldTagLineSeedsYourStreamFromForYou` — no `includeInYourStream`, `includeInForYou: false` → `inclusions()->isIncludedIn(InclusionSurface::YourStream)` false
  - `testAnOldSubscriptionLineIncludesEverywhere` — none of the five keys → every surface true
  - `testItRefusesATagReferenceWithAStringPosition` — `tags: [{"name":"a","position":"1"}]` → message names `tags[0].position`
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement**; keep wire order (golden test).
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Operations/Backup` — Expected: PASS.
- [ ] **Step 5: Commit** `refactor(#2812): tag and subscription lines through the serializer`

### Task 5: Feed, label and entry-state lines behind restore gates

**Files:**
- Modify: `Dto/FeedLine.php`, `Dto/LabelLine.php`, `Dto/EntryStateLine.php`, `Pass/RestoreLoadPass.php:199`, `BackupReader.php`, `AccountBackupExporter.php`, `Pass/BackupPartWalk.php`
- Test: `Dto/FeedLineTest.php`, `Dto/LabelLineTest.php`, `Dto/EntryStateLineTest.php`, `BackupLineSerializerTest.php`, `SavedFeedBackupTest.php`

**Interfaces:**
- Consumes: `RestoreGateInterface::requireRestorable(): static` (Task 2).
- Produces:
  - `FeedLine` (constructor unchanged, `?FeedLanguage $language`) implements both interfaces; `requireRestorable()` runs `PrivateFeedRefusal::throwIfPrivateFeed()`, `SavedFeedRefusal::throwIfMixedFeed()` and returns a copy with `language` null unless `SourceFormat::carriesFeedLanguage($this->sourceFormat)`.
  - `LabelLine(string $name, int $position, ?string $color, ?string $icon)`, `style(): LabelStyle`; `requireRestorable()` trims the name and refuses empty or over `Label::NAME_MAX_LENGTH` with the current message.
  - `EntryStateLine` constructor unchanged with `list<string> $labels = []`; `requireRestorable()` trims and drops empty/over-long names.
  - `RestoreLoadPass` reads `$line->style()`.

- [ ] **Step 1: Write failing tests** in `BackupLineSerializerTest`:
  - `testAnUnknownFeedLanguageReadsAsNull` — `language: "xx"` on an RSS feed → `null`
  - `testALanguageOnAFormatThatCarriesNoneIsDropped` — use a source format where `carriesFeedLanguage()` is false
  - `testAPrivateSocialFeedIsRefused` — the URL/format `PrivateFeedRefusal` refuses → `InvalidBackupException` with its message
  - `testALabelNameIsTrimmed` / `testABlankLabelNameIsRefused`
  - `testAnEntryStateWithoutLabelsReadsEmpty`, `testAnEntryStateDropsBlankAndOverlongLabelNames`, `testANonStringLabelIsRefused` (message names `labels[1]`)
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Operations/Backup` — Expected: PASS.
- [ ] **Step 5: Commit** `refactor(#2812): feed, label and entry state lines through the serializer`

### Task 6: Account line through `AccountLineNormalizer`

**Files:**
- Create: `AccountLineNormalizer` where `ServiceRoleRule` puts it (expected module root `src/Service/Operations/Backup/AccountLineNormalizer.php`)
- Modify: `Dto/AccountLine.php`, `Model/ReadingSettingsLineModel.php`, `AccountLineSource.php`, `BackupReader.php`, `BackupLineInterface` mapping
- Test: `Dto/AccountLineTest.php`, `AccountLineSourceTest.php`, `BackupLineSerializerTest.php`

**Interfaces:**
- Produces: `final readonly class AccountLineNormalizer implements NormalizerInterface, DenormalizerInterface`
  - `normalize(mixed $data, ?string $format = null, array $context = []): array` — today's `toBackupLine()` array, `kind` first
  - `denormalize(mixed $data, string $type, ?string $format = null, array $context = []): AccountLine` — today's `fromLine()`; a non-array `$data` throws `InvalidBackupException`
  - `supportsNormalization()` / `supportsDenormalization()` true only for `AccountLine`; `getSupportedTypes(): [AccountLine::class => true]`
  - `ReadingSettingsLineModel::fromLine()` moves in as a private helper; `fromSettings()` stays.
  - `AccountLineSource::buildAccountLine()` returns `formatLine(...)`.

- [ ] **Step 1: Write failing tests** — move every read-side case of `AccountLineTest` to `BackupLineSerializerTest` (`parseLine` on the same arrays, same assertions), plus `testAnAccountLineReachesItsNormalizer`: a line whose muted terms repeat reads deduplicated (only the custom code does that).
- [ ] **Step 2: Run** — Expected: FAIL (`account` not mapped).
- [ ] **Step 3: Implement**; `AccountLine` loses `fromLine()`/`toBackupLine()` and the `EXCLUDED_NETWORKS_KEYS` constant moves to the normalizer.
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Operations/Backup` — Expected: PASS, golden `account` cases unchanged.
- [ ] **Step 5: Commit** `refactor(#2812): account line through its own normalizer`

### Task 7: Entry line through `EntryLineNormalizer`

**Files:**
- Create: `EntryLineNormalizer` where `ServiceRoleRule` puts it (expected `src/Service/Operations/Backup/EntryLineNormalizer.php`)
- Modify: `Dto/EntryLine.php`, `BackupReader.php`, `Pass/BackupPartWalk.php`, `BackupLineInterface` mapping
- Test: `Dto/EntryLineTest.php`, `EntryMediaBackupRoundTripTest.php`, `CanonicalItemRestoreTest.php`, `BackupLineSerializerTest.php`

**Interfaces:**
- Produces: `final readonly class EntryLineNormalizer implements NormalizerInterface, DenormalizerInterface`, same shape as Task 6 for `EntryLine`. `EntryLine` keeps its constructor, `fromEntry()` and `withContentHtml()`; `fromLine()`, `toBackupLine()` and the private parse/field helpers move to the normalizer.

- [ ] **Step 1: Write failing tests** — move every read-side case of `EntryLineTest` to `BackupLineSerializerTest` (`parseLine`, same assertions), plus `testAnEntryLineReachesItsNormalizer`: a `url` with a tracking parameter reads stripped.
- [ ] **Step 2: Run** — Expected: FAIL (`entry` not mapped).
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Operations/Backup` — Expected: PASS, golden `entry` cases unchanged.
- [ ] **Step 5: Commit** `refactor(#2812): entry line through its own normalizer`

### Task 8: Golden test on the serializer, `LineField` trimmed

**Files:**
- Modify: `tests/Service/Operations/Backup/Dto/BackupLineGoldenTest.php`, `Support/LineField.php`, `Support/LineFieldWithDefault.php`, the `Dto/*LineTest` files still calling a removed method
- Modify: `docs/superpowers/specs/2026-12-10-2812-backup-lines-serializer-design.md` Tests section only if the golden test's shape differs from what it says

**Interfaces:**
- Consumes: everything above.

- [ ] **Step 1:** Switch `BackupLineGoldenTest` to `BackupLineSerializer::formatLine()` from the container; expected strings unchanged.
- [ ] **Step 2:** `BackupReader::toDto()` is one `parseLine()` call with no `match`; delete every `LineField`/`LineFieldWithDefault` method with no remaining caller (`grep -rn "LineField::" src tests`).
- [ ] **Step 3: Run** `php bin/phpunit tests/Service/Operations/Backup`, `composer cs`, `composer stan` — Expected: PASS, no errors.
- [ ] **Step 4: Commit** `refactor(#2812): golden bytes through the serializer, unused line fields gone`
