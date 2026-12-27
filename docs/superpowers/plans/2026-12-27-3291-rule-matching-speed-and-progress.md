# Fast rule matching and its progress ring Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A rule on all feeds is matched in the request that saves it, the rules page shows a progress ring while a
rule is matching, the label pill opens the label's posts, and the envelope switches "Include in digest".

**Architecture:** `RuleBackfill` steps through 2,000 entries instead of 2,000 ids, with the range end read by a new
`RuleCandidateRepository` query, and matches every saved rule for `SAVE_SECONDS`. A new read service `RuleProgress`
gives a matching rule its share of entries passed, which `RuleJson` sends as `progress`. The frontend gains a shared
`<app-progress-ring>`; the rules row uses it, turns the label pill into a link and the envelope into a flag toggle.

**Tech Stack:** Symfony 8.1, Doctrine ORM (MySQL and SQLite), PHPUnit 12; Angular 22 signals, Jest in the Docker
`frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-27-3291-rule-matching-speed-and-progress-design.md`

## Global Constraints

- Issue #3291, branch `feature/3291-rule-matching-speed-and-progress`. Commits: `type(#3291): lower-case summary`.
  No Claude attribution in commits, the PR or comments.
- `CLAUDE.md` binds every task: the method verb table, `final readonly` services, queries only in `src/Repository`,
  no comment unless a reader would get the code wrong without it, every touched `src` file PHPMD-clean.
- Both MySQL and SQLite are production engines: every new query runs on both, written in DQL or QueryBuilder.
- The API stays plain JSON a Swift client can read: `progress` is a number from 0 to 1 or `null`.
- No new dependency, backend or frontend.
- SCSS: no hex colours, no ad-hoc `px`, no media-query literals; styles in the sibling `.scss`.
- No new translation key: the envelope uses `reader.digest.include` and `reader.digest.included`, the ring
  `settings.rules.matching`.
- Gate cadence: per task, only the tests named in the task plus `composer cs` and `vendor/bin/phpstan analyse` on the
  changed PHP files, or the named Jest spec. The full gate set runs once, in "Finish".
- Jest runs only in the container, from the repo root: `docker compose exec -T frontend npx jest <path>`.
- Backend tests run from `backend/`: `php bin/phpunit <file>`.
- Subagents run foreground commands only: no background shells, no `until` or `sleep` loops.
- Values from the spec: `ENTRY_SPAN = 2000`; `BATCH_SIZE` stays 500; `SAVE_SECONDS` stays 10;
  `WHOLE_RANGE_MAX_FEEDS` stays 20.

## Review Focus

- **No entry left below the ceiling** (clean-up ran while the rule waited): the progress is 0, not a division by
  zero, and the next slice finishes the rule. Pinned in Task 3 (`RuleProgressTest`) and by the existing
  `testAPassWithoutAnyPostEndsWithTheNextSweep`.
- **Fewer than a span of entries left:** the range ends at the ceiling and the rule finishes in that slice, also when
  the last entries sit far up the id range. Pinned in Task 1.
- **A save that 10 s do not finish:** the answer carries `matching: true` and a `progress` below 1, and the sweep
  goes on from the mark. Pinned in Task 2 (`testMatchingNowStopsAtItsTimeLimit` stays) and Task 3.
- **A `progress` the ring cannot draw** (`null` on a matching rule, below 0, above 1, `NaN`): an empty or a full
  ring, never a broken arc. Pinned in Task 4 and Task 5.
- **A label that is not known yet or is gone:** no pill and no link, and the envelope still switches. Pinned in
  Task 5.

---

### Task 1: The walk steps by entries

**Files:**
- Modify: `backend/src/Repository/RuleCandidateRepository.php`
- Modify: `backend/src/Service/Library/Rule/RuleBackfill.php`
- Test: `backend/tests/Repository/RuleCandidateRepositoryTest.php`
- Test: `backend/tests/Service/Library/Rule/RuleBackfillTest.php`
- Test: `backend/tests/Service/Operations/Maintenance/MaintenanceSweep/RulesTickSweepTest.php`

**Interfaces:**
- Produces: `RuleCandidateRepository::findSpanEndEntryId(int $afterEntryId, int $span): ?int`, the id of the
  `$span`-th entry above `$afterEntryId` in id order, `null` when fewer exist.
- Produces: `RuleBackfill::ENTRY_SPAN = 2000`. `RuleBackfill::ID_SPAN` is gone.

- [ ] **Step 1: Write the failing repository tests**

```php
public function testTheSpanEndIsTheIdOfTheLastEntryOfTheSpan(): void
{
    $feed = $this->persistFeed('https://example.com/a.xml');
    $first = $this->persistEntry($feed, 'one');
    $second = $this->persistEntry($feed, 'two');
    $third = $this->persistEntry($feed, 'three');

    self::assertSame($second->requireId(), $this->candidates->findSpanEndEntryId(0, 2));
    self::assertSame($third->requireId(), $this->candidates->findSpanEndEntryId($first->requireId(), 2));
}

public function testASpanWithFewerEntriesLeftHasNoEnd(): void
{
    $feed = $this->persistFeed('https://example.com/a.xml');
    $this->persistEntry($feed, 'one');
    $second = $this->persistEntry($feed, 'two');

    self::assertNull($this->candidates->findSpanEndEntryId(0, 3));
    self::assertNull($this->candidates->findSpanEndEntryId($second->requireId(), 1));
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php bin/phpunit tests/Repository/RuleCandidateRepositoryTest.php`
Expected: 2 errors, "Call to undefined method … findSpanEndEntryId()".

- [ ] **Step 3: Implement `findSpanEndEntryId()`**

A DQL query over `Entry` alone: `entry.id > :after`, `ORDER BY entry.id`, `setFirstResult($span - 1)`,
`setMaxResults(1)`. It counts every entry, whatever its feed, as the id spans did.

- [ ] **Step 4: Run the repository tests**

Run: `php bin/phpunit tests/Repository/RuleCandidateRepositoryTest.php`
Expected: PASS.

- [ ] **Step 5: Rewrite the backfill tests that lean on id spans**

In `RuleBackfillTest`:

- Add `private const int FAR_ID_GAP = 6000;` and use it in `persistFarEntry()` and in
  `testASweepLeavesARuleToAnAnnouncedChangeAndWalksTheOthers()` in place of `3 * RuleBackfill::ID_SPAN`.
- `testBackfillStopsAtTheDeadlineAndResumesFromItsMark()`: seed `persistCandidatesInTurn(BATCH_SIZE + 1, $feed)` and
  `startBackfill()` instead of one entry under a ceiling of 5000. After `sweep($this->deadlineIn(-1))` the mark is
  `$posts[RuleBackfill::BATCH_SIZE - 1]->requireId()`, `caughtUp` is false and `rulesSwept` is 1; after
  `sweep($this->deadlineIn(60))` the mark is the rule's ceiling and `caughtUp` is true.
- Rename `testAnIdSpanWithMoreThanABatchOfCandidatesLosesNone` to
  `testARangeWithMoreThanABatchOfCandidatesLosesNone`; its body stays.
- Replace `testARuleOnMoreFeedsWalksIdSpansOfItsFeedsOnly` with `testARuleOnMoreFeedsReadsItsFeedsOnly`: same
  seeding, one `sweep($this->deadlineIn(-1))`, then `assertSame([$far->requireId()], $this->findMutedEntryIds())`
  and `assertFalse($this->reloadRule($rule)->isBackfilling())`.
- Rename `testMatchingNowFinishesARuleThatWalksIdSpans` to `testMatchingNowFinishesARuleThatWalksEntrySpans`.
- Add the two tests below, with a helper `persistQuietEntries(int $count, Feed $feed): array` beside
  `persistCandidatesInTurn()` that persists entries titled `quiet` and returns them lowest id first.

```php
public function testARuleOnAllFeedsReachesAFarPostInOneSlice(): void
{
    $far = $this->persistFarEntry($this->persistFeed(), '(g+) far');
    $alice = $this->subscribedUser('alice@example.com', $far->getFeed());
    $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

    $report = $this->backfill->sweep($this->deadlineIn(-1));

    self::assertTrue($report->caughtUp);
    self::assertSame([$far->requireId()], $this->findMutedEntryIds());
    self::assertFalse($this->reloadRule($rule)->isBackfilling());
}

public function testASliceEndsAtTheLastEntryOfItsSpan(): void
{
    $feed = $this->persistFeed();
    $alice = $this->subscribedUser('alice@example.com', $feed);
    $entries = $this->persistQuietEntries(RuleBackfill::ENTRY_SPAN + 1, $feed);
    $rule = $this->startBackfill($alice, RuleConditionKind::Words, '(g+)');

    $stopped = $this->backfill->sweep($this->deadlineIn(-1));

    self::assertSame(
        $entries[RuleBackfill::ENTRY_SPAN - 1]->requireId(),
        $this->reloadRule($rule)->getMatchedUpToEntryId(),
    );
    self::assertFalse($stopped->caughtUp);
    self::assertTrue($this->backfill->sweep($this->deadlineIn(60))->caughtUp);
}
```

In `RulesTickSweepTest`, `testAPastDeadlineStillRunsOneSlice()` and
`testTheTickCapsTheBackfillAtTenSecondsOfItsOwnBudget()` need a rule one slice cannot finish: add
`seedRuleNeedingTwoSlices(): Rule`, which persists `RuleBackfill::BATCH_SIZE + 1` entries titled `(g+) x` on a
subscribed feed and starts the backfill up to the newest entry. Both tests replace
`assertSame(RuleBackfill::ID_SPAN, $this->reloadMark($rule))` with
`assertGreaterThan(0, $mark)` and `assertLessThan($rule->getBackfillCeilingEntryId(), $mark)`.

- [ ] **Step 6: Run them to see them fail**

Run: `php bin/phpunit tests/Service/Library/Rule/RuleBackfillTest.php tests/Service/Operations/Maintenance/MaintenanceSweep/RulesTickSweepTest.php`
Expected: errors on the undefined constant `RuleBackfill::ENTRY_SPAN`, and
`testARuleOnAllFeedsReachesAFarPostInOneSlice` fails on `caughtUp` once the constant exists.

- [ ] **Step 7: Change `RuleBackfill`**

`ID_SPAN` becomes `ENTRY_SPAN = 2000`. `resolveRangeEnd()` becomes an instance method: a rule on few feeds keeps the
ceiling; any other takes `min($this->candidates->findSpanEndEntryId($rule->getMatchedUpToEntryId(), self::ENTRY_SPAN) ?? $ceiling, $ceiling)`.
The class comment above `WHOLE_RANGE_MAX_FEEDS` says "id spans"; it now walks entry spans.

- [ ] **Step 8: Run the tests, cs and stan**

Run: `php bin/phpunit tests/Service/Library/Rule tests/Repository/RuleCandidateRepositoryTest.php tests/Service/Operations/Maintenance/MaintenanceSweep/RulesTickSweepTest.php`
Expected: PASS.
Run: `composer cs` and `vendor/bin/phpstan analyse` on the five files. Expected: no findings.

- [ ] **Step 9: Commit**

```bash
git add backend/src/Repository/RuleCandidateRepository.php backend/src/Service/Library/Rule/RuleBackfill.php backend/tests
git commit -m "perf(#3291): the rule walk steps by entries, not ids"
```

---

### Task 2: The saving request matches every rule

**Files:**
- Modify: `backend/src/Service/Library/Rule/RuleBackfill.php`
- Modify: `backend/src/Controller/Api/RuleController.php`
- Test: `backend/tests/Service/Library/Rule/RuleBackfillTest.php`
- Test: `backend/tests/Controller/Api/RuleControllerTest.php`

**Interfaces:**
- Produces: `RuleBackfill::matchNow(Rule $rule): void`. `matchChosenFeedsNow()` is gone.

- [ ] **Step 1: Write the failing tests**

In `RuleBackfillTest`, rename every `matchChosenFeedsNow` call to `matchNow` and replace
`testMatchingNowLeavesARuleOnAllFeedsToTheSweep` with:

```php
public function testMatchingNowFinishesARuleOnAllFeeds(): void
{
    $feed = $this->persistFeed();
    $alice = $this->subscribedUser('alice@example.com', $feed);
    $post = $this->persistEntry($feed, '(g+) x');
    $rule = $this->startOpenBackfill($this->persistRule($alice, RuleConditionKind::Words, '(g+)'));

    $this->backfill->matchNow($rule);

    self::assertFalse($rule->isBackfilling());
    self::assertSame([$post->requireId()], $this->findMutedEntryIds());
}
```

In `RuleControllerTest`, `testCreateListAndDelete()` now asserts `assertFalse($created['rule']['matching'])`, and a
new test stands beside `testARestrictedRuleIsMatchedWhenItIsAdded()`:

```php
public function testARuleOnAllFeedsIsMatchedWhenItIsAdded(): void
{
    $client = $this->bootClient();
    $user = $this->factory()->create('all-feeds-at-once@example.com');
    $feed = $this->persistFeed('https://all-feeds-at-once.example/feed.xml');
    $this->subscribe($user, $feed);
    $this->persistEntry($feed, '(g+) x');

    $created = $this->send($client, 'POST', self::RULES, $this->jsonBearerFor($user), self::buildBody('words', '(g+)'));

    self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
    self::assertIsArray($created['rule']);
    self::assertFalse($created['rule']['matching']);
    self::assertSame(1, $created['rule']['matchCount']);
}
```

- [ ] **Step 2: Run them to see them fail**

Run: `php bin/phpunit tests/Service/Library/Rule/RuleBackfillTest.php tests/Controller/Api/RuleControllerTest.php`
Expected: errors on the undefined method `matchNow()`.

- [ ] **Step 3: Rename the method and drop its early return**

`matchNow()` walks any rule until `SAVE_SECONDS`. Its docblock no longer says that a rule on all feeds waits for the
sweep. `RuleController::create()` and `change()` call `matchNow()`. Search `backend/tests` and `docs/*.md` (not the
old plans) for an assertion or a sentence that a rule on all feeds is still matching after a save, and correct it.

- [ ] **Step 4: Run the tests, cs and stan**

Run: `php bin/phpunit tests/Service/Library/Rule tests/Controller/Api/RuleControllerTest.php tests/Controller/Api/RuleControllerLabelTest.php`
Expected: PASS.
Run: `composer cs` and `vendor/bin/phpstan analyse` on the changed files. Expected: no findings.

- [ ] **Step 5: Commit**

```bash
git add backend/src backend/tests
git commit -m "feat(#3291): the saving request matches a rule on all feeds too"
```

---

### Task 3: A matching rule says how far it is

**Files:**
- Create: `backend/src/Service/Library/Rule/RuleProgress.php`
- Modify: `backend/src/Repository/RuleCandidateRepository.php`
- Modify: `backend/src/Http/RuleJson.php`
- Modify: `backend/src/Controller/Api/RuleController.php`
- Test: `backend/tests/Service/Library/Rule/RuleProgressTest.php` (new, a `DbTestCase`)
- Test: `backend/tests/Repository/RuleCandidateRepositoryTest.php`
- Test: `backend/tests/Http/RuleJsonTest.php`
- Test: `backend/tests/Controller/Api/RuleControllerTest.php`

**Interfaces:**
- Produces: `RuleCandidateRepository::countEntriesPassed(int $positionEntryId, int $ceilingEntryId): array`, shaped
  `array{passed: int, total: int}`: the entries with an id up to the position, and up to the ceiling, in one query.
- Produces: `RuleProgress` (`final readonly`, constructor `RuleCandidateRepository $candidates`):
  - `findShare(Rule $rule): ?float`: `null` when the rule is not backfilling; `0.0` while its ceiling is open or
    no entry is left up to the ceiling; else `passed / total`.
  - `findShares(array $rules): array`: `list<Rule>` in, `array<int, float>` by rule id out, matching rules only.
- Produces: `RuleJson::one(Rule $rule, int $matchCount, ?float $progress): array` with `'progress' => $progress`
  after `'matching'`; `RuleJson::list(array $rules, array $matchCounts, array $progressShares): array`, a rule missing
  from `$progressShares` getting `null`.

- [ ] **Step 1: Write the failing tests**

`RuleCandidateRepositoryTest`:

```php
public function testEntriesPassedAreCountedUpToThePositionAndUpToTheCeiling(): void
{
    $feed = $this->persistFeed('https://example.com/a.xml');
    $first = $this->persistEntry($feed, 'one');
    $this->persistEntry($feed, 'two');
    $third = $this->persistEntry($feed, 'three');
    $this->persistEntry($feed, 'above the ceiling');

    self::assertSame(
        ['passed' => 1, 'total' => 3],
        $this->candidates->countEntriesPassed($first->requireId(), $third->requireId()),
    );
    self::assertSame(['passed' => 0, 'total' => 3], $this->candidates->countEntriesPassed(0, $third->requireId()));
    self::assertSame(['passed' => 0, 'total' => 0], $this->candidates->countEntriesPassed(0, 0));
}
```

`RuleProgressTest`, each on a rule built with `persistRule()`, `startBackfill()`, `fixBackfillCeiling()` and
`advanceMatchedUpTo()`:

- `testARuleThatIsNotMatchingHasNoShare`: `assertNull($progress->findShare($rule))` for a fresh rule.
- `testAnOpenCeilingIsNoProgressYet`: after `startBackfill()` alone, `assertSame(0.0, …)`.
- `testTheShareIsTheEntriesPassedOutOfThoseUpToTheCeiling`: four entries, ceiling the fourth, position the first:
  `assertSame(0.25, …)`; a fifth entry above the ceiling changes nothing.
- `testACeilingWithNoEntryLeftBelowItIsNoProgress`: no entry, ceiling 10: `assertSame(0.0, …)`.
- `testSharesAreKeyedByRuleIdAndLeaveOutMatchedRules`: one matching rule at 0.5 and one matched rule:
  `assertSame([$matching->requireId() => 0.5], $progress->findShares([$matching, $matched]))`.
- `testSharesAskNothingWhileNoRuleIsMatching`: with `QueryRecorder` (see its use in `RuleBackfillTest`), no query
  for `findShares([$matched])`.

`RuleJsonTest`: `testOneShapesTheRuleWithItsCountAndMatchingState` calls `RuleJson::one($rule, 7, 0.25)` and expects
`'progress' => 0.25` after `'matching' => true`; `testAMatchedRuleIsNoLongerMatching` passes `null` and asserts
`assertNull($shaped['progress'])`; the list test passes `[3 => 0.5]` and asserts the first rule's `progress` is `0.5`
and the second's `null`.

`RuleControllerTest`:

```php
public function testAMatchingRuleCarriesItsProgress(): void
{
    $client = $this->bootClient();
    $user = $this->factory()->create('rule-progress@example.com');
    $feed = $this->persistFeed('https://rule-progress.example/feed.xml');
    $this->subscribe($user, $feed);
    $first = $this->persistEntry($feed, 'one');
    $this->persistEntry($feed, 'two');
    $this->persistEntry($feed, 'three');
    $fourth = $this->persistEntry($feed, 'four');
    $rule = $this->persistRule($user, RuleConditionKind::Words, '(g+)');
    $rule->startBackfill();
    $rule->fixBackfillCeiling($fourth->requireId());
    $rule->advanceMatchedUpTo($first->requireId());
    $this->entityManager()->flush();

    $listed = $this->send($client, 'GET', self::RULES, $this->jsonBearerFor($user));

    self::assertTrue($listed['rules'][0]['matching']);
    self::assertSame(0.25, $listed['rules'][0]['progress']);
}
```

Use the test class's own way to reach the entity manager and to persist a rule; `testCreateListAndDelete()` and
`testARuleOnAllFeedsIsMatchedWhenItIsAdded()` also assert `assertNull($created['rule']['progress'])`.

- [ ] **Step 2: Run them to see them fail**

Run: `php bin/phpunit tests/Service/Library/Rule/RuleProgressTest.php tests/Repository/RuleCandidateRepositoryTest.php tests/Http/RuleJsonTest.php tests/Controller/Api/RuleControllerTest.php`
Expected: errors on the missing class `RuleProgress`, the missing method `countEntriesPassed()` and the argument
count of `RuleJson::one()`.

- [ ] **Step 3: Implement**

`countEntriesPassed()` is one DQL query: `COUNT(entry.id)` and
`SUM(CASE WHEN entry.id <= :position THEN 1 ELSE 0 END)` over `entry.id <= :ceiling`; `SUM` over no row is `NULL`,
which becomes 0. `RuleProgress::findShare()` asks no query for a rule that is not backfilling or whose ceiling is
open. `RuleController` takes `RuleProgress` as a sixth constructor argument and passes `findShares()` to
`RuleJson::list()` and `findShare()` to `RuleJson::one()` in `create()` and `change()`. The `RuleRow` type in
`RuleJson` gains `progress: float|null`.

- [ ] **Step 4: Run the tests, cs, stan and md**

Run: the command of Step 2, plus `tests/Controller/Api/RuleControllerLabelTest.php` (its expected rule gains
`'progress' => null`). Expected: PASS.
Run: `composer cs`, `vendor/bin/phpstan analyse` on the changed files, `composer md`. Expected: no findings.

- [ ] **Step 5: Commit**

```bash
git add backend/src backend/tests
git commit -m "feat(#3291): a matching rule carries its progress"
```

---

### Task 4: The progress ring

**Files:**
- Create: `frontend/src/app/shared/progress-ring/progress-ring.component.ts`
- Create: `frontend/src/app/shared/progress-ring/progress-ring.component.scss`
- Test: `frontend/src/app/shared/progress-ring/progress-ring.component.spec.ts`
- Modify: `docs/design-language.md` (an entry `### <app-progress-ring>` after `### <app-pending-dots>`)

**Interfaces:**
- Produces: `ProgressRingComponent`, selector `app-progress-ring`, `OnPush`, inputs
  `value = input.required<number>()` (0 to 1) and `ariaLabel = input.required<string>()`.
- Host: `role="progressbar"`, `aria-valuemin="0"`, `aria-valuemax="100"`, `aria-valuenow` the rounded percentage,
  `aria-label` the input.
- Template: one `<svg viewBox="0 0 16 16">` with a `<circle class="track">` and a `<circle class="arc">`, both
  `pathLength="100"`, the arc with `stroke-dasharray="100"` and `[attr.stroke-dashoffset]` of `100 - percent`.

- [ ] **Step 1: Write the failing spec**

```ts
const mount = (value: number) => {
  const fixture = TestBed.createComponent(ProgressRingComponent);
  fixture.componentRef.setInput('value', value);
  fixture.componentRef.setInput('ariaLabel', 'Matching');
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
};
const offset = (host: HTMLElement) => host.querySelector('.arc')!.getAttribute('stroke-dashoffset');

it('draws the arc as far as the value goes', () => {
  expect([0, 0.25, 1].map((value) => offset(mount(value)))).toEqual(['100', '75', '0']);
});

it('says the value to assistive tech as a percentage', () => {
  const host = mount(0.404);
  expect(host.getAttribute('role')).toBe('progressbar');
  expect(host.getAttribute('aria-valuenow')).toBe('40');
  expect(host.getAttribute('aria-valuemin')).toBe('0');
  expect(host.getAttribute('aria-valuemax')).toBe('100');
  expect(host.getAttribute('aria-label')).toBe('Matching');
});

it('draws an empty or a full ring for a value it cannot draw', () => {
  expect([-1, 1.4, Number.NaN].map((value) => offset(mount(value)))).toEqual(['100', '0', '100']);
});
```

- [ ] **Step 2: Run it to see it fail**

Run: `docker compose exec -T frontend npx jest src/app/shared/progress-ring`
Expected: FAIL, the component file does not exist.

- [ ] **Step 3: Implement the component and its styles**

The percentage is a `computed` that clamps to 0–100 and maps `NaN` to 0. Styles, modelled on
`pending-dots.component.scss`: the host is the `sm` icon slot (`icon-lead.self-sized(var(--icon-sm))`), the circles
have no fill and stroke `currentcolor`, the track at a lower opacity, the SVG turned so the arc starts at 12 o'clock
and runs clockwise. The arc's `stroke-dashoffset` glides with the motion tokens `docs/design-language.md` gives for a
value coming to rest, and does not move under `prefers-reduced-motion` (follow how an existing component guards
it). Stroke width and radius are SVG attributes in viewBox units, so no `px` enters the stylesheet.

- [ ] **Step 4: Run the spec**

Run: `docker compose exec -T frontend npx jest src/app/shared/progress-ring`
Expected: PASS.

- [ ] **Step 5: Add the catalog entry**

In `docs/design-language.md`, after the `<app-pending-dots>` entry: what the ring is for (a known share of a
running task; the dots stay for a wait of unknown length), its two inputs, that it takes the text colour of its
place, and its usage line `<app-progress-ring [value]="rule.progress ?? 0" [ariaLabel]="…" />`.

- [ ] **Step 6: Commit**

```bash
git add frontend/src/app/shared/progress-ring docs/design-language.md
git commit -m "feat(#3291): a shared progress ring"
```

---

### Task 5: The rule row: ring, label link, envelope switch

**Files:**
- Modify: `frontend/src/app/settings/rules/rules-api.ts`
- Modify: `frontend/src/testing/rule-testing.ts`
- Modify: `frontend/src/app/settings/rules/rules-section.component.ts`
- Modify: `frontend/src/app/settings/rules/rules-section.component.html`
- Modify: `frontend/src/app/settings/rules/rules-section.component.scss`
- Modify: `frontend/e2e/rules.spec.ts` (its stubbed rules gain `progress`)
- Modify: `docs/design-language.md` (the "Digest rows" paragraph: Settings › Rules now has the switch)
- Test: `frontend/src/app/settings/rules/rules-section.component.spec.ts`

**Interfaces:**
- Consumes: `ProgressRingComponent` (Task 4); `RulesStore.setIncludeInDigest(id: number, value: boolean): void`;
  `FlagToggleDirective` (`button[appFlagToggle]`); `IconButtonDirective` (`button[appIconButton]`);
  `selectionQueryParams`.
- Produces: `RuleDto.progress: number | null`; `aRule()` defaults it to `null`.
- Test ids: `rule-result` (the pill, unchanged), `rule-digest` (the envelope switch), `rule-digest-slot` (the empty
  slot of a mute rule).

- [ ] **Step 1: Write the failing spec changes**

Replace the `'the digest envelope'` block and the dots test, and add the pill tests:

```ts
describe('the digest envelope', () => {
  const pressed = (): (string | null)[] =>
    rows().map((row) => find('rule-digest', row)?.getAttribute('aria-pressed') ?? null);

  it('is a switch on every label rule, pressed while the rule is included', () => {
    mount([
      aLabelRule({ id: 1, term: 'a', includeInDigest: true }),
      aLabelRule({ id: 2, term: 'b' }),
      aRule({ id: 3, term: 'c', includeInDigest: true }),
    ]);

    expect(pressed()).toEqual(['true', 'false', null]);
  });

  it('is on no rule while the digest is off, and leaves no slot', () => {
    digest.digestOn.set(false);
    mount([aLabelRule({ includeInDigest: true }), aRule({ id: 3, term: 'c' })]);

    expect(pressed()).toEqual([null, null]);
    expect(root().querySelector('[data-testid="rule-digest-slot"]')).toBeNull();
  });

  it('stands after the label pill, in its slot', () => {
    mount([aLabelRule({ includeInDigest: true })]);
    const pill = find('rule-result', rows()[0])!;

    expect(pill.parentElement!.classList).toContain('row-pill');
    expect(pill.nextElementSibling).toBe(find('rule-digest', rows()[0]));
  });

  it('keeps its slot empty on a mute rule, so the pills line up', () => {
    mount([aRule({ id: 3 })]);
    const pill = find('rule-result', rows()[0])!;

    expect(pill.nextElementSibling).toBe(find('rule-digest-slot', rows()[0]));
  });

  it('flips the rule at once and saves the choice', () => {
    mount([aLabelRule({ id: 1 })]);

    find<HTMLButtonElement>('rule-digest', rows()[0])!.click();
    fixture.detectChanges();

    expect(pressed()).toEqual(['true']);
    const save = http.expectOne({ method: 'PATCH', url: `${URL}/1` });
    expect(save.request.body).toEqual({ includeInDigest: true });
  });

  it('still switches while the label is not known', () => {
    labels.labels.set([]);
    mount([aLabelRule({ id: 1 })]);

    expect(find('rule-result', rows()[0])).toBeNull();
    expect(pressed()).toEqual(['false']);
  });

  it('names the switch, and says in its tooltip whether the rule is included', () => {
    mount([aLabelRule({ id: 1, includeInDigest: true }), aLabelRule({ id: 2, term: 'b' })]);
    const switches = rows().map((row) => find('rule-digest', row)!);

    expect(switches.map((button) => button.getAttribute('aria-label'))).toEqual([
      'Include in digest',
      'Include in digest',
    ]);
    expect(switches.map((button) => button.getAttribute('title'))).toEqual([
      'In the digest',
      'Include in digest',
    ]);
  });
});
```

In `'the result pill'`:

```ts
it("links a label's pill to the label's posts, and leaves Mute plain", () => {
  mount([aRule({ id: 4 }), aLabelRule()]);
  const pills = rows().map((row) => find('rule-result', row)!);

  expect(pills.map((pill) => [pill.tagName, pill.getAttribute('href')])).toEqual([
    ['A', '/?view=labeled&label=2'],
    ['SPAN', null],
  ]);
});
```

In `'the count'`, in place of the dots test:

```ts
it('shows the ring with the progress only on a rule that is matching', () => {
  mount([
    aRule({ id: 1, term: 'a', matching: true, progress: 0.4 }),
    aRule({ id: 2, term: 'b', matching: true }),
    aRule({ id: 3, term: 'c' }),
  ]);

  expect(
    rows().map((row) => row.querySelector('app-progress-ring')?.getAttribute('aria-valuenow') ?? null),
  ).toEqual(['40', '0', null]);
  fixture.destroy();
});
```

Adapt the helper names (`labels`, `URL`, the label fixture's id) to what the spec file already has; the row order in
each expectation follows the default sort, name A to Z. The existing test "is no link while the rule still matches"
counts `row.querySelector('a')`: narrow it to the count link (`rule-count`), as a label rule's pill is a link now.

- [ ] **Step 2: Run it to see it fail**

Run: `docker compose exec -T frontend npx jest src/app/settings/rules/rules-section.component.spec.ts`
Expected: FAIL on the new tests (`rule-digest` not found, the pill is a `SPAN`, no `app-progress-ring`).

- [ ] **Step 3: Change the DTO, the fixture and the row**

- `RuleDto` gains `progress: number | null`; `aRule()` and every other literal `RuleDto` (search
  `matching: false` under `frontend/src` and `frontend/e2e`) gain `progress: null`.
- The ring takes the dots' place: `<app-progress-ring class="matching-ring" [value]="rule.progress ?? 0"
  [ariaLabel]="'settings.rules.matching' | transloco" />`; `.matching-dots` becomes `.matching-ring` with the same
  two declarations.
- The pill of a label rule whose label is known is an `<a rowPill appPill="chip" data-testid="rule-result">` with
  the id it has today, `routerLink="/"` and `[queryParams]="selectionQueryParams({ view: 'labeled', label: action.labelId })"`,
  holding the glyph and the name as today, without an underline. The Mute pill stays the `<span>` it is.
- After the pill, in the `rowPill` slot, while `digestOn()`:
  - on a label rule, whether or not its label is known:
    `<button type="button" rowPill appIconButton data-testid="rule-digest" [appFlagToggle]="rule.includeInDigest"
    [attr.aria-label]="'reader.digest.include' | transloco"
    [attr.title]="(rule.includeInDigest ? 'reader.digest.included' : 'reader.digest.include') | transloco"
    (click)="toggleDigest(rule)"><app-icon name="mail" size="dense" /></button>`
  - on a mute rule: `<span rowPill class="digest-slot" data-testid="rule-digest-slot" aria-hidden="true"></span>`,
    as wide as the button, from the same size token the icon button's box uses.
- `RulesSectionComponent` gains `protected toggleDigest(rule: RuleDto): void`, which calls
  `this.store.setIncludeInDigest(rule.id, !rule.includeInDigest)`. Its imports lose `DigestMarkerComponent` and
  `PendingDotsComponent` and gain `ProgressRingComponent`, `FlagToggleDirective` and `IconButtonDirective`.

- [ ] **Step 4: Run the specs**

Run: `docker compose exec -T frontend npx jest src/app/settings/rules src/app/settings/email-digest`
Expected: PASS.

- [ ] **Step 5: Update the design language**

In the "Digest rows" paragraph of `docs/design-language.md`, the sentence "Settings › Rules hides its marker then
too" becomes: Settings › Rules shows the switch a followed story's header has, after the label pill, on every label
rule; a mute rule keeps the slot empty; all of it is gone with mail or the account's digest off.

- [ ] **Step 6: Commit**

```bash
git add frontend docs/design-language.md
git commit -m "feat(#3291): the rule row shows its progress, links its label and switches the digest"
```

---

## Finish

- [ ] Whole-branch review, then `/simplify`.
- [ ] Real render for sign-off, before the PR: on `http://localhost:4200/settings/rules`, with the rules request
  stubbed to hold one matching rule (`progress: 0.4`), one included label rule, one label rule that is not included
  and one mute rule, take a screenshot on desktop and on a phone viewport in portrait. Check on the render: the ring
  sits where the dots were, in the row's text colour; the right side reads pill, envelope, Edit; the pills' right
  edges line up across label and mute rows; the grey envelope is the muted flag-toggle colour. Send both screenshots
  to Lars and wait for his go.
- [ ] The gate set once, started concurrently (Jest never alongside the test legs): `composer cs`, `composer stan`,
  `composer md`, `composer tramp`, `docker compose exec php composer test:parallel`, `composer infection:pre-pr`,
  `composer perf`, PhpStorm lint on the changed PHP, `docker compose exec -T frontend npm run check`,
  `npm run build`. Commit the coverage map last.
- [ ] Scan today's `backend/var/log/dev-*.log` for deprecations and swallowed errors.
- [ ] PR into `develop` with `Closes #3291`. Merge only on Lars's go; no tag.
