# Fill a Saved Search on Save Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A new saved search holds its newest matches as soon as the save answers.

**Architecture:** A new service runs the search being saved, passes the rows through the saved-search matcher and
stores the matches. `SavedSearchEditor` calls it before the existing 8-second sweep, which stays as it is.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-15-2987-fill-saved-search-on-save-design.md`

## Global Constraints

- No migration, no API or frontend change, no new dependency.
- The fill takes `EntryQuery::MAX_LIMIT` (100) rows, read and unread, newest first.
- Only `SearchEngineUnavailableException` is caught; it is logged as a warning.
- CLAUDE.md's clean-code rules; every touched `src` file PHPMD-clean. Commits: `type(#2987): lower-case summary`, no
  attribution lines.
- The worktree has no `backend/vendor`: run `composer install` there, never symlink it. Docker serves the main
  checkout, so tests run natively.

## Review Focus

- Every match is already read: the saved search still holds them.
- A whole-word or phrase search: the fill uses the saved mode, so "art" saved as a whole word does not store "party".
- The engine is down while the interactive search falls back: nothing is stored, one warning, the save succeeds.
- The search finds nothing: the save succeeds and the search is empty.
- A term already saved is saved again: no fill runs.

---

### Task 1: Fill from the search result on create

**Files:**
- Create: `backend/src/Service/Library/Search/Membership/SavedSearchResultFill.php`
- Modify: `backend/src/Service/Library/Search/SavedSearchEditor.php` (constructor, `create()`)
- Test: `backend/tests/Service/Library/Search/Membership/SavedSearchResultFillTest.php` (new),
  `backend/tests/Service/Library/Search/SavedSearchEditorTest.php`

**Interfaces:**
- Consumes: `EntrySearchInterface::search(EntrySearchQuery): EntrySearchResultModel`,
  `SavedSearchTerms::buildTermModel(SavedSearch): SavedSearchTermModel`,
  `SavedSearchMatcherInterface::matchingIds(array $searches, array $candidateEntryIds): array`,
  `SavedSearchMembershipWriterInterface::insertMissing(array $entryIdsBySavedSearchId, \DateTimeImmutable $matchedAt): int`.
- Produces: `final readonly class SavedSearchResultFill` with
  `__construct(EntrySearchInterface $search, SavedSearchMatcherInterface $matcher, SavedSearchMembershipWriterInterface $memberships, ClockInterface $clock, LoggerInterface $logger)`
  and `fillFromSearchResult(SavedSearch $savedSearch): void`.

- [ ] **Step 1: Write the failing unit tests** in `SavedSearchResultFillTest` (a `DbTestCase`; container
  `LikeEntrySearch` and `SavedSearchEntryMembershipRepository`, `MockClock`, `RecordingLogger`,
  `RecordingSavedSearchMatcher` where a call is asserted, the container's `DatabaseSavedSearchMatcher` otherwise;
  members read through `TranscriptSearchFixtures::memberEntryIds()`). Entries sit in a feed the owner subscribes to.
  - `testTheSearchResultBecomesMembers`: "climate" over one matching and one other entry; members
    `=== [$hit->requireId()]`.
  - `testReadEntriesAreStoredToo`: the matching entry has an `EntryState` that is read; members
    `=== [$hit->requireId()]`.
  - `testTheSavedModeDecidesWhatMatches`: "art" saved whole-word, entries titled "art fair" and "party"; only
    "art fair" is a member. The same for the phrase "climate change" against "climate change" and
    "change of climate".
  - `testTheNewestHundredAreTaken`: 101 matching entries one minute apart; the recording matcher received exactly one
    call with 100 candidates, without the oldest entry's id.
  - `testOnlyWhatTheMatcherConfirmsIsStored`: two entries match the search, the recording matcher confirms one; only
    that one is a member.
  - `testNoResultStoresNothing`: a term without matches; members `=== []`, no log record.
  - `testAnUnavailableEngineIsLoggedAndStoresNothing`: the matcher throws
    `new SearchEngineUnavailableException('down')`; members `=== []`, one record, level `warning`, the exception under
    the context key `exception`.
- [ ] **Step 2: Write the failing editor tests** in `SavedSearchEditorTest`.
  - `testANewSavedSearchHoldsAMatchTooYoungForTheSweep`: an entry created now (inside
    `SettledCeiling::SETTLE_SECONDS`, so the sweep cannot reach it) that matches is a member after `save()`.
  - `testSavingAnExistingTermDoesNotFillAgain`: save, then add a matching entry created now, then save again; the new
    entry is not a member.
- [ ] **Step 3: Run them to see them fail.** From `backend/`:
  `php bin/phpunit tests/Service/Library/Search/Membership/SavedSearchResultFillTest.php tests/Service/Library/Search/SavedSearchEditorTest.php`.
  Expected: errors for the missing class, and the first editor test fails on an empty member list. The second editor
  test passes already; it pins behaviour the change must keep.
- [ ] **Step 4: Implement** `SavedSearchResultFill::fillFromSearchResult()` as the spec's three steps. Build the query
  with `new EntrySearchQuery($savedSearch->getUser()->requireId(), $terms, limit: EntryQuery::MAX_LIMIT)`.
  Inject it into `SavedSearchEditor` as `$resultFill` and call it in `create()` after the slug flush, before
  `sweepOne()`.
- [ ] **Step 5: Run Step 3's command, then** `php bin/phpunit tests/Service/Library/Search tests/Controller/Api --filter SavedSearch`.
  Expected: all pass. If a controller test pinned a young entry as absent after a create, report it; do not change it
  silently.
- [ ] **Step 6: Lint the changed files.** `vendor/bin/phpcs` and `vendor/bin/phpstan analyse` on the four files, and
  `composer md`. Expected: no findings.
- [ ] **Step 7: Commit** as `fix(#2987): fill a new saved search from its search result`.
