# #2889 A federated link post's card shows and opens the page it links to

## Intent

A Lemmy link post that reaches Lars through a Mastodon timeline is a status whose only link is the post itself
(`https://lemmy.ml/post/56481880`). Mastodon's preview card for that link copies the Lemmy page, which copies the
linked page: the card looks like GitHub but opens the Lemmy post, and the home-instance rewrite turns that into an
empty lemmy.world search (Strato entry 1803718). The page the post shares is only in its ActivityPub object: a `Page`
with `attachment: [{type: Link, href: …}]`. The card must show and open that page.

## Decided by Lars

- Fix the card from the ActivityPub object (fix 1 of two offered). The home-instance search rewrite stays as it is.
- No backfill: stored entries keep their cards.
- Work autonomously; implement subagent-driven.

## Goals

- **Self-link.** A link a post shares whose tracking-free form equals the entry's own guid or url is the post's
  *self-link*. Host-agnostic: any server that federates a link post as an object with a `Link` attachment.
- **No network card for a self-link.** `PostedLinkCard::resolveCard` never files a network card under a self-link. A
  post whose only target is a self-link gets no card at settle and waits for a page fetch (`link_cards` row); a post
  with other links files the card under them, and its self-link still waits.
- **The plan names self-links.** `ShareFetchPlanModel` carries the self-links among its urls; each costs two fetches
  (object + page). `ReusableShareUrls` never offers a self-link for a stored shared link, so the old card's shared
  link is never reused for it.
- **Reading a self-link.** `ShareTargetReader` asks a new `FederatedLinkSourceInterface` for the object's link: one
  GET of the self-link with `Accept: application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"`
  through `GuardedApiClient` (SSRF guard, size limit, no redirects). The first `attachment` entry of type `Link` with
  an absolute http(s) `href` is the linked page. That page's card (`PageCardReaderInterface::read`) becomes the
  entry's card, under the linked URL, so `EntryLinks::keyPost` keys the post by the article it shares.
- **Fallback.** No object, no JSON, no such attachment, or a failed fetch: the self-link is read as a page, as every
  link is today.

## Non-goals

- The home-instance rewrite of Lemmy post links (fix 2).
- Repairing stored entries.
- Following the object's `url`, `inReplyTo` or a `Note`'s links.

## Anti-goals

- No host lists, no Lemmy-specific code: a Lemmy API call (`/api/v3/post?id=`) would only cover Lemmy.
- No fetch on the request path or during the timeline store: the fetch runs in the existing link-card queue.

## Approaches

1. **ActivityPub object in the link-card queue (picked).** Reuses the queue, its budget and its fallback; generic.
2. **Lemmy API lookup.** Exact for Lemmy, useless for any other server that federates link posts.
3. **Fetch the object while the timeline page is stored.** Puts one remote call per such status in the refresh run,
   with no budget; the queue already exists for this.

## Framework check

**Installed:** Symfony HttpClient through the project's `GuardedApiClient` (SSRF guard, failover, size limit), used
as `GuardedTranscriptSource` uses it; `symfony/serializer` is not needed to read one array field.
**Not installed:** an ActivityPub library (e.g. `landrok/activitypub`) does not fit because we read one field of one
object; a dependency to keep current for that is not worth it.

## Left to the builder

Names, where the self-link test lives (`Social/Share/Support`), the exact Accept value's tests, budget wiring.
