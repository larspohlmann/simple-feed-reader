# Notification thread-root keys Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Mastodon or Bluesky notification about my comment in a thread opens the thread's entry when the thread's starting post is one of my readable entries (#2648).

**Architecture:** #2391 already resolves `subject_root_key_hash` at list time; nothing writes it for Mastodon, and Bluesky writes it only for replies. Mastodon names a status inside the thread at fetch time, and `MastodonNotificationContextSource` resolves that status's first ancestor once per fresh notification. Bluesky takes the root from the liked post's `record.reply.root.uri`, which `fetch()` already loads.

**Tech Stack:** Symfony 8.1, PHP 8.5, PHPUnit 12, `RoutedHttpClient`/`MockResponse` test doubles.

**Spec:** GitHub issue #2648, with two rulings since it was written: Bluesky replies already carry their root (only likes and reposts on a reply lack one), and **no backfill** (Lars, 2026-11-29). Background: `docs/superpowers/plans/2026-11-21-notification-opens-entry.md` (#2391).

## Global Constraints

- Lookups happen at poll time for fresh rows only (`NotificationContextLookup::completing`), never while the list loads.
- A failed or empty lookup leaves the row as it is today: no root hash, external link.
- Hashes are built with `MastodonStatusKey::parseStatusKey(...)?->keyHash()` / `BlueskyPostKey::parseKey(...)?->keyHash()`, the same normalisation entries use.
- No migration: `subject_root_key_hash` exists already.
- Quotes stay out of scope: a quoting post is never inside the quoted thread.
- Gate cadence per CLAUDE.md: per task, targeted tests and `composer cs`/`composer stan` on changed files.

## Review Focus

1. **A first poll with many fresh comment notifications** (up to 50). There is one context call per *distinct* thread-member id. A `SocialNetworkThrottledException` stops the remaining root lookups for that poll, and the rows store without a root. The answered-status context still applies.
2. **A root on another instance**, e.g. `https://nrw.social/users/…/statuses/…`, or an `/ap/users/<id>/statuses/<id>` address. Its key must equal the key the entry was stored under, so use `parseStatusKey` on the ancestor node, not on a hand-built URL.
3. **An ancestor list that is empty** (status deleted upstream, or a top-level status): no root, no error.
4. **A like on my top-level post** names no thread member and makes no context call.
5. **A reply and its root found in the same poll**: the row carries both the answered and the root hash, and neither overwrites the other.

---

### Task 1: Mastodon names a thread member and resolves its root

**Files:**
- Modify: `backend/src/Service/Social/Notification/Model/ContextReferenceModel.php`
- Modify: `backend/src/Entity/NotificationPostKeys.php`
- Modify: `backend/src/Service/Social/Mastodon/MastodonNotificationSource.php` (`buildReferences`)
- Modify: `backend/src/Service/Social/Mastodon/MastodonNotificationContextSource.php`
- Test: `backend/tests/Service/Social/Mastodon/MastodonNotificationSourceTest.php`
- Test: `backend/tests/Service/Social/Mastodon/MastodonNotificationContextSourceTest.php`
- Test: `backend/tests/Entity/NotificationPostKeysTest.php` (create if missing)

**Interfaces:**
- Produces: `ContextReferenceModel::$threadMemberId` (`?string`, default `null`, third promoted parameter): the id of a post inside the thread whose root the context source still has to find. The existing Bluesky `threadRootId` keeps its meaning (a known root).
- Produces: `NotificationPostKeys::withRoot(?string $rootHash): self`, `#[\NoDiscard]`, `clone($this, ['rootHash' => $rootHash])`.

- [ ] **Step 1: Write the failing tests**

`MastodonNotificationSourceTest`:
- `testALikeOnYourCommentNamesItsStatusAsThreadMember`: a `favourite` whose `status` has `id: '200'` and `in_reply_to_id: '100'` gives `references->threadMemberId === '200'`.
- `testALikeOnYourTopLevelPostNamesNoThreadMember`: `in_reply_to_id: null` gives `threadMemberId === null`.
- `testAReplyNamesItselfAsThreadMember`: a `mention` with `in_reply_to_account_id` equal to the own id and `status.id: '300'` gives `answeredId` unchanged and `threadMemberId === '300'`.

`MastodonNotificationContextSourceTest` (route `GET …/api/v1/statuses/{id}/context`, answer `{"ancestors":[{"id":"1","uri":"https://nrw.social/users/m/statuses/1","url":"https://nrw.social/@m/1"}, …],"descendants":[]}`):
- `testACommentGainsTheThreadRootKey`: a row with `threadMemberId: '200'` comes back with `subject->keys->rootHash === MastodonStatusKey::parseEntryKey('https://nrw.social/users/m/statuses/1', null)?->keyHash()`, and `postHash` unchanged.
- `testTheRootIsTheFirstAncestor`: with two ancestors, the hash is the first one's.
- `testAReplyGainsBothTheAnsweredAndTheRootKey`: `answeredId` and `threadMemberId` both set; both hashes land on one subject.
- `testOneContextCallPerThreadMember`: two rows with the same `threadMemberId` make exactly one context request, and both rows gain the root.
- `testNoAncestorsMeansNoRoot`: `ancestors: []` gives no entry for that row in the map (when there is no answered context either).
- `testAFailedContextLookupLeavesTheRowWithoutARoot` (data provider: 404, 403, 500): no root, and other rows' roots still apply.
- `testThrottlingStopsTheRemainingRootLookups`: the first context call answers 429. No further context request is sent, and an answered-status context in the same poll still applies.
- `testARowWithoutThreadMemberMakesNoContextCall`.

`NotificationPostKeysTest::testWithRootKeepsPostAndAnswered`.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit --filter 'MastodonNotification|NotificationPostKeys'`
Expected: FAIL (unknown named argument / property `threadMemberId`, undefined method `withRoot`).

- [ ] **Step 3: Implement**

- `ContextReferenceModel`: add `public ?string $threadMemberId = null`.
- `NotificationPostKeys::withRoot()` as in Interfaces.
- `MastodonNotificationSource::buildReferences`: `threadMemberId` is `status.id` when `status.in_reply_to_id !== null` for every kind except `Follow` and `Quote`.
- `MastodonNotificationContextSource::findSubjects`: in addition to the batched answered statuses, collect the distinct `threadMemberId`s. Ask each one's `/api/v1/statuses/{id}/context` through `$this->mastodon->askAboutPost()`, and keep `ancestors[0]`'s `parseStatusKey()` hash per id. Catch the same exceptions `findStatuses` catches, per call. Catch `SocialNetworkThrottledException` and stop asking. Each row's subject gets the answered context and keys (as today), then `withKeys($keys->withRoot($rootHash))` when a root was found. A row goes into the returned map when either changed. Keep the class PHPMD-clean through real decomposition (a private method per lookup), with no new class unless it would survive without PHPMD.

- [ ] **Step 4: Run them to verify they pass**

Run: `php bin/phpunit --filter 'MastodonNotification|NotificationPostKeys|NotificationList'`
Expected: PASS. Then run `composer cs` and `composer stan` on the changed files, and `vendor/bin/phpmd` (codesize) on the two Mastodon classes. Expect them clean.

- [ ] **Step 5: Commit**

`git commit -m "fix(#2648): a mastodon notification about your comment carries the thread root key"`

### Task 2: Bluesky like or repost on a reply carries the thread root

**Files:**
- Modify: `backend/src/Service/Social/Bluesky/BlueskyNotificationSource.php` (`fetched`, `buildKeys`)
- Test: `backend/tests/Service/Social/Bluesky/BlueskyNotificationSourceTest.php`

**Interfaces:**
- Consumes: nothing from Task 1.
- Produces: `private static function likedThreadRoot(JsonNodeModel $entry, SocialNotificationKind $kind, array $likedPosts): ?string`: the liked post's `record.reply.root.uri`, `null` when the liked post is top-level or was not found.

- [ ] **Step 1: Write the failing tests**

- `testALikeOnAReplyCarriesTheThreadRoot`: the liked post `at://did:plc:me/app.bsky.feed.post/r1` has a record with `reply.root.uri = 'at://did:plc:other/app.bsky.feed.post/root'`. Expect `subject->keys->rootHash === BlueskyPostKey::parseKey('at://did:plc:other/app.bsky.feed.post/root')?->keyHash()` and `postHash` = the liked post's hash. Run the same for `repost` (data provider).
- `testALikeOnATopLevelPostCarriesNoRoot`: no `reply` in the liked record gives `rootHash === null`.
- `testALikeOnAPostTheLookupMissedCarriesNoRoot`.
- The existing `testAReplyCarriesParentAndRoot` stays green, unchanged.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit --filter BlueskyNotificationSourceTest`
Expected: FAIL on `rootHash` being null.

- [ ] **Step 3: Implement**

The root key is `$references->threadRootId ?? likedThreadRoot(...)`. `references` themselves are **not** changed for likes, so `BlueskyNotificationContextSource` adds no thread text to likes. Thread the liked posts to `buildKeys` without passing a fifth parameter: compute the root URI in `fetched` and hand `buildKeys` that value in place of the whole `ContextReferenceModel` if that reads cleaner.

- [ ] **Step 4: Run them to verify they pass**

Run: `php bin/phpunit --filter 'BlueskyNotification'`, then `composer cs`, `composer stan` and phpmd on the file.
Expected: PASS, clean.

- [ ] **Step 5: Commit**

`git commit -m "fix(#2648): a bluesky like on your reply carries the thread root key"`
