# Posted Reply As A Full Comment Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `POST /api/entries/{id}/social/replies` also answers the published reply as a full comment, in the shape `GET /api/entries/{id}/comments` gives one, so the panel shows it right at once (#2682).

**Architecture:** Each network's `PostWriterInterface` implementation already holds the network's view of the new post (Mastodon's status, Lemmy's `comment_view`), or reads it once (Bluesky `getPosts`). It maps that view through the same mapper the comments endpoint uses and returns it on `PublishedPostModel::$comment`. What only the entry knows (which replies the entry's author wrote) travels to the writer in a new `EntryThreadModel` on `PublicationModel`, set only for a reply. `SocialResponses` marks the comment as the viewer's own with `OwnReplies`, the same step `SocialRepliesSource` applies. A new `src/Http/PublishedReplyJson` adds `comment` through `CommentsJson::comment()`. The SPA carries the comment on `SentPost` and inserts it; `sent-comment.ts` stays the fallback for `comment: null`.

**Tech Stack:** Symfony 8.1, PHP 8.5, PHPUnit 12; Angular 20, Jest.

**Spec:** GitHub issue #2682 (design agreed with Lars, restated in the constraints below).

## Global Constraints

- Only a reply (`ComposerKind::Reply`) gets a comment. The quote endpoint keeps answering exactly `{address, url}`, and a quote, a link post or a text post never triggers a Bluesky follow-up read.
- One rendering path: the comment comes from `MastodonContextReplies`, `LemmyThread` and `BlueskyThreadReplies`, the mappers the comments endpoint uses, and is serialised by `CommentsJson`. No second mapper, no hand-built comment array.
- Reply JSON: `{"address": string, "url": string|null, "comment": <CommentsJson comment>|null}`, camelCase as everywhere else. `comment` is null when the network has not shown the post yet or the follow-up read failed.
- A failure after the network took the post never fails the request. A Bluesky reply the AppView does not answer (empty, or a credentials, throttled or unreachable error) is assembled from the record as sent plus the account's AppView profile, and mapped through the same `BlueskyThreadReplies` path. `comment` is null only when the profile read fails too. The answer stays `201`.
- The Bluesky follow-up read names the post by its DID-form AT URI: `AtPostUri::withAuthority($uri, $account->getIdentity())`. A Bluesky account's identity is its DID (`BlueskyVerifier`), and getPosts rejects handle-form URIs.
- `byEntryAuthor` is judged the way the comments endpoint judges it, against the **entry's** post, never against the parent being answered:
  - Mastodon: the author prefix of `SocialPostAddresses::findPost($entry)->address` against the account's `url`/`uri`.
  - Bluesky: the authority of that same address against the author's `did`/`handle`.
  - Lemmy: `$entry->getAuthorUrl()` against `creator.actor_id`.
- Module direction stays `Mastodon|Bluesky|Lemmy → Publishing → Social → Content/Comments`. `Publishing` already names `Content/Comments` (`CommentsLoader`). `PublishedPostModel` may name `EntryCommentModel`, and `Social/Social`/`Content/Comments` never name `Publishing`.
- Depth: the server answers `depth: 0`. The SPA's `withReply()` already places the reply under its parent and overwrites `depth`, as it does for the stand-in today.
- Keep a native iOS client viable (docs/architecture.md §6): JSON only, no new browser-only input. The client gets a finished comment.
- CLAUDE.md binds every task: `final readonly` + promotion, `#[\NoDiscard]` clone withers, no boolean flag parameters, no new comments beyond one-liners that clear the bar, `Response::HTTP_*` never a literal, PHPMD-clean touched `src` files.

## Review Focus

- **A Bluesky AppView that has not indexed the post yet, or a follow-up read that errors.** The reply was published, so the user expects `201` and the reply with their name, avatar and rich text, never an error toast that invites a duplicate resend. Pinned in Task 4 (assembled view, failed reads, profile failure).
- **A reply to a reply (`?address=`).** `byEntryAuthor` must still compare with the entry's post author, not the parent's. Pinned in Task 1 (`thread` names the entry's post on a reply to a reply) and Tasks 2 and 4 (the mapper takes the entry address).
- **The reader replying under their own post.** `byEntryAuthor: true` on all three networks, as after reload. Pinned in Tasks 2, 3 and 4.
- **A Lemmy create answer whose comment is removed, deleted or renders to no HTML.** `LemmyThread` drops it, so `comment: null` and the SPA falls back. Must not throw. Pinned in Task 3.
- **A quote, a link post or a text post.** No `comment` key, no extra Bluesky call. Pinned in Task 4 (no getPosts on a quote) and Task 5 (quote payload keys).

---

### Task 1: Publishing carries the entry thread and the published comment

**Files:**
- Create: `backend/src/Service/Social/Publishing/Model/EntryThreadModel.php`
- Modify: `backend/src/Service/Social/Publishing/Model/PublicationModel.php`
- Modify: `backend/src/Service/Social/Publishing/Model/PublishedPostModel.php`
- Modify: `backend/src/Service/Social/Publishing/SocialResponses.php`
- Modify: `backend/tests/Support/FakeMastodonNetwork.php`
- Test: `backend/tests/Service/Social/Publishing/Model/PublicationModelTest.php`
- Test: `backend/tests/Service/Social/Publishing/SocialResponsesTest.php`

**Interfaces:**
- Produces:
  - `final readonly class EntryThreadModel { __construct(public ?string $postAddress, public ?string $authorUrl) }`: the entry a reply joins. `$postAddress` is what `SocialPostAddresses::findPost($entry)?->address` gives (Mastodon, Bluesky), and `$authorUrl` is `$entry->getAuthorUrl()` (Lemmy). Carries the `@noinspection AutowireWrongClass` line like its siblings.
  - `PublicationModel::$thread` (`public ?EntryThreadModel $thread = null`, last constructor parameter) and `#[\NoDiscard] public function withThread(EntryThreadModel $thread): self` (clone wither).
  - `PublishedPostModel::$comment` (`public ?EntryCommentModel $comment = null`) and `#[\NoDiscard] public function withComment(EntryCommentModel $comment): self` (clone wither). Update the class doc to say that a reply carries the comment the network shows.
  - Contract for Tasks 2 to 4: **a writer builds a comment exactly when `null !== $publication->thread`.** `SocialResponses` sets the thread only on a reply.
- `SocialResponses::__construct` gains `private SocialPostAddresses $postAddresses`.

- [ ] **Step 1: Write the failing tests**

`PublicationModelTest`:
```php
public function testWithThreadKeepsTheRestAndLeavesTheOriginalAlone(): void
{
    $original = new PublicationModel(new PostDraftModel('Hi'));
    $thread = new EntryThreadModel('https://mastodon.social/@Gargron/110', null);

    $threaded = $original->withThread($thread);

    self::assertSame($thread, $threaded->thread);
    self::assertSame($original->draft, $threaded->draft);
    self::assertNull($original->thread);
}
```

`FakeMastodonNetwork`: record the last publication (`public ?PublicationModel $lastPublication`), and add `answersWithComment(EntryCommentModel $comment): void`. With a comment set and `null !== $publication->thread`, `publish()` returns `->withComment($comment)`. Otherwise it returns what it returns today.

`SocialResponsesTest` (`responses()` passes `SocialRuleWiring::postAddresses()` for the new parameter):
```php
public function testAReplyTellsTheWriterWhichEntryThreadItJoins(): void
{
    $entry = $this->post();
    $this->responses()->respond($this->owner, new ResponseTargetModel($entry), ComposerKind::Reply, self::hi());

    self::assertEquals(
        new EntryThreadModel(self::STATUS_URL, $entry->getAuthorUrl()),
        $this->mastodon->lastPublication?->thread,
    );
}

public function testAReplyToAReplyStillJoinsTheEntrysThread(): void
{
    // as testAReplyToAReplyAnswersThatReply, with ResponseTargetModel($entry, self::REPLY_URI)
    self::assertSame(self::STATUS_URL, $this->mastodon->lastPublication?->thread?->postAddress);
}

public function testAQuoteJoinsNoThread(): void
{
    // ComposerKind::Quote on the entry's post
    self::assertNull($this->mastodon->lastPublication?->thread);
}

public function testTheReplysCommentIsMarkedAsTheViewersOwn(): void
{
    $this->mastodon->answersWithComment(self::commentBy($this->account->getIdentity()));

    $published = $this->responses()->respond($this->owner, new ResponseTargetModel($this->post()), ComposerKind::Reply, self::hi());

    self::assertTrue($published->comment?->post?->viewer->isOwn);
}

public function testAReplyWithoutACommentAnswersNone(): void
{
    $published = $this->responses()->respond(/* reply, fake sets no comment */);

    self::assertNull($published->comment);
}
```
`commentBy(string $identity)` builds an `EntryCommentModel` whose `CommentPostModel` has `authorIdentity: $identity` and a viewer with `isOwn` false. Keep the existing `assertEquals(new PublishedPostModel(...), $published)` assertions as they are: they still hold with `comment` null.

- [ ] **Step 2: Run the tests and see them fail**

Run (from `backend/`): `php bin/phpunit tests/Service/Social/Publishing/Model/PublicationModelTest.php tests/Service/Social/Publishing/SocialResponsesTest.php`
Expected: FAIL, because `EntryThreadModel` / `withThread` / `answersWithComment` are not defined.

- [ ] **Step 3: Implement**

- `respond()` adds the thread to a reply's publication only: `$response->withThread($this->buildThread($target->entry))` when `ComposerKind::Reply === $kind`. Leave `buildResponse()` at three parameters.
- `private function buildThread(Entry $entry): EntryThreadModel` builds the model from `$this->postAddresses->findPost($entry)?->address` and `$entry->getAuthorUrl()`.
- `private static function withOwnComment(PublishedPostModel $published, SocialAccount $account): PublishedPostModel` returns `$published` unchanged when `comment` is null. Otherwise it applies `OwnReplies::marked([$comment], [$account])[0]` and returns `withComment(...)`: the same identity check the comments endpoint uses. `respond()` returns its result.

- [ ] **Step 4: Run the tests and see them pass**

Run: the Step 2 command. Expected: PASS.

- [ ] **Step 5: Gates on the changed files**

Run (from `backend/`): `vendor/bin/phpcs <changed files>`, `vendor/bin/phpstan analyse --memory-limit=512M <changed files>`, `vendor/bin/phpmd analyze src/Service/Social/Publishing/SocialResponses.php src/Service/Social/Publishing/Model --no-progress`
Expected: no findings.

- [ ] **Step 6: Commit**

```bash
git add backend/src/Service/Social/Publishing backend/tests/Support/FakeMastodonNetwork.php backend/tests/Service/Social/Publishing
git commit -m "feat(#2682): a reply's publication names its entry thread and answers the comment"
```

---

### Task 2: Mastodon answers the status it created as a comment

**Files:**
- Modify: `backend/src/Service/Social/Mastodon/Support/MastodonAuthor.php`
- Modify: `backend/src/Service/Social/Mastodon/Pass/MastodonReplyThread.php` (`isByPostAuthor` delegates)
- Modify: `backend/src/Service/Social/Mastodon/MastodonContextReplies.php`
- Modify: `backend/src/Service/Social/Mastodon/MastodonPostWriter.php`
- Test: `backend/tests/Service/Social/Mastodon/MastodonContextRepliesTest.php`
- Test: `backend/tests/Service/Social/Mastodon/MastodonPostWriterTest.php`

**Interfaces:**
- Consumes: `PublicationModel::$thread`, `PublishedPostModel::withComment()` (Task 1).
- Produces:
  - `MastodonAuthor::isPostAuthor(JsonNodeModel $account, ?string $postAuthor): bool` is the comparison `MastodonReplyThread::isByPostAuthor` makes today (`$postAuthor` among the account's `url`/`uri`). `MastodonReplyThread::isByPostAuthor` calls it.
  - `MastodonContextReplies::buildPublishedReply(JsonNodeModel $status, ?string $entryPostAddress): EntryCommentModel` delegates to `buildComment()`. `byPostAuthor` is `MastodonAuthor::isPostAuthor($status->node('account'), <authorPrefix of MastodonStatusAddress::parseAddress($entryPostAddress)>)`, or false when the address is null.
  - `MastodonPostWriter::__construct` gains `private MastodonContextReplies $replies`.

- [ ] **Step 1: Write the failing tests**

`MastodonContextRepliesTest` (pattern: `testASelfReplyRendersLikeItsThreadComment`):
```php
public function testAPublishedReplyRendersLikeItsThreadComment(): void
{
    // status '201' from the CONTEXT fixture, the address parseReplies() is given in replies()
    $published = $reader->buildPublishedReply($status, self::POST_ADDRESS);

    self::assertEquals($node->comment(), $published);
}

public function testAPublishedReplyBySomeoneElseThanTheEntrysAuthorIsNotMarkedSo(): void
{
    // a status from the fixture whose ReplyNode has byEntryAuthor false
    self::assertFalse($reader->buildPublishedReply($status, self::POST_ADDRESS)->byEntryAuthor);
}

public function testAPublishedReplyWithoutAnEntryPostIsNotTheEntryAuthors(): void
{
    self::assertFalse($reader->buildPublishedReply($status, null)->byEntryAuthor);
}
```

`MastodonPostWriterTest` (build `MastodonContextReplies` with `SocialApiWiring::commentBodyRenderer()`):
```php
public function testAReplyInAThreadAnswersTheStatusAsItsComment(): void
{
    // STATUSES answers {id, uri, url, created_at, content: '<p>Hi <a href="https://x.test">x</a></p>',
    //   account: {acct: 'alice', display_name: 'Alice', url: 'https://mastodon.example/@alice', avatar: 'https://mastodon.example/a.png'}}
    $published = $writer->publish($account, self::replyTo(self::post())->withThread(new EntryThreadModel(self::ENTRY_POST, null)));

    $comment = $published->comment;
    self::assertSame('Alice', $comment?->author->name);
    self::assertSame('@alice@mastodon.example', $comment?->author->handle);
    self::assertSame('https://mastodon.example/@alice', $comment?->author->profileUrl);
    self::assertSame('https://mastodon.example/a.png', $comment?->author->avatarUrl);
    self::assertStringContainsString('href="https://x.test"', $comment?->html ?? '');
    self::assertFalse($comment?->byEntryAuthor);
}

public function testAReplyUnderTheReadersOwnPostIsTheEntryAuthors(): void
{
    // EntryThreadModel('https://mastodon.example/@alice/120', null), same status
    self::assertTrue($published->comment?->byEntryAuthor);
}

public function testAPostOutsideAThreadAnswersNoComment(): void
{
    // the existing standalone / quote publications, no thread
    self::assertNull($published->comment);
}
```

- [ ] **Step 2: Run the tests and see them fail**

Run: `php bin/phpunit tests/Service/Social/Mastodon/MastodonContextRepliesTest.php tests/Service/Social/Mastodon/MastodonPostWriterTest.php`
Expected: FAIL, because `buildPublishedReply` is not defined and the writer's constructor takes two arguments.

- [ ] **Step 3: Implement.** `publish()` decodes the status once, as it does now. It adds `withComment($this->replies->buildPublishedReply($status, $publication->thread->postAddress))` only when `null !== $publication->thread`. Extract a private method if `publish()` outgrows PHPMD.

- [ ] **Step 4: Run the tests and see them pass.** Use the Step 2 command, plus `tests/Service/Social/Mastodon/MastodonReplyThreadSourceTest.php tests/Service/Social/Mastodon/MastodonSelfThreadFoldTest.php` (they cover the delegated `isByPostAuthor`). Expected: PASS.

- [ ] **Step 5: Gates.** Run `phpcs` and `phpstan` on the changed files and `vendor/bin/phpmd analyze <changed src files> --no-progress`. Expected: clean.

- [ ] **Step 6: Commit**

```bash
git commit -m "feat(#2682): Mastodon answers the reply it published as its comment"
```

---

### Task 3: Lemmy answers the comment view it created as a comment

**Files:**
- Modify: `backend/src/Service/Social/Lemmy/LemmyPostWriter.php`
- Modify: `backend/tests/Fixtures/lemmy/comment-create.json` (add the fields a real create answers: `"my_vote": 1` on `comment_view`, `"published": "2026-11-30T10:00:00Z"` on `comment`, `"avatar": "https://origin.example/pictrs/ada.png"` on `creator`)
- Test: `backend/tests/Service/Social/Lemmy/LemmyPostWriterTest.php`

**Interfaces:**
- Consumes: `PublicationModel::$thread`, `PublishedPostModel::withComment()` (Task 1).
- Produces: `LemmyPostWriter::__construct` gains `private CommentBodyRenderer $bodies`. The comment is `new LemmyThread($thread->authorUrl, $this->bodies, true)->comments([$commentView])[0] ?? null`. `LemmyThread` is a per-call `Pass`, built with `new` exactly as `LemmyCommentsSource::read()` builds it. `true` because the reply was written by an account, so the vote is carried.

- [ ] **Step 1: Write the failing tests** (writer built with `SocialApiWiring::commentBodyRenderer()`)

```php
public function testACommentInAThreadAnswersItsCommentView(): void
{
    $published = $writer->publish($account, self::replyTo('42', null)->withThread(new EntryThreadModel(null, 'https://origin.example/u/bob')));

    $comment = $published->comment;
    self::assertSame('Ada', $comment?->author->name);
    self::assertSame('https://origin.example/u/ada', $comment?->author->profileUrl);
    self::assertSame('https://origin.example/pictrs/ada.png', $comment?->author->avatarUrl);
    self::assertSame('https://lemmy.example/comment/9001', $comment?->url);
    self::assertSame(1, $comment?->score);
    self::assertSame(VoteScore::Up, $comment?->vote?->myVote);
    self::assertFalse($comment?->byEntryAuthor);
    self::assertNull($comment?->post);
}

public function testACommentUnderTheReadersOwnPostIsTheEntryAuthors(): void
{
    // EntryThreadModel(null, 'https://origin.example/u/ada')
    self::assertTrue($published->comment?->byEntryAuthor);
}

public function testARemovedCommentInTheAnswerLeavesNoComment(): void
{
    // fixture with comment.removed true
    self::assertNull($published->comment);
    self::assertSame('https://lemmy.example/comment/9001', $published->address);
}

public function testACommentWithoutAThreadAnswersNoComment(): void
{
    self::assertNull($published->comment);
}
```
Every existing test in the file, and `EntrySocialPostControllerTest`'s Lemmy tests, must stay green with the fixture's new fields.

- [ ] **Step 2: Run the tests and see them fail.** Run `php bin/phpunit tests/Service/Social/Lemmy/LemmyPostWriterTest.php`. Expected: FAIL.

- [ ] **Step 3: Implement.** `publishComment()` decodes the answer once. It reads the address as `requirePublishedPost()` does today (keep the `SocialNetworkUnreachableException` for a missing `ap_id`) and adds the comment only when `null !== $publication->thread`. `publishComment()` needs the thread: pass the `PublicationModel` instead of its two parts, so the parameter count stays at two.

- [ ] **Step 4: Run the tests and see them pass.** Run the Step 2 command plus `tests/Service/Social/Lemmy/LemmyOwnPostsTest.php`. Expected: PASS.

- [ ] **Step 5: Gates.** Run `phpcs`, `phpstan` and `phpmd` on the changed files. Expected: clean.

- [ ] **Step 6: Commit**

```bash
git commit -m "feat(#2682): Lemmy answers the comment it published as its comment"
```

---

### Task 4: Bluesky answers the reply as a comment, from the AppView or from what it sent

**Files:**
- Create: `backend/src/Service/Social/Bluesky/Model/BlueskySentPostModel.php`
- Create: `backend/src/Service/Social/Bluesky/Support/UnindexedPostView.php`
- Create: `backend/src/Service/Social/Bluesky/BlueskyPublishedReplies.php`
- Modify: `backend/src/Service/Social/Bluesky/BlueskyThreadReplies.php`
- Modify: `backend/src/Service/Social/Bluesky/BlueskyPostWriter.php`
- Test: `backend/tests/Service/Social/Bluesky/Support/UnindexedPostViewTest.php`
- Test: `backend/tests/Service/Social/Bluesky/BlueskyThreadRepliesTest.php`
- Test: `backend/tests/Service/Social/Bluesky/BlueskyPublishedRepliesTest.php`
- Test: `backend/tests/Service/Social/Bluesky/BlueskyPostWriterTest.php`

**What the writer has, checked against the source:**
- `BlueskyRecords::createPost()` answers only the AT URI. It is DID-form, because `repo` is `$account->getIdentity()`, which is the DID (`BlueskyVerifier`).
- The writer drops the `cid`. No mapping step reads a cid: neither `BlueskyThreadReplies::buildComment`, nor `BlueskyCommentPost::parsePost`, nor `PostEmbedRenderer::render`. A like or repost of the comment re-resolves the post by address (`BlueskyPostResolver`). So the assembled view carries no `cid`, and `createPost()`'s return type stays as it is.
- The record is the `$fields` closure (`text`, `reply`, `embed`, `facets`, `langs`) plus `$type` and `createdAt`. `BlueskyRecords` adds the last two, and its `createdAt` never reaches the writer.
  - Facets are included (`buildFacetsField`).
  - A reply carries no `embed`: `SocialResponses::buildResponse` attaches an embed only to a quote, and `buildEmbedField` builds one only from `$publication->embed`.
- No Bluesky client reads one profile through the account's session. `AppViewClient::getProfiles` (`Social/BlueskyPost`) already reads profiles by DID from the public AppView and keys them by DID. `BlueskyProfilePictures` and `AppViewHiddenProfiles` use it, and `Bluesky → BlueskyPost` is an existing dependency.
  - So the plan reuses `AppViewClient::profiles([$did])` (one `app.bsky.actor.getProfiles?actors=<did>` call) instead of adding a `getProfile`.
  - An account's profile is indexed long before its new post. The post lags, not the profile.

**Interfaces:**
- Consumes: `PublicationModel::$thread`, `PublishedPostModel::withComment()` (Task 1).
- Produces:
  - `BlueskyThreadReplies::buildPublishedReply(JsonNodeModel $post, ?string $entryPostAddress): EntryCommentModel` calls `buildComment($post, self::parsePublishedAt($post), <AtPostUri::parseAuthority($entryPostAddress), or null when the address is null>)`. It is the single rendering path for both a fetched view and an assembled one.
  - `final readonly class BlueskySentPostModel { __construct(public SocialAccount $account, public string $uri, public array $record) }`, where `$record` (`array<string, mixed>`) is the post record as sent, `$fields` plus `createdAt`. This is a per-publish value, so `findComment()` stays at two parameters.
  - `UnindexedPostView::build(string $uri, array $record, JsonNodeModel $profile): JsonNodeModel` (a static-only `Support` class) builds an `app.bsky.feed.defs#postView`-shaped node:
    `{uri, author: {did, handle, displayName, avatar} (read from $profile), record: {$type: 'app.bsky.feed.post', ...$record}, likeCount: 0, repostCount: 0, replyCount: 0, quoteCount: 0, viewer: {}, indexedAt: $record['createdAt']}`.
    The zero counts are required: without them `BlueskyPostCounts::parsePost` answers null and the comment loses its `post` (no `isOwn`, no like button).
  - `final readonly class BlueskyPublishedReplies { __construct(private BlueskyPostLookup $lookup, private AppViewClient $appView, private BlueskyThreadReplies $replies) }` has one public method, `findComment(BlueskySentPostModel $sent, ?string $entryPostAddress): ?EntryCommentModel`, which tries in this order:
    1. `$this->lookup->byUri($sent->account, [$didUri])[$didUri]`, with `$didUri = AtPostUri::withAuthority($sent->uri, $sent->account->getIdentity())`. `SocialCredentialsRejectedException | SocialNetworkThrottledException | SocialNetworkUnreachableException` counts as "no post".
    2. With no post: unless `$this->appView->isThrottled()`, it reads `$this->appView->profiles([$did])[$did]`, with `FetchException | AppViewAnswerException` counting as "no profile", and maps `UnindexedPostView::build($didUri, $sent->record, $profile)`.
    3. With no profile either: null.
    Both nodes go through `$this->replies->buildPublishedReply(…, $entryPostAddress)`.
  - `BlueskyPostWriter::__construct` gains `private BlueskyPublishedReplies $publishedReplies` and `private NaiveUtcClock $clock`.
    - `$fields` is memoised (built at most once per publish).
    - With a thread, the writer calls `findComment(new BlueskySentPostModel($account, $uri, [...$fields(), 'createdAt' => <clock now, BlueskyRecords' 'Y-m-d\TH:i:s.v\Z' format>]), $publication->thread->postAddress)`.
    - On a resend whose post already existed, this builds the fields once at that point. For a reply that means text, reply refs, facets (mention resolution) and langs, and no thumbnail upload, because a reply has no embed.

**What the assembled view loses against the AppView's, and what the comment shows for each:**
- `createdAt`: the writer's clock, not the record's (`BlueskyRecords` stamps its own). It is milliseconds apart on a first send. On a resend that found its post it is the resend time, not the first send's.
- `viewer.replyDisabled` / `viewer.embeddingDisabled` (thread and post gates) are absent, so `canReply` and `canQuote` read true. The AppView view would read false under a gated thread.
- Counts are 0, and `viewer.like` / `viewer.repost` are absent. Both are true of a post seconds old.
- Author `labels` and `viewer` (muted, blocking) are absent. `buildComment` reads neither, so nothing changes.
- Embed views: none are lost for a reply, since it sends no embed. For an embed the record did carry, `PostEmbedRenderer` would find no `#view` type and render nothing. That cannot happen while only quotes and link posts carry embeds.
- Text: `BlueskyRichText::asHtml` reads only `record.text` and `record.facets`, both as sent, so links, mentions and hashtags render exactly as after reload.

- [ ] **Step 1: Write the failing tests**

`UnindexedPostViewTest` proves it is one rendering path:
```php
public function testTheAssembledViewRendersLikeTheAppViewsViewOfTheSamePost(): void
{
    $record = ['text' => 'Hi https://x.test', 'facets' => [<link facet over the URL>], 'reply' => [...], 'createdAt' => '2026-11-30T10:00:00.000Z'];
    $profile = JsonNodeModel::fromValue(['did' => 'did:plc:alice', 'handle' => 'alice.test', 'displayName' => 'Alice', 'avatar' => 'https://cdn.example/a.jpg']);
    $appViewView = JsonNodeModel::fromValue([/* the postView getPosts answers for that record: cid, zero counts, viewer {}, indexedAt = createdAt */]);
    $replies = new BlueskyThreadReplies(/* as BlueskyThreadRepliesTest builds it */);

    self::assertEquals(
        $replies->buildPublishedReply($appViewView, self::ENTRY_POST),
        $replies->buildPublishedReply(UnindexedPostView::build(self::REPLY_URI, $record, $profile), self::ENTRY_POST),
    );
}

public function testTheAssembledViewCountsZeroSoTheCommentIsAPost(): void
{
    $comment = $replies->buildPublishedReply(UnindexedPostView::build(self::REPLY_URI, $record, $profile), null);

    self::assertSame(self::REPLY_URI, $comment->post?->address);
    self::assertSame('did:plc:alice', $comment->post?->authorIdentity);
    self::assertFalse($comment->post?->viewer->isLiked);
}
```

`BlueskyThreadRepliesTest` (pattern: `testASelfReplyRendersLikeItsThreadComment`):
```php
public function testAPublishedReplyRendersLikeItsThreadComment(): void
{
    self::assertEquals($node->comment(), $replies->buildPublishedReply($post, self::POST_ADDRESS));
}

public function testAPublishedReplyNamesTheEntryAuthorByTheEntrysPostOnly(): void
{
    // a reply by did:plc:alice; entry post at://did:plc:alice/... → true; at://did:plc:bob/... → false; null → false
}
```

`BlueskyPublishedRepliesTest`, with routes `GET_POSTS = 'GET https://pds.example.test/xrpc/app.bsky.feed.getPosts'` and `GET_PROFILES = 'GET https://public.api.bsky.app/xrpc/app.bsky.actor.getProfiles'`:
```php
public function testAnIndexedReplyIsTheAppViewsView(): void
{
    // getPosts answers the view (displayName 'Alice (AppView)')
    self::assertSame('Alice (AppView)', $published->findComment($sent, null)?->author->name);
    self::assertNotContains(self::GET_PROFILES, $this->routesAsked());
    self::assertStringContainsString('uris=' . rawurlencode(self::REPLY_URI), <the getPosts request URL>);
}

public function testAReplyTheAppViewHasNotIndexedRendersFromItsRecordAndTheProfile(): void
{
    // getPosts {"posts":[]}; getProfiles {"profiles":[{did:'did:plc:alice', handle:'alice.test', displayName:'Alice', avatar:…}]}
    $comment = $published->findComment($sent, 'at://did:plc:alice/app.bsky.feed.post/3own');

    self::assertSame('Alice', $comment?->author->name);
    self::assertSame('@alice.test', $comment?->author->handle);
    self::assertSame('https://cdn.example/a.jpg', $comment?->author->avatarUrl);
    self::assertStringContainsString('<a href="https://x.test"', $comment?->html ?? '');
    self::assertTrue($comment?->byEntryAuthor);
    self::assertSame(self::REPLY_URI, $comment?->post?->address);
    self::assertStringContainsString('actors=' . rawurlencode('did:plc:alice'), <the getProfiles request URL>);
}

#[DataProvider('failedPostReads')]
public function testAFailedPostReadFallsBackToTheRecord(MockResponse $answer): void
{
    // getPosts fails; getProfiles answers
    self::assertSame('Alice', $published->findComment($sent, null)?->author->name);
}

public static function failedPostReads(): iterable
{
    yield 'unreachable' => [new MockResponse('', ['http_code' => Response::HTTP_BAD_GATEWAY])];
    yield 'throttled' => [new MockResponse('', ['http_code' => Response::HTTP_TOO_MANY_REQUESTS])];
}

public function testWithoutThePostOrTheProfileThereIsNoComment(): void
{
    // getPosts {"posts":[]}; getProfiles 502, or {"profiles":[]}
    self::assertNull($published->findComment($sent, null));
}
```

`BlueskyPostWriterTest`:
```php
public function testAReplyInAThreadAnswersItsComment(): void
{
    // getPosts {"posts":[]}, getProfiles answers: the record as sent shows
    $published = $writer->publish($account, $reply->withThread(new EntryThreadModel(self::POST_URI, null)));

    self::assertSame(self::REPLY_URI, $published->address);
    self::assertSame('Alice', $published->comment?->author->name);
    self::assertSame('2026-11-30T10:00:00+00:00', $published->comment?->publishedAt?->format(\DATE_ATOM)); // MockClock
}

public function testAQuoteOrAPostWithoutAThreadIsNeverReadBack(): void
{
    self::assertNotContains(self::GET_POSTS, $this->routesAsked());
    self::assertNotContains(self::GET_PROFILES, $this->routesAsked());
    self::assertNull($published->comment);
}

public function testAResentReplyThatFindsItsPostStillAnswersItsComment(): void
{
    // as testRetryReturnsThePostAlreadyCreated, with a thread: no createRecord, comment set
}
```
Match the existing helpers for route names and the asked-routes accessor (`$this->http->requests` / `routesAsked()`). Build `AppViewClient` the way `BlueskyProfilePicturesTest` builds it.

- [ ] **Step 2: Run the tests and see them fail.** Run `php bin/phpunit tests/Service/Social/Bluesky/Support/UnindexedPostViewTest.php tests/Service/Social/Bluesky/BlueskyThreadRepliesTest.php tests/Service/Social/Bluesky/BlueskyPublishedRepliesTest.php tests/Service/Social/Bluesky/BlueskyPostWriterTest.php`. Expected: FAIL.

- [ ] **Step 3: Implement** the interfaces above. `publish()` keeps building `$uri` as now, then returns `PublishedPostModel`, with `withComment()` only when a thread is set and `findComment()` found one.

- [ ] **Step 4: Run the tests and see them pass.** Run the Step 2 command plus `tests/Service/Social/Bluesky/BlueskyReplyThreadSourceTest.php`. Expected: PASS.

- [ ] **Step 5: Gates.** Run `phpcs`, `phpstan` and `phpmd` on the changed files. Also run a full `composer stan` once here: `ServiceModuleCycleRule` needs the whole tree, and Tasks 1 to 4 are the only ones that add module dependencies. `Bluesky → BlueskyPost` and `Bluesky → Foundation/Clock` already exist. Expected: clean, no cycle reported.

- [ ] **Step 6: Commit**

```bash
git commit -m "feat(#2682): Bluesky answers the published reply as its comment, from its record while the AppView lags"
```

---

### Task 5: The reply endpoint answers the comment

**Files:**
- Modify: `backend/src/Http/CommentsJson.php` (the private `comment()` becomes public. Same name and body.)
- Create: `backend/src/Http/PublishedReplyJson.php`
- Modify: `backend/src/Controller/Api/EntrySocialPostController.php` (`reply()` only)
- Test: `backend/tests/Http/PublishedReplyJsonTest.php`
- Test: `backend/tests/Controller/Api/EntrySocialPostControllerTest.php`

**Interfaces:**
- Consumes: `PublishedPostModel::$comment` (Task 1), with comments built by Tasks 2 and 3.
- Produces:
  - `CommentsJson::comment(EntryCommentModel $comment): array<string, mixed>` (now public).
  - `final readonly class PublishedReplyJson { __construct(private CommentsJson $commentsJson); /** @return array{address: string, url: string|null, comment: array<string, mixed>|null} */ public function from(PublishedPostModel $reply): array }` returns `PublishedPostJson::from($reply)` plus `comment`.
  - The controller injects `private PublishedReplyJson $publishedReplyJson`. `reply()` answers `$this->publishedReplyJson->from($published)` with `Response::HTTP_CREATED`. `quote()` is unchanged.

- [ ] **Step 1: Write the failing tests**

`PublishedReplyJsonTest`:
```php
public function testAReplyWithoutACommentAnswersNull(): void
{
    self::assertSame(['address' => 'a', 'url' => null, 'comment' => null], $json->from(new PublishedPostModel('a', null)));
}

public function testAReplysCommentIsTheShapeTheCommentsEndpointGives(): void
{
    $comment = /* an EntryCommentModel with a CommentPostModel */;
    self::assertSame($commentsJson->comment($comment), $json->from(new PublishedPostModel('a', 'u')->withComment($comment))['comment']);
}
```

`EntrySocialPostControllerTest`:
- `testAReplyIsPublishedOnceWithTheComposersKey`: the payload assertion becomes `address`/`url` as before plus `comment`. Extend that test's STATUSES answer with `created_at`, `content`, `visibility: 'unlisted'` and `account {acct: 'alice', display_name: 'Alice', url: 'https://mastodon.example/@alice', avatar: 'https://mastodon.example/a.png'}`, and assert:
  ```php
  $comment = $this->payload($client)['comment'];
  self::assertSame('Alice', $comment['author']);
  self::assertSame('@alice@mastodon.example', $comment['authorHandle']);
  self::assertSame('https://mastodon.example/@alice', $comment['authorUrl']);
  self::assertSame('https://mastodon.example/a.png', $comment['authorAvatarUrl']);
  self::assertFalse($comment['byEntryAuthor']);
  self::assertSame(0, $comment['depth']);
  self::assertSame(self::REPLY, $comment['post']['address']);
  self::assertTrue($comment['post']['isOwn']);
  self::assertFalse($comment['post']['isLiked']);
  self::assertSame(0, $comment['post']['counts']['likes']);
  ```
- `testRepliesToALemmyPost`: the payload asserts `address`, `url` and `comment` with `author: 'Ada'`, `vote: {address: 'https://lemmy.example/comment/9001', myVote: 1, canReply: true}`, `score: 1`, `post: null`.
- `testAQuoteQuotesThePostWithTheComposersChoices`: add `self::assertSame(['address', 'url'], array_keys($this->payload($client)));`.

- [ ] **Step 2: Run the tests and see them fail.** Run `php bin/phpunit tests/Http/PublishedReplyJsonTest.php tests/Controller/Api/EntrySocialPostControllerTest.php tests/Http/CommentsJsonTest.php`. Expected: FAIL.

- [ ] **Step 3: Implement** the interfaces above.

- [ ] **Step 4: Run the tests and see them pass.** Run the Step 2 command. Expected: PASS. Then scan today's dev log for new errors: `ls -t var/log/dev-*.log | head -1 | xargs tail -n 50 | jq .`.

- [ ] **Step 5: Gates.** Run `phpcs` and `phpstan` on the changed files (ThinControllerRule included) and `phpmd` on the changed `src` files. Expected: clean.

- [ ] **Step 6: Commit**

```bash
git commit -m "feat(#2682): the reply endpoint answers the published reply as a comment"
```

---

### Task 6: The SPA inserts the server's comment, the stand-in only as fallback

**Files:**
- Modify: `frontend/src/app/reader/social/composer/composer-dto.ts` (`PublishedPostDto`)
- Modify: `frontend/src/app/reader/social/composer/composed-post.ts` (`SentPost`)
- Modify: `frontend/src/app/reader/social/composer/composer-lane.ts` (`sentAs`)
- Modify: `frontend/src/app/reader/article/post-actions/article-post-actions.service.ts` (`reply`)
- Modify: `frontend/src/app/reader/article/post-actions/sent-comment.ts` (doc line only: the stand-in for a reply the network did not show yet)
- Test: `frontend/src/app/reader/social/composer/composer-lanes.spec.ts`
- Test: `frontend/src/app/reader/article/post-actions/article-post-actions.service.spec.ts`
- Every spec that types a `SentPost` literal without a cast gets `comment: null` (`article-post-actions.service.spec.ts`'s `sent`, and any `tsc` names).

**Interfaces:**
- Consumes: the reply JSON from Task 5.
- Produces:
  - `PublishedPostDto` gains `/** A reply's answer only: the reply as the comments panel shows it; null until the network shows it. */ comment?: EntryCommentDto | null;`. Update the doc to name the reply answer.
  - `SentPost` gains `comment: EntryCommentDto | null`, which is null for every kind but a reply the network showed.
  - `sentAs()` sets `comment: published.comment ?? null`.
  - `ArticlePostActions.reply()` inserts `sent.comment ?? sentComment(sent, new Date())`.

- [ ] **Step 1: Write the failing tests**

`composer-lanes.spec.ts` (next to the existing send tests):
```ts
it("carries the reply's comment the server answered", () => {
  const comment = anEntryComment({ author: 'Alice' });
  api.send.mockReturnValue(of({ address: 'https://x/9', url: null, comment }));
  let sent: SentPost | undefined;

  replyLane().send(DRAFT, 'Hi').subscribe((post) => (sent = post));

  expect(sent?.comment).toBe(comment);
});

it('carries no comment when the answer has none', () => {
  api.send.mockReturnValue(of({ address: 'https://x/9', url: null }));
  // …
  expect(sent?.comment).toBeNull();
});
```
Use the spec's existing reply-lane builder and context helpers.

`article-post-actions.service.spec.ts`:
```ts
it("shows the server's comment for the reply when the answer carries one", () => {
  const comment = anEntryComment({ author: 'Alice', authorAvatarUrl: 'https://x/a.png' });
  composed = of([{ ...sent, comment }]);

  actions.reply(item, 'mastodon', ADDRESS);

  expect(comments.insertReply).toHaveBeenCalledWith(item, ADDRESS, comment);
});

it('falls back to the stand-in when the network has not shown the reply yet', () => {
  actions.reply(item, 'mastodon', null); // sent.comment is null

  expect(comments.insertReply).toHaveBeenCalledWith(item, null, expect.objectContaining({ author: null, authorHandle: '@a' }));
});
```

- [ ] **Step 2: Run the specs and see them fail**

Run (repo root): `docker compose exec -T frontend npx jest src/app/reader/social/composer/composer-lanes.spec.ts src/app/reader/article/post-actions/article-post-actions.service.spec.ts`
Expected: FAIL.

- [ ] **Step 3: Implement** the interfaces above.

- [ ] **Step 4: Run the specs and the type check, and see them pass**

Run: the Step 2 command plus `src/app/reader/article/post-actions/sent-comment.spec.ts src/app/reader/social/composer/composer-dialog.component.spec.ts src/app/reader/social/composer/post-sent-dialog.component.spec.ts`, then `docker compose exec -T frontend npx tsc -p tsconfig.spec.json --noEmit`.
Expected: PASS and no type errors. Fix every `SentPost` literal `tsc` names by adding `comment: null`.

- [ ] **Step 5: Commit**

```bash
git commit -m "feat(#2682): the panel shows the reply the server answered, the stand-in only as fallback"
```

---

## Open risks

- **Mastodon `private`/`direct` replies.** The comments endpoint hides statuses that are not `public`/`unlisted` (`MastodonReplyThread::isShown`). The published comment is still answered and shown, as the stand-in is today, but it disappears on reload. This is unchanged behaviour, but it is now a "real-looking" comment.
- **Server `depth` is 0.** A client must place the reply under its parent itself. The SPA does (`withReply`), and an iOS client has to do the same, exactly as with the stand-in.
- **Bluesky AppView lag** is covered by the assembled view (Task 4). What it gets wrong:
  - `publishedAt` is the writer's clock, not the record's own `createdAt`: milliseconds off on a first send, the resend time on a resend that found its post.
  - `canReply`/`canQuote` read true even under a thread or post gate.
  - `comment` stays null only when the public AppView's `getProfiles` also fails or is throttled.
  - The read uses the public AppView, not the user's session. That is deliberate: it reuses `AppViewClient::profiles`, the existing client method.
- **`OwnReplies` identity match.** If the account identity and the network's author identity ever differ in form, `isOwn` comes out false. The comments endpoint does the same after reload, so the two at least agree.
- **Up to two more Bluesky calls per reply**: one getPosts on the user's session, plus one public getProfiles while the AppView lags. A resend that found its post also builds the record's facets once, which can mean mention lookups.
