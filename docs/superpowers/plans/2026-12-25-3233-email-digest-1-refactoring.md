# Email digest, part 1: refactoring — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A label remembers every rule that set it, and each digest source delivers its own sections, with today's mail and pages kept.

**Architecture:** `entry_label` keeps one row per label and post and says only whether the reader set it by hand. The new `entry_label_rule` names every rule that sets its label on the post. `DigestComposer` collects sections from tagged `DigestSourceInterface` services, which live in the modules that own the data.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine ORM 3 / DBAL 4, PHPUnit 12, MySQL 8.4 and SQLite.

**Spec:** `docs/superpowers/specs/2026-12-25-3233-email-digest-page-design.md`. This plan is its Delivery step 1; step 2 is `2026-12-25-3233-email-digest-2-page.md`.

## Global Constraints

- **Precondition, set by Lars:** no commit until `develop` is clean (#3232 merged, CI green). Then merge `origin/develop` into the branch before Task 1, and read again what #3232 changed under `backend/src`.
- Visible changes are only these: a label rule's count includes every post it matches that carries its label, and label rules show "Matching" until the pass after the update ends.
- An existing test changes its expected value only where a task lists it. Any other changed expectation is a finding: stop and report it.
- Mutes keep `muted_entry` with one rule per post and the hand-over between rules.
- `Service/Library/Rule` imports nothing from `Mute` or `Label`. `Service/Outbound/Mail` imports nothing from `Curation/Trending`, `Library/Search` or `Library/Label`.
- Migrations rewrite no table on an install without label rules. No stable release has rules, so only development installs copy rows.
- No new `@phpstan-ignore`, no edit under `tests/PhpStan`. Comments follow CLAUDE.md.
- Per task: the tests it names, plus `composer cs` and `composer stan` on what changed. The full gate set runs once, before the pull request.

## Review Focus

- A rule is removed while another rule set the same label: the label stays, without a new matching run (Task 2).
- The reader takes a label off an article while one copy has it by hand: that copy keeps the label, no rule counts it any more (Task 2).
- A labelled post is rescued on unsubscribe onto a copy only one of its two rules covers: the label stays that rule's (Task 2).
- A MySQL migration that broke off halfway runs again: it finishes (Tasks 1 and 2).
- An article disappears between collecting a section and loading its rows: the section goes without it, and the mail is still sent (Task 4).

## Names

| Name | What it is |
|---|---|
| `entry_label.by_hand`, `EntryLabel::isByHand()` | true for a label the reader set |
| `Entity\EntryLabelRule`, table `entry_label_rule (rule_id, entry_id)` | this rule sets its label on this post |
| `Repository\RuleLabelRepository` | everything rules do to labels; `EntryLabelRepository` keeps the reader's own and the reads |
| `Outbound\Mail\Digest\DigestSource\DigestSourceInterface` | what a source implements |
| `Outbound\Mail\Digest\Model\DigestSectionModel` | one section before its posts are loaded |

---

### Task 1: A label says whether it was set by hand

**Files:**
- Create: `backend/migrations/Version<timestamp after 20261226150000>.php` with its test in `backend/tests/Migrations/`, `backend/src/Repository/RuleLabelRepository.php`
- Modify: `backend/src/Entity/EntryLabel.php`, `backend/src/Repository/{EntryLabelRepository,EntryLabelDql,EntryLabelRemovalRepository,SavedPostRepository,ProtectedEntryDql,MutedEntrySql,MutedEntryRepository}.php`, `backend/src/Service/Library/Label/RuleActionHandler/LabelActionHandler.php`, `backend/tests/Support/NamesLabels.php`, `backend/tests/Performance/Seed/CurationSeeder.php`, `backend/tests/Service/Operations/Backup/Support/BackupSchemaCoverageTest.php`, `docs/backup.md`
- Test: `EntryLabelingTest`, `LabelActionHandlerTest`, `SavedStateMoverTest`, `MutedEntryPredicateParityTest`

**Interfaces:**
- Produces:
  - `EntryLabel::__construct(Label $label, Entry $entry, \DateTimeImmutable $labeledAt, ?Rule $rule = null)` sets `byHand` to `null === $rule`; `EntryLabel::isByHand(): bool`. Column `by_hand`, boolean, not null, default true.
  - `RuleLabelRepository` takes over, unchanged: `addForRules()`, `deleteForRule()`, `deleteRuleLabelsOfEntries()` as `deleteForEntries(array $entryIds): void`, `deleteRuleLabelsInFeeds()` as `deleteInFeeds(int $userId, array $feedIds): void`.

- [ ] **Step 1: Write the failing migration test** on in-memory SQLite, in the manner of `Version20261225090000Test`: `testUpMarksOnlyRuleLabelsAsNotByHand` (a row with `rule_id` NULL gets 1, one with a rule gets 0), `testDownDropsTheColumn`, `testUpFinishesARunBrokenOffAfterAnyStatement`, `testUpSkipsWhenAlreadyApplied`. Run it. Expected: FAIL, class missing.
- [ ] **Step 2: Write the migration.** `ADD COLUMN by_hand … DEFAULT 1 NOT NULL` (`ALGORITHM=INSTANT` on MySQL), then `UPDATE entry_label SET by_hand = 0 WHERE rule_id IS NOT NULL`. Follow the guards of `Version20261225090000` (`$this->sm`, never `$schema`; not transactional on MySQL). Expected: the test passes.
- [ ] **Step 3: Write the failing test** `testALabelKnowsWhetherItWasSetByHand` in `EntryLabelingTest`: `isByHand()` is true after `attach()`, false after the handler's `apply()`, and true again after `attach()` on that post. Run it. Expected: FAIL.
- [ ] **Step 4: Implement.** Every "rule is null" test on `entry_label` becomes `by_hand`, in DQL and SQL, and every "rule is not null" its opposite. Every writer sets the flag. In `storeByHand()` the date still comes first in the conflict clause and now decides on `by_hand`. Move the rule methods to `RuleLabelRepository`.
- [ ] **Step 5: Check that nothing is left:** `git grep -nE "rule IS (NOT )?NULL|rule_id IS (NOT )?NULL" -- backend/src`. Expected: only `Doctrine/EntryLabelRuleIndex.php` and lines on other tables.
- [ ] **Step 6: Run** the tests above, `EntryLabelControllerTest`, `LabelControllerTest`, `SavedPostRescueTest`, `RetentionRepositoryTest` and the `Backup` tests. Expected: PASS with no changed expectation. `BackupSchemaCoverageTest` names `byHand` as derived: the file holds hand labels only.
- [ ] **Step 7: Commit** `refactor(#3233): a label says whether it was set by hand`

### Task 2: A label remembers every rule that set it

**Files:**
- Create: a second migration with its test, `backend/src/Entity/EntryLabelRule.php`, `backend/tests/Repository/RuleLabelRepositoryTest.php`
- Delete: `backend/src/Doctrine/EntryLabelRuleIndex.php` and its test
- Modify: `EntryLabel.php`, `RuleLabelRepository.php`, `EntryLabelRepository.php`, `EntryLabelDql.php`, `LabelRepository.php`, `backend/src/Service/Library/Label/{EntryLabeling.php,RuleActionHandler/LabelActionHandler.php}`, `backend/src/Service/Library/SavedPosts/SavedStateMover.php`, `backend/migrations/Version20261225090000.php`, `backend/tests/bootstrap.php`, `NamesLabels.php`, `CurationSeeder.php`, `BackupSchemaCoverageTest.php`, `docs/backup.md`, `CLAUDE.md`

**Interfaces:**
- Consumes: Task 1.
- Produces:
  - `EntryLabelRule::__construct(Rule $rule, Entry $entry)`; primary key `(rule_id, entry_id)`, index `idx_entry_label_rule_entry (entry_id)`, both keys `ON DELETE CASCADE`.
  - `EntryLabel::__construct(Label $label, Entry $entry, \DateTimeImmutable $labeledAt, bool $byHand = true)`; `getRule()`, `rule_id` and `idx_entry_label_rule` are gone.
  - `RuleLabelRepository::addForRules(array $matches): int` returns the rule rows written.
  - `RuleLabelRepository::deleteForRule(int $ruleId, array $keptFeedIds): list<int>`: the entries the rule gave up, whether or not the label stayed.
  - `RuleLabelRepository::deleteForLabel(int $labelId, array $entryIds): void`
  - `RuleLabelRepository::moveToEntries(int $userId, array $targetByEntryId): void`
- **Invariant:** a label that is not by hand has at least one rule row of a rule with that label. So writes go rule row first, label second; deletes go rule rows first, then labels not by hand that no rule row holds.

- [ ] **Step 1: Write the failing migration test:** `testUpKeepsEachRuleLabel` (row `[label 1, entry 5, rule 3]` gives `entry_label_rule` `[3, 5]`, and `entry_label` keeps date and `by_hand` 0), `testUpLeavesHandLabelsWithoutARule`, `testUpLetsLabelRulesMatchAgain` (label rules: `matched_up_to_entry_id` 0 and `backfill_ceiling_entry_id` 2147483647; mute rules unchanged), `testDownNamesTheLowestRule`, `testUpFinishesARunBrokenOffAfterAnyStatement`. Expected: FAIL.
- [ ] **Step 2: Write the migration:** create the table, `INSERT … SELECT rule_id, entry_id FROM entry_label WHERE rule_id IS NOT NULL` (ignoring rows already there), update the label rules, then drop foreign key, index and column of `entry_label.rule_id` as `Version20261225090000::dropReference()` does. That migration gets the partial index's name and statements inline, and the helper class goes with its uses in `tests/bootstrap.php` and CLAUDE.md's Gotchas.
- [ ] **Step 3: Write the failing storage tests** in `RuleLabelRepositoryTest`:

```php
public function testTwoRulesWithOneLabelAreBothStored(): void        // apply() returns 2, one entry_label row, both rules named
public function testAMatchIsStoredBesideAHandLabel(): void           // returns 1; by_hand and the reader's date stay
public function testSettingALabelByHandKeepsItsRules(): void
public function testRemovingOneOfTwoRulesLeavesTheLabel(): void
public function testRemovingTheLastRuleTakesTheLabelOff(): void
public function testRemovingARuleLeavesTheHandLabel(): void
public function testDroppedFeedsTakeOnlyThatRulesRowsThere(): void
public function testTakingALabelOffClearsTheRulesOfEveryCopy(): void // a copy labelled by hand keeps label and date, no rule rows
public function testAMatchOnAPostTheLabelWasTakenOffStoresNothing(): void
```

- [ ] **Step 4: Implement storage.** `addForRules()` runs `RuleMatchInsert` twice in one transaction, both with today's removal condition. The label of a rule row is its rule's `label_id`; the row stores none. `deleteForRule()` runs while the rule still has its old label, as `RuleEditor` withdraws before it redefines or removes. `EntryLabeling::detach()` clears the rule rows of all copies through `deleteForLabel()`.
- [ ] **Step 5: Write the failing move tests** in `SavedStateMoverTest`: `testBothRulesOfALabelMoveAlong`, `testOnlyTheRulesThatCoverTheTargetMove`, `testTheRulesOfAHandLabelMoveAlong`, `testNoRuleMovesWhereTheLabelWasTakenOff`. Then implement: `SavedStateMover` moves the removal marks, then the labels, then the rule rows. A label not by hand counts as covered when one of its rules covers the target's feed; the order "covered first, then oldest" and "becomes a hand label if no rule covers it" stay.
- [ ] **Step 6: Write the failing count tests** in `LabelActionHandlerTest`: `testCountByRuleCountsAPostForEachRuleThatMatchedIt` (two rules, one label, one post: 1 each) and `testCountByRuleCountsAMatchedPostLabelledByHand`. Implement `LabelRepository::countByRuleForUser()` over `entry_label_rule`: the posts the folder lists, a copy hiding a post only when the same rule has it too. A rule's count stays capped by its folder's. Drop `'rule'` from `EntryLabelDql::buildSharedCondition()`.
- [ ] **Step 7: Run** `LabelActionHandlerTest`, `EntryLabelingTest`, `SavedStateMoverTest`, `SavedPostRescueTest`, `Rule*`, `Label*`, `Muted*`, `SubscriptionCreatorTest`, `AccountRestorerTest`, `AccountWipe*`, `ListContentWritesTest`, `BackupSchemaCoverageTest`. These may change their expectation, and no other:
  - `testApplyKeepsAHandLabel` (1 stored), `testTwoRulesWithTheSameLabelKeepTheFirst` and `testAPostWhoseMatchesFallIntoTwoStatementsKeepsTheFirstRule` (both rules; rename them), `testFiveHundredMatchesTakeFourStatements` (statement count)
  - `testCountByRuleCountsAnArticleWhoseOtherCopyIsLabelledByHand`, `testAttachingByHand…`, `testAttachingByName…`, `testOfTwoSourcesWithOneDateTheLowestRuleKeepsTheLabel`: only where they ask which rule a label names
  - `EntryLabelRule` is wholly left out of backups, worded as `MutedEntry` is, in the coverage test and `docs/backup.md`
- [ ] **Step 8: Migrate for real on both engines** from the previous version with rows, on a scratch MySQL database, never the dev one, then `doctrine:schema:validate`. Expected: "in sync". With 500,000 hand labels and no rule label, `up` of both migrations takes under two seconds on each engine; quote the times.
- [ ] **Step 9: Measure** `countByRuleForUser()`, `countTalliesForUser()` and the labelled list on MySQL and SQLite with a rule that labelled 5,000 posts, before and after. Expected: none slower by more than 10 %. Quote the numbers. If the rule count is slower, report it before changing what it counts.
- [ ] **Step 10: Commit** `refactor(#3233): a label remembers every rule that set it`

### Task 3: Only mutes are handed over to another rule

**Files:**
- Modify: `backend/src/Service/Library/Rule/{RuleActions.php,RuleActionHandler/RuleActionHandlerInterface.php,Model/WithdrawnResultsModel.php}`, `Mute/RuleActionHandler/MuteActionHandler.php`, `Label/RuleActionHandler/LabelActionHandler.php`, `backend/tests/Support/RecordingRuleActionHandler.php`
- Test: `RuleEditorTest`, `RuleActionsTest`, `Model/WithdrawnResultsModelTest`

**Interfaces:**
- Produces: `RuleActionHandlerInterface::hasResultPerRule(): bool`: whether each matching rule has its own result, so none passes to another rule. Mute false, Label true. `WithdrawnResultsModel` gains it as a constructor field; `allowsTakeoverBy()` then refuses every rule but the edited one.

- [ ] **Step 1: Write the failing tests:** `testNoOtherRuleTakesOverWhereEachHasItsOwnResult` (model), `testRemovingALabelRuleMatchesNoPostAgain` (editor: no candidate read after the removal, and the other rule's label is there), and keep `testAnEditedLabelRuleMatchesItsOldPostsAtOnce` green or add it. Expected: the first two FAIL.
- [ ] **Step 2: Implement**, then run the three test classes and `MuteActionHandlerTest`. Expected: PASS, mute tests unchanged.
- [ ] **Step 3: Commit** `refactor(#3233): only mutes pass from rule to rule`

### Task 4: Each source owns its part of the digest

**Files:**
- Create: `backend/src/Service/Outbound/Mail/Digest/DigestSource/DigestSourceInterface.php`, `…/Digest/Model/DigestSectionModel.php`, `backend/src/Service/Library/Search/DigestSource/SavedSearchDigestSource.php`, `backend/src/Service/Curation/Trending/DigestSource/FollowedStoryDigestSource.php`, `backend/tests/Support/FixedDigestSource.php`
- Move: `Digest/Model/DigestStoryModel.php` → `Curation/Trending/Model/IncludedStoryModel.php`
- Delete: `Digest/{DigestEntryFinder,DigestStoryEntryFinder}.php`, `Digest/DigestSavedSearches/`, `Digest/DigestFollowedStories/`, `Digest/Model/DigestMatchesModel.php`
- Modify: `DigestComposer.php`, `DigestLinkBuilder.php`, `SavedSearchRepository.php`, `TrendingStoryFollowRepository.php`, `backend/config/services.yaml`, `backend/tests/Support/BuildsDigestComposer.php` and the tests that use it, `docs/architecture.md` §9

**Interfaces:**
- Produces:

```php
#[AutoconfigureTag('app.digest_source')]
interface DigestSourceInterface
{
    /** @return list<DigestSectionModel> only sections with something new, in the order of the mail */
    public function findSections(int $userId, \DateTimeImmutable $since): array;
}

final readonly class DigestSectionModel
{
    /**
     * @param non-empty-list<int> $entryIds every new post in the order to show, not capped
     * @param ?string $overviewPath the reader page for a whole mail, below the base URL; null when this section names none
     */
    public function __construct(
        public string $title,
        public string $morePath,
        public array $entryIds,
        public ?string $overviewPath = null,
    ) {}
}
```

  - `DigestComposer::__construct(#[AutowireIterator('app.digest_source')] iterable $sources, EntryListRepository $entries, DigestLinkBuilder $links)`, `public const int PER_SECTION = 10`; `compose()` keeps its signature.
  - `DigestLinkBuilder::pageUrl(string $path): string` replaces `savedSearchUrl()`, `savedSearchesUrl()` and `storyUrl()`.
  - Order by `#[AsTaggedItem(priority: …)]`: saved searches 30, followed stories 20. Labels take 10 in part 2.

- [ ] **Step 1: Write the failing composer tests** with `FixedDigestSource`, and no saved search or story in them:

```php
public function testSectionsFollowTheOrderOfTheSources(): void
public function testASectionShowsTenPostsAndCountsAll(): void          // 12 ids: 10 entries, totalCount 12, hasMore
public function testAPostThatIsGoneIsLeftOut(): void                   // unknown id between two known: those two, in order
public function testASectionWhosePostsAreAllGoneIsLeftOut(): void
public function testTheMailOpensThePageOfTheFirstSectionThatNamesOne(): void
public function testTheMailOpensTheStartPageWhenNoSectionNamesOne(): void
public function testNoSectionMeansNoMail(): void                       // null
```

- [ ] **Step 2: Implement the composer.** Load the rows of all sections with one `findCompletionRowsForUser()` call on the capped ids and put them back in each section's order.
- [ ] **Step 3: Move the two sources.** `SavedSearchDigestSource`: title the term, path `?q=<rawurlencoded term>` with a trailing encoded space for whole words, `overviewPath` `?view=saved-searches` on each section. `FollowedStoryDigestSource`: title the headline through `Whitespace::collapse()`, path `trending/stories/<id>`, no `overviewPath`, latest joined first as `pickNewestJoinedSince()` sorts today. Both query their repositories directly. The tests of the two finders move along as `SavedSearchDigestSourceTest` and `FollowedStoryDigestSourceTest`, asserting ids in place of rows.
- [ ] **Step 4: Prove the mail is the same.** The remaining tests of `DigestComposerTest` run on the two real sources through the container, with unchanged expected titles, counts, entries and links. Add `testTheContainerOrdersTheSources`: searches, then stories.
- [ ] **Step 5: Run** `Digest*`, `SendDueDigests*`, `SendTestDigest*`, `TrendingStoryFollowRepositoryTest`, `MutedEntryMembershipReadsTest`, `EveryApplicationServiceBuildsTest`, `composer stan` (module cycles). Expected: PASS. `git grep -n 'Curation\\Trending' -- backend/src/Service/Outbound` finds nothing.
- [ ] **Step 6: Commit** `refactor(#3233): each source owns its part of the digest`

### Before the pull request

- [ ] Whole-branch review, `/simplify`, then the backend gate set once (CLAUDE.md, "Gate cadence"), `composer perf` included. The body says which counts change and why label rules show "Matching" after the update. It says `Part of #3233`, not `Closes`.
