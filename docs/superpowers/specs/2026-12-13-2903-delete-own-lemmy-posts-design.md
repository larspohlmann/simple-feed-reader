# Delete your own Lemmy posts and comments (#2903)

## Intent

Parity with Bluesky and Mastodon. A reader who wrote a Lemmy post or comment can delete it from the reader, the
same way they delete their own Bluesky or Mastodon post or reply. Lemmy deletion was left out of #2218 on purpose;
the Lemmy deleter (`LemmyPostWriter::delete`) and the three own-id methods of `LemmyPostAddressRule` are stubs that
refuse.

## Goals

- **Own Lemmy post:** the Delete action shows on a Lemmy post the reader's connected Lemmy account wrote, wherever
  the Delete for an own Bluesky/Mastodon post shows (list rows, magazine cards, article). Confirming deletes it on
  Lemmy, then removes every stored copy here (`LocalPostRemoval`), as for the other networks.
- **Own Lemmy comment:** the Delete in the comment byline shows on a Lemmy comment the reader's account wrote.
  Confirming deletes it on Lemmy and drops the cached thread, so the reloaded thread no longer shows it (Lemmy
  threads already skip `deleted` comments).

## Non-goals

- Restoring a deleted post or comment (Lemmy's delete is reversible; the reader offers no undo, as for the others).
- Editing Lemmy posts or comments.
- Removing as a moderator (`post/remove`, `comment/remove`): only the reader's own writing.

## Anti-goals

- Likes, reposts or like counts appearing on Lemmy entries. `LemmyPostAddressRule::findPost()` stays `null`;
  that `null` is what keeps the like/repost machinery off Lemmy.
- Any change in how Bluesky and Mastodon deletion behaves.

## Approaches

1. **Lemmy as a regular social post** (`findPost()` returns the Lemmy post, entries get the `social` block). Every
   Delete button would work at once, but likes, reposts and counts key on the same switch and would each need a
   Lemmy opt-out. Wide and easy to get subtly wrong.
2. **Lemmy's own "yours" flag, shared delete path.** Ownership is worked out in Lemmy's own lane (the Lemmy row and
   Lemmy comments); deletion goes through the existing endpoints, confirm dialog and local cleanup, with Lemmy
   filling its stubbed slots. **Picked by Lars.**
3. **Separate Lemmy delete endpoints.** Would copy the confirm, removal and cache logic that already works. Dropped.

## Design (approach 2)

**Ownership.** A Lemmy author is the same person as the reader's account when `LemmyAuthor::identity(name, actor_id)`
of the creator equals the account's identity (the form `LemmyVerifier` stores).

- *Post:* `EntryListRowLemmy` gains `isOwn`, set in `ConnectedAccountStates::buildLemmyRow` from the entry's author
  against the user's Lemmy accounts; `EntryJson`'s `lemmy` block carries it. The frontend's Delete-post visibility
  reads `entry.social?.isOwn || entry.lemmy?.isOwn`.
- *Comment:* Lemmy comments carry an own flag next to their existing vote data (`CommentVoteModel` /
  `EntryCommentVoteDto`, which already holds the comment's address). `LemmyCommentsSource` marks it from the
  creator against the user's Lemmy accounts. `canDelete` in `entry-comments.component.ts` gets a Lemmy arm, and
  `deleteReply` sends `'lemmy'` and the vote's address when the entry has no likeable `social` block.

**Deletion.**
- *Post:* `DELETE /api/entries/{id}/post` → `OwnPostDeletion`. Today it starts from `requirePost()` (`findPost`), which
  is `null` for Lemmy; it gets a Lemmy way in from the entry's Lemmy post address (the discussion post), without
  making `findPost` non-null. `LemmyPostAddressRule::requireOwnPostId` resolves the post on the account's home
  instance (`LemmyPosts::resolveHomePostId`). Lemmy posts have no self-thread, so the reply list is empty.
- *Comment:* `DELETE /api/entries/{id}/comments/reply` → `OwnReplyDeletion`. `requireReply()` also starts from
  `requirePost()`; for Lemmy it starts from the discussion post (`requireRespondablePost` is the existing
  precedent). `LemmyPostResolver` already finds the comment on the home instance with its author identity.
- *Network call:* `LemmyPostWriter::delete` calls `POST /api/v3/post/delete` or `POST /api/v3/comment/delete` with
  `deleted: true`. A gone post or comment maps to `PostDeletion::AlreadyGone` (`LemmyApiClient` already maps
  `couldnt_find_*`/`deleted` to `SocialPostNotFoundException`).

**Calls I made (Lars, check these):**
- **The deleter must tell a post from a comment.** `PostDeleterInterface::delete(account, string $postId)` takes one
  id, and a Lemmy `SocialPostModel` carries the *post* id plus a separate `commentId`; passing `postId` for a reply
  would delete the post the comment sits under. The Lemmy id handed to the deleter names its kind (a small Lemmy
  value parsed back in the deleter, e.g. `comment:456` / `post:123`), so the shared interface stays unchanged.
  A test pins that deleting a comment never calls `post/delete`.
- `requireOwnReplyGuids` returns `[]` for Lemmy: no Lemmy feed stores comments as entries.
- No new user-facing text beyond what the existing confirm dialog says; it already names the network-neutral action.

## Framework check

**Installed:** the existing tagged-locator strategies (`app.social_post_deleter`, `app.social_post_address_rule`)
and `PatientApiClient` over Symfony HttpClient; using them, no new mechanism.
**Not installed:** a Lemmy client library — none maintained for PHP; the module's own `LemmyAccountApi` already
covers the two endpoints. Nothing else applies.

## Left to the builder

- Exactly where the Lemmy way into `OwnPostDeletion`/`OwnReplyDeletion` lives (a rule method or a branch on the
  entry's canonical item kind), within the house rules.
- Whether the comment's own flag sits on the vote model or the comment model, whichever keeps the Lemmy comment
  shape in one place.
- Cache keys: the Lemmy comments audience already varies by acting account; confirm the own flag can't leak
  between users.
