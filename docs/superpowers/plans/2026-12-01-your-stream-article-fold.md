# Your stream article fold Implementation Plan (#2698)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** In Your stream, an outlet article and the posts whose first link card lands on it fold into one row: the article leads, the posts show as Trending-style sharer pills.

**Architecture:** A stored, indexed `entry.article_hash` (outlet: its `url_hash`; post: its first root card's landing hash) is kept current at four write points. `DuplicateCollapseDql` folds on it when a `CollapseScope` opts in; `EntryDuplicateAttacher::attachShares()` hangs the folded posts on the survivor as `EntryListRow::$shares`, which `EntryJson` emits and the frontend renders with `app-story-sharers`.

**Tech Stack:** Symfony 8.1 / Doctrine ORM (PHP 8.5), MySQL + SQLite; Angular 20 signals, Jest.

**Spec:** `docs/superpowers/specs/2026-12-01-your-stream-article-fold-design.md`

## Global Constraints

- No backfill: the migration adds the column and index only; no `UPDATE` of existing rows.
- Only Your stream opts in; every other list's queries and JSON stay as they are (bar an empty `shares: []`).
- The fold is read-blind, like every existing collapse key.
- Survivor rule: outlet beats post; outlet vs outlet → lower id; post vs post → earlier `publishedAt`, then lower id.
- Queries live in `src/Repository`; one semi-join per collapse key; no `OR` across keys.
- CLAUDE.md applies in full: naming verbs, `final readonly`, no comments unless they clear the bar, PHPMD-clean touched files, `Response::HTTP_*`, no Claude attribution.
- Gate cadence (CLAUDE.md "Testing"): per task only the tests covering it plus `composer cs`/`composer stan` on changed files (frontend: the relevant spec in the Docker `frontend` container). Foreground commands only; no background shells, no `sleep`/`until` loops.
- Commits: `type(#2698): lower-case summary`.

## Review Focus

1. **Short link resolved after the post folded nowhere** — a Mastodon post whose card URL is a `t.co`-style short link must fold under the article once `settle()` resolves it. Pinned in Task 2.
2. **Two cross-posts of one account sharing an article, no outlet present, id order opposite to publish order** — exactly one survives. Pinned in Task 3.
3. **An outlet entry that also carries link cards** (e.g. a feed item with an embedded link) keeps its own `url_hash` as key; `settle()` and `attach()` never overwrite it. Pinned in Task 2.
4. **Mark all read in Your stream** marks the folded posts too, not just survivors. Pinned in Task 4.
5. **Paging**: a page of `limit` rows stays full and no folded post appears on a later page. Pinned in Task 4.

---

### Task 1: The `article_hash` column, set for outlets at construction

**Files:**
- Modify: `backend/src/Entity/Entry.php`
- Create: `backend/migrations/Version20261201120000.php`
- Test: `backend/tests/Entity/EntryTest.php` (create if absent)

**Interfaces:**
- Produces: `Entry::getArticleHash(): ?string`, `Entry::setArticleHash(string $hash): void`; column `entry.article_hash VARCHAR(64) NULL`; index `idx_entry_article_hash (article_hash, id)`.

- [ ] **Step 1: Write the failing tests**

```php
public function testAnOutletEntryIsAboutItsOwnAddress(): void
{
    $entry = new Entry($this->outletFeed(), 'guid', 'https://example.com/a', 'A', $now, $now, 'hash-a');
    self::assertSame('hash-a', $entry->getArticleHash());
}

public function testAPostIsAboutNothingUntilItsCardSaysSo(): void
{
    $entry = new Entry($this->mastodonFeed(), 'guid', 'https://social.example/@a/1', 'A', $now, $now, 'hash-post');
    self::assertNull($entry->getArticleHash());
}
```

(A feed becomes social through `Feed::classifyAs(SocialNetwork::Mastodon)`.)

- [ ] **Step 2: Run** `php bin/phpunit tests/Entity/EntryTest.php` — expect FAIL (undefined method).

- [ ] **Step 3: Implement**

`#[ORM\Column(name: 'article_hash', length: 64, nullable: true)] private ?string $articleHash = null;` on `Entry`, set in the constructor to `$feed->isFromAnOutlet() ? $urlHash : null`; add `#[ORM\Index(name: 'idx_entry_article_hash', columns: ['article_hash', 'id'])]`. Migration: `ALTER TABLE entry ADD article_hash VARCHAR(64) DEFAULT NULL` and `CREATE INDEX idx_entry_article_hash ON entry (article_hash, id)` on both platforms (SQLite `ADD COLUMN` keeps the `entry_search` triggers; no table rebuild), `skipIf` when the column exists, `down()` drops index then column, `isTransactional(): false` like `Version20261129230000`.

- [ ] **Step 4: Run** the test (PASS), then `bin/console doctrine:migrations:migrate --no-interaction --env=dev` against the dev DB and `bin/console doctrine:schema:validate` — expect "in sync".

- [ ] **Step 5: Commit** `feat(#2698): add entry.article_hash, set for outlet entries`

---

### Task 2: Keep the post key current (attach, settle, restore)

**Files:**
- Modify: `backend/src/Service/Content/LinkCard/EntryLinks.php`
- Modify: `backend/src/Repository/SharedLinkResolutionRepository.php`
- Modify: `backend/src/Repository/EntryBatchInserter.php`, `backend/src/Service/Operations/Backup/Pass/RestoreEntryLoader.php:190`
- Test: `backend/tests/Service/Content/LinkCard/EntryLinksTest.php`, `backend/tests/Repository/SharedLinkResolutionRepositoryTest.php`, `backend/tests/Repository/EntryBatchInserterTest.php`

**Interfaces:**
- Consumes: Task 1's `Entry::getArticleHash()/setArticleHash()`.
- Produces: `SharedLinkResolutionRepository::resolveLandingHash(SharedLink $link): string` — the settled `resolved_url_hash` when one exists, else `$link->getUrlHash()` (also for a link with no id yet); `EntryBatchInserter::keyArticles(list<int> $entryIds): void`.

- [ ] **Step 1: Write the failing tests**

- `EntryLinksTest::testAPostTakesItsFirstCardsLandingAsItsArticle` — attach two cards to a Mastodon entry; `getArticleHash()` equals the first card's link `url_hash`.
- `EntryLinksTest::testAPostSharingAnAlreadyResolvedLinkTakesTheLanding` — the first card's link has a settled resolution with `resolved_url_hash = 'landing'`; key is `'landing'`.
- `EntryLinksTest::testALaterAttachKeepsTheFirstKey` — attach card A, then card B; key stays A's.
- `EntryLinksTest::testAnOutletEntryKeepsItsOwnAddress` — attach a card to an outlet entry; key stays its `url_hash`.
- `SharedLinkResolutionRepositoryTest::testSettlingALinkRekeysThePostsItLeads` — post P1 (first root card = short link L, key = L's url_hash), post P2 (L is its second card, key = other), outlet O with a card of L (key = O's url_hash), pre-deploy post P3 (first card L, key NULL); `settle(L, resolved('https://x/a', 'landing'))` → P1 `'landing'`, P2, O unchanged, P3 still NULL.
- `EntryBatchInserterTest::testRestoredEntriesAreKeyedLikeIngestedOnes` — restore one outlet line and one social line with a card; outlet key = its url_hash, post key = its first card link's url_hash.

- [ ] **Step 2: Run** the three test classes — expect FAIL.

- [ ] **Step 3: Implement**

- `EntryLinks::attach()`: after `ensureLinks`, when the entry is not from an outlet and `getArticleHash() === null`, set it to `resolveLandingHash()` of the first card's link. Inject `SharedLinkResolutionRepository $resolutions`.
- `settle()`: when `$landing->urlHash !== null`, also `UPDATE entry SET article_hash = ? WHERE article_hash IS NOT NULL AND feed_id IN (SELECT id FROM feed WHERE network IS NOT NULL) AND id IN (SELECT card.entry_id FROM link_card card WHERE card.shared_link_id = ? AND` + `LinkLandingSql::FIRST_ROOT_CARD` + `)`.
- `keyArticles()`: two set-based `UPDATE`s over the ids — outlets (`feed.network IS NULL`) take `url_hash`; posts take the first root card's `LinkLandingSql::URL_HASH` via a correlated subquery. `RestoreEntryLoader` calls it right after `insertLinkCards` with `array_values($createdIds)`.

- [ ] **Step 4: Run** the three test classes on SQLite — PASS; then the same three in Docker on MySQL: `docker compose exec php bin/phpunit tests/Repository/SharedLinkResolutionRepositoryTest.php tests/Repository/EntryBatchInserterTest.php` — PASS (MySQL rejects some correlated `UPDATE`s SQLite accepts).

- [ ] **Step 5: Commit** `feat(#2698): key posts by the article their first card lands on`

---

### Task 3: Fold on the article key behind a `CollapseScope` opt-in

**Files:**
- Modify: `backend/src/Repository/CollapseScope.php`, `backend/src/Repository/DuplicateCollapseDql.php`, `backend/src/Repository/EntryAliases.php`
- Test: create `backend/tests/Repository/ArticleCollapseTest.php` (pattern: `CrossPostCollapseTest.php`)

**Interfaces:**
- Produces: `CollapseScope::withArticleFold(): self` (`#[\NoDiscard]`, `clone($this, ['foldsArticles' => true])`), `public bool $foldsArticles` (default false); `EntryAliases::articleCollapse()` → `('e5', 'es5', 'esh5', 's5', 'nf5')`.

- [ ] **Step 1: Write the failing tests** (a list query through a test scope that applies `DuplicateCollapseDql` with and without `withArticleFold()`)

- `testAnArticleHidesThePostsThatShareItWhateverTheIds` — post (lower id), article, post: only the article survives.
- `testWithoutAnOutletTheEarliestPublishedPostSurvives` — posts A (id lower, published 10:05) and B (id higher, 10:00): B survives.
- `testCrossPostsSharingAnArticleNeverBothDisappear` — one account's Mastodon and Bluesky copies with a shared `crossPostHash` and the same `article_hash`, id order opposite to publish order: exactly one row.
- `testTwoOutletCopiesKeepTheLowestIdAsTheUrlFoldDoes` — same url, both outlets: lowest id survives, exactly one row.
- `testAPostWithoutAKeyNeverFolds` — post with NULL key and the article: both listed.
- `testTheFoldIsOffUnlessTheScopeOptsIn` — the first test's data without `withArticleFold()`: all three listed.

- [ ] **Step 2: Run** `php bin/phpunit tests/Repository/ArticleCollapseTest.php` — expect FAIL.

- [ ] **Step 3: Implement**

In `apply()`, when `$scope->foldsArticles`, `hideWhenEarlierExists($qb, 'e.articleHash', …)` with a semi-join over `EntryAliases::articleCollapse()` joining `e5.feed` and comparing to the outer entry's feed alias — resolve it the way `resolveItemAlias()` resolves `e.canonicalItem` (reuse one helper for both joins). The "better" condition, in DQL:

```
e5.articleHash = e.articleHash AND (
     (articleFeed.network IS NULL AND outerFeed.network IS NOT NULL)
  OR (articleFeed.network IS NULL AND outerFeed.network IS NULL AND e5.id < e.id)
  OR (articleFeed.network IS NOT NULL AND outerFeed.network IS NOT NULL
      AND (e5.dates.publishedAt < e.dates.publishedAt
           OR (e5.dates.publishedAt = e.dates.publishedAt AND e5.id < e.id))))
```

Scope the semi-join with `$scope->copies`.

- [ ] **Step 4: Run** the new test plus `DuplicateCollapseTest.php` and `CrossPostCollapseTest.php` — PASS; same three in Docker on MySQL — PASS.

- [ ] **Step 5: Commit** `feat(#2698): fold entries that share an article when a list opts in`

---

### Task 4: Your stream folds, attaches shares, and emits them

**Files:**
- Modify: `backend/src/Repository/EntryListRow.php`, `backend/src/Repository/EntryDuplicateAttacher.php`, `backend/src/Repository/YourStreamEntryRepository.php`, `backend/src/Service/Library/EntryList/EntryListRowEnricher.php`, `backend/src/Http/EntryJson.php`
- Test: `backend/tests/Repository/YourStreamEntryRepositoryTest.php`, `backend/tests/Controller/Api/YourStreamEntriesControllerTest.php`, `backend/tests/Http/EntryJsonTest.php`

**Interfaces:**
- Consumes: Task 3's `CollapseScope::withArticleFold()`.
- Produces: `EntryListRow::$shares` (`list<self>`, last constructor parameter, default `[]`), `EntryListRow::withShares(array $shares): self` (`#[\NoDiscard]`); `EntryDuplicateAttacher::attachShares(array $survivors, CollapseScope $scope, int $userId): array` (list of rows in, list out); JSON field `shares: list<EntryRow>` on every list row.

- [ ] **Step 1: Write the failing tests**

- `YourStreamEntryRepositoryTest::testAnArticleLeadsWithThePostsThatShareItAsShares` — the Yager case: Mastodon post, Bluesky post, then the outlet article, all members; `listMembers` returns one row, the article, whose `shares` are the two posts, earliest-published first.
- `…::testAPageStaysFullAndNoFoldedPostTurnsUpLater` — 3 groups of article + post and `limit = 2`: page 1 has 2 articles, page 2 (by cursor) has the third article and no post.
- `…::testTheTallyCountsAFoldedGroupOnce` — `countMembersAndUnread` → `[1, 1]` for the Yager case.
- `…::testMarkAllReadReachesTheFoldedPosts` — `findUnreadMemberIdsUpTo` returns all three ids.
- `…::testAReadArticleStillHidesItsUnreadPosts` — article read (an `EntryState` hidden), posts unread, `onlyUnread` page: empty.
- `YourStreamEntriesControllerTest::testTheListShowsSharesUnderTheArticle` — GET `/api/entries/your-stream` → one entry whose `shares` holds two rows with `subscriptionId`, `faviconUrl` and `poster`.
- `EntryJsonTest::testARowWithoutSharesEmitsAnEmptyList`.

- [ ] **Step 2: Run** those classes — expect FAIL.

- [ ] **Step 3: Implement**

- `EntryListRow`: add `$shares`, `withShares()`; `copyWith()` and `enrichedFrom()` carry and enrich shares like duplicates. `EntryListRowEnricher` walks `[$row, ...$row->duplicates, ...$row->shares]` where it walks duplicates today.
- `attachShares()`: one query — `rowQueryBuilder`, the scope's `copies` callback, `e.articleHash IN (:articleHashes)`, `f.network IS NOT NULL`, `e.id NOT IN (:survivorIds)`, ordered `publishedAt ASC, id ASC` — grouped by `articleHash` through the existing `groupCopies()`.
- `YourStreamEntryRepository`: split `restrictToMembers()` into `restrictToMembers()` (collapse without the article fold; used by `findUnreadMemberIdsUpTo`) and `restrictToFoldedMembers()` (scope `->withArticleFold()`; used by `listMembers` and `countMembersAndUnread`). `listMembers` returns `attachShares(...)` over the hydrated rows. Inject `EntryDuplicateAttacher`.
- `EntryJson::listRow()`: `'shares' => array_map($this->listRow(...), $row->shares)`; add `shares` to the row's PHPStan shape.

- [ ] **Step 4: Run** those classes on SQLite — PASS; `YourStreamEntryRepositoryTest.php` in Docker on MySQL — PASS; `composer cs` and `composer stan`; `vendor/bin/phpmd` on the touched `src` files — clean.

- [ ] **Step 5: Commit** `feat(#2698): your stream shows posts that share an article as its shares`

---

### Task 5: Frontend — render shares and mark them read with the row

**Files:**
- Modify: `frontend/src/app/reader/models.ts:300`, `state/held-item.ts`, `list/magazine/more-sources.component.{ts,html}`, `list/magazine/magazine-block-height.ts`, `list/entry-row/entry-row.component.{ts,html}`, `list/entry-list/above-fold.ts`, `shell/entry-state-actions.service.ts`
- Test: the sibling `.spec.ts` of each

**Interfaces:**
- Consumes: Task 4's JSON `shares`.
- Produces: `EntryDto.shares?: EntryDto[]`.

- [ ] **Step 1: Write the failing specs**

- `more-sources.component.spec.ts` — an entry with two shares and no story renders `app-story-sharers` with two pills; an entry with neither renders nothing.
- `entry-row.component.spec.ts` — the same outside a story context.
- `magazine-block-height.spec.ts` — `blockHeight('hero', entryWithShares(3), null)` exceeds `blockHeight('hero', entryWithShares(0), null)` by two sharer rows (`2 * STORY_SHARERS_ROW.height + STORY_SHARERS_ROW.gap`).
- `above-fold.spec.ts` — `withHiddenDuplicates([1], [{ id: 1, shares: [{ id: 7 }] }])` → `[1, 7]`.
- `held-item.spec.ts` — a held row's `ids` include its shares' ids and its `item()` carries `shares`.
- `entry-state-actions.service.spec.ts` — opening an entry with one unread and one read share calls `markEntriesRead([unreadId])` once and then `markHiddenLocally([unreadId])`; an entry without shares makes no such call.

- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest <those specs>` — expect FAIL.

- [ ] **Step 3: Implement**

- `held-item.ts`: hold `shares` as `duplicates` are held (each one a held row; ids flattened; `item()` re-attaches them).
- `more-sources`: a `shared` computed returning `{ ...entry(), shares }` when `entry().shares` is non-empty, else null; template order story → shares (`app-story-sharers`) → duplicates.
- `entry-row.component.html`: `@else if (shared(); as shared) { <app-story-sharers [article]="shared" /> }` after the story branch.
- `magazine-block-height.ts`: the sharer-row height takes a count; `blockHeight` uses the story lead's shares, else `entry.shares`.
- `above-fold.ts`: push each `shares` id after the duplicates.
- `entry-state-actions.service.ts`: in `saveState`, when `localStatePatch(patch).isHidden === true` and the entry has unread shares, `api.markEntriesRead(ids)` then `rows.markHiddenLocally(ids)` and `subscriptions.reloadCountsQuietly()`; a failure shows the problem toast. Marking the row unread leaves the shares as they are.

- [ ] **Step 4: Run** the specs — PASS; `docker compose exec -T frontend npx eslint` and `npx prettier --check` on the changed files — clean.

- [ ] **Step 5: Commit** `feat(#2698): show a row's shares as sharer pills and read them with it`

---

### Task 6: Live check

- [ ] **Step 1:** With the Docker stack up and migrated, seed (via the dev UI or a throwaway uncommitted script) an outlet article plus a Mastodon and a Bluesky post whose first card links to it, all Your stream members. Open `https://localhost:4200` → Your stream in magazine and in list layout: one row, the article, with two sharer pills; the badge reads 1. Open a pill: the post opens. Open the article: both posts turn read in Home. Screenshot both layouts.
- [ ] **Step 2:** Scan the dev log (`ls -t backend/var/log/dev-*.log | head -1 | xargs tail -n 200 | jq .`) for deprecations or errors.
