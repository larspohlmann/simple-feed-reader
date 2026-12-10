# Console commands with #[Option] and #[Argument] Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every command in `backend/src/Command` becomes a Symfony 8.1 invokable command that declares its input with `#[Option]` / `#[Argument]` on `__invoke()`, so `configure()`, `getOption()`, `getArgument()`, `ConsoleOption::wholeNumber()`/`limit()` and `MalformedOptionException` go away (#2813).

**Architecture:** Each command stops extending `Command`: it keeps `#[AsCommand]` on the class and gets `public function __invoke(...): int`, whose parameters are the options and arguments (plus `SymfonyStyle $io` or `OutputInterface $output` where it writes). Symfony's built-in resolvers parse `int` (rejecting non-numeric input with `InvalidOptionException`) and backed enums (rejecting unknown cases with the supported values listed). A command with more than three options takes them as one `#[MapInput]` class in `src/Command/Input/`. `ConsoleOption` shrinks to the one rule the framework lacks: trim-to-null.

**Tech Stack:** PHP 8.5, Symfony Console 8.1.11 (`vendor/symfony/console/Attribute/{Option,Argument,MapInput}.php`, `ArgumentResolver/ValueResolver/{BuiltinType,BackedEnum}ValueResolver.php`), PHPUnit 12.

**Spec:** issue #2813 (no separate spec; this plan's Framework check stands in for one).

## Framework check

**Installed:** `symfony/console` 8.1.11 — using `#[Option]`, `#[Argument]`, `#[MapInput]`, the `BuiltinTypeValueResolver` (int parsing) and `BackedEnumValueResolver` (enum parsing), and the `SymfonyStyle` parameter `InvokableCommand` injects. `#[MapDateTime]` considered for `--before`: does not fit, the option's absence means "now", which a nullable string plus `new \DateTimeImmutable($before ?? 'now')` says in one line.
**Not installed:** nothing needed.

## Global Constraints

- Command names, option names, argument names, shortcuts, descriptions, and defaults stay exactly as they are today. The `#[Option]`/`#[Argument]` first argument is the description; give `name:` only where Symfony's derived kebab-case name (`$noPrune` → `no-prune`, `$perFeed` → `per-feed`, `$baseUrl` → `base-url`, `$ifEmpty` → `if-empty`) would differ.
- A class no longer `extends Command` and calls no `parent::__construct()`; `Command::SUCCESS`/`FAILURE`/`INVALID` stay as return values. `__invoke()` returns `int`.
- Kept guards (issue: "Stays"): `ConsoleOption`'s trim-to-null, `--budget >= 1` in `RefreshFeedsCommand`, the `--user is required` messages in `TrendingExplain`/`TrendingRebuild`/`YourStreamExplain`, `max(1, …)` on `CheckCatalogUrls --limit` and `YourStreamExplain --days`, `RecommendationDrainCommand`'s lock and shutdown handling untouched.
- Accepted behavior change: a non-numeric int option, an unknown `--window`/`window`/`--mode` now throws Symfony's `InvalidOptionException`/`InvalidArgumentException` (the application prints it, non-zero exit) instead of the command's own error line. Tests assert the exception class and that the service was never called.
- `#[MapInput]` classes: `final class`, public non-readonly typed properties (the resolver instantiates without the constructor and assigns from outside, so `readonly` is impossible), one `#[Option]` per property with its default.
- Tests keep constructing `new CommandTester(new XCommand(...))` — `CommandTester` accepts any callable. A test that needs the definition wraps it: `(new Command(code: $command))->getDefinition()`.
- CLAUDE.md naming, no comments unless they clear its bar, PHPMD-clean on every touched `src` file, per-task gate: the touched tests + `composer cs`/`composer stan` on the changed files.

## Review Focus

1. `RefreshFeedsCommand --budget=0` / `--budget=-5` must still print the positive-integer error and return `INVALID` without calling the runner (the int resolver lets negatives through).
2. `--no-prune`, `--per-feed`, `--base-url`, `--if-empty` keep their exact names — the derived kebab name must match; pinned by definition tests in the owning tasks.
3. A blank `--file=" "` on `app:catalog:import` must still fall back to the bundled catalog (trim-to-null), and a blank `--user` on `app:reader:audit` must still mean "widest subscriber".
4. `app:recommendations:drain --detach` is spawned by name from a web request; the option must still exist after the class stops extending `Command`.
5. The production start script runs `app:catalog:import --if-empty`; `--mode` must still default to `merge`.

---

### Task 1: Commands without options, and with flags or plain arguments only

**Files:**
- Modify: `backend/src/Command/{DumpEmbedFrameAllowlist,E2ePurgeUsers,ListCacheWarm,PurgeUnverifiedUsers,RedisCheck,SavedSearchRematch,SearchReindex,CreateAdmin,ResetUserPassword,E2eSeedAdmin,E2eSeedAdminSubscription,RecommendationDrain}Command.php`
- Modify: `backend/src/Command/ConsoleOption.php`
- Test: `backend/tests/Command/{RecommendationDrainCommand,CreateAdminCommand,ResetUserPasswordCommand,ConsoleOption}Test.php`, plus the existing tests of the others run unchanged.

**Interfaces:**
- Produces: the conversion pattern later tasks follow.
- Produces: `ConsoleOption::parseText(?string $value): ?string` — `null` for `null` or a blank string, otherwise the trimmed string. The old `text()`/`wholeNumber()`/`limit()` stay until Task 4.

- [ ] **Step 1: Tests.** `ConsoleOptionTest` gains `parseText` cases (`null`→`null`, `''`→`null`, `'  '`→`null`, `' a '`→`'a'`). In `CreateAdminCommandTest` add `testItDeclaresTheEmailArgumentAndTheForceFlag`: argument `email` is required, option `force` accepts no value. In `ResetUserPasswordCommandTest` the same for `email` / `generate`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Command/ConsoleOptionTest.php tests/Command/CreateAdminCommandTest.php tests/Command/ResetUserPasswordCommandTest.php`. Expected: the `parseText` cases FAIL (method missing), the definition tests PASS (they pin today's behavior).
- [ ] **Step 3: Convert.** `execute(InputInterface, OutputInterface)` → `__invoke(...)`; remove `extends Command`, `parent::__construct()`, `configure()`, and unused `Input*` imports. Signatures:
  - `CreateAdminCommand::__invoke(#[Argument('Administrator email')] string $email, SymfonyStyle $io, #[Option('Create even if an administrator already exists')] bool $force = false): int`
  - `ResetUserPasswordCommand::__invoke(#[Argument('The account email')] string $email, SymfonyStyle $io, #[Option('Generate a random password and print it')] bool $generate = false): int`
  - `E2eSeedAdminCommand::__invoke(SymfonyStyle $io, #[Argument('Admin email')] string $email = 'e2e-admin@example.com', #[Argument('Admin password')] string $password = 'e2e-admin-password-123'): int`
  - `E2eSeedAdminSubscriptionCommand::__invoke(SymfonyStyle $io, #[Argument('Admin email')] string $email = 'e2e-admin@example.com'): int`
  - `RecommendationDrainCommand::__invoke(OutputInterface $output, #[Option('Leave the spawning request\'s session (used by the web spawner)')] bool $detach = false): int` — body otherwise unchanged.
  - The seven without input: `__invoke(SymfonyStyle $io): int` or `__invoke(OutputInterface $output): int`, whichever the body already uses.
  The `is_string()` checks on `getArgument()` results disappear with the typed parameters. Add `ConsoleOption::parseText()`. In `RecommendationDrainCommandTest`, the `getDefinition()->hasOption('detach')` line becomes `(new Command(code: $this->command()))->getDefinition()`, also asserting the option accepts no value.
- [ ] **Step 4: Run** the twelve commands' tests plus `bin/console list app` (all twelve names listed) and `bin/console app:recommendations:drain --help` (shows `--detach`). Expected: PASS.
- [ ] **Step 5: cs + stan on the changed files, commit** — `refactor(#2813): flag and argument commands as invokables`.

### Task 2: Integer options

**Files:**
- Modify: `backend/src/Command/{CheckCatalogUrls,YourStreamExplain,ReaderAuditReport,RefreshFeeds}Command.php`
- Create: `backend/src/Command/Input/RefreshFeedsInput.php`
- Test: `backend/tests/Command/{CheckCatalogUrlsCommand,YourStreamExplainCommand,ReaderAuditReportCommand,RefreshFeedsCommandRequest,RefreshFeedsCommand}Test.php`

**Interfaces:**
- Produces: `final class RefreshFeedsInput { public int $budget; public bool $force; public ?int $feed; public ?int $user; public bool $noPrune; }` with `#[Option]` descriptions and defaults copied from today's `configure()` (`budget` default `RefreshFeedsCommand::DEFAULT_BUDGET_SECONDS`).

- [ ] **Step 1: Retarget the malformed-input tests.** Every `catch (MalformedOptionException)` in `RefreshFeedsCommandRequestTest` and `ReaderAuditReportCommandTest` becomes `catch (InvalidOptionException)` (`Symfony\Component\Console\Exception\InvalidOptionException`), still asserting the runner/report was never reached. Add to `RefreshFeedsCommandRequestTest`: `testANonPositiveBudgetIsRefusedBeforeTheRunner` with a provider `['0'], ['-5']`, asserting status `Command::INVALID`, display contains `The --budget option must be a positive integer number of seconds.`, runner `never()`. Add a definition test: options `budget`, `force`, `feed`, `user`, `no-prune` exist, `force`/`no-prune` take no value, `budget` defaults to `DEFAULT_BUDGET_SECONDS`.
- [ ] **Step 2: Run** — the `abc` cases FAIL (today they throw `MalformedOptionException`); the rest PASS.
- [ ] **Step 3: Convert.**
  - `CheckCatalogUrlsCommand::__invoke(SymfonyStyle $io, #[Option('Check at most this many URLs')] ?int $limit = null): int` — passes `$limit === null ? null : max(1, $limit)`.
  - `YourStreamExplainCommand::__invoke(SymfonyStyle $io, #[Option('The user id whose Your stream is explained')] ?int $user = null, #[Option('How many days of entries to replay')] ?int $days = null): int`
  - `ReaderAuditReportCommand::__invoke(SymfonyStyle $io, #[Option('Glob of the sweep JSONL files')] string $in = self::DEFAULT_IN, #[Option('HTML report to write')] string $out = self::DEFAULT_OUT, #[Option('Candidates to list in the report')] int $top = 300): int`
  - `RefreshFeedsCommand::__invoke(SymfonyStyle $io, #[MapInput] RefreshFeedsInput $input): int`; `allDueRequest(RefreshFeedsInput $input): RefreshRequestModel` reads `noPrune`/`force`/`budget` off it.
- [ ] **Step 4: Run** the five test files. Expected: PASS.
- [ ] **Step 5: cs + stan + `vendor/bin/phpmd` on the changed `src` files, commit** — `refactor(#2813): integer options through the console's own resolver`.

### Task 3: Enum options and arguments

**Files:**
- Modify: `backend/src/Command/{TrendingExplain,TrendingRebuild,ImportCatalog}Command.php`
- Test: `backend/tests/Command/{TrendingExplainCommand,TrendingRebuildCommand,ImportCatalogCommand}Test.php`

**Interfaces:**
- Consumes: `App\Enum\TrendingWindow`, `App\Service\Sourcing\Catalog\Model\CatalogImportMode` (both backed string enums).
- Consumes from Task 1: `ConsoleOption::parseText(?string $value): ?string` for `--file`; `document(?string $file)` takes its result.

- [ ] **Step 1: Retarget the unknown-value tests.** `TrendingExplainCommandTest` (line ~73) and `TrendingRebuildCommandTest` (line ~87) stop asserting `Unknown window. Use one of: day, week.`; they expect `InvalidOptionException` / `InvalidArgumentException` respectively, and the explainer/builder `never()` called. `ImportCatalogCommandTest`'s unknown-mode case expects `InvalidOptionException` and the importer `never()` called. Add `testTheModeDefaultsToMerge` (no `--mode`, importer called `with(…, CatalogImportMode::Merge)`) and `testABlankFileFallsBackToTheBundledCatalog` (`--file=' '`).
- [ ] **Step 2: Run** — the retargeted cases FAIL; the new ones PASS.
- [ ] **Step 3: Convert.**
  - `TrendingExplainCommand::__invoke(SymfonyStyle $io, #[Option('The user id whose included feeds are grouped')] ?int $user = null, #[Option('day or week')] TrendingWindow $window = TrendingWindow::Day): int`
  - `TrendingRebuildCommand::__invoke(#[Argument('day or week')] TrendingWindow $window, SymfonyStyle $io, #[Option('The id of the user to build for')] ?int $user = null): int`
  - `ImportCatalogCommand::__invoke(SymfonyStyle $io, #[Option('Path to a catalog OPML document')] ?string $file = null, #[Option('merge or replace')] CatalogImportMode $mode = CatalogImportMode::Merge, #[Option('Import only while the catalog is still empty')] bool $ifEmpty = false): int` — the `mode()` helper and its error branch go; the `ValidationException` catches in the two Trending commands go.
- [ ] **Step 4: Run** the three test files. Expected: PASS. `bin/console app:trending:explain --help` lists `day`/`week` as the window's suggested values.
- [ ] **Step 5: cs + stan + phpmd, commit** — `refactor(#2813): windows and import mode as enum input`.

### Task 4: Reader audit through MapInput, and ConsoleOption shrinks to trim-to-null

**Files:**
- Create: `backend/src/Command/Input/ReaderAuditInput.php`
- Modify: `backend/src/Command/ReaderAuditCommand.php`, `backend/src/Command/ConsoleOption.php`
- Delete: `backend/src/Command/Exception/MalformedOptionException.php` (and the folder)
- Test: `backend/tests/Command/ReaderAuditCommandTest.php`, `backend/tests/Command/ConsoleOptionTest.php`

**Interfaces:**
- Consumes from Task 1: `ConsoleOption::parseText()`. This task deletes `wholeNumber()`, `limit()` and `text(InputInterface, string)`.
- Produces: `final class ReaderAuditInput` with public properties `?string $user = null`, `int $limit = 1000`, `int $perFeed = 8`, `int $seed = 20260831`, `?string $before = null`, `?string $entries = null`, `int $shards = 1`, `int $shard = 0`, `string $baseUrl = 'http://localhost:4200'`, `string $out = 'var/reader-audit/findings.jsonl'`, descriptions copied from today's `configure()`; the `DEFAULT_*` constants move here (or go, if only the defaults used them).

- [ ] **Step 1: Tests.** `ConsoleOptionTest` keeps only the `parseText` cases; the rest are deleted. `ReaderAuditCommandTest`'s `MalformedOptionException` catch becomes `InvalidOptionException`; add a definition test that `per-feed`, `base-url`, `shards`, `shard`, `before`, `entries` exist with today's defaults, and `testABlankUserMeansTheWidestSubscriber` (`--user=' '` → resolver called `with(null)`).
- [ ] **Step 2: Run** — the `InvalidOptionException` case FAILS.
- [ ] **Step 3: Implement.** `ReaderAuditCommand::__invoke(SymfonyStyle $io, #[MapInput] ReaderAuditInput $input): int`; `articlesToAudit(ReaderAuditInput $input, int $userId)`; the `number()` helper goes. `user`, `entries`, `before` pass through `ConsoleOption::parseText()`. Delete the old `ConsoleOption` methods and `MalformedOptionException`.
- [ ] **Step 4: Run** `tests/Command` whole, then `grep -rn "MalformedOption\|wholeNumber\|ConsoleOption::limit\|getOption(\|getArgument(\|function configure" backend/src/Command` — expected: no output. Grep `docs/` and `backend/` for `MalformedOptionException`/`ConsoleOption::wholeNumber` mentions and update them.
- [ ] **Step 5: cs + stan + phpmd, commit** — `refactor(#2813): reader audit input as a MapInput, ConsoleOption keeps trim-to-null`.
