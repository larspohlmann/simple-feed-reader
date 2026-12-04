# Muted-term wildcards Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Words and Title muted terms accept `*` (any run of characters) and `?` (exactly one character).

**Architecture:** `MutedTermText` (a `Support/` helper) turns a normalised needle into a glob regex: literal pieces are `preg_quote`d, wildcards become character classes that never match the title/summary separator `\x1F`. `MutedTermModel` holds the compiled pattern and the longest literal piece (a cheap `str_contains` precheck). The SQL prefilter fragment is taken from wildcard-free pieces only. A term with a wildcard and fewer than two letters/digits is refused with a new typed exception.

**Tech Stack:** PHP 8.5 / Symfony 8.1, PHPUnit 12; Angular 20 + Transloco, Jest.

**Spec:** GitHub issue #2736 (`gh issue view 2736`).

## Global Constraints

- `*` matches any run of characters, including none and spaces; `?` exactly one character of any kind. A wildcard also matches its own character. No escape, no flag, no new kind, no migration.
- Words: a wildcard never crosses from title into summary (`\x1F`, `MutedTermText::FIELD_SEPARATOR`). The word-edge rule is unchanged: an end of the needle that is a literal letter/digit needs a word edge; a wildcard end gets no edge check.
- Title: the whole normalised title must match (anchored `^…$`).
- Account terms are untouched (`*`/`?` stay literal there).
- Matching runs on the normalised text, as today (lowercase, NFC, whitespace collapsed).
- **Ruling (recorded here):** the "at least two letters or digits outside the wildcards" rule applies only to terms that contain a wildcard. Plain terms keep today's rules, so `(g+)` (one letter) and single-character terms stay valid.
- Copy in en, de, fr, es. CLAUDE.md Clean Code rules and verb table apply.

## Review Focus

1. A stored Title term ending in `?` (`is this the end?`) still matches that literal title — pinned in Task 1.
2. Regex metacharacters next to a wildcard stay literal: Words `(g+)*` matches `(g+)tablet`, not `ggg` — pinned in Task 1.
3. `*` in Words never spans title and summary — pinned in Task 1.
4. Backfill of `*coin` finds a post titled "Bitcoin fällt": the LIKE fragment must not contain `*` — pinned in Task 1 (backfill test).
5. Restore skips a vague wildcard term instead of failing the whole restore — pinned in Task 2.

---

### Task 1: Wildcard matching and prefilter

**Files:**
- Modify: `backend/src/Service/Library/Mute/Support/MutedTermText.php`
- Modify: `backend/src/Service/Library/Mute/Model/MutedTermModel.php`
- Test: `backend/tests/Service/Library/Mute/Support/MutedTermTextTest.php`, `backend/tests/Service/Library/Mute/Model/MutedTermModelTest.php`, `backend/tests/Service/Library/Mute/MutedTermBackfillTest.php`

**Interfaces:**
- Produces:
  - `MutedTermText::buildWordsPattern(string $needle): string` — now wildcard-aware (same name, callers unchanged).
  - `MutedTermText::buildTitlePattern(string $needle): string` — `/^…$/u`.
  - `MutedTermText::findLongestLiteral(string $needle): string` — the longest wildcard-free piece by byte length, `''` when there is none.
  - `MutedTermText::hasWildcard(string $needle): bool` — true when it holds `*` or `?`.
  - `MutedTermText::findPrefilterFragment(string $needle): ?string` — same contract; runs are taken from wildcard-free pieces only.
  - `MutedTermText::hasWords()` keeps its signature; its precheck uses `findLongestLiteral()`.
  - `MutedTermModel`: Title terms match through `buildTitlePattern()` (precheck `str_contains($title, literal)`), Words terms through `buildWordsPattern()` (same precheck). Build both lazily or per kind in the constructor; Account builds neither.

- [ ] **Step 1: Write the failing tests.** Add rows to `MutedTermTextTest::wordMatches()` (term, title, expected):
  - `'*coin'`, `'Bitcoin fällt'`, true
  - `'coin'`, `'Bitcoin fällt'`, false (existing rule, guards the edge)
  - `'trump*'`, `'Trumpism rises'`, true
  - `'trump*'`, `'Antitrumpism'`, false (leading literal letter keeps its edge)
  - `'colo?r'`, `'Colour me'`, true; `'colo?r'`, `'Color me'`, false (`?` is exactly one character)
  - `'(g+)*'`, `'(g+)Tablet'`, true; `'(g+)*'`, `'ggg Tablet'`, false
  - `'elon * says'`, `'Elon Musk says'`, true
  - `'a*z'`, `'abc xyz'`, true (spans spaces)

  New test `testAWildcardNeverSpansTheTitleAndTheSummary`: `hasWords(buildEntryWords('Elon', 'says hello'), 'elon*says')` is false; `hasWords(buildEntryWords('Elon', 'says'), 'elon?says')` is false.

  New data-provider rows for `fragments()`: `'*coin'` → `'coin'`; `'bitc*oin'` → `'bitc'`; `'??'` → null; `'(g+)*'` → `'(g+)'`.

  New data-provider test for `findLongestLiteral`: `'elon * reports'` → `' reports'`; `'*'` → `''`; `'fc bayern'` → `'fc bayern'`.

  `MutedTermModelTest`: `testATitleTermWithAWildcardMatchesThePrefixedTitles` — Title `'breaking: *'` matches title text `'breaking: storm'`, not `'not breaking: storm'`; `testATitleTermEndingInAQuestionMarkStillMatchesItsOwnTitle` — Title `'is this the end?'` matches `'is this the end?'` and `'is this the end!'`, not `'is this the end'`. Extend `testFindPrefilterFragment` with Words `'*coin'` → `'coin'`.

  `MutedTermBackfillTest`: a Words term `*coin` mutes an entry titled `Bitcoin fällt` and not one titled `Coinbase news` (the literal end `n` keeps its word edge). Follow the file's existing setup helpers.
- [ ] **Step 2: Run them, see them fail.** `php bin/phpunit tests/Service/Library/Mute` — expect the new rows to FAIL.
- [ ] **Step 3: Implement.** Wildcard pieces: `*` → `[^\x{1F}]*`, `?` → `[^\x{1F}]`. Split the needle with `preg_split('/([*?])/', $needle, -1, PREG_SPLIT_DELIM_CAPTURE)`; quote the rest with `preg_quote($piece, '/')`. Edge lookarounds stay as in `buildWordsPattern` today (they already skip a non-word end, and `*`/`?` are non-word). Prefilter: split on `[*?]`, apply `PREFILTER_RUN_PATTERN` to each piece, keep the longest run.
- [ ] **Step 4: Run them, see them pass** — same command, all green. Then break one thing per pin (e.g. let `*` become `.*`, drop the precheck change) and quote the FAIL.
- [ ] **Step 5: `composer cs` and `composer stan` on the changed files; commit** `feat(#2736): match wildcards in words and title muted terms`.

### Task 2: Refuse vague wildcard terms

**Files:**
- Create: `backend/src/Service/Library/Mute/Exception/MutedTermTooVagueException.php` (`final class … extends \RuntimeException`)
- Modify: `backend/src/Service/Library/Mute/Support/MutedTermText.php` (`requireNormalized`)
- Modify: `backend/src/Http/Problem/ExceptionProblems/MutedTermProblems.php`
- Modify: `backend/src/Service/Operations/Backup/Dto/AccountLine.php` (`parseNormalizedTerm` catches both exceptions)
- Modify: `backend/src/Service/Library/Mute/Factory/MutedTermFactory.php` (`@throws` line only)
- Test: `MutedTermTextTest`, `tests/Http/Problem/ExceptionProblems/MutedTermProblemsTest.php`, `tests/Controller/Api/MutedTermControllerTest.php`, the AccountLine/restore test that already covers skipped muted terms (find it with `grep -rn parseNormalizedTerm\|mutedTerms tests/Service/Operations/Backup`)

**Interfaces:**
- Consumes: `MutedTermText::hasWildcard()` from Task 1.
- Produces: problem type `muted_term_too_vague`, status 422, title `Muted term too vague`, detail `A term with a wildcard needs at least two letters or digits besides it.`

- [ ] **Step 1: Failing tests.** `MutedTermTextTest`: data provider `vagueTerms` with Words `*`, Title `* *`, Words `?*`, Words `a*`, Title `?1?` → `expectException(MutedTermTooVagueException::class)`; and a provider of accepted terms: Words `ab*`, Words `5?g`, Title `breaking: *`, Words `(g+)` (no wildcard, one letter), Words `x` (no wildcard), Account `*a` is out of scope (Account normaliser runs, no vague check — assert it returns `'*a'`). Controller provider row `'too vague' => [['kind' => 'words', 'term' => 'a*'], 'muted_term_too_vague']`. Problems test: the new arm maps to 422 and the type. Restore test: a backup with a `words` term `*` and a valid term restores only the valid one.
- [ ] **Step 2: Run, see FAIL.**
- [ ] **Step 3: Implement.** In `requireNormalized`, after the blank check, for Words/Title: when `hasWildcard($normalized)` and the count of `\p{L}`/`\p{N}` characters is under 2, throw. Keep `requireNormalized` short — extract the check to a private static method named for the act.
- [ ] **Step 4: Run, see PASS;** break the threshold (2 → 1) and quote the FAIL.
- [ ] **Step 5: cs/stan on changed files; commit** `feat(#2736): refuse wildcard muted terms without two letters or digits`.

### Task 3: Frontend hint and problem copy

**Files:**
- Modify: `frontend/src/app/settings/muted-terms/muted-terms-section.component.html` (pass `[hint]` to the `app-field`)
- Modify: `frontend/src/app/settings/muted-terms/muted-terms-section.component.ts` (a computed hint: the translated `settings.mutedTerms.wildcardHint` for `words`/`title`, `null` for `account`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `frontend/src/app/settings/muted-terms/muted-terms-section.component.spec.ts`

**Interfaces:** consumes problem type `muted_term_too_vague` from Task 2.

Copy (exact):

| key | en | de | fr | es |
|---|---|---|---|---|
| `settings.mutedTerms.wildcardHint` | `* stands for any characters, ? for exactly one.` | `* steht für beliebige Zeichen, ? für genau eines.` | `* remplace n'importe quels caractères, ? exactement un.` | `* sustituye cualquier secuencia de caracteres; ?, exactamente uno.` |
| `problem.muted_term_too_vague` | `A term with * or ? needs at least two letters or digits.` | `Ein Begriff mit * oder ? braucht mindestens zwei Buchstaben oder Ziffern.` | `Un terme avec * ou ? doit contenir au moins deux lettres ou chiffres.` | `Un término con * o ? necesita al menos dos letras o cifras.` |

One key serves both kinds; the copy is the same.

- [ ] **Step 1: Failing spec.** The form shows the hint text for `words` and `title`, and no `.hint` for `account`; a `muted_term_too_vague` 422 shows the translated problem text in `.add-error`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/settings/muted-terms` is NOT possible from a worktree (the container mounts the main checkout); run `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/settings/muted-terms` inside `frontend/` of the worktree. See FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, see PASS.**
- [ ] **Step 5: Commit** `feat(#2736): hint at wildcards in the muted-term form`.
