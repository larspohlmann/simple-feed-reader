# Problem mappers as a lookup table — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The 33 `*Problems` mappers return a table of rows keyed by exception class instead of a `match` of
`instanceof` arms; every rendered problem stays byte-identical.

**Architecture:** `ExceptionProblemsInterface::problems()` returns ordered rows (`ApiProblem`, `MessageProblem` or a
closure). `ProblemCatalog` walks mappers, then rows, and turns the first matching row into a `ResolvedProblem`.

**Tech Stack:** PHP 8.5, Symfony 8.1, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-10-2814-problem-mappers-lookup-table-design.md`

## Global Constraints

- Every mapped exception renders the same body bytes, status, headers and `isServerFault()` as before (#2814).
- Status codes are `Response::HTTP_*`, never a literal.
- Rows keep their arm's order within a mapper; a subclass row stays above its parent's.
- No comments beyond the house rule; the existing class docblocks on `ImageProblems` and `SocialInteractionProblems`
  stay if still true.
- Gate cadence per task: tests covering the touched code, `composer cs` and `composer stan` on changed files only.
  Foreground commands only, no background shells or polling loops.

## Review Focus

- A subclass and its parent both mapped in one mapper (`SocialInteractionProblems`: throttled/unavailable/outcome-
  unknown above unreachable): the subclass's row must win. Pinned by `ProblemCatalogTest` row-order test and the
  snapshot diff.
- A closure row whose exception has a nullable field (`SocialNetworkThrottledException::$retryAfterSeconds` null):
  no `Retry-After` header. Pinned by the snapshot's `[nulls]` variant.
- An expected 5xx (`UpdaterUnavailableException`, `EmbedDescriptionUnreachableException`): `isServerFault()` stays
  false, so nothing is logged. Pinned by the snapshot.
- A closure returning something other than a `ResolvedProblem`: `\LogicException`, never a silent 500 with a
  misleading log. Pinned in Task 2.
- An exception no row claims still reaches the framework arms and then the opaque 500. Pinned by existing
  `ProblemCatalogTest` cases.

---

### Task 1: `MessageProblem`

**Files:**
- Create: `backend/src/Http/Problem/MessageProblem.php`
- Test: `backend/tests/Http/Problem/MessageProblemTest.php`

**Interfaces:**
- Produces: `final readonly class App\Http\Problem\MessageProblem` with
  `__construct(public string $type, public string $title, public int $status)` and
  `buildProblem(\Throwable $exception): ApiProblem`.

- [ ] **Step 1: Write the failing test** `testTheDetailIsTheExceptionsMessage`:

```php
$problem = (new MessageProblem('backup_does_not_fit', 'The backup does not fit', Response::HTTP_CONFLICT))
    ->buildProblem(new \DomainException('Too many feeds.'));

self::assertSame(
    ['type' => 'backup_does_not_fit', 'title' => 'The backup does not fit', 'status' => 409, 'detail' => 'Too many feeds.'],
    $problem->toArray(),
);
```

- [ ] **Step 2: Run it** — `php bin/phpunit tests/Http/Problem/MessageProblemTest.php`, expect FAIL (class missing).
- [ ] **Step 3: Implement** the class; one-line docblock: a problem whose detail is the exception's own message.
- [ ] **Step 4: Run it** — expect PASS; `vendor/bin/phpcs` and `vendor/bin/phpstan analyse` on both files clean.
- [ ] **Step 5: Commit** — `refactor(#2814): a message problem takes its detail from the exception`.

### Task 2: Mappers as tables, catalog walks the rows

**Files:**
- Modify: `backend/src/Http/Problem/ExceptionProblems/ExceptionProblemsInterface.php`
- Modify: `backend/src/Http/Problem/ProblemCatalog.php` (`mapped()` and a private row resolver)
- Modify: all 33 `backend/src/Http/Problem/ExceptionProblems/*Problems.php`
- Create: `backend/tests/Http/Problem/ExceptionProblems/SingleMapperCatalog.php`
- Modify: the 11 `backend/tests/Http/Problem/ExceptionProblems/*Test.php`, `backend/tests/Http/Problem/ProblemCatalogTest.php`
- Modify: `CLAUDE.md` (the "Map a new one to HTTP" sentence)

**Interfaces:**
- Consumes: `MessageProblem` from Task 1.
- Produces:
  - `ExceptionProblemsInterface::problems(): array`, docblock
    `@return array<class-string<\Throwable>, ApiProblem|MessageProblem|\Closure>` and one line: rows are tried in
    order, so a subclass row goes above its parent's. `resolve()` is removed.
  - `SingleMapperCatalog::resolve(ExceptionProblemsInterface $mapper, \Throwable $exception): ResolvedProblem` —
    a `ProblemCatalog` over that one mapper, `NullLogger`, `debug: false`, path `'/api/test'`.

- [ ] **Step 1: Write the failing `ProblemCatalogTest` cases.** Replace the `claiming()` helper's anonymous mapper
  with one returning `problems()`; add, with an anonymous `ExceptionProblemsInterface`:
  - `testAFixedRowIsTheProblemAsWritten` — row `\DomainException::class => new ApiProblem('fixed', 'Fixed', 409, 'Always this.')`;
    resolving `new \DomainException('ignored')` gives `problem->toArray()` `['type' => 'fixed', 'title' => 'Fixed', 'status' => 409, 'detail' => 'Always this.']`, headers `[]`, extensions `[]`.
  - `testAMessageRowTakesTheDetailFromTheException` — `new MessageProblem('told', 'Told', 422)`; detail is `'the reason'`
    for `new \DomainException('the reason')`.
  - `testAClosureRowBuildsTheWholeResolvedProblem` — closure `static fn (\DomainException $exception): ResolvedProblem => new ResolvedProblem(new ApiProblem('custom', 'Custom', 503), ['Retry-After' => '5'], ['extra' => 1], expected: true)`;
    `assertSame` on the returned object.
  - `testTheFirstMatchingRowWinsSoASubclassRowGoesFirst` — rows `\LengthException::class` (type `'length'`) then
    `\LogicException::class` (type `'logic'`): `\LengthException` → `'length'`, `\DomainException` → `'logic'`.
  - `testAClosureThatReturnsNoResolvedProblemIsAProgrammingError` — closure returning `'oops'`;
    `expectException(\LogicException::class)`, message contains `\DomainException::class`.
  Keep `testTheMapperThatOwnsAnExceptionAnswersForItInAnyOrder` and the rest passing unchanged in substance.
- [ ] **Step 2: Run** `php bin/phpunit tests/Http/Problem/ProblemCatalogTest.php` — expect FAIL.
- [ ] **Step 3: Change the interface and `ProblemCatalog::mapped()`.** Walk mappers in order, then each mapper's
  rows; first `instanceof` match returns the resolved row: `ApiProblem` → `new ResolvedProblem($row)`,
  `MessageProblem` → `new ResolvedProblem($row->buildProblem($exception))`, closure → its result, which must be a
  `ResolvedProblem` or `\LogicException(sprintf('The problem row for %s did not build a resolved problem.', $exception::class))`.
  Keep each method short (PHPMD-clean).
- [ ] **Step 4: Convert all 33 mappers.** Each implements `problems()` returning `[Class::class => row, …]` in the
  old arm order:
  - fixed detail, no detail, `ApiProblem::forStatus(X)` → that `ApiProblem` as the row;
  - `$exception->getMessage()` as the detail, nothing else read → `new MessageProblem(type, title, status)`;
  - anything else (a field, `sprintf`, `forStatus(X, $exception->getMessage())`, `$exception->errors`, headers,
    `extensions:`, `ResolvedProblem::expected`) → `static fn (TheException $exception): ResolvedProblem => …`
    keeping the arm's expression; `SocialInteractionProblems`' `throttled()`/`serviceFailure()` become closures
    (a shared local closure for the two `serviceFailure` rows).
  - `AiProblems::isProviderRefusal`, `SocialProblems::isCredentialRefusal`/`isUnresolvable` → one row per class,
    the rows sharing a local variable holding the `MessageProblem`; the helpers go.
  Format a row on one line when it fits in 120 columns, else break the constructor arguments one per line.
- [ ] **Step 5: Run** `php bin/phpunit tests/Http/Problem/ProblemCatalogTest.php tests/Http/Problem/ProblemContractTest.php`
  — expect PASS.
- [ ] **Step 6: Move the 11 mapper tests to `SingleMapperCatalog::resolve()`.** Same assertions; drop
  `assertNotNull`. A "belongs to another module" test asserts the result's `problem->type` is `'internal_error'`.
  Run `php bin/phpunit tests/Http/Problem` — expect PASS.
- [ ] **Step 7: Snapshot diff.** Run
  `php /private/tmp/claude-501/s/493252288551/scratchpad/golden.php "$PWD" /private/tmp/claude-501/s/493252288551/scratchpad/classes.txt > /private/tmp/claude-501/s/493252288551/scratchpad/after.json && diff /private/tmp/claude-501/s/493252288551/scratchpad/before.json /private/tmp/claude-501/s/493252288551/scratchpad/after.json`
  — expect no output (the class list was taken from the pre-change mappers; do not regenerate it).
- [ ] **Step 8: CLAUDE.md:** "Map a new one to HTTP by adding an arm to its module's" → "Map a new one to HTTP by
  adding a row to its module's".
- [ ] **Step 9: Gates on changed files:** `vendor/bin/phpcs` and `vendor/bin/phpstan analyse` over
  `src/Http/Problem tests/Http/Problem`, `vendor/bin/phpmd src/Http/Problem text phpmd.xml.dist` (or the
  `composer md` ruleset) — all clean.
- [ ] **Step 10: Commit** — `refactor(#2814): problem mappers are tables of rows the catalog walks`.
