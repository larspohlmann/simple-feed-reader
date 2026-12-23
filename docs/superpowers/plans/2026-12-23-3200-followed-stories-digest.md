# Followed stories in the digest mail — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Followed stories can be part of the digest mail, and saved searches and followed stories share one ⋯ menu with a digest switch, a remove item and a visible digest marker.

**Architecture:** The choice is a flag on `trending_story_follow`, set over a new `PATCH`. The digest module owns an interface for included stories, which the follow repository implements, and composes one section per story from the unread members the sidebar already reads. In the sidebar both row kinds use the existing `<app-sidebar-row-menu>` and `<app-menu-checkbox>`, plus one new marker component.

**Tech Stack:** Symfony 8.1, Doctrine ORM/DBAL (MySQL and SQLite), Twig, Angular 22 signals, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-23-3200-followed-stories-digest-design.md`

## Global Constraints

- A followed story is not in the digest until its reader switches it on; this holds for new and existing follows.
- The ⋯ of both row kinds sits in the column all other ⋯ use, with the chevron column to its right left empty.
- The bell keeps its one meaning; the digest marker is an envelope before the count, not clickable.
- With mail or the account's digest off, checkbox, rule and marker are hidden; removal stays.
- At most 10 articles per section, at most 30 in the HTML mail.
- Every new string in `en`, `de`, `fr`, `es`, with the exact copy given in the tasks.
- Every query works on MySQL and SQLite and lives in `src/Repository/`.
- CLAUDE.md applies in full: `requireId()`, no single-letter names, comments only where the code would mislead, component styles in the sibling `.scss`, no hex and no ad-hoc `px`.
- During a task run only the named tests plus `composer cs` and `composer stan` (backend) or the named specs (frontend, in the Docker `frontend` container). The full gate set runs once, before the PR.
- Never stop, restart or recreate a dev container. The repo's Playwright config does (its global setup recreates `php`), so run Playwright only with a config outside the repo: `testDir` on `frontend/e2e`, `baseURL: 'http://localhost:4200'`, `ignoreHTTPSErrors: true`, no `globalSetup`.
- Commits: `type(#3200): lower-case summary`, no attribution lines.

## Review Focus

1. **A counts poll answers while the switch is being saved:** the switch must not jump back. (Task 4)
2. **Removing a saved search from its menu while another list is open:** the open list stays; only the list of the removed search is left. (Task 5)
3. **A long story title in a marked row:** the title is cut, never the marker, the count or the ⋯. (Task 5, e2e)
4. **A story title with `&`, `<` or quotes in the HTML mail:** shown as text, never as markup. (Task 3)
5. **A story whose feeds the reader has all left:** no section, no error, the rest of the mail is sent. (Task 3)

---

### Task 1: The digest flag on a follow, and its endpoint

**Files:**
- Create: `backend/migrations/Version20261223180000.php`, `backend/src/Dto/Trending/UpdateStoryFollowRequest.php`
- Modify: `backend/src/Entity/TrendingStoryFollow.php`, `backend/src/Repository/TrendingStoryFollowRepository.php`, `backend/src/Repository/TrendingStoryHistoryRepository.php` (`FollowRow`, `mergeFollows()`, `findFollows()`), `backend/src/Service/Curation/Trending/TrendingStoryFollowing.php`, `backend/src/Service/Curation/Trending/Model/FollowedStoryRowModel.php`, `backend/src/Http/FollowedStoryJson.php`, `backend/src/Controller/Api/TrendingStoryFollowController.php`
- Test: `backend/tests/Controller/Api/TrendingStoryFollowControllerTest.php`, `backend/tests/Repository/TrendingStoryHistoryRepositoryTest.php`

**Interfaces — Produces:**
- Column `trending_story_follow.include_in_digest`, boolean, `NOT NULL DEFAULT 0`; `TrendingStoryFollow::$includeInDigest` (`public readonly bool`, false in the constructor).
- `TrendingStoryFollowRepository::changeDigestInclusion(int $userId, int $storyId, bool $includeInDigest): int` (rows changed)
- `TrendingStoryFollowing::changeDigestInclusion(int $userId, int $storyId, bool $includeInDigest): void`, throws `TrendingStoryNotFollowedException`
- `FollowedStoryRowModel::$includeInDigest` (`bool`, last constructor parameter)
- `PATCH /api/trending/stories/{id}/follow` with `{"includeInDigest": bool}` → `204`; `404` `trending_story_not_followed`; `GET /api/trending/followed` carries `includeInDigest`.

- [ ] **Step 1: Write the failing tests**

`TrendingStoryFollowControllerTest`: add `'includeInDigest' => false` to the expected story in `testFollowingAStoryListsItWithNothingNew`, add the PATCH route to `routes()`, and add:

```php
testAFollowedStoryJoinsAndLeavesTheDigest()
    // follow; PATCH true → 204, followedStories()[0]['includeInDigest'] === true
    // PATCH true again → 204 (MySQL reports no changed row); PATCH false → 204 and false
testFollowingAgainKeepsTheStoryInTheDigest()      // follow, PATCH true, follow → still true
testChangingTheDigestOfAStoryNotFollowedIsNotFound() // 404, type trending_story_not_followed
testChangingTheDigestNeedsTheFlag()               // body '{}' → 422
```

`TrendingStoryHistoryRepositoryTest`, as a data provider over `[survivor, merged, expected]`:

```php
testAMergedFollowIsInTheDigestWhenEitherWas()
    // [true, false, 1], [false, true, 1], [true, true, 1], [false, false, 0]
testAFollowMovedToTheSurvivorKeepsItsDigestFlag() // only the merged story is followed, flag true → true
```

- [ ] **Step 2: Run them and see them fail**

Run (in `backend/`): `php bin/phpunit tests/Controller/Api/TrendingStoryFollowControllerTest.php tests/Repository/TrendingStoryHistoryRepositoryTest.php`
Expected: the new tests fail (405 for the PATCH, unknown column in the merge tests).

- [ ] **Step 3: Implement**

Migration: same shape as `Version20261221120000` (skip when present, `TINYINT(1)` or `BOOLEAN`, `isTransactional(): false`). `follow()` keeps its column list, so the database default applies. `TrendingStoryFollowing::changeDigestInclusion()` follows `markOpened()`: on 0 changed rows call `requireFollowed()`. The controller action carries `#[ListCacheEffect(ListCacheWriteEffect::None)]` and `#[MapRequestPayload]`. `mergeFollows()` stores `max()` of the two flags.

- [ ] **Step 4: Run the tests from Step 2** — Expected: PASS. Then `composer cs && composer stan` — Expected: no errors.

- [ ] **Step 5: Verify the migration on both engines**

```bash
docker compose exec php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec php bin/console doctrine:schema:validate
```

Then from empty on SQLite, with `DATABASE_URL` pointing at a file in the scratchpad: `doctrine:migrations:migrate --no-interaction` and `doctrine:schema:validate`.
Expected: both report mapping and database in sync.

- [ ] **Step 6: Commit** — `feat(#3200): a followed story can be marked for the digest`

---

### Task 2: The HTML mail deals its 30 articles out across the sections

**Files:**
- Modify: `backend/src/Service/Outbound/Mail/Digest/Factory/DigestPageFactory.php`
- Test: `backend/tests/Service/Outbound/Mail/Digest/Factory/DigestPageFactoryTest.php`

**Interfaces:** `DigestPageFactory::build(DigestModel $model, int $maxCards): DigestPageModel` keeps its signature.

- [ ] **Step 1: Write the failing tests** (cards per group, with the file's `group()` helper)

```php
testDealsTheCardsOutOnePerGroupInTurn()        // 4 groups of 10, budget 30 → 8, 8, 7, 7; remaining 2, 2, 3, 3
testAShortGroupLeavesItsShareToTheOthers()     // a: 30, b: 5, budget 30 → 25, 5 (replaces testGroupsPastTheBudgetGetNoCards)
testABudgetBelowTheGroupCountLeavesHeadingsOnly() // 3 groups of 3, budget 2 → 1, 1, 0; remaining 2, 2, 3
testKeepsEachGroupsFirstEntries()              // group 'a' of 10 with budget 2 → titles 'a 1', 'a 2'
```

The existing 10/10/10 and negative-budget tests stay and must pass.

- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Outbound/Mail/Digest/Factory/DigestPageFactoryTest.php` — Expected: the 8/8/7/7, 25/5 and 1/1/0 cases fail.

- [ ] **Step 3: Implement.** Go round the groups giving one card to each that has entries left, until the budget is spent or no group has any. Then build the page groups from the shares. Update the class comment: later groups are no longer heading-only by rule.

- [ ] **Step 4: Run the test again, then `composer cs && composer stan`** — Expected: PASS, no errors.

- [ ] **Step 5: Commit** — `feat(#3200): the digest mail shares its articles out across all sections`

---

### Task 3: Story sections in the digest mail

**Files:**
- Create: `backend/src/Service/Outbound/Mail/Digest/DigestFollowedStories/DigestFollowedStoriesInterface.php`, `…/Digest/Model/DigestStoryModel.php`, `…/Digest/DigestStoryEntryFinder.php`, `backend/tests/Support/BuildsDigestComposer.php`, `backend/tests/Service/Outbound/Mail/Digest/DigestStoryEntryFinderTest.php`
- Rename: `Model/DigestSearchMatchesModel` → `Model/DigestMatchesModel`; property `$term` → `$title` on `DigestGroupModel` and `DigestPageGroupModel`
- Modify: `DigestComposer.php`, `DigestLinkBuilder.php`, `DigestHtmlRenderer.php`, `DigestTextRenderer.php`, `Model/DigestModel.php`, `Model/DigestPageModel.php`, `Factory/DigestPageFactory.php` (all in the digest module), `backend/src/Repository/TrendingStoryFollowRepository.php`, `backend/config/services.yaml` (alias beside `DigestSavedSearchesInterface`), `backend/templates/emails/digest/_group.html.twig`, `backend/translations/emails.{en,de,fr,es}.yaml`
- Test: the digest tests that build these classes, `backend/tests/Repository/TrendingStoryFollowRepositoryTest.php`

**Interfaces**
- Consumes: Task 1's column; `TrendingStoryEntryListRepository::findUnreadMembersByStory(int $userId, array $storyIds)`; `EntryListRepository::rowsByIdsForUser(int $userId, array $entryIds)`.
- Produces:
  - `DigestFollowedStoriesInterface::findIncludedInDigestForUser(int $userId): array` — `list<DigestStoryModel>`, newest joined first
  - `DigestStoryModel(int $storyId, string $headline)`
  - `DigestStoryEntryFinder::PER_STORY = 10`, `findJoinedSince(int $userId, array $storyIds, \DateTimeImmutable $since): array` — `array<int, DigestMatchesModel>` by story id, a story with nothing new has no key
  - `DigestLinkBuilder::storyUrl(int $storyId): string` → `<base>trending/stories/<id>`
  - `DigestModel` and `DigestPageModel` gain `string $openReaderUrl` as last parameter
  - `DigestComposer::__construct($savedSearches, $finder, $followedStories, $storyFinder, $links)`

- [ ] **Step 1: Write the failing repository tests** (`TrendingStoryFollowRepositoryTest`)

```php
testFindsOnlyTheIncludedStoriesNewestJoinedFirst()
testLeavesOutAnotherReadersIncludedStories()
testFindsNoStoryForAReaderWithTrendingOff()       // ReadingSettings trendingEnabled = false → []
testLeavesOutAStoryWithoutAHeadline()             // untitled, reader subscribes to none of its feeds → []
```

- [ ] **Step 2: Write the failing finder tests** (`DigestStoryEntryFinderTest`, `DbTestCase` with `TrendingFixtures`)

```php
testFindsWhatJoinedSinceTheLastMail()             // joined after $since → listed; joined exactly at $since → not
testCountsAnOldArticleThatJoinedLate()            // published before $since, joined after → listed
testLeavesOutReadArticles()
testCapsTheRowsButKeepsTheTotal()                 // 12 joined → 10 entries, totalCount 12
testAStoryWithNothingNewHasNoKey()
testAsksNothingForNoStories()                     // [] → []
```

- [ ] **Step 3: Write the failing composer, link, page and renderer tests**

```php
// DigestComposerTest
testStorySectionsComeAfterTheSavedSearches()      // titles ['rust', 'Alpha leads'], totalCount is their sum
testAStorySectionLinksToItsStory()                // moreUrl 'https://reader.example/trending/stories/<id>'
testAMailOfStoriesAloneOpensTheReadersStartPage() // openReaderUrl 'https://reader.example/'
testAMailWithASavedSearchOpensTheSavedSearches()  // openReaderUrl ends with '?view=saved-searches'
testAStoryWithNothingNewGivesNoSection()          // and compose() is null when nothing else is new
// DigestLinkBuilderTest
testStoryUrlOpensTheStory()                       // 'https://lars-pohlmann.de/reader/trending/stories/42'
// DigestHtmlRendererTest
testAStoryTitleIsShownAsText()                    // 'Q&A <b>"live"</b>' → contains 'Q&amp;A &lt;b&gt;', no '<b>'
testTheOpenReaderLinkIsThePages()                 // href is $page->openReaderUrl
```

- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Outbound/Mail/Digest tests/Repository/TrendingStoryFollowRepositoryTest.php` — Expected: FAIL on the missing classes and methods.

- [ ] **Step 5: Implement**

- The repository query is `followedBy()`'s join plus the flag, plus the reader's `user_reading_settings` row with Trending on or absent. Drop rows with a null headline in PHP.
- The finder keeps members with `joinedAt > $since`, sorts them by `joinedAt` then `entryId`, both descending, and hydrates the first `PER_STORY`.
- `DigestComposer` builds search groups, then story groups; `openReaderUrl` is `savedSearchesUrl()` when a search group exists, else `base()`.
- `BuildsDigestComposer` (trait) offers `digestComposer(DigestSavedSearchesInterface $savedSearches, ?DigestFollowedStoriesInterface $followedStories = null): DigestComposer` and replaces the five hand-built composers in the tests.
- `digest.intro`, exact copy:
  - en: `These are the new entries from your saved searches and followed stories.`
  - de: `Das sind die neuen Einträge aus deinen gespeicherten Suchen und gefolgten Stories.`
  - fr: `Voici les nouveaux articles de vos recherches enregistrées et de vos sujets suivis.`
  - es: `Estas son las entradas nuevas de tus búsquedas guardadas y noticias seguidas.`

- [ ] **Step 6: Run** the Step 4 command plus `tests/Service/Operations/Worker/SendDueDigestsTest.php tests/Controller/Api/MeDigestTestControllerTest.php`, then `composer cs && composer stan && composer md` — Expected: PASS, no errors.

- [ ] **Step 7: Commit** — `feat(#3200): followed stories get their own sections in the digest mail`

---

### Task 4: Digest switch and marker on followed stories

**Files:**
- Create: `frontend/src/app/reader/shell/sidebar/digest-marker.component.ts` and `.spec.ts`
- Modify: `frontend/src/app/reader/trending/trending.models.ts`, `trending-api.ts`, `frontend/src/app/reader/state/followed-stories.store.ts`, `frontend/src/app/reader/shell/sidebar/sidebar-followed-stories.component.{ts,html}`, `_sidebar-row.scss` (`row-parts`), `sidebar.component.{ts,html}`, `frontend/src/testing/entry-testing.ts`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `trending-api.spec.ts`, `followed-stories.store.spec.ts`, `sidebar-followed-stories.component.spec.ts`

**Interfaces**
- Consumes: Task 1's endpoint and wire field.
- Produces:
  - `FollowedStoryWire.includeInDigest: boolean` (so `FollowedStoryDto` has it too; `aFollowedStoryWire()` defaults it to `false`)
  - `TrendingApi.setStoryInDigest(storyId: number, includeInDigest: boolean): Observable<void>`
  - `FollowedStoriesStore.setIncludeInDigest(id: number, value: boolean): void`
  - `FollowedStoriesStore.hasLoaded: Signal<boolean>` — true once answered, or while Trending is off
  - `<app-digest-marker />`, no inputs, built like `FeedExclusionMarkerComponent`: `role="img"`, `title` and `aria-label` from `reader.digest.included`, icon `mail` at `size="dense"`
  - Input `digestOn: boolean` on `SidebarFollowedStoriesComponent`; `SidebarComponent.showDigestToggles` is renamed `digestOn` and passed to it

- [ ] **Step 1: Write the failing store and API tests**

```ts
// trending-api.spec.ts
'marks a story for the digest'   // PATCH …/api/trending/stories/3/follow, body { includeInDigest: true }
// followed-stories.store.spec.ts, describe('setIncludeInDigest()')
'shows the change before the PATCH answers'
'puts the old value back when the PATCH fails'
'ignores a story that is not followed'                              // no request
'is not undone by a load already out when the switch was flipped'   // via loadStillOut()
'is not undone by a load sent before the PATCH answered'
'hasLoaded is false until the stories answered, and true with Trending off'
```

- [ ] **Step 2: Write the failing row tests** (`sidebar-followed-stories.component.spec.ts`; `mount()` gains a `digestOn` argument, default `true`)

```ts
'marks a story in the digest, and only that one'       // one app-digest-marker, in the included row
'titles the marker for a pointer and a screen reader'  // title and aria-label 'In the digest'
'offers the digest switch, a rule and the removal in the row menu'
    // [role=menuitemcheckbox] checked per story, one hr, menuitem 'Unfollow story' with class danger
'flips the digest from the menu and leaves the menu open' // setIncludeInDigest(2, true); closeMenu not called
'shows neither switch nor marker while the digest is off' // digestOn false: no checkbox, hr or marker; 'Unfollow story' stays
'keeps an empty count beside the marker of a story with nothing unread' // .count exists, text ''
```

- [ ] **Step 3: Run** `docker compose exec -T frontend npx jest src/app/reader/trending/trending-api.spec.ts src/app/reader/state/followed-stories.store.spec.ts src/app/reader/shell/sidebar/sidebar-followed-stories.component.spec.ts` — Expected: FAIL on the missing members.

- [ ] **Step 4: Implement**

- Store: patch at once and count a local change both when sending and when answered, as `markOpened()` does; restore the old value on error. Add `includeInDigest` to `sameStory()`, or the list never shows the change.
- Row: the marker sits between the title (and quiet badge) and the count. Render the count when the story has unread articles **or** a marker, empty if there are none, so the marker keeps its column.
- `row-parts`: `app-digest-marker` is `flex: none`, `margin-left: auto`, `color: var(--accent)`; the `.count` after it has `margin-left: 0` and `min-width: 3ch`. With the counts hidden (#3108) it keeps that width, so the marker does not move.
- Strings, exact copy:

| key | en | de | fr | es |
|---|---|---|---|---|
| `reader.digest.include` | Include in digest | In den Digest aufnehmen | Inclure dans le récapitulatif | Incluir en el resumen |
| `reader.digest.included` | In the digest | Im Digest | Dans le récapitulatif | En el resumen |

- [ ] **Step 5: Run the Step 3 command plus `digest-marker.component.spec.ts` and `sidebar.component.spec.ts`** — Expected: PASS.

- [ ] **Step 6: Commit** — `feat(#3200): followed stories join the digest from their menu, with an envelope to show it`

---

### Task 5: The same menu and marker on saved searches

**Files:**
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar-saved-searches.component.{ts,html,scss}`, `sidebar.component.{ts,html}`, `frontend/src/app/reader/shell/reader-shell.component.html`, `frontend/src/app/reader/shell/saved-search-toggle.service.ts`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `sidebar.component.spec.ts`, `reader-shell.component.spec.ts`, `frontend/e2e/sidebar-views-groups.spec.ts`, and the selectors in `e2e/saved-search-layout.spec.ts`, `saved-searches-combined.spec.ts`, `sidebar-lead-space.spec.ts`, `header-scroll-mobile.spec.ts`, `pill-sizes.spec.ts`

**Interfaces**
- Consumes: `<app-digest-marker />`, `digestOn`, `reader.digest.include` from Task 4; `SavedSearchesStore.setIncludeInDigest(id, value)`.
- Produces:
  - Row markup as a followed story's: `div.savedsearch-item` holding `a.nav`, `<app-sidebar-row-menu>`, `span.trail`; `.active` stays on `.savedsearch-item`
  - `removeSavedSearch = output<number>()` on `SidebarSavedSearchesComponent` and `SidebarComponent`, replacing `toggleDigest`
  - `SavedSearchToggle.confirmRemove(id: number): void`, replacing the private `confirmRemoveSavedSearch`; `confirmToggleDigest` is deleted

- [ ] **Step 1: Write the failing specs**

```ts
// sidebar.component.spec.ts, replacing describe('per-search digest toggle')
'marks a saved search in the digest, and only that one'
'offers the digest switch, a rule and the removal in the row menu'  // 'Remove saved search', class danger
'flips the digest from the menu without a dialog'                   // store.setIncludeInDigest(1, true)
'shows neither switch nor marker while mail or the digest is off'   // both cases; the removal stays
'asks the shell to remove the search'                               // removeSavedSearch emits 1, menu closed
'links the row to its search'                                       // .savedsearch-item .nav href
// reader-shell.component.spec.ts, replacing the three confirmToggleDigest tests
'removes a saved search from its menu once confirmed'               // DELETE …/saved-searches/4
'leaves the open list alone when another search is removed'         // viewing 4, confirmRemove(5): no navigation
'falls back to all saved searches when the open one is removed'     // → /searches/saved/all
```

- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/reader/shell/sidebar/sidebar.component.spec.ts src/app/reader/shell/reader-shell.component.spec.ts` — Expected: the new specs fail.

- [ ] **Step 3: Implement.** Styles follow `sidebar-followed-stories.component.scss` (`row-link`, `row-states`, `menu-takes-chevron-column`); delete every `.digest-toggle` rule. `confirmRemove` leaves for `/searches/saved/all` only when the removed search is the one being viewed. Delete `reader.digest.toggleAria`, `enable*` and `disable*` in all four dictionaries and add `reader.savedSearchMenu`: en `Saved search actions`, de `Aktionen für die gespeicherte Suche`, fr `Actions de la recherche enregistrée`, es `Acciones de la búsqueda guardada`.

- [ ] **Step 4: Run the Step 2 command** — Expected: PASS.

- [ ] **Step 5: Extend the e2e geometry** in `sidebar-views-groups.spec.ts`: the stubbed account has mail and digest on, one saved search and one story with a long title are in the digest, one included story has nothing unread. For both styles:

```ts
'every ⋯ sits in one column'            // desktop: centre x of each .views-group .dots equals .tags-head .dots
                                        // phone: the saved-search ⋯ equals the followed-story ⋯
'every digest marker sits in one column' // same left x, with and without a count
'a long title gives way to marker, count and ⋯' // .name right ≤ marker left ≤ count left ≤ .dots left; marker width > 0
```

Update the listed selectors: `a.savedsearch-item` → `.savedsearch-item .nav`, lead `.savedsearch-item > .nav > app-icon`.

- [ ] **Step 6: Run** (in `frontend/`) `npx playwright test --config <scratch config> sidebar-views-groups saved-search-layout saved-searches-combined sidebar-lead-space pill-sizes` — Expected: PASS. All stub their API. Run `header-scroll-mobile` too if it needs no seeded account; otherwise say it was not run.

- [ ] **Step 7: Commit** — `feat(#3200): saved searches get the followed stories' menu and digest marker`

---

### Task 6: Settings → Email counts stories, and the docs

**Files:**
- Modify: `frontend/src/app/settings/account/email-section.component.{ts,html}`, `frontend/public/i18n/{en,de,fr,es}.json`, `docs/design-language.md` (§ *Followed stories*, § *Sublists*, the component catalog beside `<app-feed-exclusion-marker>`), `docs/features.md` (*Email digests*)
- Test: `email-section.component.spec.ts`

**Interfaces — Consumes:** `FollowedStoriesStore.stories`, `.hasLoaded`, `.reloadIfStale()`.

- [ ] **Step 1: Write the failing specs** (`mount()` gains the followed stories)

```ts
'is absent when only a followed story is included'       // notice gone, send button enabled
'says nothing is included when neither a search nor a story is'
'is absent while the followed stories have not loaded'
'loads both stores on mount'
```

- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/settings/account/email-section.component.spec.ts` — Expected: FAIL.

- [ ] **Step 3: Implement.** `noSearchesIncluded` becomes `nothingIncluded` (searches and stories), `hasLoadedSearches` becomes `hasLoaded` (both stores), the test id becomes `nothing-included`, and the key `settings.email.noSearchesIncluded` becomes `nothingIncluded`:
  - en: `No saved search or followed story is included, so the digest has nothing to send.`
  - de: `Es ist keine gespeicherte Suche und keine gefolgte Story ausgewählt, daher hat die Zusammenfassung nichts zu senden.`
  - fr: `Aucune recherche enregistrée ni aucun sujet suivi n'est inclus, le récapitulatif n'a donc rien à envoyer.`
  - es: `No hay ninguna búsqueda guardada ni noticia seguida incluida, así que el resumen no tiene nada que enviar.`

- [ ] **Step 4: Run the Step 2 command** — Expected: PASS.

- [ ] **Step 5: Update the docs.** The design language describes the shared menu (switch, rule, danger item), the marker and its column, and lists `<app-digest-marker>`. `features.md` says the digest covers the saved searches and followed stories you choose, from their ⋯ menu.

- [ ] **Step 6: Commit** — `feat(#3200): the email settings count followed stories too`

---

## After the tasks

1. Whole-branch review, then `/simplify`.
2. Check the running app on desktop and phone width: both menus, marker, alignment against the last mockup, and a test digest with a story in it, read in Mailpit.
3. The full gate set once, as CLAUDE.md lists it, then the PR into `develop` with `Closes #3200`.
