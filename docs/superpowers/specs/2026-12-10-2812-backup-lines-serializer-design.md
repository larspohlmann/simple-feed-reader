# Backup lines through the Serializer (#2812)

## Intent

The backup line DTOs in `Service/Operations/Backup/Dto` read every field through `LineField::` and write every line
as a hand-built array. Symfony's Serializer is installed (8.1, with `symfony/type-info` and the phpDocumentor
extractors) and does both from the constructor types. The plain line kinds move onto it; the two lines whose reading
is mostly bespoke policy keep their code.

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
- `AccountLine` and `EntryLine` keep their own `fromLine()`/`toBackupLine()` (the issue allows it): their reading is
  bespoke policy (`EXCLUDED_NETWORKS_KEYS`, muted-term dedup, quote and link-card gates, URL clamps, lenient
  categories), and a custom normalizer would move that code, not shrink it.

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
- `ObjectNormalizer` writes every public property **and** every `is*`/`has*`/`get*`/`can*` method:
  `BackupHeader::isFoundation()` needs `#[Ignore]`.

## Approaches

1. **Serializer for the nine plain line kinds, Account and Entry keep their code** *(chosen)*. Header, footer, tag,
   label, saved search, feed, subscription, entry state and entry share go through one service; the nested
   `SubscriptionTagReference` and `BackupTotals` come along as typed properties. Most of the line count drops
   here, and the two lines whose reading is policy stay readable.
2. **All eleven through the Serializer, with custom normalizers for Account and Entry.** Uniform, but the two
   normalizers are the old `fromLine()`/`toBackupLine()` bodies with a new signature: no lines saved, one more
   indirection, and the issue does not require it.
3. **Serializer on the write side only.** Smallest risk, but reading is where the 97 `LineField::` calls are; it
   saves almost nothing.

## Design

- **`BackupLineInterface`** (empty marker) carries `#[DiscriminatorMap(typeProperty: 'kind', mapping: [...])]` with
  the nine `BackupSchema::KIND_*` constants. The nine line classes implement it; its folder follows
  `ServiceRoleRule` (an interface sits in a folder named after it with its same-module implementations).
- **`BackupLineSerializer`** (`final readonly`, module root) wraps the container's `SerializerInterface`:
  - `formatLine(BackupLineInterface $line): string` — normalizes with the UTC/ATOM date context and hands the
    array to `BackupLineFormat::encode()`.
  - `parseLine(array $decoded): BackupLineInterface` — denormalizes to the interface with the same context and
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
- **Callers.** `BackupReader::toDto()` sends account and entry lines to their `fromLine()`, every other kind to
  `parseLine()`; `BackupHeader::fromLine` and `FooterLine::fromLine` go. `AccountBackupExporter`,
  `BackupPartWalk` (through `BackupPartWalkFactory`) write through `formatLine()` except
  for account and entry lines. The named constructors from entities (`fromTag()`, `fromSubscription()`, …) stay.
- **`LineField`/`LineFieldWithDefault`** shrink to what `AccountLine`, `EntryLine`, `ReadingSettingsLineModel` and
  the reader still call; methods nothing calls go.

## Tests

- **Golden bytes first**, before any production change: `BackupLineGoldenTest` builds every serializer-bound
  line kind with fixed values (both header shapes, nullable dates set and unset, a non-UTC offset, tags with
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
- Whether the read-side `#[Ignore]`s and context live as attributes or in the serializer's context.

## Framework check

**Installed:** `symfony/serializer` 8.1 with `ObjectNormalizer`, `BackedEnumNormalizer`, `DateTimeNormalizer`,
`#[DiscriminatorMap]` and constructor-default handling — using it for nine line kinds. `symfony/validator` was
considered for the restore gates and does not fit: the gates normalise (trim, drop, null a language) as well as
refuse, and the refusals carry their own typed messages.
**Not installed:** nothing applies.
