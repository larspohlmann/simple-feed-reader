# Feature Counts' Own Endpoints Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The For you, Your stream and notification counts each get their own endpoint and store, and the sidebar endpoints read only subscription and entry-state tables.

**Architecture:** The three endpoints are added first, then the frontend moves onto them, then the old fields go, so no commit breaks the app; between Tasks 3 and 4 an action's badge change waits for the poll. Three stores follow `TrendingCountStore`; `ReadingCounts` bundles the reload for the counts that reading moves, and `SubscriptionReload` the one for writes to feeds and tags.

**Tech Stack:** Symfony 8.1 / PHP 8.5, Angular 22 signals, PHPUnit, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-22-2914-feature-counts-own-endpoints-design.md`

## Global Constraints

- Work only in this worktree, on `refactor/2914-feature-counts-own-endpoints`. No new dependency, no migration.
- `CLAUDE.md` applies: no abbreviations, no comment unless a reader would get the code wrong without it, `requireId()`, `Response::HTTP_*`.
- Commits: `type(#2914): lower-case summary`, no attribution lines.
- Never run `docker compose` from this worktree: it rebinds the shared stack.
- Backend tests: `php bin/phpunit <path>` from `backend/`, after one `composer install` there (the lock file moved).
- Frontend tests run in a throwaway container, from the worktree root; run `npm ci` through it once first:
  `docker run --rm -v "$PWD/frontend:/app" -v sfr-2914-node-modules:/app/node_modules -w /app node:26-slim npx jest <paths>`
- Per task: the tests named in it, `composer cs` and `composer stan`, or `npx tsc --noEmit -p tsconfig.app.json`, ESLint and Prettier on the changed files. The full gates run once, in Task 7.
- Foreground commands only.

## Review Focus

1. **A poll answer sent before mark-all-read arrives after it** — the badge stays at 0. Test in Task 2.
2. **Mark-all-read fails on the server** — the badge returns to the server's count. Test in Task 4.
3. **Signing out while a count is on the wire** — the next account never sees it. Test in Task 2.
4. **One count endpoint answers 500** — its badge keeps the last value and the others still move. Tests in Tasks 2 and 5.
5. **OPML import or backup restore from settings, with no reader open** — the For you and Your stream badges are right on return. Test in Task 4.

---

### Task 1: The three count endpoints

**Files:**
- Create: `backend/src/Controller/Api/ForYouCountController.php`, `backend/src/Http/{ForYouCountJson,YourStreamTallyJson,NotificationCountsJson}.php`, `backend/src/Service/Curation/YourStream/YourStreamTallyReader.php`
- Move: `Service/Library/Subscription/Model/YourStreamTallyModel.php` to `Service/Curation/YourStream/Model/`, updating every import
- Modify: `YourStreamEntriesController.php`, `SocialNotificationController.php`, `SubscriptionTallyReader.php`
- Test: `backend/tests/Controller/Api/{ForYouCountControllerTest,YourStreamCountControllerTest,NotificationCountControllerTest}.php`, `backend/tests/Service/Curation/YourStream/YourStreamTallyReaderTest.php`, `backend/tests/Http/NotificationCountsJsonTest.php`, `backend/tests/Performance/Scenario/CountsScenarioTest.php`

**Interfaces produced:**
- `YourStreamTallyReader::readTally(int $userId): YourStreamTallyModel`
- `ForYouCountJson::from(int $unreadCount): array{unreadCount: int}`
- `YourStreamTallyJson::from(YourStreamTallyModel $tally): array{available: bool, unreadCount: int, entryCount: int}`
- `NotificationCountsJson::from(array $unseenByNetwork): array{networks: list<array{network: string, unseenCount: int}>}`
- Routes: `api_recommendations_count` `GET /api/recommendations/count`; `api_entries_your_stream_count` `GET /api/entries/your-stream/count`; `api_me_notifications_count` `GET /api/me/notifications/count`

- [ ] **Step 1: Write the failing tests**

Move the For you fixture of `SubscriptionTallyReaderTest` and the two stream fixtures of `SubscriptionControllerTest` over. Assertions:

```php
// ForYouCountControllerTest
testCountsTheUnreadPicksOnly:       self::assertSame(['unreadCount' => 1], $this->payload($client));
testAnAccountWithoutPicksCountsNone: self::assertSame(['unreadCount' => 0], $this->payload($client));
// YourStreamCountControllerTest
testCountsUnreadAndAllMatches:      ['available' => true, 'unreadCount' => 2, 'entryCount' => 3]
testADisabledStreamIsUnavailable:   ['available' => false, 'unreadCount' => 0, 'entryCount' => 0]
// NotificationCountControllerTest: two unseen Bluesky groups, one seen, one unseen on Mastodon, one of another user
testCountsUnseenGroupsPerNetwork:   ['networks' => [['network' => 'bluesky', 'unseenCount' => 2], ['network' => 'mastodon', 'unseenCount' => 1]]]
testAnAccountWithoutNotificationsCountsNone: ['networks' => []]
// each of the three
testRejectsAnonymous:               self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
// NotificationCountsJsonTest: input ['mastodon' => 2, 'bluesky' => 1]
testListsNetworksInTheirFixedOrder: ['networks' => [['network' => 'bluesky', 'unseenCount' => 1], ['network' => 'mastodon', 'unseenCount' => 2]]]
```

`YourStreamTallyReaderTest` takes over the six stream tests of `SubscriptionTallyReaderTest` against `readTally()`, the one proving a disabled stream runs no `your_stream_entry` query included.

- [ ] **Step 2: Run them.** Expected: FAIL, routes answer 404 and the classes are missing.
- [ ] **Step 3: Implement.** `readTally()` is today's `countStream()`. `ForYouCountController` calls `RecommendationItemRepository::countForYou()`, and `SocialNotificationController::count()` calls `SocialNotificationRepository::countUnseenGroups()`. `SubscriptionTallyReader` delegates to `YourStreamTallyReader` until Task 6.
- [ ] **Step 4: Add perf scenarios** `testForYouBadgePoll`, `testYourStreamBadgePoll`, `testNotificationsBadgePoll` to `CountsScenarioTest`, each a `ScenarioKind::Request` over the call above, without a plan pin.
- [ ] **Step 5: Run the tests of Step 1 and `tests/Controller/Api/SubscriptionControllerTest.php`.** Expected: PASS.
- [ ] **Step 6: Commit** `feat(#2914): give the for you, your stream and notification counts their own endpoints`

### Task 2: The three stores

**Files:**
- Create, each with its spec: `frontend/src/app/reader/state/for-you-count.store.ts`, `reader/state/your-stream-count.store.ts`, `reader/notifications/notification-count.store.ts`
- Create: `frontend/src/testing/feature-count-testing.ts`
- Modify: `reader/reader-api.ts`, `reader/notifications/notifications-api.ts` and their specs

**Interfaces produced:**

```ts
ReaderApi.forYouCount(): Observable<{ unreadCount: number }>;
ReaderApi.yourStreamCount(): Observable<YourStreamTallyDto>;
NotificationsApi.counts(): Observable<{ networks: NotificationCountDto[] }>;

class ForYouCountStore { readonly unread: Signal<number>; load(): void; reloadIfStale(): void; markListRead(): void; }
class YourStreamCountStore { readonly tally: Signal<YourStreamTallyDto>; load(): void; reloadIfStale(): void; markListRead(): void; }
class NotificationCountStore {
  readonly counts: Signal<NotificationCounts>;
  readonly unseenNetworks: Signal<readonly NotificationCountDto[]>;
  readonly unseenTotal: Signal<number>;
  load(): void; reloadIfStale(): void;
}

// feature-count-testing.ts: writable signals, jest.fn() methods
stubForYouCount(); stubYourStreamCount(); stubNotificationCount();
provideFeatureCountStubs(stubs?: Partial<FeatureCountStubs>): Provider[];
```

- [ ] **Step 1: Write the failing specs** on the pattern of `trending-count.store.spec.ts`. All three: `asks nothing until it is loaded`, `loads its count`, `asks again on a poll tick only once its answer is stale`, `keeps the last count when the read fails`, `adopts only the answer to the latest request`, `forgets the count at sign-out and drops the answer still on the wire`. For you and Your stream also:

```ts
it('drops to zero when its list is marked read, and discards the answer still on the wire', () => {
  store.load(); answer(3); store.load();
  const overtaken = ctrl.expectOne(url);
  store.markListRead();
  expect(overtaken.cancelled).toBe(true);
  expect(store.unread()).toBe(0);
  store.reloadIfStale();
  ctrl.expectNone(url);
});
```

Your stream asserts `{ available: true, unreadCount: 0, entryCount: 9 }` after the drop. Your stream and notifications also: `keeps the same value when a poll finds nothing changed` (`expect(store.tally()).toBe(before)`).

- [ ] **Step 2: Run them.** Expected: FAIL, modules not found.
- [ ] **Step 3: Implement** with `accountSignal` and `StaleGatedLoad`. `markListRead()` calls `loads.supersede()`. Pass `sameYourStreamTally` and `sameNotificationCounts` as `accountSignal`'s `equal`. All three requests carry `retryingTransientGatewayErrors()`.
- [ ] **Step 4: Run them.** Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2914): add a store for each feature's count`

### Task 3: Badges read the new stores

**Files:**
- Modify, with specs: `reader/shell/{list-heading.service,favicon-unseen-dot.service,list-reload.service,sidebar-counts-poll.service}.ts`, `reader/shell/reader-shell.component.{ts,html}`, `reader/shell/header/reader-header.component.ts`, `reader/shell/sidebar/sidebar.component.{ts,html}`, `reader/shell/sidebar/sidebar-social-section.component.{ts,html}`, `reader/state/social-sections.ts`, `reader/state/subscriptions.store.ts`

**Interfaces:**
- Consumes: Task 2.
- Produces: `SidebarComponent.notificationCounts = input<NotificationCounts>(NO_NOTIFICATION_COUNTS)`; `SidebarSocialSectionComponent.notificationsUnseen = input(0)`; `SocialSection` without `notificationsUnseen`; `buildSocialSections(subscriptions, socialAccounts, unread: UnreadTotals)`.

- [ ] **Step 1: Write the failing specs**
  - poll: `a tick reloads each feature count if stale` and `regaining the tab reloads each feature count` (`expect(stub.reloadIfStale).toHaveBeenCalledTimes(1)`, on each of the three stubs; both paths use `reloadIfStale`, as the subscription counts do)
  - list reload: `opening a list reloads the feature counts if stale`; the first selection covers the boot, so `ReaderBootLoads` stays unchanged
  - sidebar: `gives each network's bell its own count`; a network without a count passes 0
  - list heading, header, favicon and shell specs: the existing badge assertions, with the value set on the new stub and not on `SubscriptionsStore`
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** `SubscriptionsStore` loses `notificationCounts`, `unseenNotifications` and `unseenNotificationsTotal`; `yourStream` and `forYouUnread` stay until Task 4, where their last writer goes. Update the poll's class comment where it names the stores.
- [ ] **Step 4: Run the changed specs.** Expected: PASS.
- [ ] **Step 5: Commit** `refactor(#2914): read each badge from its feature's store`

### Task 4: Each action reloads only the counts it moves

**Files:**
- Create, with spec: `frontend/src/app/reader/state/reading-counts.service.ts`
- Modify, with specs: `reader/feeds/manage/{subscription-reload,manage-actions,tag-actions,tag-placement}.service.ts`, `reader/shell/{entry-state-actions,mark-read-actions,list-reload,refresh-actions}.service.ts`, `reader/state/{network-exclusions.store,subscriptions.store,list-read-badges,unread-totals}.ts`, `reader/sidebar-totals.ts`, `reader/models.ts`, `reader/notifications/notifications.store.ts`, `reader/feeds/social-picker/social-import-dialog.component.ts`, `discover/discover.component.ts`, `settings/import/opml-section.component.ts`, `settings/backup/backup-section.component.ts`, `settings/social/social-accounts.service.ts`, `settings/muted-terms/muted-terms-section.component.ts`, `settings/recommendations/recommendation-settings.service.ts`, `settings/your-stream/your-stream-settings.service.ts`

**Interfaces produced:**

```ts
class ReadingCounts {
  reload(): void;                                // subscriptions.reloadCountsQuietly(), forYou.load(), yourStream.load()
  markTargetRead(target: MarkReadTarget): void;  // 'for-you' and 'your-stream' to their store, every other target to SubscriptionsStore
}
class SubscriptionReload {
  afterWrite(changed: readonly ExclusionSurface[]): void; // plus forYou.load() / yourStream.load() for its surface
  afterMembershipChange(): void;                          // plus both
  afterPlacementChange(): void;                           // subscriptions.reloadQuietly() plus both
  afterImport(): void;                                    // subscriptions.load() plus both
}
```

| Caller | Asks |
|---|---|
| `entry-state-actions` (4 sites), `mark-read-actions` (recount and failed write), `muted-terms-section` | `ReadingCounts.reload()` |
| `mark-read-actions` `markTargetRead` | `ReadingCounts.markTargetRead()` |
| `list-reload` on `completedStamp`; `recommendation-settings` purge | `ForYouCountStore.load()` |
| `list-reload` on a refresh slice | `afterImport()` and `NotificationCountStore.load()` |
| `network-exclusions.store`, by surface | `allItems`: `subscriptions.reloadCountsQuietly()`; `forYou`, `yourStream`: its store; `trending`: as today, without the subscription counts |
| `your-stream-settings` when switched | `YourStreamCountStore.load()` |
| `notifications.store` (2 sites) | `NotificationCountStore.load()` |
| `manage-actions` move, `tag-placement`, `tag-actions` tag change | `afterPlacementChange()` |
| `refresh-actions` feed added, `discover`, OPML, backup, social import, and the refresh each of the last three starts | `afterImport()` |
| `social-accounts` connect and disconnect | `afterImport()` and `NotificationCountStore.load()` |
| `manage-actions` retry, `page-article-swap`, `organise-section`, `statistics-section`, `visibility-section`, `feed-directory.store` | unchanged: they move none of the three |

- [ ] **Step 1: Write the failing specs.** For each row, assert the stores asked and the stores not asked. The ones that carry the issue:

```ts
// notifications.store.spec: 'marking seen reloads only the notification count'
// recommendation-settings spec: 'purging reloads only the for you count'
// your-stream-settings spec: 'switching the stream reloads only its count'
expect(featureStub.load).toHaveBeenCalledTimes(1);
expect(subscriptions.reloadCountsQuietly).not.toHaveBeenCalled();
// mark-read-actions.spec: 'asks for the counts again when marking all read fails'
expect(readingCounts.reload).toHaveBeenCalledTimes(1);
// opml-section.spec and backup-section.spec: 'reloads the counts again once the import has been fetched'
expect(subscriptionReload.afterImport).toHaveBeenCalledTimes(2);
```

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Remove `yourStream` and `forYouUnread` from `SubscriptionsStore`, `forYou` from `UnreadTotals` and its DTO, `yourStream` and `notifications` from `SidebarTotalsDto`, and `yourStreamWithListRead`, `createYourStreamSignal`. In `list-read-badges.ts` the `for-you` and `your-stream` scopes become `null`.
- [ ] **Step 4: Prove nothing still reads the old fields**

Run from the worktree root: `grep -rnE "subs(criptions)?\.(yourStream|forYouUnread|notificationCounts|unseenNotifications)" frontend/src`
Expected: no output. Then `tsc` for the app and spec configs: no errors.

- [ ] **Step 5: Run every spec under `reader`, `settings` and `discover`.** Expected: PASS.
- [ ] **Step 6: Commit** `refactor(#2914): reload only the counts an action moves`

### Task 5: Playwright stubs

**Files:**
- Modify: `frontend/e2e/support/{reader,menu-rows}.ts`, `frontend/e2e/{sidebar-views-groups,sidebar-airy-style,sidebar-lead-space,social-notifications,list-header-count-one-line,saved-search-layout,desktop-search-split}.spec.ts` where they set one of the three counts

**Interfaces produced:** `stubFeatureCounts(page: Page, counts?: { forYou?: number; yourStream?: YourStreamTallyDto; notifications?: NotificationCountDto[] }): Promise<void>` in `support/reader.ts`, called by `stubOneFeedReader` with zeros, after its `**/api/recommendations/**` route so it wins.

- [ ] **Step 1: Add the helper and move each stubbed count onto it.** `subscriptionsJson()` drops the three fields.
- [ ] **Step 2: Add to `social-notifications.spec.ts`** `a failing notification count leaves the feeds and the other badges`: the count route answers 500; assert the fixture feed's row and its unread count of 51 are visible and the bell shows no badge.
- [ ] **Step 3: Type-check the e2e config.** Expected: no errors. The suite needs the shared stack, which serves the main checkout, so it runs in Task 7 against a dev server for this worktree.
- [ ] **Step 4: Commit** `test(#2914): stub the feature counts on their own endpoints`

### Task 6: The sidebar endpoints drop the three counts

**Files:**
- Modify: `backend/src/Service/Library/Subscription/SubscriptionTallyReader.php`, its `Model/{SubscriptionTalliesModel,UnreadTotalsModel}.php`, `backend/src/Http/{SubscriptionCountsJson,UnreadTotalsJson}.php`
- Modify: `backend/tests/Support/{QueryRecorder,SubscriptionTallies}.php`
- Test: `backend/tests/Controller/Api/SidebarCountsIsolationTest.php` (create), `SubscriptionControllerTest`, `SubscriptionTallyReaderTest`, `SubscriptionCountsJsonTest`, `UnreadTotalsJsonTest`, `SubscriptionJsonListTest`

**Interfaces produced:** `QueryRecorder::failQueriesMatching(string $needle): void`; from then on `record()` throws `SimulatedFailure` for a statement containing it.

- [ ] **Step 1: Write the failing test**

```php
#[DataProvider('provideFeatureCounts')]
public function testAFailingFeatureCountLeavesTheSidebarStanding(string $table, string $countEndpoint): void
// rows: recommendation_item, /api/recommendations/count
//       your_stream_entry, /api/entries/your-stream/count
//       social_notification, /api/me/notifications/count
```

It requests the table's own endpoint and expects `HTTP_INTERNAL_SERVER_ERROR`, which proves the failure is real, then `/api/subscriptions` and `/api/subscriptions/counts` and expects 200. The client reboots its kernel between requests, so arm the recorder again for each, or call `disableReboot()`. The account needs Your stream switched on.

- [ ] **Step 2: Run it.** Expected: FAIL, 500 from both sidebar endpoints in all three rows.
- [ ] **Step 3: Remove the fields.** `SubscriptionTalliesModel(array $unreadCounts, array $entryCounts, array $flagCounts, UnreadTotalsModel $unreadTotals)`; `UnreadTotalsModel(int $allItems, array $tags, array $networks, array $networkProfiles, array $feedGroups)`. The reader keeps `$entryStates`, `$entryCounts`, `$unreadCounts`, `$entryShares`, `$entryList`.
- [ ] **Step 4: Cut the bundled assertions** from the five existing tests; Task 1 already owns each count. `SubscriptionControllerTest` asserts `assertArrayNotHasKey` for `notifications` and `yourStream`, and for `forYou` inside `unreadTotals`.
- [ ] **Step 5: Run `tests/Controller/Api`, `tests/Http` and `tests/Service/Library/Subscription`.** Expected: PASS.
- [ ] **Step 6: Commit** `refactor(#2914): keep other features' counts out of the sidebar endpoints`

### Task 7: Final gates and pull request

- [ ] **Step 1: Whole-branch review, then `/simplify`.**
- [ ] **Step 2: Run the gates once.** Backend: `composer check`, `composer md`, `php bin/phpunit`, the MySQL leg natively on a database named `feedreader_test_wt2914`, `composer infection:diff`, `composer perf`. Frontend: `npm run check` in the throwaway container and `npm run build`. The two test legs and infection run one after the other, since they share this worktree's cache. PhpStorm lint cannot see worktrees; say so in the PR.
- [ ] **Step 3: Check it in the browser** against a dev server for this worktree: every badge at boot, after reading an article, after mark-all-read in For you, after marking notifications seen, and after switching Your stream off and on. The network panel shows no `/api/subscriptions/counts` for the last two. The shared stack's backend is the main checkout's, so this needs a native backend from this worktree.
- [ ] **Step 4: Run the changed Playwright specs** against that dev server.
- [ ] **Step 5: Open the PR** into `develop` with `Closes #2914`, naming the old-build consequence from the spec. Do not merge.
