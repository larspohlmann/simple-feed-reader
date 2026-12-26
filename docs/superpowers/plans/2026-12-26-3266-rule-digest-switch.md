# Digest switch in the rule dialog Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The rule dialog sets whether a label rule goes into the digest mail, and the rules overview shows it.

**Architecture:** `POST` and `PUT /api/me/rules` take an optional `includeInDigest`, stored by `RuleDigestInclusion` after `RuleEditor` is done. `DigestAvailabilityService.digestOn` becomes the one place that says whether digest controls show. The envelope moves to `shared/`.

**Tech Stack:** Symfony 8.1, Doctrine ORM, Angular 22 signals, Jest, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-26-3266-rule-digest-switch-design.md`

## Global Constraints

- The switch shows for "Add label" only; the switch and the envelope show only while mail and the account's digest are on.
- Left out of a request, `includeInDigest` keeps the stored value. A new rule starts with it off.
- Changing only the switch must not start a backfill.
- No new i18n key: `reader.digest.include` ("Include in digest"), `reader.digest.included` ("In the digest").
- No migration, no new dependency, no change to `RuleEditor` and none under `tests/PhpStan`.
- Styles in the sibling `.scss`; no hex colour, ad-hoc `px` or media-query literal.
- Names in full words; HTTP statuses as `Response::HTTP_*`; default to no comment; commits are `type(#3266): lower-case summary` without attribution.
- Work only in this worktree. Do not touch the main checkout, stash, or start, stop or recreate a compose container.
- During a task run only the tests named in it, in the foreground.

## Review Focus

- A client that leaves `includeInDigest` out of a `PUT` keeps the rule in the digest (exists: `testEditingARuleKeepsItsPlaceInTheDigest`).
- The answer to a `PUT` shows the value just stored, not the one before.
- A rule in the digest, opened and saved with the digest off, stays in the digest.
- A rule switched to Mute and back to Add label in one open dialog keeps the choice.
- An unchanged rule still closes without a request, mute rules included.

---

### Task 1: The API takes the switch with the rule

**Files:**
- Modify: `backend/src/Entity/Rule.php`, `backend/src/Dto/Rule/RuleRequest.php`, `backend/src/Service/Library/Rule/RuleDigestInclusion.php`, `backend/src/Controller/Api/RuleController.php`
- Test: `backend/tests/Service/Library/Rule/RuleDigestInclusionTest.php`, `backend/tests/Controller/Api/RuleControllerLabelTest.php`

**Interfaces:**
- Produces: `RuleRequest::$includeInDigest` (`?bool`, default `null`, last argument); `Rule::setIncludeInDigest(bool $includeInDigest): void`; `RuleDigestInclusion::applyChoice(Rule $rule, ?bool $includeInDigest): void`, which does nothing for `null`, else sets the managed rule and flushes.
- `create` and `change` call `applyChoice($rule, $request->includeInDigest)` right after the editor, before the backfill.

- [ ] **Step 1: Write the failing tests**
  - `RuleDigestInclusionTest::testAChoiceIsStoredWithTheRule` over `switchPositions`: after `applyChoice($rule, $includeInDigest)`, both `$rule->isIncludeInDigest()` and the reloaded rule equal it.
  - `RuleDigestInclusionTest::testNoChoiceKeepsTheSwitch`: a rule put in with `true`, then `applyChoice($rule, null)`; the reloaded rule is still in.
  - `RuleControllerLabelTest::testANewRuleGoesIntoTheDigestWhenAsked`: `POST` with `buildLabelBody() + ['includeInDigest' => true]` answers `201`, `rule.includeInDigest === true`, and the list says the same.
  - `RuleControllerLabelTest::testAChangeOfTheSwitchAloneMatchesNothingAgain`: create the rule, note `matched_up_to_entry_id` and `backfill_ceiling_entry_id`, `PUT` the same body with `includeInDigest => true`, then with `false`; each answer carries the sent value, `matchCount` stays 1, both columns and `findLabelRows()` are unchanged.
- [ ] **Step 2: Run them:** `cd backend && php bin/phpunit tests/Service/Library/Rule/RuleDigestInclusionTest.php tests/Controller/Api/RuleControllerLabelTest.php`. Expected: the new tests fail (undefined method; `false` is not `true`).
- [ ] **Step 3: Implement** the interfaces above.
- [ ] **Step 4: Run** the same command plus `tests/Controller/Api/RuleControllerTest.php tests/Dto/Rule/RuleRequestTest.php`. Expected: PASS. Then `vendor/bin/phpcs`, `vendor/bin/phpstan analyse` and `vendor/bin/phpmd … text` with the repo's configuration on the changed files: clean.
- [ ] **Step 5: Commit** `feat(#3266): a rule is saved with its digest switch`

### Task 2: One answer to "is the digest on", and the shared envelope

**Files:**
- Modify: `frontend/src/app/core/preferences/digest-availability.service.ts` and its spec; `frontend/src/app/reader/shell/reader-shell.component.{ts,html}`; `frontend/src/app/reader/shell/sidebar/sidebar.component.{ts,spec.ts}`; the two sidebar components that import the marker; `_sidebar-row.scss`
- Move: `reader/shell/sidebar/digest-marker.component{,.spec}.ts` to `shared/digest-marker/`

**Interfaces:**
- Produces: `DigestAvailabilityService.digestOn: Signal<boolean>`, true when `user().mail.enabled` and `DigestService.enabled()`. It does not ask for a verified address, as the sidebar does not today.
- Produces: `DigestMarkerComponent` (`app-digest-marker`) from `shared/digest-marker/digest-marker.component`; its own styles set `display: inline-flex; flex: none; color: var(--accent)`, and `_sidebar-row.scss` keeps only `margin-left: auto` and the count rule.
- The sidebar takes one input `digestOn` in place of `mailEnabled` and `digestEnabled`.

- [ ] **Step 1: Write the failing test** in `digest-availability.service.spec.ts`, `it.each` over mail on/off and digest on/off: `digestOn()` is true only for on/on; and it is true on/on with an unverified address.
- [ ] **Step 2: Run** the spec. Expected: FAIL, `digestOn` is missing.
- [ ] **Step 3: Implement**, move the marker, and carry the sidebar's specs over to `digestOn`. Drop `digest` from the shell when nothing else there reads it.
- [ ] **Step 4: Run** the specs of `core/preferences`, `shared/digest-marker`, `reader/shell`. Expected: PASS.
- [ ] **Step 5: Commit** `refactor(#3266): one signal says whether the digest is on`

### Task 3: The switch and the envelope

**Files:**
- Modify: `frontend/src/app/settings/rules/rules-api.ts`, `rule-dialog/rule-form.ts`, `rule-dialog/rule-dialog.component.{ts,html,scss}`, `rules-section.component.{ts,html}`, `frontend/src/app/shared/settings/settings-row/settings-row.component.{ts,scss}`, `docs/features.md`, `docs/design-language.md`
- Test: `rule-dialog/rule-form.spec.ts`, `rule-dialog/rule-dialog.component.spec.ts`, `rules-section.component.spec.ts`

**Interfaces:**
- Consumes: `DigestAvailabilityService.digestOn`, `DigestMarkerComponent`; the API field of Task 1.
- Produces: `RuleDraft.includeInDigest?: boolean`; `RuleForm.includeInDigest: WritableSignal<boolean>`, started from the rule, `false` for a new one. The draft carries it for a label action only, and `hasChanged` compares it for a label action only.

- [ ] **Step 1: Write the failing tests**
  - `rule-form.spec.ts`: a new label rule's draft has `includeInDigest: false`, and `true` once set; a mute draft has no such key (`not.toHaveProperty`); Mute and back to Add label keeps `true`; `hasChanged` is false for an included label rule and an included mute rule left alone, true once the switch differs.
  - `rule-dialog.component.spec.ts`, with `DigestAvailabilityService` stubbed as `{ digestOn: signal(true) }`: `[data-testid="rule-digest"]` is absent for Mute and shows for Add label; it shows the rule's value; flipping it and Save sends the `PUT` with `includeInDigest: true`; Cancel sends nothing; with `digestOn` false it is absent and saving another term sends the rule's stored `true`.
  - `rules-section.component.spec.ts`: the envelope is on an included label rule, not on one outside the digest, not on an included mute rule, and on none with `digestOn` false; it stands before the label pill.
- [ ] **Step 2: Run** the three specs. Expected: the new tests fail.
- [ ] **Step 3: Implement.** The switch is a `<label for="rule-digest-switch">` with `reader.digest.include` and an `<app-toggle inputId="rule-digest-switch">` at the right end of one line, below the action's note inside the "Then" group. The envelope is `<app-digest-marker rowPill>` in its own `@if` before the pill's, as only a block with one root node is projected; `.row-pill` gets `align-items: center` and `gap: var(--space-2)`.
- [ ] **Step 4: Run** the three specs and `shared/settings`. Expected: PASS. Then ESLint, Prettier and Stylelint on the changed files, and `tsc` for app and spec.
- [ ] **Step 5: Docs.** `features.md`: the rule's dialog has the same switch. `design-language.md`: the marker's new home and second user, its "Digest rows" gate, and the switch line of the rule dialog.
- [ ] **Step 6: Commit** `feat(#3266): the rule dialog sets the digest switch and the overview shows it`
