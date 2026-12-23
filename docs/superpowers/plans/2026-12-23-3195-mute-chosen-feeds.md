# Muted Terms for Chosen Feeds Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A muted term can apply to all feeds or to only the subscriptions the user chooses.

**Architecture:** The choice is stored on the term and applied when a post is matched, so no list or count query changes.
Every matching path passes one check in `MutedEntryMatcher`; changing a term's feeds corrects the rows already written.
The backend lands first (Tasks 1–6) and every response keeps its old fields, so no commit breaks the app.

**Tech Stack:** Symfony 8.1 / PHP 8.5, Doctrine ORM 3.6, MySQL and SQLite, Angular 22 signals, Angular CDK Dialog,
Transloco, PHPUnit, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-23-3195-mute-chosen-feeds-design.md`

## What the spec left to the builder

- **The link** is a unidirectional many-to-many on `MutedTerm`, no entity of its own.
- **A slice against a change of feeds:** a named `symfony/lock` per term, taken by both. A change waits for the running slice,
  then removes its rows for dropped feeds and restarts its mark: the outcome the spec asks for, without an extra column. A lock
  on the term's row was tried first and dropped: on MySQL an arriving post's `muted_entry` insert needs that row too, and the
  two deadlocked.
- **A replaced subscription:** `PrivateFeeds` copies the links through `MutedTermRepository`; a repository is no module, so
  there is no cycle.
- **The picker's list** is the feed directory's checklist, lifted to `shared/checklist/`. Its removable chips come with it, so
  the tag picker's chips are not copied. If `frontend/src/app/shared/pill` is on `develop` when Task 7 starts, the chips use it.
- **Virtual scrolling** is decided by the measurement in Task 10.

## Global Constraints

- Work only in this worktree, on `feature/3195-mute-chosen-feeds`. No new dependency.
- "No feeds" is never "all feeds": not in the database, the API, the matcher, a restore or the picker.
- No list or count query changes; `MutedEntryDql` and `MutedEntrySql` stay as they are.
- `CLAUDE.md` applies: verbs from its table, no abbreviations, no comment unless a reader would get the code wrong without it,
  `requireId()`, `Response::HTTP_*`, queries only in `src/Repository`, no PHPStan rule edits or ignores. If PHPMD fires, fix the
  design; a class made only to get under a count is not a fix.
- Styles in the sibling `.scss`, tokens only: no hex, no ad-hoc `px`. Texts in all four dictionaries; French *vous*, Spanish *tú*.
- Commits: `type(#3195): lower-case summary`, no attribution lines. Merge `origin/develop` into the branch after each task.
- Never run `docker compose` from this worktree: it rebinds the shared stack.
- Setup, once: `composer install` in `backend/` (never a symlinked `vendor`), and `npm ci` through the container below.
- Backend tests: `php bin/phpunit <path>` from `backend/`. Frontend tests, from the worktree root:
  `docker run --rm -v "$PWD/frontend:/app" -v sfr-3195-node-modules:/app/node_modules -w /app node:26-slim npx jest <paths>`
- Per task: the tests it names, plus `composer cs` and `composer stan`, or `npx tsc --noEmit -p tsconfig.app.json`, ESLint,
  Stylelint and Prettier on the changed files. The full gates run once, in Task 10. Foreground commands only.

## Review Focus

1. **Someone with 900 feeds checks nearly all of them:** the choice saves; the limit is 5000 ids, as for other bulk requests
   (Task 4).
2. **The subscriptions cannot be loaded:** the picker says so and offers a retry, and Save stays off (Task 8).
3. **A checked feed was unsubscribed in another tab:** Save is refused, the dialog stays open with the message, the term keeps
   its feeds (Task 8).
4. **A term names a feed the picker does not offer**, such as an RSS feed on an Account term set through the API: it shows as
   a chip and saving does not drop it silently (Task 8).
5. **An Account term, and no social feed is followed:** the picker says why its list is empty (Task 8).

---

### Task 1: A term stores its feeds

**Files:**
- Create: `backend/migrations/Version20261223120000.php`, `backend/tests/Entity/MutedTermTest.php`
- Modify: `backend/src/Entity/MutedTerm.php`, `backend/src/Repository/MutedTermRepository.php`, `backend/tests/Support/MutesEntries.php`,
  `backend/tests/Service/Operations/Backup/Support/BackupSchemaCoverageTest.php`
- Test: also `backend/tests/Repository/MutedTermRepositoryTest.php`

**Interfaces produced:**

```php
// MutedTerm; column all_feeds, default true; join table muted_term_subscription, both keys ON DELETE CASCADE
public function isForAllFeeds(): bool;
/** @return list<Subscription> lowest id first; empty for a term on all feeds, and for one with no feed left */
public function getSubscriptions(): array;
/** @param list<Subscription> $subscriptions may be empty: a term with no feed left */
public function restrictToSubscriptions(array $subscriptions): void;
public function applyToAllFeeds(): void;
public function addSubscription(Subscription $subscription): void;

// MutedTermRepository
/** @param list<int> $termIds
 *  @return array<int, list<int>> keyed by term id; no key for a term whose feeds are all gone */
public function findChosenFeedIds(array $termIds): array;

// tests/Support/MutesEntries: links the user's subscriptions to these feeds; no feed = a term with no feed left
private function persistRestrictedTerm(User $user, MutedTermKind $kind, string $term, Feed ...$feeds): MutedTerm;
```

- [ ] **Step 1: Write the failing tests**

| Test | Assertions |
|---|---|
| `MutedTermTest::testANewTermAppliesToAllFeeds` | `isForAllFeeds()` true, `getSubscriptions()` `[]` |
| `…::testRestrictingReplacesTheChosenFeeds` | restrict to A, B, then B, C: exactly B, C; not for all feeds |
| `…::testARestrictionWithoutFeedsIsNotAllFeeds` | `restrictToSubscriptions([])`: `isForAllFeeds()` false |
| `…::testApplyingToAllFeedsForgetsTheChosenOnes` | `isForAllFeeds()` true, `[]` |
| `MutedTermRepositoryTest::testUnsubscribingTakesTheFeedOutOfTheTerm` | `DELETE FROM subscription` by raw SQL, then clear: the other feed remains |
| `…::testUnsubscribingTheLastFeedLeavesTheTermRestricted` | same with one feed: `isForAllFeeds()` false, `[]` |
| `…::testFindForUserReadsTheChosenFeedsInOneQuery` | two restricted terms, both `getSubscriptions()` read: one recorded query names `muted_term_subscription` |
| `…::testFindChosenFeedIdsIsKeyedByTerm` | `[$first => [$feedA, $feedB], $second => [$feedB]]`; `[]` for no ids |

- [ ] **Step 2: Run them.** Expected: FAIL, unknown methods.
- [ ] **Step 3: Implement.** `restrictToSubscriptions()` keeps the links both choices share. `findForUser()` fetch-joins
  `term.subscriptions`. `findChosenFeedIds()` selects `IDENTITY(subscription.feed)` as scalars; it hydrates no entity.
- [ ] **Step 4: Declare both fields** in `BackupSchemaCoverageTest::NOT_BACKED_UP` with the reason `Carried from Task 6 of #3195.`
  Task 6 removes it.
- [ ] **Step 5: Write the migration** after `Version20261221120000` (one `ADD COLUMN`) and `Version20261129230000` (a table per
  platform): `skipIf` applied, `isTransactional(): false`, working `down()`. Take the index and key names from
  `bin/console doctrine:schema:create --dump-sql` on each platform.
- [ ] **Step 6: Verify it on both databases.** With `DATABASE_URL=sqlite:///%kernel.project_dir%/var/migration-check.db`, then with
  the Docker MySQL server and a fresh database `feedreader_test_wt3195_migrations`: `doctrine:migrations:migrate -n`,
  `doctrine:schema:validate`, then `doctrine:migrations:execute --down` and `--up` of this version, validate again. Expected:
  both mapping and database "in sync" each time. Before the `--down`, insert a term and check it reads `all_feeds = 1`.
- [ ] **Step 7: Run the tests and the coverage test.** Expected: PASS.
- [ ] **Step 8: Commit** `feat(#3195): store the feeds a muted term applies to`

### Task 2: Matching honours the feeds

**Files:**
- Modify: `backend/src/Service/Library/Mute/{MutedEntryMatcher,MutedTermBackfill}.php`, its
  `Model/{MutedTermModel,MatchableEntryModel,MutedTermSliceModel}.php`,
  `backend/src/Repository/{MutedTermRepository,MutedTermCandidateRepository,MutedEntryRepository}.php`
- Test: `backend/tests/Service/Library/Mute/{MutedEntryMatcherTest,MutedTermBackfillTest}.php`,
  `backend/tests/Service/Library/Mute/Model/MutedTermModelTest.php`, `backend/tests/Repository/{MutedTermCandidateRepositoryTest,MutedEntryRepositoryTest}.php`

**Interfaces:**
- Consumes: `findChosenFeedIds()`, `persistRestrictedTerm()` from Task 1.
- Produces:

```php
MutedTermModel::__construct(int $id, int $userId, MutedTermKind $kind, string $needle, ?array $feedIds); // null = all feeds, [] = none; no default
MutedTermModel::isForFeed(int $feedId): bool;
MutedTermModel::fromTerm(MutedTerm $term, ?array $feedIds): self;   // required, so no caller can forget it
MatchableEntryModel::__construct(int $entryId, int $feedId, string $title, ?string $summary, ?SocialNetwork $network, ?string $authorUrl);
MutedTermSliceModel::__construct(int $userId, MutedTermKind $kind, ?string $prefilterFragment, int $afterEntryId, int $upToEntryId, ?array $feedIds);
/** @param list<int> $feedIds */
MutedEntryRepository::deleteForUserInFeeds(int $userId, array $feedIds): void;
```

- [ ] **Step 1: Write the failing tests**

| Test | Setup | Assertions |
|---|---|---|
| `MutedTermModelTest::testATermWithNoFeedLeftIsForNoFeed` | feedIds `null`, `[3]`, `[]` | `isForFeed(3)` true, true, false; `isForFeed(4)` true, false, false |
| `MutedEntryMatcherTest::testArrivalMutesOnlyInTheChosenFeed` | same title in two followed feeds, term on one | `matchArrived()` returns that feed's entry only |
| `…::testArrivalNamesTheLowestIdTermThatAppliesToTheFeed` | older term on another feed, newer on all | the row names the newer term |
| `…::testATermWithNoFeedLeftMutesNothing` | restricted, no feed | `[]` |
| `…::testArrivalReadsTheChosenFeedsOnceForAllTerms` | two restricted terms, two entries | one recorded query names `muted_term_subscription` |
| `…::testRematchKeepsARestrictedTermOutOfOtherFeeds` | `rematch()` in both feeds | row for the chosen feed only |
| `MutedTermBackfillTest::testBackfillReadsOnlyTheChosenFeeds` | one matching post in each of two feeds | its post only; `candidatesScanned` 1 |
| `…::testATermWithNoFeedLeftFinishesItsBackfill` | restricted, no feed, one matching post | nothing muted, `candidatesScanned` 0, `isBackfilling()` false |
| `…::testMatchFeedsForUserKeepsARestrictedTermOutOfANewFeed` | term on another feed | returns 0 |
| `…::testSubscribingAgainShowsWhatARestrictedTermHidBefore` | Alice and Bob follow the feed and each mute there; Alice's subscription goes and comes back; `matchFeedsForUser()` for Alice | Alice has no row, Bob keeps his |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
  - `findRows()` keeps only terms with `isForFeed($entry->feedId)` before it builds the text. That is the only place that decides.
  - `findModelsForUsers()` selects `term.allFeeds` and asks `findChosenFeedIds()` once, for the restricted terms only; none, no query.
  - `findCandidates()` adds `entry.feed IN (:feedIds)` for a list and returns `[]` without a query for an empty one.
  - `matchFeedsForUser()` calls `deleteForUserInFeeds()` before it matches; without terms it still returns 0 first.
    `MutedTermBackfill` gains `MutedEntryRepository $mutedEntries`.
- [ ] **Step 4: Run the Mute, Repository and `tests/Service/Library/Subscription` tests.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3195): match a muted term only in its chosen feeds`

### Task 3: Changing a term's feeds

**Files:**
- Create: `backend/src/Service/Library/Mute/MutedTermLock.php`, `backend/src/Service/Library/Mute/Model/MutedTermFeedsModel.php`, `backend/tests/Service/Library/Mute/Model/MutedTermFeedsModelTest.php`
- Modify: `backend/src/Service/Library/Mute/{MutedTermEditor,MutedTermBackfill}.php`, `backend/src/Repository/MutedEntryRepository.php`,
  `backend/src/Controller/Api/MutedTermController.php` (passes `MutedTermFeedsModel::all()` until Task 4)
- Test: `backend/tests/Service/Library/Mute/{MutedTermEditorTest,MutedTermBackfillTest}.php`

**Interfaces:**
- Consumes: Tasks 1 and 2; `SubscriptionRepository::findAllByIdsForUser(int $userId, array $subscriptionIds)`, which returns fewer
  rows than ids for a foreign, unknown or repeated one.
- Produces:

```php
/** @throws InvalidSelectionException when a restriction names no feed, or a term on all feeds names some */
MutedTermFeedsModel::__construct(bool $allFeeds, /** @var list<int> */ array $subscriptionIds);
MutedTermFeedsModel::all(): self;
MutedTermEditor::add(User $user, MutedTermDefinitionModel $definition, MutedTermFeedsModel $feeds): MutedTerm;
/** @throws InvalidSelectionException */
MutedTermEditor::changeFeeds(MutedTerm $term, MutedTermFeedsModel $feeds): void;
/** @return list<int> the entries it brought back */
MutedEntryRepository::deleteForTermOutsideFeeds(int $termId, array $feedIds): array;
```

- [ ] **Step 1: Write the failing editor tests.** Feeds A and B, each with one matching post, unless said otherwise.

| Test | Change | Assertions |
|---|---|---|
| `testAddStoresTheChosenFeeds` | add on A | restricted to A, backfilling |
| `testAddRefusesFeedsThatAreNotAllTheUsersOwn` (provider: foreign, unknown, repeated id) | add | `InvalidSelectionException`, no term stored |
| `testDroppingAFeedBringsItsPostsBackAtOnce` | A, B → A | only A's post muted, not backfilling |
| `testAPostAnotherTermMutesStaysHiddenUnderThatTerm` | A, B → A, second term on all feeds matches B's post | `findReasonsForUser()` names the second term |
| `testFromAllFeedsToSomeDropsTheRest` | all → A | only A's post muted, not backfilling |
| `testAddingAFeedMatchesItsOlderPostsInTheBackground` | A → A, B | A's row kept, mark 0, ceiling the newest entry id |
| `testFromSomeFeedsToAllMatchesInTheBackground` | A → all | as above, `isForAllFeeds()` true |
| `testSwappingFeedsDropsOneAndMatchesTheOther` | A → B | A's post back, backfilling |
| `testATermWithNoFeedLeftCanBeGivenAFeed` | none → A | restricted to A, backfilling |
| `testAnUnchangedChoiceDoesNothing` | A, B → B, A | not backfilling, no `DELETE FROM muted_entry` recorded |
| `testAnAddedFeedRestartsABackfillThatAdvancedMeanwhile` | term loaded, then raw SQL sets `matched_up_to_entry_id = 1, backfill_ceiling_entry_id = 1` behind it; A → A, B | reloaded mark 0. Without the refresh Doctrine sees 0 → 0 and writes nothing |

- [ ] **Step 2: Write the failing backfill tests**
  - `testASliceHoldsTheTermWhileItMatches`: while the slice reads the term, a second lock of its name cannot be acquired; afterwards
    it can.
  - `testAChangeBetweenTwoSlicesCountsForBoth`: term on A, one slice mutes A's post, `changeFeeds()` to B, a second slice. Only B's
    post is muted and the term is finished. Mark and ceiling are relative to the posts' ids, which keep growing on MySQL.
- [ ] **Step 3: Run both files.** Expected: the new tests FAIL.
- [ ] **Step 4: Implement `changeFeeds()` in this order**, which is what makes it safe beside the worker:
  1. Resolve the ids to subscriptions; throw when the count differs.
  2. Under `MutedTermLock::runChange()`: `refresh($term)`, which also forgets the loaded feeds. Return if the choice is unchanged. In one
     transaction apply it, flush, and call `deleteForTermOutsideFeeds()` for a restricted term. After its commit, if a feed was
     added, `startBackfillUpTo(findNewestEntryId())` and flush: read after the commit, for the reason `add()` states.
  3. Outside the lock, match the returned entries against all the user's terms, in the chunks of 500 `remove()` uses; both share
     one private method. It comes last, so its failure cannot lose the restart.
- [ ] **Step 5: Lock the slice.** `walkNextSlice()` runs under `MutedTermLock::runSlice()`, from loading its term to `clear()`, without a
  surrounding transaction. A waiting change announces itself under a second lock name; a slice does not start while one is
  announced and leaves the term to the next run. Without that, a change waited up to 45 s between back-to-back slices.
- [ ] **Step 6: Run the Mute tests on SQLite, and once on MySQL** (`DATABASE_URL` for a native run on `feedreader_test_wt3195`). Expected: PASS.
- [ ] **Step 7: Commit** `feat(#3195): change the feeds of a muted term`

### Task 4: The API

**Files:**
- Create: `backend/src/Dto/MutedTerm/MutedTermFeedsRequest.php`, `backend/tests/Dto/MutedTerm/MutedTermFeedsRequestTest.php`
- Modify: `backend/src/Dto/MutedTerm/MutedTermRequest.php`, `backend/src/Http/MutedTermJson.php`, `backend/src/Controller/Api/MutedTermController.php`
- Test: `backend/tests/Controller/Api/MutedTermControllerTest.php`, `backend/tests/Http/MutedTermJsonTest.php`,
  `backend/tests/Controller/Attribute/ListCacheEffectTest.php`

**Interfaces:**
- Consumes: `MutedTermFeedsModel`, `add()`, `changeFeeds()` from Task 3.
- Produces: every term gains `allFeeds: bool, subscriptionIds: list<int>`; `PATCH /api/me/muted-terms/{id}`, route `api_muted_terms_change_feeds`,
  answers `{term: …}`. Both requests have `toFeeds(): MutedTermFeedsModel`.

- [ ] **Step 1: Write the failing tests**

| Test | Request | Assertions |
|---|---|---|
| `testATermWithoutFeedsInTheRequestMutesEverywhere` | POST kind, term | 201, `allFeeds` true, `subscriptionIds` `[]` |
| `testCreateOnChosenFeeds` | POST with one own id | 201, both fields, and the same in the list |
| `testChangingTheFeedsAnswersWithTheTermAndItsCount` | PATCH from two feeds to one, two posts muted | 200, `mutedCount` 1 |
| `testAContradictoryChoiceIsUnprocessable` (provider: `false` + `[]`, `true` + `[id]`) | POST and PATCH | 422, term unchanged |
| `testAMissingAllFeedsCannotWidenATerm` | PATCH `{subscriptionIds: [id]}` and `{}` | 422, term unchanged |
| `testFeedsThatAreNotTheUsersOwnAreUnprocessable` (foreign, unknown, repeated) | PATCH | 422, term unchanged |
| `testAnotherUsersTermCannotBeChanged` | PATCH | 404 |
| `MutedTermFeedsRequestTest::testAsManyFeedsAsAnyBulkRequestAreValid` | validator over `range(1, 5000)` and `range(1, 5001)` | no violation; one on `subscriptionIds` |
| `ListCacheEffectTest` | map row | `api_muted_terms_change_feeds` is `ReaderWide` |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Ids carry the attributes `BulkUnsubscribeRequest` uses, with `max: SubscriptionService::MAX_BULK_REQUEST_IDS` and no
  minimum. `allFeeds` defaults to true on POST and has no default on PATCH. The contradiction is the model's exception, already a
  422 through `RequestProblems`; no second validator. The count comes from `countHiddenByTermForUser()`.
- [ ] **Step 4: Run the three files.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3195): set and change a muted term's feeds over the api`

### Task 5: A term follows a subscription the app replaces

**Files:**
- Modify: `backend/src/Repository/MutedTermRepository.php`, `backend/src/Service/Social/Social/PrivateFeeds.php`, `backend/tests/Support/PrivateFeedsWiring.php`
- Test: `backend/tests/Service/Social/Social/PrivateFeedsTest.php`, `backend/tests/Service/Social/Bluesky/HiddenProfileSwitchSweepTest.php`

**Interfaces:**
- Consumes: `MutedTerm::addSubscription()`.
- Produces: `MutedTermRepository::findAllForSubscription(Subscription $subscription): array`, the terms that chose it.

- [ ] **Step 1: Write the failing tests**
  - `PrivateFeedsTest::testAnAuthorFeedInPlaceOfAnotherSubscriptionKeepsItsMutedTerms`: a term restricted to `$previous`, one restricted to
    another feed, one on all feeds. After `subscribeKeepingSettings()` the first names both subscriptions, the second is
    unchanged, the third is still for all feeds.
  - `HiddenProfileSwitchSweepTest::testATermOnTheRefusedFeedEndsUpOnTheAuthorFeedAlone`: after the move finished,
    `getSubscriptions()` is exactly the author subscription.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement** inside the closure of `subscribeKeepingSettings()`, next to `takeSettingsFrom()`, so it commits with the subscription and
  before the feed's first fetch.
- [ ] **Step 4: Cover the move that never subscribes.** When the user already follows the author feed, or restricts a term while the
  move waits, `HiddenProfileMove::finish()` would drop the old feed without the links. It calls
  `MutedTermEditor::replaceSubscription(Subscription $previous, Subscription $replacement): void` before `unsubscribe()`, which goes
  through `changeFeeds()` and so matches the posts the author feed already holds. One test per path.
- [ ] **Step 5: Run both files and `composer stan`** (`ServiceModuleCycleRule`). Expected: PASS.
- [ ] **Step 6: Commit** `feat(#3195): keep a muted term on a feed the app moves`

### Task 6: Backup and restore

**Files:**
- Create: `backend/src/Service/Operations/Backup/Model/MutedTermLineModel.php`
- Modify: `backend/src/Service/Operations/Backup/{AccountLineSource,AccountLineNormalizer}.php`, `Dto/BackupLine/AccountLine.php`, `Pass/RestoreLoadPass.php`,
  `backend/tests/Support/{BackupFieldDeclarations,FullyPopulatedAccount}.php`, `BackupSchemaCoverageTest`, `docs/backup.md`
- Test: `AccountLineSourceTest`, `AccountLineNormalizerTest`, `AccountRestorerTest`, `RestoreLoadPassTest`, `BackupLineGoldenTest`

**Interfaces produced:** `MutedTermLineModel(MutedTermDefinitionModel $definition, ?array $feedUrls)`, null for all feeds;
`AccountLine::$mutedTerms` becomes `list<MutedTermLineModel>`.

- [ ] **Step 1: Write the failing tests**

| Test | Assertions |
|---|---|
| `AccountLineSourceTest::testARestrictedTermNamesItsFeeds` | `{"kind":"words","term":"(g+)","feeds":["https://…"]}`; a term on all feeds has no `feeds` key |
| `…::testATermWithNoFeedLeftHasAnEmptyList` | `"feeds":[]` |
| `…::testAnAuthorFeedIsNamedByItsPublicAddress` | the address `ExportedFeeds` gives, no `social:` address in the line |
| `…::testATermOnlyOnPrivateFeedsHasAnEmptyList` | a Home timeline: `"feeds":[]` |
| `AccountLineNormalizerTest::testATermWhoseFeedsAreNoListOfAddressesIsDropped` (provider: string, null, object, list with a number) | term absent |
| `…::testAFileWithoutFeedsRestoresTheTermForAllFeeds` | `feedUrls` null |
| `AccountRestorerTest::testARestrictedTermRoundTripsOntoItsFeed` | restricted to the restored subscription, and only that feed's post muted |
| `…::testAFeedTheRestoreDoesNotBringBackIsLeftOut` | one of two addresses has no subscription: the other alone |
| `…::testATermWhoseFeedsAreAllMissingRestoresWithNoFeedLeft` | `isForAllFeeds()` false, `[]` |
| `RestoreLoadPassTest::testTheTermsAndTheirFeedsAreStoredInOneFlush` | with a mocked entity manager, `flush()` once before the slugs, links already set |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Write: `buildExport($subscription)->feedUrl`, without `SocialFeedUrl::isPrivate()` ones, each once. Restore: hold the
  terms with their addresses, keep a map from a line's `feedUrl` to its subscription, and restrict right before the final `flush()`.
  `BackupSchema::VERSION` stays 3.
- [ ] **Step 4: Declare** `allFeeds` and `subscriptions` as `mutedTerms.feeds` in `BACKED_UP`, remove Task 1's entry, and give `FullyPopulatedAccount` a
  restricted term.
- [ ] **Step 5: Document** in `docs/backup.md`: the `account` row's `mutedTerms` gains `feeds` (left out: all feeds; empty: none left; private feeds
  never named; a missing address dropped), and an older app ignores it and mutes in all feeds.
- [ ] **Step 6: Run `tests/Service/Operations/Backup`.** Expected: PASS.
- [ ] **Step 7: Commit** `feat(#3195): back up the feeds of a muted term`

### Task 7: The checklist moves to shared

**Files:**
- Create: `frontend/src/app/shared/checklist/{checklist.ts,checklist.spec.ts,checklist.component.ts,.html,.scss,.spec.ts}`
- Modify: `frontend/src/app/settings/feed-directory/scope-picker/{scope-options.ts,feed-directory-scope-picker.component.ts,.html,.scss}`, `docs/design-language.md`
- Delete: `frontend/src/app/settings/feed-directory/scope-picker/scope-checklist.ts`

**Interfaces produced:**

```ts
export interface ChecklistOption<K> { readonly key: K; readonly name: string; readonly detail?: string }
export class Checklist<K, O extends ChecklistOption<K>> {
  constructor(options: Signal<readonly O[]>, initialPicks: () => readonly K[], unlisted: (key: K) => O | null);
  readonly filter: WritableSignal<string>;
  readonly visible: Signal<readonly O[]>;   // name or detail contains the filter, ignoring case
  readonly chips: Signal<readonly O[]>;     // a pick outside the options comes from unlisted()
  readonly hasPick: Signal<boolean>;
  isPicked(key: K): boolean;
  toggle(key: K): void;
  keys(): K[];                              // exactly the chips: a pick unlisted() answers with null is in neither
}
// <app-checklist [list] [filterLabel] removeLabelKey><ng-template let-option>…</ng-template></app-checklist>
```

- [ ] **Step 1: Write the failing tests.** `checklist.spec.ts`: the filter matches name and detail; a pick outside the options is a chip through
  `unlisted` and in `keys()`; one `unlisted` answers with null is in neither, and alone leaves `hasPick` false. Component: a chip's button carries the remove label and
  unchecks its option; the template renders per option.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Lift it.** Chips, search box and options move with their styles and class names; heading, count and Save stay in the scope picker.
  `ScopeOption.code` becomes `key`; its `unlisted` returns `{ key, name: key, sites: 0 }` as today. The list's height is a custom
  property, `--checklist-max-h`, default `20rem`.
- [ ] **Step 4: Run the new specs and `feed-directory-scope-picker.component.spec.ts` unchanged.** Expected: PASS.
- [ ] **Step 5: Add `<app-checklist>`** to the component catalog in `docs/design-language.md`.
- [ ] **Step 6: Commit** `refactor(#3195): lift the feed directory's checklist into shared`

### Task 8: The feed picker

**Files:**
- Create: `frontend/src/app/settings/muted-terms/{muted-term-feeds.ts,muted-term-feeds.spec.ts}`,
  `frontend/src/app/settings/muted-terms/feeds-dialog/muted-term-feeds-dialog.component.{ts,html,scss,spec.ts}`
- Modify: the four dictionaries

**Interfaces:**
- Consumes: `Checklist` and `<app-checklist>` from Task 7; `SubscriptionsStore` (`subscriptions`, `resolved`, `error`, `loadIfStale()`, `load()`).
- Produces:

```ts
export interface MutedTermFeeds { readonly allFeeds: boolean; readonly subscriptionIds: readonly number[] }
export const ALL_FEEDS: MutedTermFeeds;
export interface FeedOption extends ChecklistOption<number> { readonly detail: string; readonly faviconUrl: string | null }
export function feedOption(subscription: SubscriptionDto): FeedOption;      // detail: the network's name, else the site's host, else the feed's
export function offeredFeeds(subscriptions: readonly SubscriptionDto[], kind: MutedTermKind, collator: Intl.Collator): FeedOption[];
export function namedFeeds(feeds: MutedTermFeeds, subscriptions: readonly SubscriptionDto[], collator: Intl.Collator): { names: string[]; more: number };

export interface MutedTermFeedsDialogData {
  readonly term: string | null;                                             // null: the new term of the form
  readonly kind: MutedTermKind;
  readonly feeds: MutedTermFeeds;
  readonly save: (feeds: MutedTermFeeds) => Observable<unknown>;            // the dialog closes once it completes
}
export class MutedTermFeedsDialogComponent {}                               // DialogRef<void>
```

Copy, under `settings.mutedTerms.feeds`:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `headingNew` | Feeds for the new term | Feeds für den neuen Begriff | Flux pour le nouveau terme | Feeds para el nuevo término |
| `heading` | Feeds for “{{term}}” | Feeds für „{{term}}“ | Flux pour « {{term}} » | Feeds para «{{term}}» |
| `choice` | Where the term applies | Wo der Begriff gilt | Où le terme s'applique | Dónde se aplica el término |
| `all` | All feeds | Alle Feeds | Tous les flux | Todos los feeds |
| `only` | Only these feeds | Nur diese Feeds | Seulement ces flux | Solo estos feeds |
| `filter` | Filter feeds | Feeds filtern | Filtrer les flux | Filtrar feeds |
| `remove` | Remove {{name}} | {{name}} entfernen | Retirer {{name}} | Quitar {{name}} |
| `noMatch` | No feed matches. | Kein Feed passt. | Aucun flux ne correspond. | Ningún feed coincide. |
| `noSocial` | You follow no social feeds, and an account can only appear in those. | Du folgst keinen Social-Media-Feeds, und nur dort kann ein Account vorkommen. | Vous ne suivez aucun flux de réseau social, et un compte ne peut apparaître que là. | No sigues ningún feed de redes sociales, y una cuenta solo puede aparecer ahí. |

Save, Cancel and Retry reuse `settings.feedDirectory.scope.save`, `settings.tags.cancel` and `settings.feedDirectory.retry`.

- [ ] **Step 1: Write the failing function tests**
  - `offeredFeeds`: alphabetical by the collator; no "Saved from …" feed; for `account` only social feeds; two feeds titled `Politico` keep
    different details, `politico.eu` and `politico.com`.
  - `namedFeeds`: `['Golem', 'Heise'], more 3` for five feeds in any order; an id without a subscription counts in `more`; only unknown
    ids give no names.
- [ ] **Step 2: Write the failing dialog tests**

| Test | Assertions |
|---|---|
| opens on All feeds without a list | no `app-checklist`, Save on; Save sends `ALL_FEEDS` and closes |
| Only these feeds needs a feed | Save off; checking one turns it on; Save sends `{ allFeeds: false, subscriptionIds: [id] }` |
| keeps the picks while switching to All feeds and back | the same boxes are checked |
| finds a feed by its host and by its network | typing `politico.eu` leaves one option, `mastodon` the Mastodon feeds; `noMatch` for nonsense |
| a term with no feed left opens on Only these feeds, nothing checked | Save off |
| a chosen feed that is not offered shows as a chip and is kept on Save | Account term on an RSS feed: chip visible, its id in the sent choice |
| forgets a feed that is no longer subscribed | term on ids 1 and 99, only 1 loaded: one chip, Save sends `[1]` |
| says why an Account list is empty | `noSocial` |
| stays open with the message when saving fails | `save` errors with a 422 problem: text shown, not closed, Save on again |
| sends one request for a double click | `save` called once |
| says when the feeds cannot be loaded | `error` set: banner, Save off under Only these feeds, Retry calls `load()` |
| waits for the feeds | `resolved` false: pending dots instead of an empty list |

- [ ] **Step 3: Run them.** Expected: FAIL.
- [ ] **Step 4: Implement.** `unlisted` looks the id up in all the user's subscriptions. The dialog is `app-overlay-panel fillOnMobile cdkTrapFocus`, with
  `app-segmented-choice` over `['all', 'only']`, `app-checklist` showing `<app-favicon>`, name and detail, and `app-button`s in the
  `footer` slot. The list grows to fill the screen on phones; the panel
  does not jump in height while filtering.
- [ ] **Step 5: Run both specs.** Expected: PASS.
- [ ] **Step 6: Commit** `feat(#3195): pick the feeds a muted term applies to`

### Task 9: The form and the rows

**Files:**
- Modify: `frontend/src/app/settings/muted-terms/{muted-terms-api.ts,muted-terms-section.component.ts,.html,.scss}`, the four dictionaries
- Test: `muted-terms-section.component.spec.ts`; the terms in `muted-terms-order.spec.ts` and `muted-posts.component.spec.ts` gain the two fields where the compiler asks

**Interfaces:**
- Consumes: Task 8's types and dialog.
- Produces: `MutedTermDto extends MutedTermFeeds`; `MutedTermsApi.add(kind, term, feeds: MutedTermFeeds)`;
  `MutedTermsApi.changeFeeds(id: number, feeds: MutedTermFeeds): Observable<{ term: MutedTermDto }>`.

Copy, under `settings.mutedTerms`; `caption` gets its sentence appended:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `caption` | A term applies to all feeds, or only to the ones you choose. | Ein Begriff gilt für alle Feeds oder nur für die, die du auswählst. | Un terme s'applique à tous les flux, ou seulement à ceux que vous choisissez. | Un término se aplica a todos los feeds o solo a los que elijas. |
| `appliesTo` | Applies to: | Gilt für: | S'applique à : | Se aplica a: |
| `feeds.more` | {{names}} +{{count}} | {{names}} +{{count}} | {{names}} +{{count}} | {{names}} +{{count}} |
| `feeds.gone` | None of its feeds are left | Keiner seiner Feeds ist noch abonniert | Il ne reste aucun de ses flux | Ya no queda ninguno de sus feeds |
| `feeds.change` | Change the feeds of “{{term}}”: {{feeds}} | Feeds von „{{term}}“ ändern: {{feeds}} | Modifier les flux de « {{term}} » : {{feeds}} | Cambiar los feeds de «{{term}}»: {{feeds}} |

- [ ] **Step 1: Write the failing tests**

| Test | Assertions |
|---|---|
| names the feeds of each row | the five lines of the spec's table: `All feeds · 31 hidden`, `Golem, Heise · 12 hidden`, `Golem, Heise +3 · 12 hidden`, `Golem · Matching`, `None of its feeds are left` with the warning class and no `hidden` |
| shows the count alone until the feeds have loaded | `resolved` false: `31 hidden`, no feed text; the count keeps its link |
| mutes in all feeds unless told otherwise | POST body `{ kind, term, allFeeds: true, subscriptionIds: [] }` |
| keeps the chosen feeds for the next term | choose Golem, add two terms: both bodies name it |
| forgets them when the kind changes | after opening another tab the line reads `All feeds` |
| keeps text and feeds when a term is refused | 409: both still there |
| changes a row's feeds from its own line | click opens the dialog with the term's choice; its `save` sends PATCH to `/api/me/muted-terms/1`; the row takes the answer, the lists reload once, and a backfilling answer starts the poll |
| leaves the row alone when that fails | PATCH 422: row unchanged, no reload |

- [ ] **Step 2: Run the spec.** Expected: FAIL.
- [ ] **Step 3: Implement.** The form's choice is a `linkedSignal` on `kind`, as `addError` is. `ngOnInit` calls `SubscriptionsStore.loadIfStale()`. The form's `save` is
  `of(feeds)` with a `tap` that sets the line; the row's is `changeFeeds()` with a `tap` that replaces the term, then `schedulePoll()`
  and `reloadLists()`. Dialogs open with `panelClass: 'app-dialog'`. The feed text is a `button` in the `.quiet-link` look; the
  `·` is `aria-hidden`.
- [ ] **Step 4: Run every spec under `settings/muted-terms`.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(#3195): show and change a muted term's feeds in settings`

### Task 10: End to end, docs, sign-off and gates

**Files:**
- Modify: `frontend/e2e/muted-terms.spec.ts`, `docs/features.md` (the "Muted terms" item), `docs/superpowers/specs/2026-11-29-muted-terms-design.md` (its "No
  per-feed scoping" line names #3195 as superseding it)

- [ ] **Step 1: Write the Playwright case** `a term is limited to one feed and opened up again`. It stubs `/api/me/muted-terms` (GET, POST, PATCH) and
  `/api/subscriptions` through `subscriptionsJson()`: choose Golem in the form and add, the row reads `Golem`; open it from the row,
  pick All feeds, save, the row reads `All feeds`. The existing stubs gain the two fields.
- [ ] **Step 2: Update the docs.** Commit `docs(#3195): describe muted terms for chosen feeds`
- [ ] **Step 3: Serve this worktree natively** (`ng serve --port 4201`, backend from this worktree on its own SQLite file) and run
  `muted-terms.spec.ts` against it.
- [ ] **Step 4: Measure the picker** at 375×812 with 900 stubbed subscriptions and 4× CPU slowdown: from the click on "Only these feeds" to the painted
  list, and one typed letter. Under 200 ms each the plain list stays; otherwise `cdk-virtual-scroll-viewport` inside `app-checklist`.
  Put both numbers in the PR.
- [ ] **Step 5: Real-page sign-off by Lars** before the PR: form, rows and picker, desktop and phone portrait, both themes, light and dark.
- [ ] **Step 6: Whole-branch review, then `/simplify`.**
- [ ] **Step 7: Run the gates once.** Backend: `composer check`, `composer md`, `php bin/phpunit`, the MySQL leg natively on `feedreader_test_wt3195`,
  `composer infection:diff`, `composer perf`; the two test legs and infection one after the other, as they share this worktree's cache.
  Frontend: `npm run check` in the container and `npm run build`. PhpStorm lint cannot see worktrees; say so in the PR.
- [ ] **Step 8: Open the PR** into `develop` with `Closes #3195`. Do not merge.
