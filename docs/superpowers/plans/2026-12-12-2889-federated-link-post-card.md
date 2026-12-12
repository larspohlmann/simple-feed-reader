# #2889 Federated Link Post Card Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A post whose shared link is its own address (a federated link post) gets the card of the page its ActivityPub object links to.

**Architecture:** The share plan marks *self-links* (a shared link equal to the entry's guid or url). A network card is never filed under one, so the post waits in the existing `link_cards` queue. There `ShareTargetReader` asks a new `FederatedLinkSourceInterface` for the object's `Link` attachment and reads that page's card; without one it reads the self-link as a page, as today.

**Tech Stack:** PHP 8.5, Symfony 8.1, PHPUnit 12, `GuardedApiClient`.

**Spec:** `docs/superpowers/specs/2026-12-12-2889-federated-link-post-card-design.md`

## Global Constraints

- Host-agnostic: no host names, no Lemmy-specific code.
- No fetch on the request path or during the timeline store; only inside the link-card queue.
- No backfill of stored entries.
- Accept header, verbatim: `application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"`.
- CLAUDE.md house rules (names, `final readonly`, role folders, no comments unless needed, PHPMD-clean touched files).
- Gate cadence per task: the touched tests plus `composer cs` / `composer stan` on changed files. No full legs.
- Foreground commands only; no background shells or `sleep`/`until` loops.

## Review Focus

1. A self-link carrying trackers (`?utm_source=…`) still counts as the self-link — Task 1 test.
2. A post with a self-link AND another link: the network card goes to the other link, the self-link still waits — Task 1 DB test.
3. A stored shared link for the self-link URL (the old Lemmy card) is never reused for it — Task 1 `ReusableShareUrls` test.
4. An object whose first attachment is an `Image`, or whose `href` is relative / `javascript:` — skipped, next `Link` or none — Task 2 test.
5. The object answers HTML, 404, or a fetch error — falls back to reading the self-link as a page — Task 2 (null) + Task 3 test.

---

### Task 1: Self-links in the share plan

**Files:**
- Modify: `backend/src/Service/Social/Share/Model/ShareFetchPlanModel.php`
- Modify: `backend/src/Service/Social/Share/Support/ShareTargets.php`
- Modify: `backend/src/Service/Content/LinkCard/Support/ReusableShareUrls.php`
- Modify: `backend/src/Service/Social/Completion/Support/PostedLinkCard.php`
- Test: `backend/tests/Service/Social/Share/Support/ShareTargetsTest.php`, `backend/tests/Service/Content/LinkCard/Support/ReusableShareUrlsTest.php`, `backend/tests/Service/Social/Completion/ShareEnrichmentQueueTest.php`, a `ShareFetchPlanModel` test next to existing model tests (create `backend/tests/Service/Social/Share/Model/ShareFetchPlanModelTest.php` if none exists)

**Interfaces:**
- Produces: `ShareFetchPlanModel::__construct(array $urls, array $postedForms = [], array $known = [], array $selfLinks = [])`, `public array $selfLinks` (`list<string>`, tracking-free, a subset of `$urls`, in post order). `fetches()` adds `count($selfLinks)` (each self-link costs an object read and a page read). `withoutChecks()` and `withKnown()` keep `selfLinks`; `withKnown()` never makes a self-link known.

- [ ] **Step 1: Write the failing tests**

`ShareTargetsTest`:
- `testAPostLinkToItsOwnAddressIsASelfLink`: entry guid `https://lemmy.example/post/1`, url `https://lemmy.example/post/1`, derived headline, body `<p><strong>Title</strong></p><p><a href="https://lemmy.example/post/1">https://lemmy.example/post/1</a></p>` → `buildPlan($entry, [])->urls === ['https://lemmy.example/post/1']` and `->selfLinks === ['https://lemmy.example/post/1']`.
- `testALinkToTheGuidAloneIsASelfLink`: guid `https://a.example/objects/9`, url `https://a.example/@x/9`, body links the guid → `selfLinks === ['https://a.example/objects/9']`.
- `testATrackedSelfLinkIsStillASelfLink`: body links `https://lemmy.example/post/1?utm_source=mastodon` → `selfLinks === ['https://lemmy.example/post/1']`.
- `testOtherLinksAreNoSelfLinks`: body links the self-link and `https://b.example/2` → `urls` both, `selfLinks` only the self-link.
- `testATitledShareHasNoSelfLinks`: existing `titledShare()` → `selfLinks === []`.

`ShareFetchPlanModelTest`:
- `testASelfLinkCostsTwoFetches`: `new ShareFetchPlanModel(['https://s.example/1', 'https://b.example/2'], [], [], ['https://s.example/1'])` → `fetches() === 3`.
- `testWithKnownNeverMakesASelfLinkKnown`: `withKnown(['https://s.example/1' => <SharedLink>])` → `known === []`, `selfLinks` unchanged.

`ReusableShareUrlsTest`:
- `testASelfLinkIsNeverReused`: plan urls `[self, other]`, selfLinks `[self]` → `filterUrls() === [other]`.

`ShareEnrichmentQueueTest` (DbTestCase, beside `testAMastodonCardCardsItsLinkWithoutAPageFetch`):
- `testANetworkCardForTheSelfLinkIsNotTakenAndThePostWaitsForItsPage`: a Mastodon-style entry whose guid/url is `https://lemmy.example/post/1` and whose body only links it, known card with url `https://lemmy.example/post/1` → `storedCards()` empty, `queuedKinds()` is `[ShareEnrichmentKind::LinkCards]`.
- `testANetworkCardGoesToTheOtherLinkWhileTheSelfLinkWaits`: body links the self-link first and `https://b.example/2`, card url `https://b.example/2` → stored card url `https://b.example/2`, and `LinkCards` is queued.

- [ ] **Step 2: Run them, expect FAIL** (`selfLinks` undefined / card stored under the self-link)

Run: `php bin/phpunit --filter 'ShareTargetsTest|ShareFetchPlanModelTest|ReusableShareUrlsTest|ShareEnrichmentQueueTest'`

- [ ] **Step 3: Implement**

- `ShareTargets::buildPlan`: for a post, `selfLinks` = the planned urls equal to `TrackingFreeUrl::stripTracking()` of the entry's guid or (non-null) url. Titled shares: `[]`.
- `ReusableShareUrls::filterUrls`: also drops `$plan->selfLinks`.
- `PostedLinkCard::resolveCard`: work on the plan's urls without its self-links; a card whose url is a self-link is not kept as is; no remaining target → `null`.

- [ ] **Step 4: Run the tests, expect PASS**, plus `composer cs` and `vendor/bin/phpstan analyse <changed files>`.

- [ ] **Step 5: Commit** `fix(#2889): mark a post's links to its own address as self-links`

---

### Task 2: ActivityPub link source

**Files:**
- Create: `backend/src/Service/Content/LinkCard/FederatedLinkSource/FederatedLinkSourceInterface.php`
- Create: `backend/src/Service/Content/LinkCard/FederatedLinkSource/ActivityPubLinkSource.php`
- Create: `backend/src/Service/Content/LinkCard/Support/ActivityPubLink.php`
- Test: `backend/tests/Service/Content/LinkCard/FederatedLinkSource/ActivityPubLinkSourceTest.php`, `backend/tests/Service/Content/LinkCard/Support/ActivityPubLinkTest.php`
- Create: `backend/tests/Support/StubFederatedLinkSource.php` (for Task 3)

**Interfaces:**
- Produces: `FederatedLinkSourceInterface::findLinkedUrl(string $objectUrl): ?string` — the page the federated object at `$objectUrl` links to; `null` when the address answers no object, the object names no link, or the fetch fails.
- Produces: `ActivityPubLink::parseLinkedUrl(array $object): ?string` (static) — the `href` of the first `attachment` entry whose `type` is `Link` and whose `href` is an absolute http(s) URL no longer than `LinkCardContent::URL_MAX`; `attachment` may be a single object instead of a list.
- Produces: `StubFederatedLinkSource(array $linkedUrlsByObject = [])` implementing the interface, recording `askedUrls(): list<string>`.

- [ ] **Step 1: Write the failing tests**

`ActivityPubLinkTest`:
- `testTheFirstLinkAttachmentIsTheLinkedPage`: `['type' => 'Page', 'attachment' => [['type' => 'Link', 'href' => 'https://github.com/a/b']]]` → `'https://github.com/a/b'`.
- `testANonLinkAttachmentIsSkipped`: `[['type' => 'Image', 'url' => 'https://i.example/1.png'], ['type' => 'Link', 'href' => 'https://b.example/2']]` → `'https://b.example/2'`.
- `testASingleAttachmentObjectCounts`: `'attachment' => ['type' => 'Link', 'href' => 'https://b.example/2']` → that href.
- data provider `testNoUsableLinkIsNull`: no attachment; `href` `/relative`; `href` `javascript:alert(1)`; `href` not a string; `type` `Document` → `null`.

`ActivityPubLinkSourceTest` (build `GuardedApiClient` as `GuardedTranscriptSourceTest` does, with `MockHttpClient`):
- `testAsksForTheObjectAsActivityPub`: the recorded request's `Accept` header equals the Global Constraints value, method GET, url the object url; answer `{"type":"Page","attachment":[{"type":"Link","href":"https://github.com/a/b"}]}` with `Content-Type: application/activity+json` → `'https://github.com/a/b'`.
- data provider `testAnUnusableAnswerIsNull`: 404; 200 with HTML body; 200 with `[]`; a transport error → `null`.

- [ ] **Step 2: Run, expect FAIL** (classes missing). `php bin/phpunit --filter 'ActivityPubLink'`

- [ ] **Step 3: Implement** `ActivityPubLinkSource` (`final readonly`, constructor `GuardedApiClient $api`): `sendWithin(ApiRequestModel::get($url, ['Accept' => …]), new ApiBudgetModel(…standard timeout…, ResponseSizeLimit::Api))`; `FetchException` (and subclasses), non-success status, or a body that is not a JSON object → `null`; else `ActivityPubLink::parseLinkedUrl()`. Check the container autowires it as the interface's only implementation (`bin/console debug:container FederatedLinkSourceInterface`).

- [ ] **Step 4: Run, expect PASS**, plus cs/stan on the new files.

- [ ] **Step 5: Commit** `feat(#2889): read the page a federated object links to`

---

### Task 3: Read a self-link through its object

**Files:**
- Modify: `backend/src/Service/Content/LinkCard/ShareTargetReader.php`
- Modify: test wiring that constructs `ShareTargetReader` (`tests/Support/ShareLinkCardsWiring.php` and any other `new ShareTargetReader(` in `tests/`)
- Test: `backend/tests/Service/Content/LinkCard/ShareTargetReaderTest.php`, `backend/tests/Service/Content/LinkCard/ShareLinkCardsTest.php`

**Interfaces:**
- Consumes: `ShareFetchPlanModel::$selfLinks` (Task 1), `FederatedLinkSourceInterface`, `StubFederatedLinkSource` (Task 2).
- Produces: `ShareTargetReader::__construct(PageCardReaderInterface $pageCards, QuotedPostSourceInterface $quotedPosts, PostedUrlCheck $postedUrls, FederatedLinkSourceInterface $federatedLinks, LoggerInterface $logger)`.

- [ ] **Step 1: Write the failing tests**

`ShareTargetReaderTest`:
- `testASelfLinkIsCardedByThePageItsObjectLinksTo`: stub maps `https://lemmy.example/post/1` → `https://github.com/a/b`; plan `new ShareFetchPlanModel(['https://lemmy.example/post/1'], [], [], ['https://lemmy.example/post/1'])` → page reads `['https://github.com/a/b']`, the one page card's `card->url === 'https://github.com/a/b'`.
- `testASelfLinkWhoseObjectNamesNoLinkIsReadAsAPage`: empty stub → page reads `['https://lemmy.example/post/1']`.
- `testAnOrdinaryLinkNeverAsksForAnObject`: plan `[self::PAGE]`, no self-links → `askedUrls() === []`.

`ShareLinkCardsTest`:
- `testAFederatedLinkPostIsCardedAndKeyedByTheLinkedPage`: queued post (guid and url `https://lemmy.example/post/1`, body only links it), wiring with a stub mapping it to `https://github.com/a/b` → `cardTitles($post) === ['Card for https://github.com/a/b']`, and the post's `getLocation()->getArticleHash()` equals the stored `shared_link.url_hash` of `https://github.com/a/b`.

- [ ] **Step 2: Run, expect FAIL.** `php bin/phpunit --filter 'ShareTargetReaderTest|ShareLinkCardsTest'`

- [ ] **Step 3: Implement** in `resolvePageCard`: a URL in `$plan->selfLinks` reads `$this->pageCards->read($linked)` when `findLinkedUrl()` names a page, else `read($url)`. Wire the stub through `ShareLinkCardsWiring` (default: an empty stub, so other tests are unchanged).

- [ ] **Step 4: Run, expect PASS**, plus cs/stan on changed files, plus `php bin/phpunit tests/Service/Content/LinkCard tests/Service/Social`.

- [ ] **Step 5: Commit** `fix(#2889): card a federated link post by the page it links to`
