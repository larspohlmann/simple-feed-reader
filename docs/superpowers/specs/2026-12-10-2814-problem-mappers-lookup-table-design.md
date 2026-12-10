# Problem mappers as a lookup table (#2814)

## Intent

The 33 `src/Http/Problem/ExceptionProblems/*Problems` mappers spend 1,326 lines on 101 `instanceof` arms, almost
all of them a fixed `ApiProblem` wrapped in `new ResolvedProblem(...)`. Each mapper becomes a table of rows keyed by
exception class; the catalog does the matching once. The `application/problem+json` response stays byte-identical
for every arm: type slugs, titles, details, statuses, headers, extension members and the "expected 5xx" flag.

Non-goals: no change to `ProblemCatalog`'s order (authentication first, then mappers, then the framework, then the
opaque 500), to the framework arms, to the tag, or to which module owns which exception.

## Design

- **`ExceptionProblemsInterface`** loses `resolve()` and gains `problems(): array`, typed
  `array<class-string<\Throwable>, ApiProblem|MessageProblem|\Closure>`. Rows are tried in order, so a subclass row
  stays above its parent's (`SocialInteractionProblems`) exactly as its arm did.
- **A row is one of three things:**
  - an `ApiProblem` — the problem is fixed (a literal detail, no detail, or `ApiProblem::forStatus(…)`);
  - a `MessageProblem(type, title, status)` — the detail is the exception's message, the most common arm (50 of 101);
  - a closure `static fn (TheException $exception): ResolvedProblem` — for the arms that read a field, add headers
    or extension members, or are an expected 5xx (about ten).
- **`MessageProblem`** is a new `final readonly` value in `src/Http/Problem` next to `ApiProblem`, with
  `buildProblem(\Throwable $exception): ApiProblem`.
- **Arms that matched several classes** (`isProviderRefusal`, `isCredentialRefusal`, `isUnresolvable`) become one row
  per class sharing a local row value; the private `is…` helpers go.
- **`ProblemCatalog::mapped()`** walks mappers, then rows, and returns the first row whose class the exception is an
  instance of, turned into a `ResolvedProblem`: `ApiProblem` → `new ResolvedProblem($row)`, `MessageProblem` →
  `new ResolvedProblem($row->buildProblem($exception))`, closure → its result. A closure that returns anything but a
  `ResolvedProblem` is a programming error and throws `\LogicException` naming the exception class.

## Tests

- A characterisation snapshot, taken before any change, renders every one of the 101 mapped classes (instances
  built without their constructor, every field filled, then again with nullable fields null) through the container's
  `ProblemCatalog` and `ProblemResponseFactory`, and records body bytes, status, headers and `isServerFault()`. The
  same run after the change must diff empty. It is a verification step, not a committed test:
  `ProblemContractTest` already pins the contract end to end.
- The eleven `tests/Http/Problem/ExceptionProblems/*Test` call `->resolve()` on one mapper; they resolve through a
  `ProblemCatalog` built over that one mapper instead, assertions unchanged.
- `ProblemCatalogTest` gains: a fixed row, a message row, a closure row, row order within a mapper (subclass above
  parent wins), mapper order, and the `\LogicException` for a closure that returns something else.

## Docs

- CLAUDE.md: "Map a new one to HTTP by adding an arm to its module's … mapper" → "a row to its module's …
  mapper".

## Framework check

**Installed:** `framework.exceptions` maps a class to a status and log level only, with no type slug, title or
detail. Serializer's `ProblemNormalizer` emits a generic URL `type` rather than our slugs, which would break the
SPA and iOS contract. `#[WithHttpStatus]` would put HTTP into `Service/*/Exception`, which `DomainKnowsNoHttpRule`
forbids. None of them fits.
**Not installed:** nothing applies; a lookup table keyed by class is plain PHP.
