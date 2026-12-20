# Story unread counts agree (#3118) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Trending story's unread count is the same in the sidebar's Followed stories, on its Trending card, and in the story view's header, and it moves with every read the way the listed rows do.

**Architecture:** The server already agrees with itself. The web client keeps three copies that move at different times: `FollowedStoriesStore` and `TrendingUnreadStore` each have their own `ReadSinceLoad`, and the story header reads `OpenStory`'s snapshot of the page's `unreadCount`. The fix is one root store, `StoryUnreadStore`, that holds each story's unread entry ids. All three server answers feed it, and the newest one sent wins for each story. It keeps one `ReadSinceLoad`, and the sidebar, the card and the header all read `countUnread(storyId)` from it. For this, the story page sends `unreadEntryIds` from the same query the other two endpoints use (`findUnreadMembersByStory`). The page's `unreadCount` stays for other clients and is now derived from those ids.

**Tech Stack:** Symfony 8.1 / PHP 8.5 (Doctrine DQL), Angular 22 signals, Jest in the Docker `frontend` container.

**Spec:** issue #3118 (the bug report and the root cause); design chosen in session: "One shared store".

## Global Constraints

- Every read path that the sidebar or card already follows also moves the header: opening an article or ticking it (`viewOptimistically`), mark above read, folded shares read with their row, and mark all read (through the reload).
- `GET /api/entries/trending-stories/{id}` keeps `unreadCount` (iOS-client constraint, CLAUDE.md) and adds `unreadEntryIds: list<int>`, ascending by id. `unreadCount === count(unreadEntryIds)`.
- Listed rows still pick up new members only when the list reloads, as in every list. This plan does not change that.
- The stores stay `providedIn: 'root'`, and state lives in `accountSignal`s so it resets on account switch.
- House rules apply: CLAUDE.md naming verbs, no comments unless a reader would get the code wrong without one, `Response::HTTP_*`, and commits formatted as `type(#3118): lower-case summary`.

## Review Focus

1. A read made while a load is out: the answer, sent before the read, still lists the entry. The count must not bounce back up (pin it in the Task 2 spec).
2. One entry in two stories (a followed story that also shows on the Trending card): reading it lowers both counts at once (Task 2 spec).
3. An answer that covers stories A and B must not let a read in story C come back. Pruning drops a read only once no stored story lists it (Task 2 spec).
4. Answers that land out of order: a followed answer sent after the page but landing first must not be overwritten by the older page answer (Task 2 spec, sequence numbers).
5. A story the store has never heard of counts 0 and doesn't throw (Task 2 spec).

---

### Task 1: The story page sends its unread ids

**Files:**
- Modify: `backend/src/Repository/TrendingStoryEntryListRepository.php` (`countMembersAndUnread` becomes `countMembers`)
- Delete: `backend/src/Service/Curation/Trending/Model/TrendingStoryTallyModel.php`
- Modify: `backend/src/Service/Curation/Trending/Model/TrendingStoryEntriesModel.php`, `backend/src/Service/Curation/Trending/TrendingStoryEntries.php`, `backend/src/Http/TrendingStoryPage.php`
- Test: `backend/tests/Controller/Api/TrendingStoryEntriesControllerTest.php`, `backend/tests/Repository/TrendingStoryEntryListRepositoryTest.php`, `backend/tests/Repository/MutedEntryTrendingReadsTest.php`, `backend/tests/Repository/ContinuationTrendingReadsTest.php`

**Interfaces:**
- Produces: `TrendingStoryEntryListRepository::countMembers(TrendingStoryListQuery $query): int`. `TrendingStoryEntriesModel` loses `$tally` and gains `public int $memberCount` and `public array $unreadEntryIds` (`list<int>`). The JSON page gains `'unreadEntryIds' => list<int>`, and `'unreadCount' => count($result->unreadEntryIds)`.

- [ ] **Step 1: Write the failing controller test.** In `TrendingStoryEntriesControllerTest`, add `testThePageNamesItsUnreadMembersAndCountsThem`. Build a story with three subscribed members and read one. Assert `$body['unreadEntryIds'] === [<two unread ids ascending>]` and `$body['unreadCount'] === 2`.
- [ ] **Step 2: Run it and see it fail** (`php bin/phpunit --filter testThePageNamesItsUnreadMembersAndCountsThem`). Expected: FAIL, undefined key `unreadEntryIds`.
- [ ] **Step 3: Implement.** `TrendingStoryEntries::list()` reads `UnreadMemberModel::collectEntryIds($this->entries->findUnreadMembersByStory($query->userId, [$query->storyId])[$query->storyId] ?? [])` and `countMembers($query)`. `countMembers` is `countMembersAndUnread` without the `SUM`, the `EntryState` join and the `notHidden` parameter. Delete `TrendingStoryTallyModel`. In `TrendingStoryPage`, emit both keys and update its array-shape docblock.
- [ ] **Step 4: Move the repository tests over.** Replace `->countMembersAndUnread($query)->memberCount` with `->countMembers($query)`. Where a test asserted `->unreadCount`, assert on `findUnreadMembersByStory` instead. In `MutedEntryTrendingReadsTest::testTheStoryListAndTallyHideMutedMembers`, assert `countMembers === 2` plus the two unread ids. In `TrendingStoryEntryListRepositoryTest` line ~141, delete the `unreadCount` line, because the assertion above it already pins the unread ids.
- [ ] **Step 5: Run the touched tests**, then `composer cs` and `composer stan` on the changed files. Expected: all green.
- [ ] **Step 6: Commit** `fix(#3118): story page names its unread members, counted by the query the sidebar uses`.

### Task 2: `StoryUnreadStore`, one count per story

**Files:**
- Create: `frontend/src/app/reader/state/story-unread.store.ts`, `frontend/src/app/reader/state/story-unread.store.spec.ts`

**Interfaces:**
- Produces:
  ```ts
  export interface StoryUnreadLoad { readonly sequence: number; readonly readsWhenSent: ReadonlySet<number> }
  @Injectable({ providedIn: 'root' }) export class StoryUnreadStore {
    beginLoad(): StoryUnreadLoad;                       // call when the request is sent
    adopt(load: StoryUnreadLoad, unreadByStory: ReadonlyMap<number, readonly number[]>): void;
    countUnread(storyId: number): number;               // 0 for a story never adopted
    countUnreadAmong(entryIds: readonly number[]): number;
    markEntriesRead(entryIds: readonly number[]): void;
    markEntryUnread(entryId: number): void;
  }
  ```
- `adopt` writes a story only when `load.sequence` is greater than the sequence its stored ids came from. It then forgets a read only when the read is in `load.readsWhenSent` **and** no stored story lists it. Extend `ReadSinceLoad` with `forgetWhere(predicate: (entryId: number) => boolean)` and reuse its `mark`. State lives in `accountSignal`s.

- [ ] **Step 1: Write the spec.** Each test drives the store through its public API:
  - `counts a story's ids less the ones read since`: adopt `{1: [10, 11, 12]}`, mark `[11]` read, expect `countUnread(1) === 2`.
  - `a read lowers every story that lists the entry`: adopt `{1: [10], 2: [10, 20]}`, mark `[10]`, expect `[countUnread(1), countUnread(2)]` to be `[0, 1]`.
  - `a read made while the load was out stays subtracted`: begin a load, mark `[10]`, adopt `{1: [10, 11]}` with that load, expect `1`.
  - `an answer that covers other stories keeps a read their ids still list`: adopt `{1: [10]}` with load A, mark `[10]`, begin load B, adopt `{2: [20]}` with B, expect `countUnread(1) === 0`.
  - `a read the server confirmed is forgotten`: adopt `{1: [10]}`, mark `[10]`, begin a load, adopt `{1: []}`, mark nothing, then adopt `{1: [10]}` with a newer load. Expect `1`, which shows the read was dropped.
  - `an older answer never overwrites a newer one`: begin load A, begin load B, adopt `{1: [10]}` with B, then adopt `{1: [10, 11]}` with A, expect `1`.
  - `a story never adopted counts zero`: expect `countUnread(99) === 0`.
  - `markEntryUnread puts a read back`.
  - `countUnreadAmong subtracts reads from any ids`.
- [ ] **Step 2: Run it and see it fail** (`docker compose exec -T frontend npx jest src/app/reader/state/story-unread.store.spec.ts`). Expected: FAIL, cannot find module.
- [ ] **Step 3: Implement** `StoryUnreadStore` and `ReadSinceLoad.forgetWhere`.
- [ ] **Step 4: Run the spec.** Expected: PASS.
- [ ] **Step 5: Commit** `fix(#3118): one store counts each story's unread members for every surface`.

### Task 3: The sidebar and the Trending card read the shared store

**Files:**
- Modify: `frontend/src/app/reader/state/followed-stories.store.ts`, `frontend/src/app/reader/trending/trending-unread.store.ts`
- Test: `followed-stories.store.spec.ts`, `trending-unread.store.spec.ts`

**Interfaces:**
- Consumes: `StoryUnreadStore` from Task 2.
- `FollowedStoriesStore`: drops its `readSinceLoad`, `markEntryRead` and `markEntryUnread`. `load()` calls `beginLoad()` when it sends and `adopt()` with `new Map(stories.map(s => [s.id, s.unreadEntryIds]))` when the answer lands. `stories` computes `unreadCount: storyUnread.countUnread(id)` and `newCount: storyUnread.countUnreadAmong(newEntryIds)`.
- `TrendingUnreadStore`: drops its `unreadByStory`, `readSinceLoad`, `markEntryRead` and `markEntryUnread`. It keeps `load`/`leave`/`recountUnread`, which now adopt into the shared store. `countUnread(storyId)` delegates.

- [ ] **Step 1: Adjust the specs.** Tests that called `store.markEntryRead` now call `TestBed.inject(StoryUnreadStore).markEntriesRead`. Add `a followed reload moves the Trending card's count of the same story`: load trending `{7: [1, 2]}`, then load followed `{7: [1, 2, 3]}` (sent later), expect `TrendingUnreadStore.countUnread(7) === 3`.
- [ ] **Step 2: Run them and see the new test fail.**
- [ ] **Step 3: Rewire both stores.**
- [ ] **Step 4: Run both specs.** Expected: PASS.
- [ ] **Step 5: Commit** `fix(#3118): sidebar and trending card count from the shared story store`.

### Task 4: The story header and every read path

**Files:**
- Modify: `frontend/src/app/reader/trending/trending.models.ts` (`StoryPageDto.unreadEntryIds: number[]`), `frontend/src/app/reader/state/list-page.ts` (add `'unreadEntryIds'` to the `Pick`), `frontend/src/app/reader/state/open-story.ts`, `frontend/src/app/reader/shell/list-heading.service.ts`, `frontend/src/app/reader/shell/entry-state-actions.service.ts`, `frontend/src/app/reader/shell/mark-read-actions.service.ts`
- Test: `open-story.spec.ts`, `list-heading.service.spec.ts`, `entry-state-actions.service.spec.ts`, `mark-read-actions.service.spec.ts`, and any spec fixture building a `StoryPageDto` (`src/testing/`)

**Interfaces:**
- `OpenStory`: `StoryTally` keeps only `memberCount`. When a story page lands, it calls `storyUnread.adopt(storyUnread.beginLoad(), new Map([[id, page.unreadEntryIds ?? []]]))`. This happens at landing because `OpenStory` never sees the send. The newer-sequence rule still guards against the next answer.
- `ListHeadingService` `'trending-story'`: `bySwitch(selection, storyUnread.countUnread(selection.id), tally?.memberCount ?? 0)`.
- `EntryStateActions.viewOptimistically`: the two `followedStories`/`trendingUnread` `markEntryRead` calls become one `storyUnread.markEntriesRead([entry.id])`, and the same for `markEntryUnread` on failure. `readFoldedShares` and `MarkReadActions.markAboveReadNow` call `storyUnread.markEntriesRead(ids)` on success, before `recount`.

- [ ] **Step 1: Write the failing tests.**
  - `list-heading.service.spec`: `the story header's unread count drops when an entry of the story is read`. Land a story page with `unreadEntryIds: [1, 2]` under an unread selection, call `markEntriesRead([1])`, and expect the title count to be `unread(1)`.
  - `mark-read-actions.service.spec`: `mark above read lowers the story counts at once`. After the POST answers, `countUnread(storyId)` has dropped by the marked ids.
  - `entry-state-actions.service.spec`: `reading folded shares lowers the story counts`. The existing view test now asserts on `StoryUnreadStore`.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement the wiring above.**
- [ ] **Step 4: Run the touched specs and `npx tsc -p tsconfig.spec.json --noEmit` in the container.** Expected: PASS.
- [ ] **Step 5: Commit** `fix(#3118): story header and every read path move the shared story count`.

### Final

- [ ] Whole-branch review, then `/simplify`.
- [ ] Gate set once, run concurrently: cs, stan, md, tramp, both test legs, `infection:diff`, `composer perf`, `npm run check` and `npm run build`. Jest never runs alongside the test legs.
- [ ] Live check on the `:4200` dev stack: open a followed story from the sidebar under the unread filter and read two articles. The header, the sidebar row and the unread dots move together. Back on Trending, the card shows the same number.
