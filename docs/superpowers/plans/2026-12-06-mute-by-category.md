# Mute by Category Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A fourth muted-term kind, `category`, that mutes an entry when one of its feed-declared category labels matches the term as a whole.

**Architecture:** `MutedTermKind::Category` reuses the Title normalisation and anchored pattern, applied to each label. The matcher reads labels in one batch through `EntryCategoryRepository::labelsByEntryIds()` only when a category term is in play, and hands them to `MutedEntryTextFactory`; the backfill prefilter adds an `EXISTS` on `entry_category.label`. The frontend adds the kind with labels in en/de/fr/es.

**Tech Stack:** Symfony 8.1 / PHP 8.5 / Doctrine; Angular 20, Transloco, Jest.

**Spec:** `docs/superpowers/specs/2026-12-06-mute-by-category-design.md` (issue #2745)

## Global Constraints

- Wire value of the new kind: `category`.
- Match = a displayed label (`entry_category.label`) normalised with `MutedTermText::normalizeWords`, matched by `MutedTermText::buildTitlePattern` (start to end).
- Normalisation and the vagueness rule (wildcard needs two letters or digits) are Title's.
- No migration (kind is a string column). Title terms never read categories.
- CLAUDE.md house rules: names, `final readonly`, no comments unless needed, `Response::HTTP_*`, PHPMD-clean touched files.
- Commits: `feat(#2745): …` / `test(#2745): …`.
- Gate cadence: per task only the tests covering the change + `composer cs`/`composer stan` on changed files; frontend spec in the container. Foreground commands only, no background shells or `sleep` loops.

## Review Focus

1. An entry with several categories where only the second matches → muted (Task 1 test `testACategoryTermMatchesAnyOfTheLabels`).
2. A label that only contains the term (`Motorsport` vs `sport`) → not muted (Task 1 test `testACategoryTermLeavesALabelThatOnlyContainsIt`).
3. An entry with no categories under a category term → not muted, (Task 2 test `testArrivalLeavesAnEntryWithoutCategories`).
4. Mixed-case / extra-whitespace labels (`  Sponsored   Content `) match `sponsored content` (Task 1 test).
5. A title term equal to a category label does not mute by category (Task 1 test `testATitleTermNeverReadsCategories`).

---

### Task 1: Category kind in the mute model

**Files:**
- Modify: `backend/src/Enum/MutedTermKind.php`
- Modify: `backend/src/Service/Library/Mute/Support/MutedTermText.php` (`requireNormalized` match arm)
- Modify: `backend/src/Service/Library/Mute/Model/MutedEntryTextModel.php`
- Modify: `backend/src/Service/Library/Mute/Model/MutedTermModel.php`
- Modify: `backend/src/Service/Library/Mute/Factory/MutedEntryTextFactory.php`
- Test: `backend/tests/Service/Library/Mute/Model/MutedTermModelTest.php`, `backend/tests/Service/Library/Mute/Factory/MutedEntryTextFactoryTest.php`, `backend/tests/Service/Library/Mute/Support/MutedTermTextTest.php`

**Interfaces:**
- Produces:
  - `MutedTermKind::Category = 'category'`
  - `MutedEntryTextModel::__construct(int $entryId, string $title, string $summary, ?AuthorHandleModel $handle, list<string> $categories)` — `$categories` normalised labels.
  - `MutedEntryTextFactory::buildForTerms(MatchableEntryModel $entry, list<MutedTermModel> $terms, list<string> $categoryLabels): MutedEntryTextModel` — raw labels in; normalised with `MutedTermText::normalizeWords` only when a Category term is among `$terms`, else `[]`.
  - `MutedTermModel`: Category pattern = `buildTitlePattern`; `isMatchedBy` true when any `$text->categories` entry `isFoundIn`; `findPrefilterFragment` as Words/Title.

- [ ] **Step 1: Write the failing tests**

`MutedTermTextTest`:
- `testACategoryTermNormalisesLikeATitle`: `requireNormalized(MutedTermKind::Category, '  Sponsored   CONTENT ')` === `'sponsored content'`.
- `testAVagueCategoryWildcardIsRefused`: `requireNormalized(MutedTermKind::Category, 'a*')` throws `MutedTermTooVagueException`.

`MutedTermModelTest` (build `MutedEntryTextModel` directly, title `''`, summary `''`, handle null):
- `testACategoryTermMatchesAWholeLabel`: term `sponsored`, categories `['sponsored']` → true.
- `testACategoryTermMatchesAnyOfTheLabels`: categories `['politics', 'sponsored']` → true.
- `testACategoryTermLeavesALabelThatOnlyContainsIt`: term `sport`, categories `['motorsport', 'sport news']` → false.
- `testACategoryWildcardMatchesLabels`: term `sponsor*`, categories `['sponsored content']` → true; term `?ews`, `['news']` → true.
- `testACategoryTermLeavesAnEntryWithoutCategories`: categories `[]` → false.
- `testATitleTermNeverReadsCategories`: Title term `sponsored`, title `'other'`, categories `['sponsored']` → false.
- `testACategoryTermNeverReadsTheTitle`: Category term `weekly roundup`, title `'weekly roundup'`, categories `[]` → false.
- `testACategoryTermPrefiltersOnItsLongestRun`: Category `sponsor*` → `findPrefilterFragment()` === `'sponsor'`.

`MutedEntryTextFactoryTest`:
- `testCategoryLabelsAreNormalisedForACategoryTerm`: labels `['  Sponsored   Content ', 'Café']` with a Category term → `categories` === `['sponsored content', 'café']`.
- `testCategoryLabelsAreLeftOutWithoutACategoryTerm`: same labels, only a Title term → `categories` === `[]`.
- Update existing calls to pass `[]` as `$categoryLabels`.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Library/Mute/Model/MutedTermModelTest.php tests/Service/Library/Mute/Factory/MutedEntryTextFactoryTest.php tests/Service/Library/Mute/Support/MutedTermTextTest.php`
Expected: FAIL (undefined case `Category` / argument count).

- [ ] **Step 3: Implement the interfaces above**

Every `match` on `MutedTermKind` in `src` gets a Category arm (`grep -rn "MutedTermKind::Title" src` lists them; `MutedTermCandidateRepository::applyTermPrefilter` is Task 2's — give it a temporary arm only if PHPStan needs it, Task 2 replaces it). Update every `buildForTerms` caller (`MutedEntryMatcher::findRows`) to pass `[]` for now.

- [ ] **Step 4: Run the tests to verify they pass, plus the module's suite**

Run: `php bin/phpunit tests/Service/Library/Mute` → PASS. `composer cs` and `vendor/bin/phpstan analyse` on the changed files → clean.

- [ ] **Step 5: Commit**

`git commit -m "feat(#2745): category kind in the mute model"`

---

### Task 2: Match categories on arrival and backfill

**Files:**
- Modify: `backend/src/Service/Library/Mute/MutedEntryMatcher.php`
- Modify: `backend/src/Repository/MutedTermCandidateRepository.php` (`applyTermPrefilter`)
- Test: `backend/tests/Service/Library/Mute/MutedEntryMatcherTest.php`, `backend/tests/Repository/MutedTermCandidateRepositoryTest.php`, `backend/tests/Service/Library/Mute/MutedTermBackfillTest.php`

**Interfaces:**
- Consumes: Task 1's `buildForTerms(..., list<string> $categoryLabels)`, `MutedTermKind::Category`; existing `EntryCategoryRepository::labelsByEntryIds(list<int>): array<int, list<string>>`.
- Produces: `MutedEntryMatcher` injects `EntryCategoryRepository $entryCategories`. Both `matchArrived` and `matchTerms` read labels once per call, through one private `findCategoryLabels(list<int> $entryIds, list<MutedTermModel> $terms): array<int, list<string>>` that returns `[]` without querying when no term is `Category`. `findRows` passes `$labels[$entryId] ?? []`.
- Candidate prefilter for Category: `EXISTS (SELECT 1 FROM App\Entity\EntryCategory entryCategory WHERE entryCategory.entry = entry AND entryCategory.label LIKE :fragment ESCAPE '<LikePattern::ESCAPE_CHARACTER>')`.

- [ ] **Step 1: Write the failing tests**

`MutedEntryMatcherTest` (real kernel, entries with `EntryCategory` rows persisted and flushed before matching, as ingest does):
- `testArrivalMutesAnEntryWhoseCategoryIsACategoryTerm`: term `sponsored`, entry categories `['News', 'Sponsored']` → `matchArrived` returns its id; the `muted_entry` row names the term.
- `testArrivalLeavesAnEntryWhoseCategoryOnlyContainsTheTerm`: term `sport`, category `Motorsport` → `[]`.
- `testArrivalLeavesAnEntryWithoutCategories`: term `sponsored`, no categories → `[]`.
- `testMatchTermsMutesByCategory`: `matchTerms([$categoryTerm], $candidates->findMatchableEntries([$id]))` → 1.

`MutedTermCandidateRepositoryTest`:
- `testACategorySlicePrefiltersOnTheLabels`: two entries in the range, one with category `Sponsored content`, one titled `Sponsored` without categories; `findCandidates(new MutedTermSliceModel($userId, MutedTermKind::Category, 'sponsor', 0, $max))` returns only the first.

`MutedTermBackfillTest`:
- `testABackfillMutesOlderEntriesByCategory`: an existing entry with category `Sponsored`, add a Category term `sponsor*`, `sweep(...)` → the entry is muted.

- [ ] **Step 2: Run to verify they fail**

Run: `php bin/phpunit tests/Service/Library/Mute tests/Repository/MutedTermCandidateRepositoryTest.php`
Expected: FAIL (no rows written / both candidates returned).

- [ ] **Step 3: Implement** per Interfaces.

- [ ] **Step 4: Run to verify they pass**

Run: `php bin/phpunit tests/Service/Library/Mute tests/Repository/MutedTermCandidateRepositoryTest.php tests/Repository/MutedEntryPredicateParityTest.php tests/Service/Ingestion/Ingest/ArrivedEntriesTest.php tests/Controller/Api/MutedTermControllerTest.php` → PASS. `composer cs`, PHPStan and `composer md` on the changed files → clean.

- [ ] **Step 5: Commit**

`git commit -m "feat(#2745): mute entries by category on arrival and backfill"`

---

### Task 3: Category kind in the settings UI

**Files:**
- Modify: `frontend/src/app/settings/muted-terms/muted-term.ts` (type + its doc line: add "or one of its categories (#2745)")
- Modify: `frontend/src/app/settings/muted-terms/muted-terms-section.component.ts` (`KIND_CHOICES` = `['words', 'account', 'title', 'category']`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`settings.mutedTerms.kind.category`, `.placeholder.category`, `.reason.category`, and the `caption`)
- Test: `frontend/src/app/settings/muted-terms/muted-terms-section.component.spec.ts`, `muted-posts.component.spec.ts`

Exact copy:

| key | en | de | fr | es |
|---|---|---|---|---|
| kind.category | Category | Kategorie | Catégorie | Categoría |
| placeholder.category | e.g. Sponsored | z. B. Anzeige | par ex. Sponsorisé | p. ej. Patrocinado |
| reason.category | Muted category “{{term}}” | Stummgeschaltete Kategorie „{{term}}“ | Catégorie masquée « {{term}} » | Categoría silenciada «{{term}}» |

Captions — append the category clause to the existing sentence:
- en: "Posts that mention one of these words, come from one of these accounts, or carry exactly one of these titles or categories are hidden from every list. …" (rest unchanged)
- de: "… oder genau einen dieser Titel oder eine dieser Kategorien tragen, …"
- fr: "… ou qui portent exactement l'un de ces titres ou l'une de ces catégories …"
- es: "… o que llevan exactamente uno de estos títulos o una de estas categorías …"

- [ ] **Step 1: Write the failing tests**

- section spec `adds a category term`: pick the `category` choice, type `Sponsored`, submit → request body `{ kind: 'category', term: 'Sponsored' }`; the wildcard hint is shown for `category`.
- muted-posts spec: a post with `mutedBy: { kind: 'category', term: 'sponsored' }` renders `Muted category “sponsored”`.

- [ ] **Step 2: Run to verify they fail**

Run (repo root): `docker compose exec -T frontend npx jest src/app/settings/muted-terms`
Expected: FAIL.

- [ ] **Step 3: Implement** the type, choice and copy above.

- [ ] **Step 4: Run to verify they pass**

Same command → PASS.

- [ ] **Step 5: Commit**

`git commit -m "feat(#2745): category kind in muted-terms settings"`

---

## Live check (controller, after the final review)

On localhost:4200: add a Category term matching a category shown under a real article, confirm the article leaves the list after matching completes and shows under "Show all muted posts" with the category reason; check that the four-way kind choice fits at 375 px wide.
