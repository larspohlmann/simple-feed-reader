# Backup lines through the Serializer (#2812)

## Intent

The backup line DTOs in `Service/Operations/Backup/Dto` read every field through `LineField::` and write every line
as a hand-built array. Symfony's Serializer is installed (8.1, with `symfony/type-info` and the phpDocumentor
extractors) and does both from the constructor types. Every line kind moves onto it, so a backup line is read and
written one way: the plain kinds through `ObjectNormalizer`, the two whose reading is bespoke policy through a
custom normalizer each.

**Goals:** less hand-written mapping; one place that turns a parse failure into `InvalidBackupException`.
**Non-goals:** no schema change; `BackupSchema::VERSION` stays 3; no change to what a restore accepts, drops or
refuses.
**Anti-goals:** a backup written by this branch differs in one byte from one written by `develop`; a file `develop`
restores is refused, or a file it refuses is restored.

## Constraints

- Schema v3 output stays byte-identical: key order, nulls written, ATOM dates in UTC, `JSON_UNESCAPED_SLASHES |
  JSON_UNESCAPED_UNICODE` (`BackupLineFormat::encode` keeps writing the JSON).
- Reading stays as strict as `LineField`: no type juggling (`"1"` is not an int), a missing required field fails,
  a missing nullable field is `null`, a field a pre-existing file lacks takes its documented default.
- `AccountLine` and `EntryLine` get custom normalizers (Lars, 2026-12-10: "we want to unify the approaches"). Their
  reading is bespoke policy (`EXCLUDED_NETWORKS_KEYS`, muted-term dedup, quote and link-card gates, URL clamps,
  lenient categories) that moves into the normalizer unchanged; the gain is one entry point, not fewer lines.

## Probe results (Symfony 8.1.11, run against `vendor/`)

- `#[DiscriminatorMap(typeProperty: 'kind', …)]` on an interface writes `kind` as the **first** key, then the
  constructor's properties in order; an unknown `kind` throws `NotNormalizableValueException` with path `kind`.
- Without a format, `denormalize()` enforces types strictly: `"1"` for an `int`, `5` in a `list<string>`, `"3"` in
  an `array<string, int>` all throw `NotNormalizableValueException`, with `getPath()` naming the field
  (`tags[0].position`, `labels[1]`, `counts[tag]`).
- A missing nullable constructor parameter becomes `null`; a missing required one throws
  `MissingConstructorArgumentsException` (`getMissingConstructorArguments()`); a missing parameter with a default
  takes the default; extra keys are ignored.
- `DateTimeNormalizer` with `TIMEZONE_KEY => 'UTC'` and `FORCE_TIMEZONE_KEY => true` reads any offset into UTC and
  writes `Y-m-d\TH:i:sP` in UTC (identical to `BackupLineFormat::date`); `''` throws.
- `denormalize($data, BackupLineInterface::class)` resolves the class from `kind` and builds it itself, **without**
  asking the chain: a custom normalizer for that class is never reached. `denormalize($data, $concreteClass)` reaches
  it. So `parseLine()` resolves the class first, through the container's `ClassDiscriminatorResolverInterface`.
- `ObjectNormalizer` writes every public property **and** every `is*`/`has*`/`get*`/`can*` method:
  `BackupHeader::isFoundation()` needs `#[Ignore]`.

## Approaches

1. **Serializer for the nine plain line kinds, Account and Entry keep their code.** Most of the line count drops,
   but a line is then read and written two ways.
2. **All eleven through the Serializer, with custom normalizers for Account and Entry** *(chosen by Lars: one
   approach for every line)*. The two normalizers carry the old `fromLine()`/`toBackupLine()` bodies; callers see
   only `formatLine()`/`parseLine()`.
3. **Serializer on the write side only.** Smallest risk, but reading is where the 97 `LineField::` calls are; it
   saves almost nothing.

## Design

- **`BackupLineInterface`** (empty marker) carries `#[DiscriminatorMap(typeProperty: 'kind', mapping: [...])]` with
  all eleven `BackupSchema::KIND_*` line kinds. Every line class implements it; its folder follows
  `ServiceRoleRule` (an interface sits in a folder named after it with its same-module implementations).
- **`BackupLineSerializer`** (`final readonly`, module root) wraps the container's `SerializerInterface`:
  - `formatLine(BackupLineInterface $line): string` — normalizes with the UTC/ATOM date context and hands the
    array to `BackupLineFormat::encode()`.
  - `parseLine(array $decoded): BackupLineInterface` — resolves the concrete class for `kind` through
    `ClassDiscriminatorResolverInterface`, denormalizes to that class with the same context and
    `BackedEnumNormalizer::ALLOW_INVALID_VALUES` (an unknown nullable enum reads as `null`, as `tryFrom` did), then
    applies the line's restore gate (below). It is the one place that translates
    `NotNormalizableValueException` and `MissingConstructorArgumentsException` into `InvalidBackupException`,
    keeping the `LineField` wording: `Field "<path>" is missing or not a <type>.`, `Field "<path>" is not a valid
    date.`, `Field "<name>" is missing.`, and the reader's unknown-kind message for path `kind`.
- **Restore gates.** What a restore does beyond typing stays on the line, run only on the read path by
  `parseLine()` through a small interface (`requireRestorable(): static`, `#[\NoDiscard]`):
  - `FeedLine` — `PrivateFeedRefusal`, `SavedFeedRefusal`, and the language kept only when
    `SourceFormat::carriesFeedLanguage()`.
  - `LabelLine` — name trimmed, 1..`Label::NAME_MAX_LENGTH` characters or refuse.
  - `EntryStateLine` — label names trimmed, empty or over-long names dropped.
- **Flattened wire fields become constructor parameters.** `LabelLine` takes `color`/`icon` and exposes
  `style(): LabelStyle`; `TagLine` and `SubscriptionLine` take the five `includeIn…` booleans (defaults `true`,
  `includeInYourStream` defaulting to `includeInForYou` when absent) and expose `inclusions(): InclusionSwitches`;
  `BackupInclusions` goes. Constructor parameter order is the wire key order.
- **`AccountLineNormalizer` and `EntryLineNormalizer`** implement `NormalizerInterface` and `DenormalizerInterface`
  for their one class (`getSupportedTypes()` returns only it), autoconfigured into the Serializer. `normalize()`
  returns today's `toBackupLine()` array, `kind` first; `denormalize()` is today's `fromLine()`, its private helpers
  moving with it. `ReadingSettingsLineModel::fromLine()` moves into `AccountLineNormalizer` too. The
  `InvalidBackupException`s they throw pass through `parseLine()` untouched. `AccountLine` and `EntryLine` lose
  `fromLine()`/`toBackupLine()`; `EntryLine::withContentHtml()` and `fromEntry()` stay.
- **Callers.** `BackupReader::toDto()` becomes one `parseLine()` call; `BackupHeader::fromLine` and
  `FooterLine::fromLine` go. `AccountBackupExporter`, `AccountLineSource` and `BackupPartWalk` (through
  `BackupPartWalkFactory`) write every line through `formatLine()`. The named constructors from entities
  (`fromTag()`, `fromSubscription()`, …) stay.
- **`LineField`/`LineFieldWithDefault`** shrink to what the two normalizers and the reader still call; methods
  nothing calls go.

## Tests

- **Golden bytes first**, before any production change: `BackupLineGoldenTest` builds every serializer-bound
  line kind with fixed values (account and entry lines included, both header shapes, nullable dates set and unset, a non-UTC offset, tags with
  parents, mixed inclusions, a label with and without style, an entry state with labels) and pins the exact bytes
  today's `toBackupLine()` writes. A whole-export fixture is not deterministic (`backupId` is random); line-level
  bytes are, and the reader-side golden corpus already exists. The test stays as the guard, switched to
  `formatLine()` at the end.
- The existing `Dto/*LineTest` keep their read-side assertions, now through `BackupLineSerializer` from the
  container; each loses only what tested `LineField` mechanics the Serializer now owns.
- `BackupLineSerializerTest`: one case per translated exception (wrong type, nested path, missing field, bad date,
  unknown kind), strictness (`"1"` for an int refused), missing nullable reads `null`, defaults for absent
  `includeInYourStream` and `labels`.
- `GoldenBackupRestoreTest` and `BackupReaderTest` stay green unchanged.

## Left to the builder

- Exact exception-message mapping from Serializer type names to the `LineField` words (`int` → `integer`).
- Whether the restore-gate interface and `BackupLineInterface` share a folder, as `ServiceRoleRule` decides.
- Where the two normalizers sit, as `ServiceRoleRule` decides.
- Whether the read-side `#[Ignore]`s and context live as attributes or in the serializer's context.

## As built

- R4/R5: `BackupLineSerializer` reads dates loosely (UTC forced, an offset-less date is UTC) and writes ATOM in UTC.
- R6: `BackupPartBuffer` is the entry-part writer; no new class was added for `BackupPartWalk`'s parameter count.
- R7: the five `includeIn…` wire keys fold into one `InclusionSwitches` value; `InclusionSwitchWire` folds and flattens them.
- R8/R9: each kind's raw-wire quirks live in a static `resolveWire()` on its line class, dispatched by name from one `match`.
- R10: the normalizers' type guards throw `LogicException`.
- Refusal wording drifted, every refusal kept: a missing nested field names only its leaf, list paths read `labels[1]`, and a non-object `counts` is "not an array".

## Framework check

**Installed:** `symfony/serializer` 8.1 with `ObjectNormalizer`, `BackedEnumNormalizer`, `DateTimeNormalizer`,
`#[DiscriminatorMap]` and constructor-default handling — using it for every line kind, with a custom normalizer for the account and entry lines. `symfony/validator` was
considered for the restore gates and does not fit: the gates normalise (trim, drop, null a language) as well as
refuse, and the refusals carry their own typed messages.
**Not installed:** nothing applies.
