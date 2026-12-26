# Architecture: client contract and native-client readiness

This document records the **cross-cutting constraints that govern how any client
talks to the backend** — the Angular SPA today, and a **native Swift iOS app**
that is planned but not yet built. It is not a component-by-component tour of the
system; for the OAuth flow see [oauth-sign-in.md](oauth-sign-in.md), for the
local stack see [local-docker.md](local-docker.md), and for the whole design see
the [design spec](superpowers/specs/2026-07-21-simple-feed-reader-design.md).

Its job is to make one decision durable: **keep a native iOS client viable**, and
say precisely what that costs and what it forbids.

**The SPA today, in brief.** The client that exists now lives in `frontend/` (see
[../frontend/README.md](../frontend/README.md)): Angular 22 with standalone
components and signals, bespoke SCSS over Angular CDK, and CSS-custom-property
theming (Graphite, in light/dark/system). It honours the contract below — its
transport is the bearer JWT, attached by a functional HTTP interceptor and
cleared on `401` — and its **sole credentialed call** is the OAuth code→token
exchange (§4.1). Every other request is a plain bearer call, which is exactly what
keeps the native-client door open.

---

## 1. The standing constraint

> **Keep the option of a native Swift iOS app open in all future development.**

Concretely: when a new feature or endpoint is designed, prefer patterns a client
with **no browser** can use — JSON in and out, bearer-token auth, stateless
requests. Anything that only works in a browser is flagged at design time and
given a native-friendly alternative before it lands.

This is a guardrail, not a mandate to build the app now. The point is that the
door stays open **by default**, so that adding the iOS client later is additive
work — new endpoints — and never a retrofit of decisions baked in early.

## 2. Why this is an architecture concern and not a later detail

The decisions that decide native viability are the **auth and transport**
decisions, and those are the expensive ones to reverse. If the access token had
been delivered as an httpOnly cookie the SPA never sees, a native app could not
hold it without reimplementing a cookie jar the server controls — and by the time
that is discovered, every endpoint, every test, and the SPA all assume it. The
same is true of server-side sessions, CSRF tokens, and HTML responses.

So the check has to happen when an endpoint is designed, not when the iOS project
starts. Section 6 is that check as a short list.

## 3. What is already native-ready — the invariants to preserve

An audit of the current backend (2026-07-22) found the foundation is native-ready.
These are **load-bearing invariants: do not regress them.**

| Invariant | Where | Why it matters for native |
|---|---|---|
| Access token is returned in the **JSON body** and read back from the **`Authorization: Bearer`** header — never an httpOnly auth cookie | `json_login` in `config/packages/security.yaml` uses Lexik's default success handler; no `set_cookies` / `token_extractors` override in `config/packages/lexik_jwt_authentication.yaml` | A native app posts credentials and attaches the bearer header. This is *the* decision that would otherwise close the door. |
| Firewalls are **`stateless: true`**; `framework.session` is enabled but nothing reads or writes it, so no `SESSION` cookie is issued in practice | `security.yaml` firewalls; `OAuthStateStore` stores flow state in a filesystem cache pool, not the session | No hidden server-side session state a client must carry. |
| **No CSRF token** is required on the JSON API | `framework.csrf_protection` is not set; `json_login` leaves `enable_csrf` off | Nothing expects a browser-supplied CSRF token. |
| **ALTCHA is algorithmic** sha256 proof-of-work over JSON — no browser widget is required server-side | `App\Service\Identity\Auth\AltchaService`; required only on `POST /api/auth/register` and `POST /api/auth/password-reset-request` | A native client computes the proof with CryptoKit; the widget is a web convenience, not a protocol requirement. |
| Errors are **`application/problem+json` regardless of `Accept`**; no `text/html` fallback | `App\Http\Problem\ProblemCatalog` (one mapping for every error path), used by `App\EventListener\ApiExceptionListener`, `JwtFailureResponseListener` and `App\Security\LoginFailureHandler` | A native client parses one content type for every outcome. |
| **No `Origin` / `Referer` / `Sec-Fetch-*` gating** on the API | none present: `App\EventListener\CorsListener` reads `Origin` only to choose the CORS response headers, and rejects no request | Requests are not rejected for lacking browser-set headers. |
| Request bodies write `/` as **`\/`** — standard JSON escaping, which the backend's `json_decode` reads unchanged | `escapeJsonSlashesInterceptor` in `frontend/src/app/core/http/` | The production host's content filter drops any body holding a raw `https://bsky.app/…`-style URL and misses the escaped form (#1638). Swift's `JSONEncoder` escapes slashes by default — a native client must not opt into `.withoutEscapingSlashes`. |

**The one-line rule for reviewers:** if a change moves the access token into a
cookie, adds a session dependency, adds a CSRF-token requirement, or makes an
endpoint answer `text/html`, it has closed the door — stop and reconsider.

## 4. What is web-coupled today — additive work before an iOS client

Two areas assume a browser. Neither is lock-in: the fix in each case is **new
endpoints or config alongside the existing ones**, not a rewrite. Email/password
bearer login already works for a native client with nothing added, so neither of
these is on the critical path for a first native release.

### 4.1 The OAuth handoff is browser/SPA-only

The Google/Apple flow (custom OIDC in `src/Service/Identity/OAuth/`, see
[oauth-sign-in.md](oauth-sign-in.md)) is bound to a browser in three ways:

- a **fixed web `redirect_uri`** built from `APP_BACKEND_URL`, one per provider;
- the flow `state` is **bound to a `__Host-oauth_flow` browser cookie**; and
- it finishes by **redirecting to `APP_FRONTEND_URL/auth/callback`** with a
  one-time code that the SPA exchanges as a **credentialed** cross-origin request.

A native `ASWebAuthenticationSession` returns to a custom scheme or universal
link, not to `APP_FRONTEND_URL`, and has no cookie jar the backend controls. So
the native OAuth path will need **its own endpoints** — an app-supplied redirect
plus PKCE-only binding, without the flow cookie.

The groundwork is already there: **PKCE (S256) is implemented and mandatory**
(`AbstractOidcProvider`), which is the hard cryptographic part of a native OAuth
flow. What is missing is only the browser-free binding and redirect, which is
additive.

### 4.2 Email links point at the web frontend

Verify-email, password-reset, and approval links are all web URLs on the public
base URL — the admin's setting, else `APP_FRONTEND_URL`
(`App\Service\Outbound\Mail\AccountMailer\AccountMailer`, through
`App\Service\Operations\Settings\PublicBaseUrl\PublicBaseUrlInterface`). The **tokens themselves
are generic**; only the URL base is web. Native reuse means universal links /
associated domains, or a configurable deep-link base — again additive, and it does
not change how the tokens are minted or verified.

## 5. Watch item at scale (not native-specific)

The anonymous endpoints' rate limiters — `registration`, `password_reset_request`,
`oauth_start`, `passkey_challenge`, `setup` and `client_errors` — are keyed
**purely on client IP** (`config/packages/rate_limiter.yaml`,
`RateLimitGuard::enforceForClient()`), and `framework.trusted_proxies` keeps its
default, the `SYMFONY_TRUSTED_PROXIES` env var, which no committed env file sets,
so `getClientIp()` returns `REMOTE_ADDR`. Behind carrier-grade NAT, many mobile
users collapse into one bucket and share a single allowance: 5 per 15 minutes
for registration, password reset and setup, 20 for an OAuth start, 30 for a
passkey challenge, and 30 per minute for client error reports. This hurts web users
behind a corporate NAT too; native mobile populations just make it more visible.
The fix — account-keying where feasible, plus setting `SYMFONY_TRUSTED_PROXIES`
behind a known CDN/proxy — is independent of client type and can happen any time. Worth
revisiting before a mobile launch or a CDN-fronted deployment.

## 6. Design-time checklist for new endpoints

Run this against any new client-facing endpoint before it lands. A "no" is not a
veto — it is a prompt to add the native-friendly alternative now, while it is
cheap, or to consciously accept the coupling.

- [ ] **Auth by bearer token?** The endpoint authenticates via
      `Authorization: Bearer`, not a cookie or session.
- [ ] **Stateless?** It reads no server-side session and sets no cookie the client
      must carry.
- [ ] **JSON in, JSON out?** Request and success and error bodies are JSON
      (`application/problem+json` for errors); no `text/html` response and no HTML
      form assumption.
- [ ] **No browser-only inputs?** It does not depend on `Origin` / `Referer` /
      `Sec-Fetch-*`, a CSRF token, or a browser widget.
- [ ] **No redirect-to-web handoff?** It does not hand results back by redirecting
      to a fixed web URL that only the SPA can receive. If a redirect handoff is
      unavoidable (as with OAuth), keep the web version and note that a native
      variant is future additive work.
- [ ] **Any user-facing link is client-agnostic**, or its base URL is
      configurable, so it can resolve to a native deep link later.

If every box is checked, the endpoint serves a native client unchanged.

### Posting a video

`POST /api/social/media/video?width=&height=&durationMs=` (each optional) takes the file as the raw request body, with
no multipart, and the bearer token. It answers `201` with the staged medium, whose `id` goes into the post's `media`
list as `{"id", "altText"}`, and problem+json otherwise. The file may be up to 60,000,000 bytes and is kept for 24
hours. Sending the post passes it on to the network and can take up to 240 s, so give that request a timeout to match.
It passes the checklist above (#3111).

### Media kinds

Every `media` list the API serves (an entry, a quoted post, a comment) holds objects with a `url` and a `kind`;
the other fields are left out when unknown. A native client should decode `kind` leniently and skip a medium whose
kind it does not know, since new kinds are added.

| Field | Meaning |
|---|---|
| `kind: "image"` | A picture. |
| `kind: "video"` | A clip with sound, played on request. |
| `animated: true` | Present only on a GIF, shown looping and silent: a picture (`kind: "image"`, from Bluesky's picker) or a clip (`kind: "video"`, a Mastodon `gifv`). |
| `alt` | The alt text the source gave, when it gave one. |
| `previewImageUrl` | The still shown while the medium does not play: a video's poster or a GIF's first frame. It never by itself makes a medium animated. |

### Adding a feed

Adding a feed takes two requests, so a client can show what it found before anything is subscribed (#2182).

1. `POST /api/feeds/discover` with `{"url": …}` (a bare host gets `https://`) looks the address up and never
   subscribes. It answers `200` with `candidates`, each `{url, title, format, label}`, plus `storedFormat` when
   subscribe must send one. A feed discovery has already read carries its `preview`, the object
   `POST /api/feeds/preview` answers under `feed`. A candidate that cannot be previewed carries `noPreviewReason`:
   `hidden_profile` for a Bluesky profile only logged-in users see, which the user's connected Bluesky account reads,
   or `connect_bluesky_account` for such a profile when the user has no ready Bluesky account (subscribing it then
   answers `422 bluesky_profile_hidden`). An empty list may carry `scrapeFailureReason`. Limited per user
   (`feed_discover`).
2. `POST /api/subscriptions` with the picked candidate's `url`, its `storedFormat` as `format` when it carries one,
   and optional `title` and `tagIds`, answers `201` with the `subscription`. An address that serves no feed is a
   `422` problem of type `not_a_feed`, one whose site did not deliver it is a `502` problem of type
   `feed_unreadable`, one whose site asked us to slow down is a `503` problem of type `feed_throttled`, and a feed the
   user already has is a `409` problem of type `already_subscribed`; this endpoint never answers with candidates. Send
   the address to `/api/feeds/discover` for the feeds it offers.

A candidate without `preview` or `noPreviewReason` is previewed on demand with `POST /api/feeds/preview`, with its
`storedFormat` as `format` when it carries one. Decode `format` and `noPreviewReason` leniently: new values are added.

### Opening any web address

`POST /api/reader/open` with `{"url": …}` (a bare host gets `https://`) answers what to open and fetches nothing, so it
has no limiter of its own. Exactly one of the two fields is set: `{"entryId": 12, "link": null}` when the user
subscribes to a feed carrying that address (the newest copy), else `{"entryId": null, "link": {"url", "readerToken"}}`,
the address signed as entered. Open the entry as any list entry, or load the link as below. A refused address is a
`422` problem with `errors.url`.

`POST /api/reader` with `{"url": …, "token": <readerToken>}` reads the page behind an opened address or a link card. It
is a POST so that the address stays out of the web server's access log; there is no GET. `"for": "offline"` counts the
request against the limit for offline downloads instead of the one for reading; any other value is a `422`. A link card's
token works for every user. The token of an opened address works only for the user who opened it, here and on
`POST /api/reader/summary`: anyone else gets the `404` of a token that does not belong to the URL. The requests named in
this section take a JSON body only; any other content type is a `415`.

`POST /api/entries/story-related` with `{"url": …}` lists the subscribed articles of the Trending stories a link page
belongs to, paged by `limit` and `cursor` in the same body. It is a POST for the same reason. An entry's own list stays
at `GET /api/entries/{id}/story-related`. Likewise `POST /api/social/link-composer` takes the `network`, `url`, `title`,
`quote` and `accountId` of a link to share in its body, and answers what the composer starts from.

An address can carry a private token anywhere, so reading a page writes `opened_page`, a row of that user alone, and
never creates a `shared_link`. Only a link card with exactly that address is refreshed. The AI summary hangs on the
user's row, or on the link card when they have none. Row and summary go 30 days after the server last loaded the page; a
reopen out of the browser's cache does not count. The user's own AI call log keeps its copy of the title, text and
summary until newer runs push it out.

Image requests can still carry part of a page's address: a relative image resolves under it, and one the browser cannot
load goes through `GET /api/image-proxy?url=…`.

The same holds for every store users share: the extractor writes none. The site icon cache is keyed by host and shown
to every user, so only a feed entry's article and a card opened by its exact address may call `rememberIcon()`.

## 7. Where database access lives

Every query lives in `backend/src/Repository/`: DQL, the ORM and DBAL query builders, native SQL and DBAL statements
alike. Services orchestrate. They call repository methods and own the unit of work: `persist`, `remove`, `flush`,
`clear`, `getReference`, `wrapInTransaction`. Decided in #1170.

- **An entity's own repository** (`FeedRepository`, `EntryStateRepository`) holds the queries central to that entity.
- **A concern repository** holds a pipeline that serves one concern or spans entities. It is a flat `final readonly`
  class in `src/Repository/`, named for its concern (`RetentionRepository`, `ReadingHistoryRepository`,
  `RecommendationCallRepository`). It injects `EntityManagerInterface`, or the DBAL `Connection` for raw SQL. It
  returns entities, scalars or small row objects (`TitledEntry`); mapping those into domain values stays in the service.
- **`*Query` names are taken.** `EntryQuery`, `ForYouFeedQuery` and `SavedSearchListQuery` are request value objects.
  A class that runs queries is a `*Repository`, and there is no `Repository/Query/` subdirectory.
- **Composition, not inheritance.** Shared query construction is an injected collaborator (`EntryScopePredicates`,
  `DuplicateCollapseDql`, `NextPosition`, `RowIds`, `EntryProjection`) that builds or runs a query a repository
  hands it, never an abstract base repository. Every repository is `final` (`PersistenceClassesAreFinalRule`).
- **No hidden side effects.** A write method does what its name says. `add()` persists: it neither prunes nor runs a
  whole-EntityManager `flush()` that would commit someone else's pending changes. The service that owns the unit of
  work flushes, as `MailDeliveryHealth::recordFailure()` does for the mail-failure log.
- **The owner comes first.** A user-scoped repository method takes the user, or its id, first; a lookup of owned
  rows by their ids is named `…ForUser` (`getOneForUser(int $userId, int $tagId)`, `findAllByIdsForUser(int $userId,
  array $tagIds)`). The subject a method works on otherwise stays in front
  (`EntryListRowEnricher::enrich($rows, $userId)`). Decided in #1167.
- **`src/Doctrine/`** (DQL functions, SQL walkers, schema listeners, driver middleware) extends the ORM itself and may
  touch the connection.
- **Controllers** follow the same rule and go further: they hold no unit of work either. `ThinControllerRule` and
  `ControllerMutatesNoEntityRule` keep `persist`, `flush`, `remove` and entity mutation in services (#1157).

Enforced by `QueriesLiveInRepositoriesRule` (`backend/tests/PhpStan/`, run by `composer stan`). Outside `src/Repository`
and `src/Doctrine`, no class may call `createQuery`, `createQueryBuilder`, `createNativeQuery`, `getConnection` or
`getRepository`. It
also may not reference the DBAL `Connection`, an ORM or DBAL `QueryBuilder`, `Query` or `NativeQuery`.

## 8. Where shared values live

A value or enum that an entity, an enum or an ORM extension uses lives with them, so persistence — entities, enums
and ORM extensions — never imports a service. Decided in #1182.

- **`App\Entity`** holds what an entity stores, embeds, takes or returns, next to the embeddables: `SealedSecret`,
  `Discussion`, the proxy, mail and Grafana connection values, `InstanceSettingsUpdate`, `RecommendationSettingsValues`,
  and the recommendation defaults as constants on `RecommendationSettings`.
- **`App\Enum`** holds the enums an entity or a repository uses (`FeedStatus`, `ListOrder`, `DigestCadence`,
  `MagazineStyle`, `MailKind`, `RecommendationBatchSize`…). It does not fold into `App\Entity`: several of its enums
  never touch an entity: it also holds the value sets a stored column is limited to when no entity type names them
  (`SupportedLocale`, the locales `User::$locale` may hold, which the request DTO, `translation.yaml` and the signup
  factory all read; `SourceFormat`). Module enums, including ones several `Service/*/*` modules share, stay in the
  module that owns their meaning (`ScrapeFallback`, `SocksReplyCode`, `CatalogImportMode`, `CommentsStatus`,
  `TickDriver`, `RecommendationDriverKind`, `ScrapeFailureReason`, `VisualMediaKind`): `ServiceModuleCycleRule`
  guarantees sharing one closes no cycle, and an enum that returns a Service value (`TickDriver::retryPlan()`)
  could not move below the services anyway (#1169).
- **`App\Doctrine`** holds the persistence plumbing the ORM extensions share: `WordBoundaries`.
- **`App\Dto`** is HTTP input. A controller turns a request DTO into a service value (`$request->toUpdate()`,
  `->toChange()`) or passes a plain field; no domain class imports `App\Dto`.

A repository speaks the domain's values: it may name a Service `Model/`, `Support/` or `Exception/` class
(`SearchTermsModel`, `LikePattern`, `MonthWindowModel`) and the `…Interface` it implements, never a service, a DTO
or a per-call object. `EntryBatchInserter` is the one exception: the restore's bulk insert reads the backup's line
format and hashes each URL itself, 14 times faster than going through the ORM (#1169).

Enforced by `PersistenceKnowsNoServiceRule` (no `App\Service` in `App\Entity`, `App\Enum` or `App\Doctrine`; only
Service values in `App\Repository`) and `DomainKnowsNoHttpRule` (no `App\Http` or `App\Dto` in domain code,
`App\Doctrine` included), both in `backend/tests/PhpStan/` and run by `composer stan`.

## 9. Service modules form no cycle

A `Service/*/*` module is the second directory under `backend/src/Service`, below its group: `Content/Reader` with all
its feature folders (`ArticleExtractor/`, `Paywall/`, `Media/`, …) is one module. Every service belongs to a module, and
the modules depend on each other without a cycle, so each one can be read, tested and moved without the others.
Decided in #1161.

The ten **groups** are for navigation only (#2219). A group is a folder and a namespace segment and carries no rule:
the module stays the unit of every rule below and of §10, no rule orders the groups, and a dependency between two groups
may run either way (`Ingest → Reader` and `LinkCard → Ingest` both cross `Ingestion`/`Content`).

| Group | Modules |
|---|---|
| `Foundation` | Clock, Crypto, Html, Json, Text, Stemming, Url, Sanitize, Ordering, RateLimit, Process, Persistence, CanonicalItem, EntryTrait, UserChanges |
| `Outbound` | Fetch, Proxy, Image, Mail |
| `Sourcing` (finding feeds) | Discovery, Preview, Catalog, FeedDirectory |
| `Ingestion` (feed to entries) | Feed, Parser, Category, Language, Scraper, Ingest, Refresh, Retention |
| `Content` (what an entry shows) | Reader, ReaderAudit, LinkCard, LinkResolution, OpenedPage, Comments, Transcript, Chapter |
| `Library` (the user's own state) | Subscription, SubscriptionHistory, Tag, Label, Rule, Mute, Reading, SavedPosts, SavedListExport, EpubExport, Search, Opml, EntryList |
| `Social` | Social, Publishing, Notification, Completion, Share, BlueskyPost, AuthorHandle, Thread, Bluesky, Mastodon, Lemmy |
| `Curation` | Recommendation, Ai, StoryAi, Trending, YourStream |
| `Identity` | Account, Auth, OAuth, Passkey |
| `Operations` | Admin, Backup, Maintenance, SelfUpdate, Version, Grafana, Logging, ClientError, Settings, Worker, Queue |

A new module goes into the group whose concern it serves. A class loose in a group folder or in the `Service` root, or
below a group not listed in `serviceGroups` (`backend/phpstan.dist.neon`), is rejected (`ServiceRoleRule`'s
`moduleHome`).

A directory below a module can be declared a **sub-module** by adding it, relative to `Service/`, to
`serviceSubModules` in `backend/phpstan.dist.neon` (#1344; today `Curation\Recommendation\Llm` and
`Curation\Recommendation\Scoring`). A
sub-module is a module of its own wherever a rule asks for one: it is its own node in the cycle graph, and a class in
it implementing its parent's interface is another module's implementation (§10). It may depend on its parent; the
reverse closes a cycle, and when a cycle runs through a parent's import of its own sub-module, that import is the one
reported; a cycle between peers is reported where it closes. Each hop of the reported cycle names its first site. The
longest declared directory wins, so a sub-module may declare one of its own. The boundaries below are prefixes, so
they cover a module's sub-modules too.
So `Service/Curation/Recommendation/Llm` holds the LLM engine, which depends on `Recommendation` and `Ai`, while
`Recommendation` never names it: `Recommendation\Llm → Recommendation → Ai`.
`Service/Curation/Recommendation/Scoring` holds the scoring engine the same way
(`Recommendation\Scoring → Recommendation → Ai`); the two sub-modules never name each other.

- **Staged videos are files** (#3111). `Social/Media` keeps images waiting for their post in a cache pool, and videos
  as files beside the pools (`CACHE_DIRECTORY` with `-social-videos`), since a pool loads a whole value into memory.
- **EPUB exports are files too** (#3236). `Library/EpubExport` keeps each user's books, and what is prepared for an
  unfinished one, beside the pools (`-epub-exports`). Files go before their rows, so a storage error leaves something
  that can be deleted again. A prepared part is a file, so `EpubExportSweep` can stop between any two images.
- **A queue is reported by the feature that owns it** (#3236). `Operations/Queue` owns `QueueBacklogSourceInterface`;
  repositories and services implement it, so `QueueDepths` names none of them.
- **What both sides need lives on the lower side.** When a module needs something from a module that depends on it, the
  class moves to the module that owns the concept, or the lower module owns an interface the higher one implements
  (`Recommendation\Engine\RecommendationEngine\RecommendationEngineInterface`, implemented in `Recommendation\Llm`
  and `Recommendation\Scoring`; `Recommendation\Run\ProviderCallHeartbeat\ProviderCallHeartbeatInterface`, which the
  `Recommendation\Llm` transport calls; and `Recommendation\Profile\ProfileRunDistiller\ProfileRunDistillerInterface`,
  implemented by `Recommendation\Llm`'s `LlmProfileRunDistiller`, the only way a profile run reaches the LLM).
- **Kept out on purpose.** `Reader → Search`, `Recommendation → Reader` and `Reading → Recommendation` close no
  cycle, so the cycle rule would not stop them; `ServiceModuleBoundaryRule` forbids them. Reading state, the search
  it needs and mark-read live in `Service/Library/Reading`, and the viewer time zone lives in `Service/Foundation/Clock`.
- **A network's account side is its module** (#2359). `Social/Bluesky`, `Social/Mastodon` and `Social/Lemmy` hold what
  one network's account does, and depend on `Social/Social`, `Social/Publishing`, `Social/Notification` and the other
  lower Social modules (`BlueskyPost`, `Completion`, `Share`), none of which names them. `Social/Publishing` owns what
  a post says and how it goes out (a reply, a quote, a shared link or a post of text alone, all through one
  `publish()`), on top of `Social/Social`, which never names it: deleting a post stays in
  `Social/Social` (`PostDeleterInterface`).
- **A network user's handle is its own leaf** (#2667): rules (`Library/Rule`), the network modules and `src/Http`
  depend on `Social/AuthorHandle`, which names none of them. In `Social/Social` it would close
  `Social → Subscription → Rule`.
- **A rule's action is its own module** (#3219). `Library/Rule` finds the posts a rule matches and owns
  `RuleActionHandlerInterface`; each action implements it in its own module and keeps its own data there, so
  `Library/Rule` names none of them. `Library/Mute` is the first, `Library/Label` the second.
- **A digest source lives with its data** (#3233). `Outbound/Mail` owns `DigestSourceInterface` and turns the ids a
  source returns into the mail; `Library/Search` (saved searches), `Curation/Trending` (followed stories) and
  `Library/Label` (labels set by rules) implement it, so `Outbound/Mail` names none of them. Their `#[AsTaggedItem]`
  priority is the order of the mail. A source also names its part of the mail by a translation key, and
  `Outbound/Mail` deals the places and drops copies.
- **Linking a self-thread's continuations is its own module** (#2658): `Social/Thread` (`ThreadParents`) would close
  `BlueskyPost → Social → Subscription → Completion → BlueskyPost` in `Social/Social`.

Enforced by `ServiceModuleCycleRule` and `ServiceModuleBoundaryRule`, both in `backend/tests/PhpStan/` and run by
`composer stan`. A collector records every `App\Service` name a module's code mentions (imports, class names and
strings, not comments), and the cycle rule fails while any cycle is left, naming the path of each one it reports.

## 10. Class roles

Every class in `backend/src/Service` and `backend/src/Http` has one role, and so does every event listener anywhere in
`backend/src`; its folder and its name say which.
Decided in #1202.

| Folder, inside a module or area | Holds | Contract |
|---|---|---|
| the area root (`Service/Ingestion/Refresh/`) | services | `final readonly`; the constructor takes only collaborators (services, interfaces, `#[Autowire]` configuration); no mutable property |
| `Model/` | domain data (class names end in `Model`) and the module's enums (plain names) | `final readonly` or an enum; takes no service; imports no `Dto/`; never injected |
| `Dto/` | transfer shapes whose form something outside the module dictates (the backup file's lines) | `final readonly`, data only, no domain rule, never named `…Model`; mapped to and from models at the boundary |
| `Factory/` | factories (class names end in `Factory`) | stateless services that build and return an object and never persist it |
| `Pass/` | per-call objects: one run, one import, one page, one tick | built with `new` by a service or a factory, never by the container; may hold collaborators its creator passes in; may be mutable |
| `Support/` | static-only helpers | `final`, a private constructor, static methods only, no state (no static property) |
| `Exception/` | typed exceptions and their marker interfaces (`…ExceptionInterface`) | next to the service that throws them; never a service; a marker interface stays flat |
| a folder named after an interface | the `…Interface` and its implementations in the same module | an implementation in another module stays in its own module (§9 relies on that inversion) |

- **Model is not DTO.** A model holds invariants and behaviour; a DTO carries a shape something else dictates and is
  mapped to or from a model at the boundary. A model never names a DTO; a DTO names a model only in a mapping
  method.
- **Interfaces in a role folder** carry the role before `Interface`: `…FactoryInterface`, `…ModelInterface`,
  `…ExceptionInterface`. In `Factory/` and `Model/` they sit flat when every class in the folder implements that one
  interface (`Reader/Factory/DateFormatterFactoryInterface`); otherwise each gets a subfolder named without that
  suffix (an `EntryBuilderFactoryInterface` would get `Factory/EntryBuilder/`), and the classes that implement none
  sit flat.
- **Build and save.** A service that builds an entity with real construction logic — it derives or normalises a
  value, calls three or more setters, or builds related entities together — hands the construction to a `…Factory`
  and keeps the unit of work. A `new` from ready values plus at most two setters stays in the service, and so does an
  upsert.
- **Per call or process lifetime.** A class production code builds with `new` outside a constructor is a model or a
  per-call object, never a service. A service that keeps state implements `ResetInterface`, so the Messenger worker
  drops it between messages, or carries `#[ProcessLifetimeState('why')]` when the state must outlive messages.
- **`Support/` computes; a service decides.** A static helper answers from its arguments plus a standard, a wire
  or file format, or this app's own schema (`Srcset`, `PlainText`, `LineField`). A verdict about third-party
  content tuned against observed pages, feeds or model replies (a curated list, a measured threshold or window,
  a precedence among candidate sources) is an injected root service (`PaywallSignals`, `PageFurniture`), and so
  is a class that calls one. A model keeps the measurement and a service applies the verdict to it
  (`BodyBlockModel::linkedTextLength()`, `LeadingRegion`). `Url\Support\FeedWebsite` is the one exception: its only
  caller is the static `Http\SubscriptionJson` (#1169).
- **Messaging.** Event listeners anywhere in `src`, Doctrine ones included, end in `Listener`; a worker task is a root
  service of `Operations/Worker` carrying `#[AsPeriodicTask(…, schedule: 'worker')]`, named for its act; `src/Event/`
  holds past-tense facts, `src/Message/` the imperative messages queued for the worker, each handled by a root service
  of `Operations/Worker` carrying `#[AsMessageHandler]` and named for its act (`RebuildSearchIndexInWorker`).
- **The container** registers `src/` except `Service/**/{Model,Dto,Pass,Support,Exception}/`, so a service that
  type-hints a model, a DTO or a per-call object cannot be autowired. For a private service Symfony reports that only when
  it is first built (`lint:container` passes), so `ServiceRoleRule`'s `rootService` and `EveryApplicationServiceBuildsTest`
  guard it.
- **A social network's facts live in its adapter** (#2358). What one network does differently — its post addresses,
  profile feed URLs, private feed rules, search, reconnect credentials — is a method on that network's keyed adapter
  of an interface in `Social/Social` (`PostAddressRule/`, `ProfileFeedRule/`, `PrivateFeedRule/`, `SearchSource/`,
  `NetworkVerifier/`) or, for an author's handle, in `Social/AuthorHandle` (`AuthorHandleRule/`, §9), picked by `SocialNetwork->value`; the adapters sit in the network module's root. A function only one network needs is a static
  helper named for it (`Social/Bluesky/Support/BlueskyProfileFeed`).
  No shared file in `Service/Social/Social` matches on a `SocialNetwork` case to state a fact. Since #2367 the
  import questions (`ImportRule/`) and voting (`PostVoter/`) are keyed adapters too, and the private feed rule says
  whether a 404 proves a post gone (`hasFollowersOnlyPosts()`). Network state that must go when an account does listens
  for `SocialAccountDisconnected` (`BlueskySessionForgetListener`) instead of being called by the editor.
- **`src/Http`** follows the interface and `Factory` rules; its static `…Json` mappers are that layer's own role and
  stay in its area roots.

Enforced by `ServiceRoleRule` (`backend/tests/PhpStan/`, with `ServiceRoleClassCollector` and
`ServiceRoleInstantiationCollector`, run by `composer stan`), which names each misplaced class's home.

## 11. Discussion threads: posts the feed carries in full

An entry with a null `url` and a `Discussion` page URL is a discussion thread (`Entry::isDiscussionThread()`). A
`PlatformEntryRuleInterface` rule builds it with `ParsedEntryModel::asDiscussionThread()` (`RedditEntryRule`,
`LemmyEntryRule`). Three rules follow from the shape:

- **No article extraction.** `EntryArticleReader` has no page URL to fetch, so the reader shows the feed body.
- **Link cards.** `EntryShareClassifier` takes a thread's body links that read as their own address as a link share
  (no prose limit, never media); `ShareEnrichmentQueue` then queues the existing link-card pass.
- **Comments.** `Discussion::platformThread()` keeps `CommentsLoad::Auto` without a comments feed; a
  `CommentsSourceInterface` serves it (`LemmyCommentsSource`, `CommentsFeedSource` for Reddit), sharing `CommentsEndpointFetcher`.

A new source is a platform entry rule, plus a comments source when its comments are no feed.
