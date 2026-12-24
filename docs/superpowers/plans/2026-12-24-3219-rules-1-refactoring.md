# Rules, part 1: refactoring — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Muted terms become rules inside the backend, with muting as the one action behind an interface, and nothing changes for the user.

**Architecture:** `Service/Library/Mute` turns into `Service/Library/Rule`, which owns the rule, its editor, the matching, the pass over older posts and the lock. `Rule` hands matches to `RuleActionHandlerInterface` implementations, picked by the rule's action; `Mute` keeps only its handler, which writes `muted_entry`. `Mute` depends on `Rule`, never the reverse.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine ORM 3 / DBAL 4, PHPUnit 12, MySQL 8.4 and SQLite.

**Spec:** `docs/superpowers/specs/2026-12-24-3219-rules-design.md`. This plan is its Delivery step 1. Step 2 (label action, API, page, backup, languages) gets its own plan once this is on `develop`.

## Global Constraints

- **Precondition:** #3215 is on `develop` and merged into `feature/3219-rules` before Task 1. The code named here is that of `feature/3215-label-any-article`.
- No behaviour changes. These stay byte for byte: the routes and JSON of `/api/me/muted-terms`, `mutedTerm=<id>` on the muted list, the `muted_term_*` and `invalid_muted_term` problem types, `mutedTerms` in the backup file, the `mutedTerms` key and figures of the maintenance report, `PlannedTask::MutedTerms = 'muted_terms'`, everything under `frontend/`.
- So the classes that speak that outside language keep their names: `MutedTermController`, `Dto/MutedTerm/*`, `Http/MutedTermJson`, `Http/SweepReportJson/MutedTermBackfillJson`, `Http/Problem/ExceptionProblems/MutedTermProblems`, `MutedTermLineModel`. Step 2 replaces them.
- An existing test changes only in class, method, table and column names, or where a constructor changed. A changed expected value is a finding: stop and report it.
- `Service/Library/Rule` imports nothing from `Service/Library/Mute` or `Service/Library/Label`.
- The migration changes names only. It copies no table, rewrites no row of `muted_entry`, and holds no lock for longer than a moment on either engine. The steps and their measured times are in Task 2.
- 100 rules per user (`RuleEditor::RULES_PER_USER`), as `MutedTermEditor::TERMS_PER_USER` today.
- Comments follow CLAUDE.md: none by default, one line if needed. A comment that moves is reworded to "rule" and otherwise kept.
- Per task: the tests named in it, plus `composer cs` and `composer stan` on what changed. The full gate set runs once, before the pull request.

## Review Focus

- An install with muted terms, chosen feeds and muted posts migrates on either engine: every term, link and hidden post is still there, and ids are unchanged (Task 2).
- A MySQL migration that broke off halfway is run again: it finishes instead of failing on what is already renamed (Task 2).
- A post matched by two rules loses the one that hid it: it stays hidden under the other (Task 3, existing editor tests plus the handler's).
- A rule whose chosen feeds are all gone is edited or matched: it hides nothing, and does not fall back to all feeds (Task 3).
- A rule is removed while the worker's pass over it is running: no error, and no row left behind (Task 3, existing lock and backfill tests).

## Names

| Today | Becomes |
|---|---|
| `Entity\MutedTerm`, `MutedTermRepository` | `Entity\Rule`, `RuleRepository` |
| `Enum\MutedTermKind` | `Enum\RuleConditionKind` (same cases and values) |
| `MutedTermCandidateRepository` (`findMutingSubscriberIdsByFeedIds`) | `RuleCandidateRepository` (`findSubscriberIdsWithRulesByFeedIds`) |
| `MutedTermEditor`, `MutedTermBackfill`, `MutedTermLock` | `RuleEditor`, `RuleBackfill`, `RuleLock` |
| `MutedEntryMatcher` | `RuleMatcher` |
| `MutedTermFactory`, `MutedEntryTextFactory` | `RuleFactory`, `EntryTextFactory` |
| `MutedTermModel`, `MutedTermDefinitionModel`, `MutedTermFeedsModel` | `RuleModel`, `RuleConditionModel`, `RuleFeedsModel` |
| `MutedTermSliceModel`, `MutedTermSliceResultModel`, `MutedTermBackfillReportModel`, `MutedEntryTextModel` | `RuleSliceModel`, `RuleSliceResultModel`, `RuleBackfillReportModel`, `EntryTextModel` |
| `Support\MutedTermText` | `Support\RuleText` |
| `InvalidMutedTermException`, `MutedTerm{LimitReached,NotAHandle,Taken,TooVague,UnknownFeed}Exception` | `InvalidRuleException`, `Rule{LimitReached,NotAHandle,Taken,TooVague,UnknownFeed}Exception` |
| `FeatureUse\MutedTermsInUse`, `MutedTermRepository::hasMutedTerm` | `FeatureUse\RulesInUse`, `RuleRepository::hasRule` |
| `BackfillMutedTerms`, `MutedTermsTickSweep` | `BackfillRules`, `RulesTickSweep` (its tag index stays `mutedTerms`) |
| `MutedEntry::getMutedTerm` | `MutedEntry::getRule` |

`MatchableEntryModel` keeps its name. Variables, parameters, query aliases and test names follow (`$term` → `$rule`, `$mutedTerms` → `$rules`, `matchTerms` → `matchRules`, `findBackfillingTermIds` → `findBackfillingRuleIds`). The string a rule looks for is still its `term` (`Rule::getTerm()`, `getNormalizedTerm()`). `MutedEntry`, `MutedEntryRepository`, `MutedEntryDql` and `MutedEntrySql` stay: they are the mute action's own data.

---

### Task 1: Move the module and rename its classes

**Files:**
- Move: `backend/src/Service/Library/Mute/**` → `backend/src/Service/Library/Rule/**`, `backend/src/Entity/MutedTerm.php`, `backend/src/Enum/MutedTermKind.php`, `backend/src/Repository/MutedTerm{,Candidate}Repository.php`, `backend/src/Service/Operations/Worker/BackfillMutedTerms.php`, `backend/src/Service/Operations/Maintenance/MaintenanceSweep/MutedTermsTickSweep.php`, each with its test
- Modify: every caller `git grep -lE 'MutedTerm|Library\\Mute|MutedEntryMatcher|MutedEntryText' -- backend/src backend/tests` lists, `docs/architecture.md:302` and `:344`

**Interfaces:**
- Consumes: nothing.
- Produces: the names in the table above, signatures unchanged. Tables and columns are still `muted_term`, `muted_term_subscription`, `muted_term_id` after this task.

- [ ] **Step 1: Record the baseline.** Run from `backend/`: `php bin/phpunit --filter 'Mute|Muted'`. Expected: OK. Note the number of tests and assertions.
- [ ] **Step 2: Move with `git mv`, then rename** by the table. Use `git mv` so the history follows. The entity keeps `#[ORM\Table(name: 'muted_term')]`, its index names and its join table for now. `RuleLock`'s key prefixes become `rule-` and `rule-change-`; the worker's log line becomes `Worker rule backfill finished.`
- [ ] **Step 3: Update `docs/architecture.md`:** the `Library` row lists `Rule` in place of `Mute`, and the `AuthorHandle` paragraph names `Social → Subscription → Rule`.
- [ ] **Step 4: Check that nothing is left.** Run `git grep -nE 'MutedTerm|Library\\Mute' -- backend/src`. Expected: only the outside-facing classes named in Global Constraints and their uses, and `PlannedTask::MutedTerms`.
- [ ] **Step 5: Run the moved and touched tests** (`php bin/phpunit --filter 'Rule|Mute|Muted|Backup|Restore|PrivateFeeds|HiddenProfile|Subscriber|SubscriptionCreator|Maintenance|WorkerSchedule|PlannedTask'`), then `composer cs` and `composer stan`. Expected: all pass, and every test of the baseline is still there under its new name.
- [ ] **Step 6: Commit** `refactor(#3219): muted terms are rules in the code`

### Task 2: Rename the tables and give a rule its action

**Files:**
- Create: `backend/migrations/Version<UTC timestamp>.php`, `backend/tests/Migrations/Version<timestamp>Test.php`, `backend/src/Enum/RuleAction.php`, `backend/src/Service/Library/Rule/Model/RuleDefinitionModel.php`
- Modify: `backend/src/Entity/Rule.php`, `Entity/MutedEntry.php`, `Repository/RuleRepository.php`, `Repository/MutedEntryRepository.php`, `Repository/MutedEntryDql.php`, `Repository/EntryQuery.php`, `Repository/EntryScopePredicates.php`, `Service/Library/Rule/{RuleEditor.php,Factory/RuleFactory.php,Model/RuleModel.php}`, `Dto/MutedTerm/MutedTermRequest.php`, `Service/Operations/Backup/Pass/RestoreLoadPass.php`, `backend/tests/Performance/Seed/TagsAndMutesSeeder.php`, `backend/tests/Support/MutesEntries.php`, `backend/tests/Support/BackupFieldDeclarations.php`
- Test: `backend/tests/Service/Library/Rule/RuleEditorTest.php`, `backend/tests/Repository/RuleRepositoryTest.php`

**Interfaces:**
- Consumes: Task 1's names.
- Produces:
  - `enum App\Enum\RuleAction: string { case Mute = 'mute'; }`
  - `final readonly class RuleDefinitionModel { public function __construct(public RuleConditionModel $condition, public RuleAction $action) }`
  - `RuleEditor::add(User $user, RuleDefinitionModel $definition, RuleFeedsModel $feeds): Rule`
  - `RuleFactory::create(User $user, RuleDefinitionModel $definition): Rule`
  - `Rule::__construct(User $user, RuleAction $action, RuleConditionKind $kind, string $term, string $normalizedTerm, \DateTimeImmutable $createdAt)`, `Rule::getAction(): RuleAction`. Plain values, because `PersistenceKnowsNoServiceRule` keeps service models out of entities.
  - `RuleModel` gains `public RuleAction $action`, read by `RuleRepository::findModelsForUsers()`.
  - `RuleRepository::existsForUser(int $userId, RuleDefinitionModel $definition, string $normalizedTerm): bool`
  - Tables: `rule`, `rule_subscription (rule_id, subscription_id)`, `muted_entry.rule_id`. Constraint `uniq_rule_user_action_kind_term (user_id, action, kind, normalized_term)`, indexes `idx_rule_user`, `idx_muted_entry_rule`. Column `rule.action`: string(16), not null, default `'mute'`, declared as the mapping's default too, as `all_feeds` does. That lets both engines add the column without rebuilding the table.

- [ ] **Step 1: Write the failing migration test** on in-memory SQLite, in the manner of `Version20261207130000Test`. Seed the old tables with: term 3 on all feeds, term 7 limited to subscriptions 11 and 12, and `muted_entry` rows naming both.

```php
public function testUpKeepsEveryTermLinkAndMutedPost(): void
// rule: ids 3 and 7, same user, kind, term, normalized_term, all_feeds, both marks; action 'mute' on both
// rule_subscription: [[7, 11], [7, 12]]
// muted_entry: the same (user_id, entry_id, muted_at), rule_id = the old muted_term_id
public function testUpRefusesASecondRuleWithTheSameActionAndCondition(): void   // UniqueConstraintViolationException
public function testDeletingARuleDeletesItsLinksAndMutedPosts(): void           // PRAGMA foreign_keys = ON
public function testDownRestoresTheOldTables(): void
public function testUpSkipsWhenAlreadyApplied(): void
```

- [ ] **Step 2: Run it.** Expected: FAIL, the migration class is missing.
- [ ] **Step 3: Write the migration** with these statements, and no others on `muted_entry`. Times are for 500,000 hidden posts and 100 terms, measured on 2026-12-24 on MySQL 8.4.13 and SQLite 3.54.

| Step | MySQL | SQLite |
|---|---|---|
| Both tables | one `RENAME TABLE … TO …, … TO …` (29 ms) | `ALTER TABLE … RENAME TO` (1 ms) |
| `muted_term_id` → `rule_id`, twice | `ALTER TABLE … RENAME COLUMN` (21 ms) | the same (1 ms) |
| `rule.action` | `ADD COLUMN … DEFAULT 'mute' NOT NULL` (10 ms) | the same (0.1 ms) |
| `idx_muted_entry_term` → `idx_muted_entry_rule` | `RENAME INDEX` (5 ms). Never drop and add it: 1.2 s, and it reads the whole table | SQLite cannot rename an index: drop and create (152 ms) |
| Index names on `rule` and `rule_subscription` | `RENAME INDEX` (6 ms) | drop and create, small tables |
| Unique constraint on `rule` | add the new and drop the old in one `ALTER TABLE` (41 ms) | drop and create (0.3 ms) |

  The foreign keys follow the renames on both engines, cascades included, so no key is dropped or added. Write no `ALGORITHM` or `LOCK` clause: MySQL picks the cheapest way by itself, and an older version would refuse the clause instead of falling back. Take the exact index names from `bin/console doctrine:schema:create --dump-sql`. MySQL commits each statement, so there `isTransactional()` is false and every step first checks through `createSchemaManager()` (not `$schema`, see `Version20261224150000`) whether it is already done.
- [ ] **Step 4: Write the failing editor and repository tests.** `testAddStoresTheAction` (the stored rule's `getAction()` is `RuleAction::Mute`) and `testModelsCarryTheAction`. Then implement the interfaces above. `MutedTermRequest::toDefinition()` and `RestoreLoadPass` build the definition with `RuleAction::Mute`.
- [ ] **Step 5: Run the tests** of this task's files plus `BackupSchemaCoverageTest`, `BackupLineGoldenTest`, `AccountRestorerTest`, `MutedEntry*`, `MutedTermControllerTest`, `EntryControllerMutedTest`, `EntryListCacheTest` and `ListContentWritesTest`. Expected: PASS, golden backup lines unchanged.
- [ ] **Step 6: Migrate for real on both engines,** as the CI leg does (`.github/workflows/ci.yml:204`), once from empty and once from the previous version with rows in all three tables, then `doctrine:schema:validate`. Use a scratch MySQL database (`feedreader_test_*`), never the dev one. On MySQL, also run `up` against a schema where only the first rename has happened. Expected: "in sync" each time, and no row lost. Then time it once per engine with 500,000 `muted_entry` rows in the scratch database. Expected: under one second in all. Quote both times in the task report; a slower run means a step rebuilds a table.
- [ ] **Step 7: Commit** `refactor(#3219): store rules with their action`

### Task 3: Put the action behind an interface

**Files:**
- Create: `backend/src/Service/Library/Rule/RuleActionHandler/RuleActionHandlerInterface.php`, `backend/src/Service/Library/Rule/RuleActions.php`, `backend/src/Service/Library/Rule/Model/RuleMatchModel.php`, `backend/src/Service/Library/Mute/RuleActionHandler/MuteActionHandler.php`
- Delete: `backend/src/Service/Library/Rule/Model/MutedEntryRowModel.php`
- Modify: `RuleMatcher.php`, `RuleEditor.php`, `RuleBackfill.php`, `backend/src/Repository/MutedEntryRepository.php`, `backend/src/Service/Ingestion/Ingest/ArrivedEntries.php`, `backend/tests/Support/ArrivedEntriesWiring.php`, `docs/architecture.md`
- Test: `backend/tests/Service/Library/Mute/RuleActionHandler/MuteActionHandlerTest.php`, `backend/tests/Service/Library/Rule/RuleActionsTest.php`, `RuleMatcherTest.php`

**Interfaces:**
- Consumes: `RuleModel::$action`, `RuleAction`, `Rule::getAction()` from Task 2.
- Produces:

```php
#[AutoconfigureTag('app.rule_action_handler')]
interface RuleActionHandlerInterface
{
    /**
     * @param list<RuleMatchModel> $matches
     * @return int the results stored; one already there keeps its rule
     */
    public function apply(array $matches): int;

    /**
     * @param list<int> $keptFeedIds with none, everything the rule did goes
     * @return list<int> the entries it took its result from
     */
    public function withdraw(int $ruleId, array $keptFeedIds): array;

    /** @param list<int> $entryIds */
    public function forgetEntries(array $entryIds): void;

    /** @param list<int> $feedIds */
    public function forgetFeeds(int $userId, array $feedIds): void;
}

final readonly class RuleMatchModel { public function __construct(public RuleModel $rule, public int $entryId) }

final readonly class RuleActions   // the only class that knows the locator; keyed by RuleAction->value
{
    public function apply(array $matches): int;                       // groups by $match->rule->action, sums
    public function withdraw(Rule $rule, array $keptFeedIds): array;  // the rule's own handler
    public function forgetEntries(array $entryIds): void;             // every handler
    public function forgetFeeds(int $userId, array $feedIds): void;   // every handler
}

RuleModel::buildOutcomeKey(): string           // user id and action: of the rules with one key, the first match counts
RuleMatcher::matchArrived(array $entries): array   // list<RuleMatchModel>, was list<int>
MutedEntryRepository::insertMissing(array $matches, \DateTimeImmutable $mutedAt): int  // list<RuleMatchModel>
```

- [ ] **Step 1: Write the failing handler tests** against the database, with the `MutesEntries` helpers.

```php
testApplyHidesEachMatchedPost            // one muted_entry row [userId, entryId, ruleId] per match, returns 2
testApplyKeepsTheRuleThatHidThePostFirst // second rule on the same post: returns 0, row still names the first
testWithdrawTakesBackEverythingWithoutKeptFeeds   // returns the entry ids ascending, no row left, other rule's rows stay
testWithdrawKeepsPostsInTheKeptFeeds
testForgetEntriesDropsRowsOfEveryUser
testForgetFeedsDropsOnlyThatUsersRows
```

- [ ] **Step 2: Write the failing `RuleActionsTest`** with a fake handler: matches go to the handler of their action, `forgetEntries` and `forgetFeeds` reach every handler, and a container test asserts that every `RuleAction` case has a handler.
- [ ] **Step 3: Run both.** Expected: FAIL, classes missing.
- [ ] **Step 4: Implement.** `MuteActionHandler` is indexed with `#[AsTaggedItem(index: RuleAction::Mute->value)]` and takes `MutedEntryRepository` and `NaiveUtcClock`. `RuleMatcher`, `RuleEditor` and `RuleBackfill` lose `MutedEntryRepository` and take `RuleActions`. `RuleMatcher::collectFirstMatches()` keys by `buildOutcomeKey()`.
- [ ] **Step 5: Route removal and feed changes through `withdraw()`.** `RuleEditor::remove()` calls `withdraw($rule, [])` and deletes the rule in one transaction, then matches the returned entries again. `storeFeeds()` calls it only when the rule does not cover all feeds. `MutedEntryRepository::findEntryIdsForTerm()` goes with its last caller.
- [ ] **Step 6: Keep the unread count right.** `ArrivedEntries::settle()` takes the entry ids of the matches whose action is `Mute`. Add `testArrivalReturnsTheMatchWithItsRuleAndAction` to `RuleMatcherTest`; the rest of that file asserts ids through a small helper in the test.
- [ ] **Step 7: Add the pins of the Review Focus** where no test holds them yet: `testARuleWithNoFeedLeftMatchesNothingAfterAnEdit` in `RuleEditorTest`, and `testRemovingARuleLeavesThePostHiddenUnderTheOtherMatchingRule`.
- [ ] **Step 8: Run** `php bin/phpunit --filter 'Rule|Mute|Muted|ArrivedEntries|RewrittenEntries|Subscriber|Restore|HiddenProfile'`, `composer cs`, `composer stan` (its module rules prove that `Rule` does not import `Mute`), `composer md`. Expected: all pass.
- [ ] **Step 9: Update `docs/architecture.md`:** `Mute` returns to the `Library` row beside `Rule`, and §9 gains one bullet: Rule finds the posts and owns `RuleActionHandlerInterface`; each action keeps its own data in its own module (#3219).
- [ ] **Step 10: Commit** `refactor(#3219): a rule hands its matches to an action`

---

## Before the pull request

- The full gate set of CLAUDE.md for a backend-only branch, once: cs, stan, md, tramp, both test legs, `infection:diff`, `composer perf`, PhpStorm lint.
- The unchanged frontend against the changed backend: `npm run e2e -- muted-terms`, and by hand on the dev stack add, limit to a feed, open the hidden posts, remove. Migrate the dev database first.
- The pull request says `Part of #3219`, not `Closes`, because step 2 follows.
- It also names the deploy window: Strato migrates seconds before the new code goes live, and until then the old code meets renamed tables. Article lists read only `muted_entry.user_id` and `entry_id` and keep working; the muted-terms page, a refresh and the pass over older posts can fail in those seconds and recover on the next run.
