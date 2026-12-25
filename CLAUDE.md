# simple-feed-reader

Multi-user RSS/Atom reader. **Symfony 8.1 JSON API** in `backend/` (PHP 8.5),
**Angular 22 SPA** in `frontend/` (Node 26). An install runs on MySQL or SQLite (chosen at setup;
both are production engines, so judge query cost on both); Docker uses MySQL, the native test run SQLite.

This codebase is yours: what it's for and how it's built are your call, and you'll keep building on it.

## Commands

Backend (from `backend/`):

```bash
composer cs          # PHP_CodeSniffer, PSR-12 (composer cs:fix to autofix)
composer stan        # PHPStan level max (needs a warm dev cache: bin/console cache:warmup)
composer md          # PHPMD, codesize ruleset
composer tramp       # phptramp, tramp-data chains (thresholds in phptramp.dist.json)
composer tramp:update     # re-resolve phptramp to the tip of its develop branch
composer check       # cs + stan + tramp
php bin/phpunit      # unit/integration suite (SQLite natively); `composer test` is the same
composer test:parallel    # the suite over ParaTest, one TEST_TOKEN worker per CPU — what CI runs
composer infection   # mutation testing over all of src (needs pcov or xdebug)
composer infection:diff   # …over the lines this branch changes, on the coverage map — what CI gates
composer infection:coverage    # its first step: runs the tests of what changed since the last run, and updates the
                     # coverage map in tests/CoverageMap/data; commit that with the branch, CI starts Infection from it
composer infection:pre-pr      # the same with every test: the pre-PR SQLite leg, the coverage map and the mutation gate in one
composer infection:diff:rerun  # its second step alone, on the last coverage; recollect once src lines move
composer e2e         # black-box e2e against the running Docker stack
composer perf        # SQL perf suite on Docker MySQL; skips itself when no query changed, --force runs it
                     # (docs/performance-suite.md)
```

Frontend (from `frontend/`):

```bash
npm ci
npm start            # dev server on :4200; calls /api same-origin (only the Docker frontend service proxies it)
npm run build
npm run e2e          # Playwright smokes; needs the Docker stack up
```

Anything that runs Jest goes through the Docker `frontend` container (from the repo root):

```bash
docker compose exec -T frontend npm run check   # ESLint + Prettier + Stylelint + tsc (app, spec, e2e) + Jest — the CI gate
docker compose exec -T frontend npm test
```

Docker stack (from the repo root) — see [docs/local-docker.md](docs/local-docker.md):

```bash
docker compose up -d
docker compose exec php composer test:parallel   # the MySQL leg of the suite
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
```

`docker compose down` is safe. **`docker compose down -v` deletes the MySQL volume.**
Dev also runs Grafana (http://localhost:3000, `admin`/`admin`) and Loki, for viewing
app logs.

## Layout

| Path | What |
|---|---|
| `backend/src/Controller/Api`, `Controller/Admin` | HTTP entry points; thin, they delegate to services |
| `backend/src/Service/<Group>/<Module>` | The domain work, one module per concern, in ten groups that carry no rule (`Foundation`, `Outbound`, `Sourcing`, `Ingestion`, `Content`, `Library`, `Social`, `Curation`, `Identity`, `Operations`; table in [docs/architecture.md](docs/architecture.md) §9); inside a module the folder names the role: services in the root, `Model/`, `Dto/`, `Factory/`, `Pass/`, `Support/`, `Exception/`, and a folder per interface ([docs/architecture.md](docs/architecture.md) §10) |
| `backend/src/Dto/**` | Request/response shapes, grouped by feature |
| `backend/src/Http/**` | Outbound response shapes (`*Json` mappers), problem mapping, and the helpers that read a `Request` or build a `Response` |
| `backend/src/Pagination/**` | The keyset cursors repositories, services and `src/Http` share |
| `backend/src/Entity`, `Enum`, `Repository`, `Doctrine` | Persistence; `Entity`, `Enum` and `Doctrine` also hold the values and enums that cross a layer ([docs/architecture.md](docs/architecture.md) §8) |
| `backend/tests/**` | Mirrors `src/`; `tests/E2e/` is the black-box suite |
| `frontend/src/app/reader`, `settings`, `admin`, `core`, `theme` | SPA feature areas |
| `docs/superpowers/plans/` | The implementation plans this project is built from |

## Framework first

Before designing a mechanism — cache, lock, rate limit, retry, schedule, queue, event,
serialisation, validation, HTTP client, config, CLI, mail, state machine, UUIDs, clock,
the frontend's equivalents in Angular and the CDK — find out what the framework already
gives us. Hand-rolling something Symfony ships is the default to avoid, not the default
to take (the Redis list cache went back onto `symfony/cache` in #2808).

- **Installed:** read current docs through Context7 and check what is wired:
  `composer show 'symfony/*'`, `bin/console debug:container <keyword>`,
  `bin/console config:dump-reference <bundle>`, `bin/console debug:config <bundle>`;
  `npm ls @angular/*` for the frontend.
- **Not installed:** look for a Symfony component or a maintained bundle or package
  that would simplify the task, and **offer it to the user during planning** with its
  cost (a dependency to keep current, both DB engines, the iOS-client constraint).
  Never add a dependency unasked.
- **Every design spec** in `docs/superpowers/specs/` carries a `## Framework check`
  section with an `**Installed:**` line and a `**Not installed:**` line: what was
  considered, and "using X" or "X does not fit because …". "Nothing applies" is a valid
  answer when the search was real. The project hook `.claude/hooks/framework-check-gate.sh`
  refuses a commit that brings a spec dated 2026-12-09 or later without the section (#2809).

## PHP code style — Clean Code

All PHP follows Clean Code principles: a change that passes the linters but leaves
unclear, oversized, or duplicated code is not done.

- **Names reveal intent.** No abbreviations, no `$data`/`$info`/`$tmp`, no
  encodings — except the sanctioned role suffixes that always go with their
  folder: `…Model` in `Model/`, `…Factory` in `Factory/`, `…Listener` on
  every event listener in `src`. An interface ends in `Interface`, with the role before it
  in a role folder (`…FactoryInterface`, `…ModelInterface`,
  `…ExceptionInterface`). A property holding a `…Factory` or `…FactoryInterface`
  ends in `Factory` too (`$tagFactory`, never `$tags`, which elsewhere names a
  repository); Symfony's `RateLimiterFactoryInterface $…Limiter` keeps its name and carries
  a bare `#[Target]`, as the container binds it by that name. A property holding a repository or a
  consumer-owned repository interface is named for what it holds (`$tags`,
  `$storedSettings`), never `$repository` or `$…Repo`. No name is a single letter
  or a truncated word, closure parameters, comparator operands, caught exceptions
  and loop counters included (`$tag`, `$left`/`$right`, `$exception`, `$index`);
  `$x`/`$y` stay for coordinates, `$qb` and `$io` for the Doctrine and Symfony
  idioms. If a name needs a comment to be understood, rename it.
- **A method name starts with the verb for what it does**, followed by its object
  (`buildCredentials()`, `fetchAnswers()`), never bare:

  | Verb | Meaning | Result |
  |---|---|---|
  | `build…` | Assemble a value from parts | Never null unless the signature says so; invalid parts throw |
  | `parse…` | Read a value out of a string or document | Null when the input is not one |
  | `find…` | Look something up among entries, accounts or stored data | Null when absent |
  | `require…` | `parse…` or `find…` where absence is an error | Throws a typed exception |
  | `fetch…` | Ask a network or another remote | Throws on failure |
  | `count…` | Count rows in our own store | Always the counts |
  | `format…` | Render a value for display | Always a string |
  | `select…` | Pick the adapter for a key | Always an adapter |
  | `is…`, `has…`, `owns…`, `allows…` | Yes/no question | Bool |
  | `from…`, `to…`, `with…` | Named constructor, conversion, wither | unchanged |
  | plain noun | A fixed fact that takes no input (`sourceFormat()`) | Always the value |

  `get…` is for plain property reads on entities. Choose the verb from what the whole
  body does and how callers use the result, never from the return type. When no row
  fits, use the plain verb the tree already uses for that act (`read…`, `pick…`,
  `collect…`, `resolve…`, `ensure…`), and name the same act the same way everywhere.
  Write no `of…`, `…Of` or `…Of…` name (#2360); `is…`/`has…` questions such as
  `isRenditionOf()` are fine. The names with `Of` in the middle that remain are
  renamed in #2394.
- **Functions do one thing**, at a single level of abstraction, and stay short.
  Extract until each method reads as a sentence about *what*, not *how*.
- **Few parameters.** Three is a lot; more means a DTO or value object is missing.
  **No boolean flag parameters** — split the method instead.
- **Guard clauses over nesting.** Return early; never let indentation carry logic.
- **No hidden side effects.** A method named `get…` does not mutate or persist.
- **Immutability by default.** `final readonly class` with constructor promotion is
  the house style (the majority of `src/` already is); prefer new instances over
  setters. A wither copies with `clone($this, ['field' => $value])` when the
  constructor only promotes, and carries `#[\NoDiscard]` (#2150, #2151).
  `final` unless the class is designed for extension.
- **One role per folder** ([docs/architecture.md](docs/architecture.md) §10).
  A service module's root holds stateless `final readonly` services; domain
  data goes to `Model/` (never importing a `Dto/`), transfer shapes to `Dto/`,
  factories (build, never persist) to `Factory/`, per-call objects built with
  `new` to `Pass/`, static-only helpers that compute (never a tuned verdict,
  which is an injected service, §10) to `Support/`, and each interface with
  its same-module implementations to a folder named after it. A service that
  builds an entity with real construction logic and saves it is split into a
  `…Factory` and a service that persists. A stateful service implements
  `ResetInterface` or carries `#[ProcessLifetimeState]`.
- **Depend on interfaces, inject them.** No service locators in domain code, no
  `new` on a collaborator inside a method. Strategies get a tag + keyed locator
  (see `Service/Ingestion/Refresh/FeedBodyParser.php` for the pattern).
- **Queries live in `src/Repository/`** — DQL, QueryBuilder, native SQL and
  DBAL alike; services orchestrate and own the unit of work
  ([docs/architecture.md](docs/architecture.md) §7, `QueriesLiveInRepositoriesRule`).
- **Errors are exceptions**, typed and namespaced next to their service
  (`Service/*/*/Exception/`). Never signal failure with `null` or a magic value.
  Map a new one to HTTP by adding a row to its module's
  `src/Http/Problem/ExceptionProblems/*Problems` mapper.
- **Domain code knows no HTTP.** `DomainKnowsNoHttpRule` forbids `App\Http\*`,
  anything in `App\Dto\*`, and Symfony's HttpFoundation and HTTP-exception classes,
  class names in strings included, in `Service`, `Repository`, `Entity`, `Enum`,
  `Doctrine`, `Exception` and `Pagination`. A controller hands a service a `Service/<Group>/<Module>` value
  (`$request->toChange()`) or a plain field, never the DTO (#1182). Services build no
  response arrays either: a `src/Http/*Json` mapper shapes every response, and a value
  that serialises for a store names the method after it (`toLogContext()`,
  `toCacheEntry()`). `NoToArrayInServicesRule` rejects `toArray()` and `jsonSerialize()`
  in `App\Service`.
- **Shared values have one home.** A value or enum that an entity, an enum or an ORM
  extension uses lives with them, so persistence never imports a service: `App\Entity`
  for what an entity stores, embeds, takes or returns, `App\Enum` for enums an entity or
  a repository uses, `App\Doctrine` for the persistence plumbing the ORM extensions
  share. Module enums, including ones several `Service/*/*` modules share, stay in the
  module that owns their meaning ([docs/architecture.md](docs/architecture.md) §8,
  `PersistenceKnowsNoServiceRule`). A repository names only Service values (a model, a
  helper, an exception) and the interfaces it implements.
- **Service modules form no cycle.** A module is the second directory under
  `src/Service`, below one of ten navigation-only groups (`Content/Reader`), and every
  service belongs to one; no class sits loose in a group or the root. When two modules need each other,
  the class moves to the module that owns it, or the lower module owns an interface
  the higher one implements ([docs/architecture.md](docs/architecture.md) §9).
- **Default to no comment, and mean it.** A clear name, a smaller method, a
  typed value, or the git history beats a sentence about the code — reach for
  those first, and prefer them even when a comment would be easy. Write a
  comment only when a specific future reader would get the code *wrong*
  without it: a genuinely non-obvious invariant the code cannot express, or a
  hard-won bug that returns without the warning. "It might help", "it adds
  context", a defensive branch that already reads clearly, or a *why* the
  reader could recover from the code or the linked issue is **not** enough —
  leave it out. When in doubt, no comment. Do not add or keep a comment to
  satisfy a reviewer; a moved or deleted comment that does not clear this bar
  stays gone.
- **Keep a comment to one line; three at most is the recommendation.** Longer
  needs a good reason, and the reason goes in the comment. Recommended, not
  enforced, in every language in the tree and in docblocks.
- **Delete on sight**, in code you write and code you touch: a comment that
  restates the next line, a `@param`/`@return` that repeats the signature, a
  docblock that repeats the class name, a section banner, a narration of the
  change or the review that caused it, and all commented-out code.
- **DRY.** Third occurrence is a refactor, not a copy.
- **Controllers hold no private methods that carry responsibility.** An action
  reads the request, delegates, and returns a response. Querying, response
  assembly, validation, entity mutation and security decisions belong in a
  service, a repository, or an `src/Http/*Json.php` mapper — never in a private
  method on the controller, and never inline in a public action either: a
  controller takes no `EntityManagerInterface`/`ManagerRegistry`, constructs no
  entity, and calls only `get*`/`is*`/`has*` and `requireId()` on one (#1157).
  Enforced by `ThinControllerRule` and `ControllerMutatesNoEntityRule` (PHPStan).
  The one permitted exception is a trivial single-expression helper used by
  exactly one action in exactly one controller; add it to the rule's allow-list
  with a comment that says why. The same helper in a second controller is
  duplication, and the exception no longer applies.
- **Tests are production code** — same naming, same structure, same standards.

Enforced mechanically by `composer check` and `composer md`:

- **PSR-12** (`phpcs.xml.dist`), and `declare(strict_types=1)` in every file of `src`, `tests` and `migrations`
  (`Generic.PHP.RequireStrictTypes`).
- **PHPStan level max** over `src` and `tests` — no new baselines, no
  `@phpstan-ignore` without a comment saying why.
- **`ThinControllerRule`** (`tests/PhpStan/ThinControllerRule.php`, run by
  `composer stan`) — controllers carry no private method that does real work and
  take no `ObjectManager`/`ManagerRegistry`; the allow-list of permitted trivial
  helpers lives in the rule and only ever shrinks. Its sibling
  **`ControllerMutatesNoEntityRule`** (with its siblings
  `ControllerMutatesNoEntityThroughMethodCallableRule` and
  `ControllerMutatesNoEntityThroughStaticCallableRule`) rejects, inside a controller, constructing a class Doctrine maps
  (`#[ORM\Entity]` or `#[ORM\Embeddable]`), calling a static method of one that
  returns a mapped class (a disguised `new`), and calling, or taking as a
  first-class callable, any of its methods other than `get*`/`is*`/`has*` and
  `requireId()`. A pure static helper such as `User::normalizeEmail()` is fine.
- **`AbbreviatedNameRule`** (`tests/PhpStan/AbbreviatedNameRule.php`, its names in
  `AbbreviatedNames`) — no variable, parameter or property is a single letter
  (numbered or not; `$x`/`$y` aside) or a listed truncation. An override of a
  method declared outside `App` keeps its parent's parameter names (named
  arguments bind to them), and the rule skips those; its one allow-listed wire key
  is `MarkSearchReadRequest::$q`.
- **`EntityIdCoercionRule`** (`tests/PhpStan/EntityIdCoercionRule.php`) — read a
  persisted entity's id with `requireId()`, never `(int) $entity->getId()` or
  `$entity->getId() ?? …`.
- **`NoVariableClassOrMethodNameRule`** (`tests/PhpStan/NoVariableClassOrMethodNameRule.php`, with its siblings
  `NoVariableClassOrMethodNameThroughMethodCallableRule` and
  `NoVariableClassOrMethodNameThroughStaticCallableRule`) — in `src`, no
  variable names a class or a method: `$class::create()`, `new $class`, `$object->$method()`, `$class::NAME`,
  `$value instanceof $class`, `$$name`. Call it by name, through a `match` or an interface method. Reading
  `$object::class` and calling a closure held in a variable are fine; tests are exempt (#1294).
- **`PersistenceClassesAreFinalRule`** (`tests/PhpStan/PersistenceClassesAreFinalRule.php`) — every class
  in `src/Entity` and `src/Repository` is `final`. A test that needs a repository double doubles the
  interface its consumer owns (`SavedSearchMembershipWriterInterface`, `UserByEmailInterface`, #1169).
- **`NoCollaboratorDefaultRule`** (`tests/PhpStan/NoCollaboratorDefaultRule.php`) — a service, controller,
  listener, command or HTTP class never defaults a constructor parameter with `new`; tests pass the
  collaborator in. Models, DTOs and per-call objects may default a value.
- **`InvocationMatchersOnThisRule`** (`tests/PhpStan/InvocationMatchersOnThisRule.php`) — PHPUnit's invocation matchers are called on `$this`
  (`$this->once()`, `$this->never()`); PhpStorm's EA warning on `self::once()` blocks the lint gate.
- **`ServiceModuleCycleRule`** (`tests/PhpStan/ServiceModuleCycleRule.php`, fed by
  `ServiceModuleDependencyCollector`) — no dependency cycle between `Service/*/*`
  modules; the message names the cycle. **`ServiceModuleBoundaryRule`** keeps out
  three dependencies decided against (`Reader → Search`, `Recommendation → Reader`,
  `Reading → Recommendation`); each message names its issue.
- **`ServiceRoleRule`** (`tests/PhpStan/ServiceRoleRule.php`, with
  `ServiceRoleClassCollector` and `ServiceRoleInstantiationCollector`, run by
  `composer stan`) — fails on every class in `src/Service`, `src/Http` and
  every event listener anywhere in `src` that sits outside its role, and on every
  service class outside a `<Group>/<Module>` folder, and names the folder it belongs in.
- **PHPMD codesize** — cyclomatic/NPath complexity, method and class length,
  parameter/field counts. **Standing rule: every `src` file you touch must be
  PHPMD-clean before commit**, not merely free of *new* findings. Fix the design
  the metric is pointing at; do not tune the threshold, and do not move methods or
  constructor parameters into a new class just to get under the count (#2025).
  The project hook `.claude/hooks/phpmd-gate.sh` enforces this: while a PHPMD
  finding is open, a `git commit` that brings new `backend/src` classes is denied
  until the developer starts a reply with "approve classes". A split planned
  before PHPMD ever fires passes no gate, so review asks of every new `src`
  class: would it merge back into its only caller if no PHPMD limit existed?
- **phptramp** (`phptramp.dist.json`, run by `composer tramp` and CI) — a chain
  of **4** or more methods forwarding a parameter none of them reads fails the
  build; **3** hops warns. Only chains crossing **2** or more classes count
  (`minClasses`): a value threaded through one class's own private helpers is
  decomposition, and counting it buries the real tunnels. Tramp data means the
  value has no home: the fix is a context object or a per-pass collaborator that
  holds it as a field, not a longer signature (see
  `Service/Outbound/Fetch/Pass/PageUrls.php` and `Service/Ingestion/Scraper/Pass/JsonLdArticles.php`).
  A ratchet like `minMsi` — tighten it
  as the tree catches up, never loosen it to make a branch pass, and never add a
  `--baseline` to a clean tree.
  **CI runs the tip of phptramp's `develop`, not the commit in `composer.lock`**
  — this repository doubles as that tool's proving ground, so a pin would report
  against stale code exactly while phptramp is being worked on. The cost is real:
  a red build here can be caused by a phptramp change with no commit in this repo
  to explain it. Check `composer show phptramp/phptramp` (CI prints it above
  the gate) before hunting for the cause in application code.
- PhpStorm inspections (`mcp__phpstorm__lint_files`) on changed PHP: block on
  ERROR and WARNING; weak warnings are advisory.

## Frontend conventions

- Standalone components and signals; no NgModules.
- **Offer the architectural fix, not just the patch.** When a frontend bug —
  however small — traces back to an architectural weakness, and a rework would
  both fix it and make future development simpler, propose that rework to the
  user alongside the narrow patch: what it deletes, what it risks, what the
  patch would leave behind. Let the user choose; don't silently default to the
  band-aid.
- **Hex colours are forbidden in `.scss` outside `src/app/theme/`, `src/styles/`
  and `src/styles.scss`** (Stylelint `color-no-hex`), and so are ad-hoc `px`
  spacing values and media-query literals — both fail `npm run check`.
- **Component styles live in a sibling `.scss` file** (`styleUrl`), never inline
  in the `.ts`: Stylelint has no TS syntax installed, so inline styles are
  silently unlinted.
- [docs/design-language.md](docs/design-language.md) is the source for tokens,
  the shared component catalog (`src/app/shared/`), the density/sticky/overlay
  conventions and the recorded exceptions. Read it before adding a surface.
- Bearer JWT in `localStorage` is the entire auth story — no auth cookie, no
  session. A functional interceptor attaches it and clears it on `401`.

## Gotchas

- **Datetimes are stored as naive UTC.** Doctrine persists wall-clock values, so
  normalise anything incoming to UTC *before* persisting. Feed-supplied offsets
  that skip this make entries show up as "now".
- **SQLite search runs on the `entry_search` FTS5 index**, kept by triggers on `entry` and
  `entry_transcript` (`App\Doctrine\EntrySearchIndex`). A SQLite migration that rebuilds either
  table drops those triggers: run `EntrySearchIndex::install()` again in the same migration. A rebuild of
  `entry` also recreates `idx_entry_parent` without its `WHERE`: run `EntryParentIndex::installPartial()` too.
  A rebuild of `entry_state` does the same to its favourited and kept indexes: run
  `EntryStateMarkIndexes::installPartial()`.
- **Never nest `cdkDropList`s.** Nesting silently breaks cross-list drag; use
  sibling lists.
- **Migrations need their own verification.** `tests/bootstrap.php` builds the
  schema from ORM metadata, so no test ever executes a migration — a broken or
  dialect-wrong migration passes the whole suite green. CI has a dedicated leg
  that migrates from empty on both SQLite and MySQL, then runs
  `doctrine:schema:validate`. Keep it.
- **Run e2e through `composer e2e`, not raw phpunit.** Homebrew PHP ignores the
  macOS keychain, so the script builds a CA bundle containing the mkcert root;
  bare phpunit fails TLS verification against `https://localhost:8443`.
- **e2e is black-box against the single shared Docker stack.** Run it only from
  the checkout that ran `docker compose up`; a run from another checkout (a
  worktree) tests the wrong code. Both suites preflight-guard against this and
  fail fast naming the owning path (#615, `backend/bin/e2e-preflight.sh`).
- **Scan the dev log** after backend work — deprecations and swallowed errors
  surface there. The `dev` and `test` handlers rotate daily and keep 3 files
  (`monolog.yaml`, #596), so the active file is
  `backend/var/log/dev-YYYY-MM-DD.log`, not `dev.log`. Scan today's file, e.g.
  `ls -t backend/var/log/dev-*.log | head -1`. `dev.log` reaches back 3 days;
  the level stays `debug`. The dev file is JSON lines (#983); read it with
  `jq`, e.g. `ls -t backend/var/log/dev-*.log | head -1 | xargs tail -n 50 | jq .`.
- Symfony's `SendmailTransport` hardcodes `-bs`; a sendmail DSN needs an explicit
  `?command=` or mail fails silently after a `202`.

## Standing architectural constraint

**Keep a native Swift iOS client viable.** Bearer-token auth, stateless requests,
JSON in and `application/problem+json` out, no CSRF token, no browser-only inputs,
no `text/html` fallback. Run the design-time checklist in
[docs/architecture.md](docs/architecture.md) §6 against any new client-facing
endpoint; flag browser-coupled patterns rather than baking them in.

The OIDC boundary (`IdTokenModel` and friends in `Service/Identity/OAuth/Oidc/`) is a security
control, not ceremony — do not "simplify" it away, and do not delete
`OidcBoundaryTest`.

## Workflow

- **No Claude attribution anywhere**: no "Generated with Claude Code", `Co-Authored-By: Claude`
  or session-link lines in commits, PR bodies or GitHub comments.
- **Boy-scout principle.** An issue you come across that is easy to fix gets fixed, even when it is
  not part of the current task: commit it on its own and name it in the PR. Larger finds still get
  an issue or a separate session.
- **git-flow.** Feature branches off `develop`; PRs merge into `develop`, never
  `main`. Every merge to `develop` is shippable.
- **Branch names embed the GitHub issue number**: `feature/114-tag-triggered-deploy`,
  `fix/112-arbitrary-join-on`. **Every change starts from an issue**: when a request
  or a bug report has none, create one first and name the branch after it.
- `develop` is the repository's **default branch**, so a PR whose body says
  `Closes #NN` **auto-closes the issue on merge**. Keep writing `Closes #NN`;
  after a merge, verify the issue closed rather than closing it by hand.
- **Deploys are tag-triggered**: pushing a `vX.Y.Z-dev.N` tag on a `develop` commit
  runs `.github/workflows/deploy-strato.yml`, which requires that the commit is on
  `develop` and that CI was green on that exact SHA. A tag push runs the workflow
  file *as it exists at that tag*.
- The global gitignore hides `composer.lock`; this repo re-includes it with
  `!/composer.lock`. Keep it committed.
- Concurrent Claude sessions can share this checkout — **check before any
  `checkout`, `reset`, or `stash`**; another session may be mid-edit.

## Testing

- **Gate cadence: the full set runs once per branch, not per task** (#2525).
  - *During a task* (an SDD implementer included): run the tests that cover the code you
    touched, plus `composer cs`/`composer stan` on the changed files; for frontend, the
    relevant spec in the container. No full test legs, no `infection:diff`, no `npm run check`.
  - *Reviewers and the controller* do not rerun gates an implementer already ran with
    quoted output; they check the diff.
  - *Once, before the PR*, after the final review and `/simplify`: cs, stan, md, tramp, the
    MySQL leg, `composer infection:pre-pr` (the SQLite leg too), `composer perf` (skips itself when no query changed; not in
    CI), PhpStorm lint, `npm run check` and `npm run build`, started concurrently (Jest never
    alongside the test legs). This run is
    `finishing-a-development-branch`'s "verify tests" step, not an extra one.
  - *After a red gate*, rerun that gate and the tests covering the fix, not the whole set.
  - *Only the side that changed*: a docs-only or frontend-only branch skips the backend
    gates, and the reverse.
  - *No local rerun after merging `develop` or pushing* unless the merge had conflicts;
    CI covers it.
- Backend unit/integration: `php bin/phpunit` (SQLite; `composer infection:pre-pr` before a PR) natively, or
  `docker compose exec php composer test:parallel` (MySQL). Both legs are part of the
  pre-PR run; they can run at the same time.
- **Direct-invocation tests mislead.** A listener test that bypasses the dispatcher
  can assert something the real wiring makes impossible — back it with a
  functional test.
- **Commit the coverage map last.** `composer infection:pre-pr` and `infection:diff` update
  `backend/tests/CoverageMap/data`; an edit after that makes CI collect the coverage itself. Each branch writes only its own directory there; the release workflow
  folds those of branches deleted from origin into `base`, never do that on a branch (#3244).
- **Mutation testing gates changed lines.** CI runs Infection over the lines a PR
  touches (`composer infection:diff`), with `minMsi` in `infection.json5`. It is a
  ratchet: raise it as the tree catches up, never lower it to make a branch pass.
  A full sweep scores lower than the gate — that is expected and is not a
  regression. Escaped mutants arrive as PR annotations on the offending line.
- **Anything that runs tests in parallel must set `TEST_TOKEN`.** Workers share a
  SQLite file and the cache pools otherwise, and `tests/bootstrap.php` deletes the
  database at every process start — so siblings fail for reasons unrelated to the
  code under test. `tests/Support/WorkerIsolation.php` gives each token its own database
  and cache directory, and runs on MySQL and SQLite never share a cache directory; `doctrine.yaml` covers the MySQL dbname. Note that a
  mutation run reads any failing test as a killed mutant, so broken isolation
  inflates the score rather than breaking the build.
  Prove isolation with `infection --noop`: noop mutants leave the code unchanged,
  so **every** one of them must survive. Any reported kill is a false one.
- Frontend unit: `docker compose exec -T frontend npm test` (Jest, jsdom). Run every
  Jest-running command inside the Docker frontend container, `npm run check` included,
  never natively. Playwright smokes need Docker and are deliberately outside the CI gate.
- Both e2e suites run weekly in CI
  (`.github/workflows/e2e-rot-check.yml`) and open an `e2e-rot` issue when they
  break. Never give that workflow a `pull_request` trigger — the cost was
  weighed in #96.
- **An e2e spec must own the data it asserts on.** Reading whatever the seeded
  account happens to hold passes on a developer machine and fails on a fresh
  database; stub the route instead (see `frontend/e2e/magazine-kicker-one-line.spec.ts`),
  and leave the fixture behind exactly as it was found.
