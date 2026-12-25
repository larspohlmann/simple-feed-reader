# Keep a removed rule's labels Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Removing a label rule asks whether its labels go; only favorites and kept posts are safe from the clean-up.

**Architecture:** First the protection shrinks to one condition, shared by the clean-up and the unsubscribe rescue. Then the rule action interface gains `release()` beside `withdraw()`, reached by `DELETE /api/me/rules/{id}?keepLabels=1`. Last, the remove dialog of a label rule offers the choice through the existing confirm checkbox.

**Tech Stack:** Symfony 8.1, Doctrine ORM (MySQL and SQLite), Angular 22, Transloco, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-25-3250-keep-rule-labels-design.md`

## Global Constraints

- Lars: "clean up the code, if possible, so it doesn't get convoluted. if a refactoring is necessary, you are allowed to do so." Prefer deleting code; no new class where a method does.
- Mutes do not change: `MutedEntryDql`, `MutedEntrySql`, `EntryLabelDql` and `EntryShareDql` stay as they are.
- `SavedStateMover` still moves shares, labels and rule rows of the posts that do move.
- No migration, no new dependency, no boolean parameter in PHP, no `tests/PhpStan` change, no `@phpstan-ignore`.
- Without `keepLabels`, `DELETE /api/me/rules/{id}` behaves as today.
- All four languages (`frontend/public/i18n/{en,de,fr,es}.json`) change together, with the exact copy given here.
- Default to no comment; status codes are `Response::HTTP_*`; commits are `type(#3250): lower-case summary` without attribution.
- `CHANGELOG.md` is written by the release workflow: do not touch it.

## Review Focus

- A post that another rule labels too: the label stays that rule's, so removing that rule later still takes it off.
- More than 500 posts of one rule: the second chunk keeps its labels too.
- `keepLabels=1` for a mute rule: its posts show again, and one another mute matches stays hidden under that one.
- A post hidden by a mute that also has the removed rule's label: with the label kept it shows in the lists again.
- A favorite that is also shared and labelled: unsubscribing still takes share and label along.

---

### Task 1: Only favorites and kept posts are protected

**Files:**
- Modify: `backend/src/Repository/ProtectedEntryDql.php`, `SavedPostRepository.php:31-73`, `RetentionRepository.php` (docblocks), `backend/src/Service/Library/Reading/Model/EntryStateChangeModel.php:29`, `backend/src/Service/Library/SavedPosts/SavedPostRescue.php` (docblock), and any other docblock in `backend/src` that names shares or hand labels as protecting
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`, `docs/features.md:17-20,58-60`; check `docs/backup.md`
- Test: `backend/tests/Repository/{RetentionRepositoryTest,SavedPostRepositoryTest,SocialFeedRepositoryTest}.php`, `backend/tests/Service/Ingestion/Retention/EntryPrunerTest.php`, `backend/tests/Service/Library/Reading/{EntryStateUpdaterTest,Model/EntryStateChangeModelTest}.php`, `backend/tests/Service/Library/SavedPosts/SavedPostRescueTest.php`, `backend/tests/Controller/Api/SavePageControllerTest.php`, and the frontend specs that quote the texts

**Interfaces:**
- Produces: `ProtectedEntryDql::exclude(QueryBuilder $qb, string $entryAlias): void` (unchanged signature) and `ProtectedEntryDql::buildMarkedCondition(string $stateAlias): string`, the one place that says `favoritedAt IS NOT NULL OR keptAt IS NOT NULL` (in parentheses). `SavedPostRepository::findFlagged(int $userId, int $feedId): array` keeps its signature and becomes one query.

- [ ] **Step 1: Turn the tests round.** Rename each to say what it now proves:
  - `RetentionRepositoryTest`: `testAnEntryFavouritedOrKeptSinceItsIdWasReadSurvivesTheDelete` (the shared entry is among the deleted; remaining `['favourite', 'kept']`), `testNoLabelProtectsAnEntry` (selections hold the hand-labelled entry; the delete returns its id).
  - `SavedPostRepositoryTest`: `testASharedOrLabelledEntryIsNotFlagged` replaces the two tests at :74 and :426 and asserts `[] === $flagged`.
  - `SocialFeedRepositoryTest`: `testOnlyAFavouritedOrKeptPostIsProtected`: the batch holds exactly the shared and the labelled post.
  - `EntryPrunerTest`: `testASharedEntryIsPruned`, `testALabelledArticleIsPruned`; drop `testItGoesOnceItsLastLabelIsRemoved` and fold the saved page case into `testASavedPageWithOnlyALabelIsPruned`. `testCleanUpDeletesAPostWithOnlyARuleLabel` says nothing more than the label test: drop it.
  - `EntryStateChangeModelTest`: `'unsharing'` yields `false`; the test name loses "OrShare".
  - `EntryStateUpdaterTest`: `testASavedPostStillSharedStays` becomes `testASavedPostStillSharedGoesWithItsLastMark` (`isDeleted` true).
  - `SavedPostRescueTest`: `testUnsubscribingLeavesASharedOrLabelledPostBehind` replaces :139 and :157; `:119` becomes `testAFavouriteTakesItsShareAndLabelAlong` (favorite, shared and hand-labelled; the copy has the shared instant, the label and its date).
- [ ] **Step 2: Run them, see them fail.** `php bin/phpunit` on the files above. Expected: the renamed tests fail on their new assertions.
- [ ] **Step 3: Implement.** One `NOT EXISTS` over `EntryState` in `exclude()`; `findFlagged()` joins the state once with `buildMarkedCondition('state')` and orders by id; delete helpers left with one caller, and imports left unused.
- [ ] **Step 4: Run them, see them pass.** Then `composer cs`, `composer stan`, `composer md`.
- [ ] **Step 5: Change the texts.** Only the named sentence changes in each value:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `settings.social.disconnectMessage` | Favourites and kept posts move to Saved from {{network}}. | Favoriten und gemerkte Beiträge wandern nach „Gespeichert aus {{network}}“. | Les favoris et les publications mises de côté passent dans Enregistrés depuis {{network}}. | Los favoritos y las publicaciones conservadas pasan a Guardado de {{network}}. |
| `settings.retention.caption` | A feed's newest 20 entries, favourites and kept entries are never deleted. | Nie gelöscht werden die neuesten 20 Einträge eines Feeds, Favoriten und gemerkte Einträge. | Les 20 articles les plus récents d'un flux, les favoris et les articles mis de côté ne sont jamais supprimés. | Las 20 entradas más recientes de un feed, los favoritos y las entradas conservadas nunca se eliminan. |
| `dialog.editFeed.queryNote` | …; favourites and kept posts stay. | …; Favoriten und gemerkte Beiträge bleiben. | … ; les favoris et les publications mises de côté restent. | …; los favoritos y las publicaciones conservadas se mantienen. |
| `manage.savedPostsMove` | Favourites and kept posts move to {{saved}}. | Favoriten und gemerkte Beiträge wandern nach „{{saved}}“. | Les favoris et les publications mises de côté sont déplacés vers {{saved}}. | Los favoritos y las publicaciones conservadas pasan a {{saved}}. |
| `manage.savedPostsMoveNew` | Favourites and kept posts move to a new {{saved}}. | Favoriten und gemerkte Beiträge wandern in einen neuen Feed „{{saved}}“. | Les favoris et les publications mises de côté sont déplacés vers {{saved}}, qui sera créé. | Los favoritos y las publicaciones conservadas pasan a un nuevo {{saved}}. |
| `manage.bulk.savedPostsMoveMany` | Favourites and kept posts move to their Saved feeds. | Favoriten und gemerkte Beiträge wandern in die passenden Gespeichert-Feeds. | Les favoris et les publications mises de côté sont déplacés vers leurs flux Enregistrés. | Los favoritos y las publicaciones conservadas pasan a sus feeds de Guardado. |
| `reader.savedArticlesIntro` | Web pages you opened here and marked favourite or keep, and your favourite and kept posts from feeds you unsubscribed from. | Webseiten, die du hier geöffnet und favorisiert oder gemerkt hast, sowie deine favorisierten und gemerkten Beiträge aus Feeds, die du abbestellt hast. | Pages web que vous avez ouvertes ici et mises en favori ou de côté, ainsi que vos publications favorites ou mises de côté des flux dont vous vous êtes désabonné. | Páginas web que abriste aquí y marcaste como favoritas o conservadas, y tus publicaciones favoritas o conservadas de los feeds de los que cancelaste la suscripción. |

  Update the specs that quote them. In `docs/features.md` the sentence about labelled articles drops "is never cleaned up" and says that only favorites and kept articles are never cleaned up; the Rules paragraph says no label, by a rule or by hand, keeps a post from being cleaned up or carries it over on unsubscribe.
- [ ] **Step 6: Check nothing promises it any more.** `git grep -nE "labelled yourself|and shared posts" -- docs/features.md docs/backup.md frontend/src frontend/public backend/src` lists only the mute texts (`settings.rules.explanation.mute`, `dialog.hint.mute`, features.md's mute sentence) and their specs. Run the touched frontend specs.
- [ ] **Step 7: Commit** as `feat(#3250): only favorites and kept posts are safe from the clean-up`.

### Task 2: A removed rule can leave its labels

**Files:**
- Modify: `backend/src/Repository/RuleLabelRepository.php`, `backend/src/Service/Library/Rule/RuleActionHandler/RuleActionHandlerInterface.php`, `RuleActions.php`, `RuleEditor.php`, `backend/src/Service/Library/Label/RuleActionHandler/LabelActionHandler.php`, `backend/src/Service/Library/Mute/RuleActionHandler/MuteActionHandler.php`, `backend/src/Controller/Api/RuleController.php`, `backend/tests/Support/RecordingRuleActionHandler.php`
- Test: `backend/tests/Repository/RuleLabelRepositoryTest.php`, `backend/tests/Service/Library/Rule/{RuleActionsTest,RuleEditorTest}.php`, `backend/tests/Controller/Api/RuleControllerLabelTest.php`

**Interfaces:**
- Produces:
  - `RuleLabelRepository::handOverToReader(int $ruleId): array` (`list<int>`, the entries the rule gave up, as `deleteForRule()` returns them; runs in the caller's transaction)
  - `RuleActionHandlerInterface::release(int $ruleId): array` (`list<int>`): gives up everything the rule did, and leaves to the reader what can stay without a rule. `MuteActionHandler::release()` returns `$this->withdraw($ruleId, [])`.
  - `RuleActions::release(Rule $rule): WithdrawnResultsModel`
  - `RuleEditor::removeKeepingLabels(Rule $rule): void`
  - `DELETE /api/me/rules/{id}?keepLabels=1` → 204

- [ ] **Step 1: Write the failing tests.**
  - `RuleLabelRepositoryTest::testAReleasedRuleLeavesItsLabelToTheReader`: first rule matches an entry; `handOverToReader` returns `[entryId]`; `findLabelRows($work)` is `[[entryId, null]]`, `readLabeledAt` is unchanged, `findMatchRows($work)` is `[]`.
  - `…::testAReleasedRuleLeavesTheLabelOfAnotherRuleToThatRule`: both rules match; releasing the first gives `[[entryId, secondId]]` and the label is not by hand; `deleteForRule($second)` then gives `[]`.
  - `…::testAReleasedRuleLeavesOtherLabelsAlone`: a rule of another label and a stranger's rule match too; their labels stay a rule's.
  - `…::testMoreLabelsThanOneStatementTakesStayWithTheReader`: 501 entries of one rule, all by hand afterwards.
  - `RuleActionsTest`: `release()` goes to the handler of the rule's action only and builds the model with `keptFeedIds` `[]`.
  - `RuleEditorTest::testRemovingARuleCanLeaveItsLabels`: the rule is gone, the label stays by hand, and no `FROM entry ` query runs.
  - `RuleEditorTest::testAMuteRemovedKeepingLabelsHandsItsPostsToTheOtherMute`: one post of two mutes stays hidden under the other, one of the removed mute alone shows.
  - `RuleControllerLabelTest::testADeletedRuleLeavesItsLabelsWhenAsked`: `DELETE …?keepLabels=1` → 204, label row `[[electionId, null]]`, no rules listed. The existing delete test keeps covering the default.
  - `RuleControllerLabelTest::testAMutedPostWhoseLabelIsKeptShowsAgain`: a mute hides the election post, the label rule labels it; after `DELETE …?keepLabels=1`, `GET /api/entries?view=all` lists it.
- [ ] **Step 2: Run them, see them fail** on the missing methods.
- [ ] **Step 3: Implement.** Refactor so that both ways share one path:
  - `RuleLabelRepository`: `giveUpEntries()` becomes the shared step that finds the entries left to others, clears the rule's rows and returns the entries no other rule labels. `deleteForRule()` then deletes those labels and `handOverToReader()` sets `byHand = true` on them, both on `label = the rule's label AND entry IN (…) AND byHand = false`, written once. Keep the lock order: matches, then rule rows, then labels.
  - `RuleActions`: `withdraw()` and `release()` share the building of the model.
  - `RuleEditor`: `remove()` and `removeKeepingLabels()` differ only in the closure (`Closure(Rule): WithdrawnResultsModel`) they hand to the locked removal; `removeAllForLabel()` keeps withdrawing.
  - `RuleController::delete()` takes `#[MapQueryParameter] bool $keepLabels = false` and calls one of the two.
- [ ] **Step 4: Run them, see them pass**, with all of `tests/Service/Library`, `tests/Repository/RuleLabelRepositoryTest.php` and `tests/Controller/Api/RuleController*Test.php`. Then `composer cs`, `composer stan`, `composer md`, `composer tramp`.
- [ ] **Step 5: Commit** as `feat(#3250): a removed rule can leave its labels to the reader`.

### Task 3: The dialog asks

**Files:**
- Modify: `frontend/src/app/settings/rules/rules-api.ts:remove`, `frontend/src/app/settings/rules/rule-dialog/rule-dialog.component.ts:askToRemove`, `frontend/public/i18n/{en,de,fr,es}.json`, `docs/features.md` (Rules paragraph, one clause)
- Test: `frontend/src/app/settings/rules/rules-api.spec.ts`, `rule-dialog/rule-dialog.component.spec.ts`, `frontend/e2e/rules.spec.ts:222`

**Interfaces:**
- Consumes: `DELETE /api/me/rules/{id}?keepLabels=1`; `ConfirmService.askWithCheckbox(data: ConfirmData): Observable<ConfirmOutcome>` with outcomes `'cancelled' | 'confirmed' | 'confirmedChecked'`.
- Produces: `RulesApi.remove(id: number): Observable<void>` and `RulesApi.removeKeepingLabels(id: number): Observable<void>`.

- [ ] **Step 1: Write the failing tests.**
  - `rules-api.spec`: `removeKeepingLabels(7)` sends `DELETE /api/me/rules/7?keepLabels=1`; `remove(7)` sends no query.
  - `rule-dialog.component.spec`: for a label rule the confirm dialog shows an unticked checkbox reading "Also take the label off posts that only this rule labelled"; confirming sends `keepLabels=1`; ticking it and confirming sends no query; cancelling sends nothing. For a mute rule there is no checkbox and no query.
- [ ] **Step 2: Run them, see them fail** (`npx jest <file>` in `frontend/`, as this worktree is not in the Docker container).
- [ ] **Step 3: Implement.** Copy:

| Key | en | de | fr | es |
|---|---|---|---|---|
| `settings.rules.dialog.removeQuestion.label` | Remove “{{term}}”? | „{{term}}“ entfernen? | the existing question without its second sentence | ¿Quitar “{{term}}”? |
| `settings.rules.dialog.takeLabelsOff` | Also take the label off posts that only this rule labelled | Label auch von Beiträgen entfernen, die es nur durch diese Regel haben | Retirer aussi le libellé des publications qui ne l'ont que par cette règle | Quitar también el rótulo de las publicaciones que lo tienen solo por esta regla |

- [ ] **Step 4: Run them, see them pass**, with the i18n key specs; adjust the e2e's expected DELETE path; `npx tsc` for app, spec and e2e as `npm run check` does.
- [ ] **Step 5: Commit** as `feat(#3250): removing a label rule asks what happens to its labels`.
