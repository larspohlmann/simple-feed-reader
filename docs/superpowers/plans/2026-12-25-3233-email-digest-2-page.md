# Email digest, part 2: rules in the mail and one page — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Posts labelled by the rules a reader picks go into the digest mail, and one Email digest page holds everything about that mail.

**Architecture:** A flag on the rule, a third `DigestSourceInterface` in `Library/Label`, a `RulesStore` that the Rules page and the new page share, and a page composed of schedule, one source section used three times, and test mail.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine, Twig; Angular 22 with signals, Transloco, Jest; MySQL 8.4 and SQLite.

**Spec:** `docs/superpowers/specs/2026-12-25-3233-email-digest-page-design.md`. This plan is its Delivery step 2.

## Global Constraints

- **Precondition:** part 1 is merged and `develop` is clean. Branch from fresh `develop`; read again the names part 1 ended up with.
- Rules are off in the digest by default. Only rules that add a label are listed and counted.
- Page: `/settings/email-digest`, title "Email digest" (de "E-Mail-Digest", fr "Récapitulatif par e-mail", es "Resumen por correo"), icon `mail`, menu group `configure`, in the place of `email`. `/settings/email` and `/settings/saved-searches` redirect to it.
- Counter: "{{included}} of {{total}}" (de "{{included}} von {{total}}", fr "{{included}} sur {{total}}", es "{{included}} de {{total}}"). Sections are collapsed on every visit.
- Mail: label sections last, in label order, posts published since the last mail, newest first, at most 10.
- Bearer auth, JSON in, `application/problem+json` out.
- All strings in English, German, French and Spanish. On this page German says "Digest" throughout, as the sidebar and the mail do. No hex colour or raw `px`, no inline styles.
- Jest runs only in the Docker `frontend` container, never beside the backend test legs. Per task: its own specs and tests; the full gate set once, before the pull request.

## Review Focus

- A rule in the digest is edited into a mute rule and back: nothing of it is mailed in between, and the switch is still on (Tasks 1 and 2).
- Two included rules set one label on a post: it appears once, and the section counts it once (Task 2).
- The rules cannot be loaded: the rules section says why, and the other two still work (Task 5).
- A switch is flipped on the page while the sidebar or a poll reloads: it does not jump back (Tasks 3 and 5).
- An old mail's footer link or `List-Unsubscribe` address opens: it lands on the new page (Task 5).

---

### Task 1: A rule can be in the digest

**Files:**
- Create: a migration with its test, `backend/src/Dto/Rule/UpdateRuleDigestRequest.php`, `backend/src/Service/Library/Rule/RuleDigestInclusion.php`
- Modify: `backend/src/Entity/Rule.php`, `backend/src/Repository/RuleRepository.php`, `backend/src/Controller/Api/RuleController.php`, `backend/src/Http/RuleJson.php`, `BackupSchemaCoverageTest.php`, `docs/backup.md`
- Test: `backend/tests/Service/Library/Rule/RuleDigestInclusionTest.php`, `backend/tests/Controller/Api/RuleControllerTest.php`, `RuleEditorTest`

**Interfaces:**
- Produces:
  - `Rule::isIncludeInDigest(): bool`; column `include_in_digest`, boolean, not null, default false. `redefine()` leaves it alone.
  - `RuleDigestInclusion::change(int $userId, int $ruleId, bool $includeInDigest): void`, throws `RecordNotFoundException`. It writes through `RuleRepository::changeDigestInclusion(int $userId, int $ruleId, bool $includeInDigest): int`, one `UPDATE`, as `TrendingStoryFollowing` does: a pass over older posts may hold the entity.
  - `PATCH /api/me/rules/{id}` (`api_rules_digest`, `#[ListCacheEffect(ListCacheWriteEffect::None)]`) with `{"includeInDigest": bool}` → `204`. `RuleJson` rows gain `includeInDigest`.

- [ ] **Step 1: Write the failing tests:**

```php
public function testARuleStartsOutsideTheDigest(): void                 // GET: includeInDigest false
public function testThePatchPutsARuleIntoTheDigest(): void              // 204, then GET: true
public function testThePatchAnswers404ForAnotherReadersRule(): void
public function testThePatchRefusesABodyWithoutTheSwitch(): void        // 422 problem+json
public function testSendingTheSameValueAgainAnswers204(): void          // MySQL reports 0 changed rows
public function testEditingARuleKeepsItsPlaceInTheDigest(): void        // PUT to mute and back to label: still true
```

- [ ] **Step 2: Run them.** Expected: FAIL. Implement, with an `ADD COLUMN … DEFAULT 0 NOT NULL` migration (`ALGORITHM=INSTANT` on MySQL) and its up/down test.
- [ ] **Step 3: Declare `includeInDigest`** on `Rule` as not carried by backups, with the reason and words saved searches use.
- [ ] **Step 4: Run** the tests above, `ListCacheEffectTest`, `BackupSchemaCoverageTest`; `doctrine:schema:validate` on both engines. Expected: PASS, "in sync".
- [ ] **Step 5: Commit** `feat(#3233): a rule can be included in the digest`

### Task 2: Labelled posts in the mail

**Files:**
- Create: `backend/src/Service/Library/Label/DigestSource/LabelDigestSource.php`
- Modify: `backend/src/Repository/{LabelRepository,EntryLabelDql}.php`, `DigestLinkBuilder.php`, `DigestHtmlRenderer.php`, `Factory/DigestMailFactory.php`, `backend/translations/emails.{en,de,fr,es}.yaml`, `docs/architecture.md`, a scenario in `backend/tests/Performance/Scenario/`
- Test: `backend/tests/Service/Library/Label/DigestSource/LabelDigestSourceTest.php`, `DigestLinkBuilderTest`, `DigestTextRendererTest`, `DigestHtmlRendererTest`

**Interfaces:**
- Consumes: `DigestSourceInterface`, `DigestSectionModel`, `EntryLabelRule` (part 1), `rule.include_in_digest` (Task 1).
- Produces:
  - `LabelRepository::findIncludedInDigestForUser(int $userId): list<Label>`: labels set by an included rule, by `position`, then id.
  - `LabelRepository::findUnreadIdsForDigest(int $userId, int $labelId, \DateTimeImmutable $since): list<int>`: newest first, each post once. It sits there because that repository has the list scope and the copy fold already.
  - `LabelDigestSource`, priority 10, title the label's name, path `?view=labeled&label=<id>`, no `overviewPath` on its sections.
  - `DigestLinkBuilder::settingsUrl(): string` → `settings/email-digest`, in place of `settingsEmailUrl()`.

- [ ] **Step 1: Write the failing source tests** on the database:

```php
public function testListsUnreadPostsAnIncludedRuleLabelled(): void
public function testLeavesOutPostsOfARuleThatIsNotIncluded(): void
public function testCountsAPostTheOtherRuleLabelledFirst(): void         // both match, only the second is included
public function testListsAPostOfTwoIncludedRulesOnce(): void
public function testJoinsTheRulesOfOneLabelInOneSection(): void
public function testLeavesOutPostsLabelledByHandOnly(): void
public function testLeavesOutPostsPublishedBeforeTheLastMail(): void     // a new rule's older matches
public function testLeavesOutReadMutedAndFollowUpPosts(): void
public function testCountsCopiesOfAnArticleOnce(): void
public function testLeavesOutAPostTheLabelWasTakenOff(): void
public function testARuleTurnedIntoAMuteGivesNoSection(): void
public function testSectionsFollowTheLabelOrder(): void
public function testASectionLinksToTheLabelsFolder(): void
```

- [ ] **Step 2: Implement.** Start from `unreadEntriesQueryBuilder()` with `effectiveDate > :since` and the scope of the Labels folder (`EntryListScope` for `EntryView::Labeled`, unread). A copy hides a post only when an included rule set the same label on it too, as saved searches fold within one search; that is a new condition beside `buildSharedRuleCondition()`, which asks for the same rule. A post two included rules labelled must come back once.
- [ ] **Step 3: Extend the order test** of part 1: searches, stories, labels. Drop the composer tests that repeat what a source's own test proves (`testAStorySectionLinksToItsStory`). Add `testAMailOfLabelsAloneOpensTheReadersStartPage`.
- [ ] **Step 4: Change the mail texts**, with the renderer tests first. Everything else in the mail stays.

| | `digest.intro` | `manage_link_label` |
|---|---|---|
| en | These are the new entries from your saved searches, followed stories and rules. | Settings → Email digest |
| de | Das sind die neuen Einträge aus deinen gespeicherten Suchen, gefolgten Stories und Regeln. | Einstellungen → E-Mail-Digest |
| fr | Voici les nouveaux articles de vos recherches enregistrées, de vos sujets suivis et de vos règles. | Paramètres → Récapitulatif par e-mail |
| es | Estas son las entradas nuevas de tus búsquedas guardadas, noticias seguidas y reglas. | Configuración → Resumen por correo |

  `digest.footer` names the same place in each language.
- [ ] **Step 5: Judge the query** with a rule that labelled 5,000 posts and a one-day window, on MySQL and SQLite. Add a perf scenario that pins the key the walk starts from. Quote plan and time for both. Expected: under 50 ms each.
- [ ] **Step 6: Run** `Digest*`, `SendDueDigests*`, `SendTestDigest*`, `composer stan`. Expected: PASS. **Commit** `feat(#3233): posts labelled by included rules are in the digest mail`

### Task 3: One store for the rules

**Files:**
- Create: `frontend/src/app/settings/rules/rules.store.ts`, `rules.store.spec.ts`
- Modify: `rules-api.ts`, `rules-section.component.ts` and `.html`, their specs

**Interfaces:**
- Produces:

```ts
// RuleDto gains
includeInDigest: boolean;
// RulesApi
setInDigest(id: number, includeInDigest: boolean): Observable<void>; // PATCH /api/me/rules/{id}

@Injectable({ providedIn: 'root' })
class RulesStore {
  readonly rules: Signal<RuleDto[]>;          // digest switches flipped here laid over the server's rows
  readonly labelRules: Signal<RuleDto[]>;     // action.type === 'label'
  readonly hasLoaded: Signal<boolean>;
  readonly loadError: Signal<Problem | null>;
  /** Loads now, then every MATCHING_POLL_MS while a rule matches, until the last watching page is gone. */
  watch(destroyRef: DestroyRef): void;
  adoptChange(change: RuleDialogResult): void;
  setIncludeInDigest(id: number, value: boolean): void;
}
```

- [ ] **Step 1: Write the failing store spec.** Move the poll and held-list cases of `rules-section.component.spec.ts` here, and add: `clears the rules when another account signs in`; `goes on polling while one of two pages is left`; for the switch the five cases of `followed-stories.store.spec.ts` under `setIncludeInDigest()`: shown before the PATCH answers, put back when it fails, not undone by a load already out, second flip sent after the first, unknown id ignored.
- [ ] **Step 2: Implement** with `PendingDigestChoices`, `accountSignal` and `onIdentityChange`. The reload of lists, counts and trending once matching ends moves into the store. The component keeps dialog, focus, filter, sorting and feed lines.
- [ ] **Step 3: Run** `docker compose exec -T frontend npm test -- rules`. Expected: PASS; what the Rules page shows is unchanged, and the cases left in its spec keep their expectations.
- [ ] **Step 4: Commit** `refactor(#3233): the rules live in a store`

### Task 4: The parts of the page

**Files:**
- Create in `frontend/src/app/settings/email-digest/`, each with `.ts`, `.html`, `.scss` where it has styles, and a spec: `digest-schedule.component`, `digest-source.component`, `digest-test-mail.component`
- Test: the cases of `settings/account/email-section.component.spec.ts` move to the schedule and test mail specs

**Interfaces:**
- Produces:

```ts
export interface DigestSourceRow {
  readonly id: number;
  readonly title: string;
  readonly description?: string;
  readonly includeInDigest: boolean;
}
// <app-digest-source>
kind = input.required<'searches' | 'stories' | 'rules'>();   // test ids and control ids: digest-<kind>-<id>
icon, title, emptyText = input.required<string>();
rows = input.required<readonly DigestSourceRow[]>();
hasLoaded = input.required<boolean>();
error = input<string | null>(null);
toggled = output<{ id: number; included: boolean }>();
// <app-digest-schedule>: no inputs; mail-off and unverified notices, resend, on/off, frequency, format, time, weekday
// <app-digest-test-mail>
nothingIncluded = input.required<boolean>();
```

- [ ] **Step 1: Write the failing source spec:** `starts collapsed`; `counts the included rows of all` ("1 of 23"); `counts again as a switch flips`; `shows no counter before the rows have loaded`; `lists each row with its switch, title and description`; `emits the row and its new value`; `says so when opened without rows`; `shows the error in place of the empty text`; `keeps the open section open when its rows change`.
- [ ] **Step 2: Implement `<app-digest-source>`** as a drill-in `<app-disclosure>` with icon, title and counter in the summary, and one `<app-settings-row>` with `<app-toggle>` per row. The switch's label is the title, and the description describes it for a screen reader.
- [ ] **Step 3: Split the Email section** into schedule and test mail, moving its spec cases with unchanged expectations, apart from the nothing-included notice: it now says that no saved search, followed story or rule is included and to choose above, with no link and no hint at the sidebar. The empty test mail text names rules too.
- [ ] **Step 4: Run** the three specs. Expected: PASS. **Commit** `feat(#3233): the parts of the email digest page`

### Task 5: The page and its addresses

**Files:**
- Create: `frontend/src/app/settings/email-digest/email-digest-section.component.{ts,html,spec.ts}`
- Delete: `settings/account/email-section.component.*`, `settings/saved-searches/`
- Modify: `settings-sections.ts`, `settings.routes.ts`, their specs, `frontend/public/i18n/{en,de,fr,es}.json`, `docs/features.md`, `docs/design-language.md`

**Interfaces:**
- Consumes: Tasks 3 and 4, `SavedSearchesStore`, `FollowedStoriesStore`, `LabelsStore`, `PreferencesService.trendingEnabled`, `DigestAvailabilityService`.

- [ ] **Step 1: Write the failing page spec:** `shows schedule, sources and test mail in that order`; `lists saved searches, followed stories and label rules, and no mute rule`; `describes a rule by its kind and label` ("Words · Climate"; the kind alone until the labels have loaded); `sends each switch to its own store`; `hides the followed stories while Trending is off`; `shows the sources while the digest is off`; `shows no source and no test mail while mail is off or the address is unverified`; `still lists searches and stories when the rules cannot be loaded`; `says nothing is included only once all three have loaded`; `loads its stores on mount`.
- [ ] **Step 2: Write the failing route specs:** `email-digest` loads `EmailDigestSectionComponent`; `/email` and `/saved-searches` forward to `/email-digest`; the `configure` group is `offline, social, sharing, email-digest, ai`.
- [ ] **Step 3: Implement.** The three sources sit in one `<app-settings-group>` titled "Included in the digest" (de "Im Digest enthalten", fr "Inclus dans le récapitulatif", es "Incluido en el resumen"). Searches and stories keep their store's order, rules are sorted by term. Followed stories with Trending off do not count as something included.
- [ ] **Step 4: Clean up the strings.** `settings.email` and `settings.savedSearches` become `settings.emailDigest`, with no unused key left in any language. French uses vous, Spanish tú.
- [ ] **Step 5: Run** the settings specs, then `npm run build` (templates are not covered by `npm run check`). Expected: PASS.
- [ ] **Step 6: Look at it** on localhost:4200 at desktop and phone width, light and dark, with a long search term and a rule on a long label. Flip one switch in each section, and check it in the sidebar or on a reload. Send a test mail to Mailpit with a rule included. Send Lars screenshots of the collapsed and the opened page and of the mail, and wait for his go.
- [ ] **Step 7: Update the docs:** `docs/features.md` (rules in the digest, Settings → Email digest), `docs/design-language.md` (a disclosure with a counter in its summary). **Commit** `feat(#3233): one page for the email digest`

### Before the pull request

- [ ] Whole-branch review, `/simplify`, then the full gate set once, backend and frontend, Jest never beside the test legs. The body says `Closes #3233`.
