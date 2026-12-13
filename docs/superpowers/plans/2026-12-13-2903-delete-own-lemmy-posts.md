# Delete your own Lemmy posts and comments — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The reader can delete a Lemmy post or comment their connected Lemmy account wrote, from the same Delete actions Bluesky and Mastodon use.

**Architecture:** Ownership stays in Lemmy's own lane: an `isOwnLemmyPost` flag on the entry state and an `isOwn` flag on a Lemmy comment's vote data. `LemmyPostAddressRule::findPost()` stays `null`, so likes and reposts stay off. Deletion reuses `DELETE /api/entries/{id}/post` (`OwnPostDeletion`) and `DELETE /api/entries/{id}/comments/reply` (`OwnReplyDeletion`), with Lemmy filling its stubbed slots.

**Tech Stack:** Symfony 8.1 / PHP 8.5 backend, Angular 20 frontend, Lemmy API v3.

**Spec:** `docs/superpowers/specs/2026-12-13-2903-delete-own-lemmy-posts-design.md`

## Global Constraints

- `LemmyPostAddressRule::findPost()` keeps returning `null` (it keeps likes/reposts/counts off Lemmy).
- Bluesky and Mastodon deletion behave exactly as before; their tests stay green untouched.
- A Lemmy identity is the lower-cased `name@host` (`LemmyAuthor::identity()`, `LemmyProfileUrl::parseHandle()->full`), compared with `SocialIdentity`.
- Lemmy delete calls: `POST /api/v3/post/delete {"post_id": int, "deleted": true}` and `POST /api/v3/comment/delete {"comment_id": int, "deleted": true}`, through `LemmyAccountApi::post()`.
- House rules in CLAUDE.md apply (verb-first names, no new comments unless they clear the bar, `Response::HTTP_*`, PHPMD-clean touched files).
- Gate cadence: per task, only the tests covering touched code plus `composer cs`/`composer stan` on changed files (frontend: the touched specs in the Docker `frontend` container). No full legs, no infection, no `npm run check`. Foreground commands only; no background shells, no `sleep`/`until` loops.

## Review Focus

1. **Deleting a comment must never delete the post under it.** A Lemmy `SocialPostModel` carries the post id in `postId` and the comment in `commentId`. Pinned in Task 1 and Task 3.
2. **A post already gone on Lemmy:** the delete reports `alreadyGone` and the copies here still go. That holds when the post has to be looked up on the home instance first, too. Pinned in Task 1.
3. **Someone else's Lemmy post or comment** never shows as yours. Also checked: the same `name` on a different host, and a `display_name` that matches your account name. Pinned in Tasks 2 and 3.
4. **A Lemmy discussion on a non-Lemmy entry** (a blog article whose comments are a Lemmy thread) is not "your post". `isOwnLemmyPost` is false there and the post delete refuses. Pinned in Task 2.
5. **The anonymous Lemmy thread** (reader without a Lemmy account) marks no comment as own. Pinned in Task 3.

---

### Task 1: Lemmy deletes a post or a comment on the network

**Files:**
- Modify: `backend/src/Service/Social/Social/Model/SocialPostModel.php`
- Modify: `backend/src/Service/Social/Lemmy/LemmyPostWriter.php` (`delete()`)
- Test: `backend/tests/Service/Social/Social/Model/SocialPostModelTest.php` (create if absent), `backend/tests/Service/Social/Lemmy/LemmyPostWriterTest.php`

**Interfaces:**
- Produces: `SocialPostModel::COMMENT_DELETION_PREFIX = 'comment:'` (public const) and `SocialPostModel::deletionId(): string`, which is `postId` when `commentId` is null, else `'comment:' . commentId`.
- Produces: `LemmyPostWriter::delete(SocialAccount $account, string $postId): PostDeletion` accepts two id forms:
  - `'comment:<home comment id>'` → `comment/delete`.
  - A Lemmy post page URL (`https://host/post/123`, as `LemmyPostUrl::parse` reads it) → `LemmyPosts::resolveHomePostId()`, then `post/delete`.
  - Anything else throws `SocialPostRefusedException`.
- Consumes: `LemmyPosts::resolveHomePostId(SocialAccount, LemmyPostModel): int` (exists). Inject `LemmyPosts` into `LemmyPostWriter`.

- [ ] **Step 1: Write the failing tests**
  - `SocialPostModelTest::testDeletionIdIsThePostIdWithoutAComment`: `SocialPostModel::onLemmy($account, '12', null)->deletionId() === '12'`.
  - `testDeletionIdNamesTheCommentWhenThereIsOne`: `onLemmy($account, '12', '34')->deletionId() === 'comment:34'`.
  - `LemmyPostWriterTest::testDeletesACommentByItsHomeId`: `delete($account, 'comment:34')` sends exactly one request, `POST {instance}/api/v3/comment/delete` with JSON `{"comment_id":34,"deleted":true}`, and returns `PostDeletion::Deleted`. Assert no request path contains `post/delete`.
  - `testDeletesAPostOnTheHomeInstanceWithoutALookup`: account on `https://lemmy.example`, id `https://lemmy.example/post/12` → one request, `POST .../api/v3/post/delete` `{"post_id":12,"deleted":true}`, `Deleted`.
  - `testDeletesAPostFromAnotherInstanceByItsHomeId`: id `https://other.example/post/7`. The lookup on other.example plus `resolve_object` on the home instance yields post id 99, then `post/delete` `{"post_id":99,...}`.
  - `testAPostTheHomeInstanceNoLongerFindsIsAlreadyGone`: `resolve_object` answers `{"error":"couldnt_find_object"}` (400) → `PostDeletion::AlreadyGone`, no delete request.
  - `testAGoneCommentIsAlreadyGone`: `comment/delete` answers `{"error":"couldnt_find_comment"}` → `AlreadyGone`. (Check how `LemmyApiClient::findFailureForCode` maps that code. If it doesn't map to `SocialPostNotFoundException`, use the code it does map, `couldnt_find_object`.)
  - `testRefusesAnIdItCannotRead`: `delete($account, 'abc')` throws `SocialPostRefusedException`.

  Use the HTTP double style `LemmyPostWriterTest` already uses for `publish`.

- [ ] **Step 2: Run, verify they fail.** `cd backend && php bin/phpunit tests/Service/Social/Social/Model/SocialPostModelTest.php tests/Service/Social/Lemmy/LemmyPostWriterTest.php`. Expected: FAIL. The deleter still throws "not supported", and `deletionId` is undefined.

- [ ] **Step 3: Implement** `deletionId()` and `delete()`. Catch `SocialPostNotFoundException` from both the resolve and the delete call and return `PostDeletion::AlreadyGone`. Keep `delete()` a short dispatcher, with one private method per kind.

- [ ] **Step 4: Run the tests again, verify PASS.** Then run `composer cs` and `composer stan` on the changed files.

- [ ] **Step 5: Commit** — `feat(#2903): Lemmy deletes a post or a comment on the network`

---

### Task 2: Your own Lemmy post shows as yours and deletes

**Files:**
- Modify: `backend/src/Service/Social/Lemmy/LemmyPostAddressRule.php` (`findAuthorIdentity`, `requireOwnPostId`)
- Modify: `backend/src/Service/Social/Social/SocialPostAddresses.php`
- Modify: `backend/src/Service/Social/Social/OwnPostDeletion.php`
- Modify: `backend/src/Repository/EntryListRowLemmy.php`, `backend/src/Service/Library/EntryList/ConnectedAccountStates.php`
- Modify: `backend/src/Http/EntryJson.php` (`stateRow`, its `EntryStateRow` shape)
- Test: `backend/tests/Service/Social/Lemmy/LemmyPostAddressRuleTest.php`, `backend/tests/Service/Library/EntryList/ConnectedAccountStatesTest.php` (or wherever its tests live; grep), `backend/tests/Http/EntryJsonTest.php`, `backend/tests/Controller/Api/EntrySocialPostControllerTest.php`

**Interfaces:**
- Consumes: the post-URL id form of `LemmyPostWriter::delete` (Task 1).
- Produces: `SocialPostAddresses::requireOwnablePost(Entry $entry): SocialPostAddressModel`. It returns `findPost($entry)`; else, for an entry whose canonical item kind is `CanonicalItemKind::Lemmy`, the Lemmy rule's `findDiscussionPost($entry)`; else it throws `NotASocialPostException`. Non-Lemmy entries with a Lemmy discussion must not qualify.
- Produces: `SocialPostAddresses::findAuthorAmong()` reads the author from the ownable post: `findPost` first, then the Lemmy fallback. Use a private `findOwnablePost(): ?SocialPostAddressModel` shared with `requireOwnablePost`.
- Produces: `LemmyPostAddressRule::findAuthorIdentity(Entry, SocialPostAddressModel): ?string` returns the lower-cased `LemmyProfileUrl::parseHandle($entry->getAuthor()->getProfileUrl())->full`, or `null`. It never derives the identity from the display name.
- Produces: `LemmyPostAddressRule::requireOwnPostId(SocialPostAddressModel $post, SocialAccount $account): string` returns `$post->address` once `LemmyPostUrl::parse` reads it, and throws `SocialPostRefusedException` otherwise. There's no network call; the deleter resolves.
- `requireOwnReplyId` and `requireOwnReplyGuids` stay refusing. A Lemmy post has no self-thread, so `OwnPostDeletion` never reaches them. Reword `NOT_DELETED` to `'A Lemmy post has no thread replies to delete.'`
- Produces: `EntryListRowLemmy` gains `public bool $isOwn = false` as its last parameter. `ConnectedAccountStates::buildLemmyRow` sets it from `findAuthorAmong($entry, $accountsByNetwork['lemmy'] ?? [])`. A row that is otherwise all-null but owned is still returned.
- Produces: `EntryJson::stateRow` emits `'isOwnLemmyPost' => (bool) $row->enrichment->lemmy?->isOwn`, a `bool` in the `EntryStateRow` array shape.
- `OwnPostDeletion::delete` starts from `requireOwnablePost()` instead of `requirePost()`.

- [ ] **Step 1: Write the failing tests**
  - `LemmyPostAddressRuleTest::testTheAuthorIsTheEntryAuthorsLemmyHandle`: entry author profile URL `https://lemmy.example/u/Alice` → `'alice@lemmy.example'`.
  - `testAnAuthorWithoutALemmyProfileHasNoIdentity`: profile URL null → null.
  - `testTheOwnPostIdIsThePostsAddress`: post address `https://other.example/post/7` → `'https://other.example/post/7'`.
  - `testAnAddressThatIsNoLemmyPostIsRefused`: address `https://other.example/c/news` → `SocialPostRefusedException`.
  - The ConnectedAccountStates tests use a Lemmy entry (canonical item kind Lemmy), authored by `https://lemmy.example/u/alice`:
    - With a Lemmy account `alice@lemmy.example`, the row's `isOwn === true`.
    - With account `bob@lemmy.example`, `isOwn === false`.
    - With account `alice@other.example`, `isOwn === false`.
    - Author display name `alice`, actor `https://lemmy.example/u/carol`, account `alice@lemmy.example` → `false`.
  - The same test class also covers a non-Lemmy entry (an RSS article) whose discussion URL is `https://lemmy.example/post/5`, authored by the account: no Lemmy row, or a row with `isOwn === false`.
  - `EntryJsonTest`: `stateRow` carries `'isOwnLemmyPost' => true` for `new EntryListRowLemmy(null, null, null, isOwn: true)` and `false` when there's no Lemmy row.
  - `EntrySocialPostControllerTest::testDeletesTheReadersOwnLemmyPost`: the user has a Lemmy account `alice@lemmy.example` (service URL `https://lemmy.example`) and a subscribed Lemmy entry authored by `https://lemmy.example/u/alice`, discussion `https://lemmy.example/post/12`. `DELETE /api/entries/{id}/post` answers `200 {"outcome":"deleted"}`. The HTTP double saw `POST https://lemmy.example/api/v3/post/delete` with `post_id` 12, and the entry is gone from the database. Follow the file's existing Bluesky/Mastodon delete test setup.
  - `testRefusesToDeleteSomeoneElsesLemmyPost`: same, author `https://lemmy.example/u/bob` → the status the existing "no connected account wrote this post" case answers, and no delete request.

- [ ] **Step 2: Run, verify they fail.** Run the four test files. Expected: FAIL.

- [ ] **Step 3: Implement** per the Interfaces block.

- [ ] **Step 4: Run, verify PASS.** Also run the existing `OwnPostDeletion`/`SocialPostAddresses` tests and `EntrySocialPostControllerTest` in full (Bluesky/Mastodon unchanged), plus `composer cs` and `composer stan` on the changed files.

- [ ] **Step 5: Commit** — `feat(#2903): your own Lemmy post shows as yours and deletes`

---

### Task 3: Your own Lemmy comment shows as yours and deletes

**Files:**
- Modify: `backend/src/Service/Content/Comments/Model/CommentVoteModel.php`
- Modify: `backend/src/Service/Content/Comments/Pass/LemmyThread.php`
- Modify: `backend/src/Service/Content/Comments/CommentsSource/LemmyCommentsSource.php`, `backend/src/Service/Social/Lemmy/LemmyPostWriter.php` (its `new LemmyThread`)
- Modify: `backend/src/Http/CommentsJson.php`
- Modify: `backend/src/Service/Social/Social/OwnReplyDeletion.php`
- Test: `backend/tests/Service/Content/Comments/Pass/LemmyThreadTest.php` (grep for the existing one), `backend/tests/Http/CommentsJsonTest.php`, `backend/tests/Service/Social/Social/OwnReplyDeletionTest.php`, `backend/tests/Controller/Api/EntrySocialPostControllerTest.php`

**Interfaces:**
- Consumes: `SocialPostModel::deletionId()` and the `comment:` id form (Task 1).
- Produces: `CommentVoteModel` gains `public bool $isOwn = false` (last constructor parameter).
- Produces: `LemmyThread::__construct(?string $entryAuthorUrl, CommentBodyRenderer $bodies, ?SocialAccount $reader)` replaces the `bool $carriesVotes` flag. Votes are carried when `$reader !== null`. A comment is own when `SocialIdentity`-style comparison finds `LemmyAuthor::identity(creator.name, creator.actor_id)` equal to `$reader->getIdentity()`, case-insensitively. `Content/Comments` must not import `Service/Social/*`, so compare inline with `mb_strtolower`.
  - `LemmyCommentsSource::read` passes `$request->audience->actingAccount`.
  - `LemmyPostWriter::publishComment` passes `$account`, so a just-sent comment comes back own.
- Produces: `CommentsJson` vote shape `{address, myVote, canReply, isOwn}`.
- `OwnReplyDeletion::delete` uses `requireRespondableReply($entry, $address)` instead of `requireReply(...)`, and deletes `$ownReply->deletionId()` instead of `$ownReply->postId`.

- [ ] **Step 1: Write the failing tests**
  - `LemmyThreadTest::testMarksTheReadersOwnComment`: reader account identity `alice@lemmy.example`; comment creator `{name: "alice", actor_id: "https://lemmy.example/u/alice"}` → `vote->isOwn === true`; creator bob → `false`.
  - `testAnAnonymousThreadMarksNothingOwn`: `$reader = null` → `vote === null` (as today).
  - `testTheSameNameOnAnotherHostIsNotOwn`: creator `alice` @ `https://other.example/u/alice` → `false`.
  - `CommentsJsonTest`: the vote serialises `'isOwn' => true` for `new CommentVoteModel('https://origin.example/comment/5', VoteScore::Down, false, isOwn: true)`. Update the existing expectation to carry `'isOwn' => false`.
  - `OwnReplyDeletionTest::testDeletesALemmyCommentByItsCommentId`: Lemmy entry (discussion `https://lemmy.example/post/12`). The resolver yields `SocialPostModel::onLemmy($account, '12', '34')` with author identity `alice@lemmy.example`. The `PostDeleterInterface` double receives exactly `'comment:34'`, never `'12'`.
  - `EntrySocialPostControllerTest::testDeletesTheReadersOwnLemmyComment`: `DELETE /api/entries/{id}/comments/reply?address=https://lemmy.example/comment/34` → `204`. The HTTP double saw `resolve_object`, then `POST .../api/v3/comment/delete` with `comment_id` 34, and no `post/delete`.

- [ ] **Step 2: Run, verify they fail.**

- [ ] **Step 3: Implement** per the Interfaces block.

- [ ] **Step 4: Run, verify PASS.** Also run the full existing `LemmyCommentsSource`, `LemmyPostWriter`, `OwnReplyDeletion` and `CommentsJson` tests, plus `composer cs` and `composer stan` on the changed files.

- [ ] **Step 5: Commit** — `feat(#2903): your own Lemmy comment shows as yours and deletes`

---

### Task 4: Frontend shows Delete on your own Lemmy post and comment

**Files:**
- Modify: `frontend/src/app/reader/models.ts` (`EntryDto.isOwnLemmyPost: boolean`), `frontend/src/app/reader/entry-state.models.ts` (add `'isOwnLemmyPost'` to `ENTRY_STATE_KEYS`), `frontend/src/app/reader/state/entry-state.ts` (default `false`). Grep for other `EntryDto` literal builders and test fixtures that need the field.
- Modify: `frontend/src/app/reader/entry-comment.ts` (`EntryCommentVoteDto.isOwn: boolean`), `frontend/src/app/reader/article/post-actions/sent-comment.ts` (`isOwn: true` on the sent Lemmy vote)
- Modify: `frontend/src/app/reader/entry/entry-actions/entry-actions.component.html:101` (`@if (entry().social?.isOwn || entry().isOwnLemmyPost)`)
- Modify: `frontend/src/app/reader/article/post-actions/article-post-actions.service.ts`:
  - `deletePost`: the network is `entry.social?.network`, else `'lemmy'` when `entry.isOwnLemmyPost`.
  - `delete`: the address is `comment.post?.address ?? comment.vote?.address`.
- Modify: `frontend/src/app/reader/article/entry-comments/entry-comments.component.ts`:
  - `canDelete`: true also when `comment.vote?.isOwn === true`.
  - `deleteReply`: falls back to `'lemmy'` when there's no likeable social and `comment.vote?.isOwn`.
- Modify: `frontend/src/app/reader/article/entry-comments/entry-comments.component.html`: the Lemmy branch (`@else if (c.vote; as lemmyVote)`) passes `[deletable]` / `(deleteRequested)` the way the Bluesky/Mastodon branch does to `comment-actions`. Read the template to match.
- Test: the existing specs for those components and services.

**Interfaces:**
- Consumes: `isOwnLemmyPost` in the entry state (Task 2) and `vote.isOwn` in comments (Task 3).

- [ ] **Step 1: Write the failing specs**
  - `entry-actions` spec: the Delete-post action renders for `{ social: null, isOwnLemmyPost: true }` and not for `{ social: null, isOwnLemmyPost: false }`.
  - `article-post-actions.service` spec:
    - `deletePost` on an entry with `social: null, isOwnLemmyPost: true` asks the confirm with the `network: 'Lemmy'` params and calls `api.deletePost(id)`.
    - `delete` on a comment with `post: undefined, vote: { address: A, myVote: 0, canReply: true, isOwn: true }` calls `api.deleteReply(id, A)`.
  - `entry-comments` spec: a Lemmy comment with `vote.isOwn: true` shows the delete control; with `isOwn: false` it doesn't. Clicking it calls `responses.delete(entry, 'lemmy', comment)`.

- [ ] **Step 2: Run, verify they fail.** `docker compose exec -T frontend npx jest <the touched spec files>`. Expected: FAIL.

- [ ] **Step 3: Implement** per the Files block. Add no new i18n keys; the existing `reader.deletePost.*` / `reader.deleteReply.*` texts take the network name.

- [ ] **Step 4: Run the touched specs and `docker compose exec -T frontend npx tsc -p tsconfig.app.json --noEmit` (and the spec tsconfig). Verify PASS.**

- [ ] **Step 5: Commit** — `feat(#2903): the reader shows Delete on your own Lemmy post and comment`
