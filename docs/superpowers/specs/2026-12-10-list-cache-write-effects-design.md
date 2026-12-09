# List cache: every write declares its effect (#2807)

## Why

A reader's cached list pages are thrown away by writes that change nothing on them. On ganesh, tag lists opened seconds after an admin-settings save came from the database (about 100 ms, once 952 ms) instead of the cache (about 14 ms). Since #2808 the mechanism is:

- `ListCacheInvalidationListener` logs every successful `/api/` write that is neither a read-state change nor in `NEUTRAL_ROUTES` as an **unclassified** `user_change`. Every page of that reader then misses until the next rebuild.
- `ListContentWrites` sets the global **content token** on any write to 22 tables, per-reader tables included (`entry_state`, `entry_label`, `muted_entry`, `subscription`, …). The next worker tick or cron sweep then rebuilds *every* reader with opens. One label attach or mark-read anywhere costs a rebuild of the whole install. #2808 accepted this in ruling F6 and left the narrowing to this issue.

Lars wants lists served from the cache unless a write really changed them, and wants writes to stay fast.

## Goals

- Every unsafe `/api/` route declares its list-cache effect, and a test fails on any route that doesn't.
- A write that changes nothing on a cached page leaves every page a hit. This covers 88 of the 149 write routes, including admin settings, notifications seen and refresh, likes and labels (unless the entry is muted), and AI configuration.
- Read-state writes patch pages in place: the two routes that carry ids today, plus the six scope-wide mark-read routes whose ids only the service knows. Copies of the marked entries are patched as well.
- A write by a reader, inside a request that declared its effect, no longer sets the global content token for a per-reader table. Other readers' pages are not rebuilt for it.
- On PHP-FPM (Docker), the views a write did break are rebuilt right after the response, instead of on the next worker tick.

## Non-goals

- **Per-subscription or per-tag scoping of misses.** Rows nest copies from other subscriptions (`duplicates`), and duplicate collapse hides a later copy across subscriptions. A subscription change can therefore alter a row in a view scoped to a *different* subscription or tag. Scoped misses would serve stale rows, so a subscription or tag write misses all of that reader's pages, as today. The 14 routes involved (subscription edits, moves, tag edits) are rare next to the 88 that become hits.
- Copying a mark-unread row into the Unread page. Kept as the issue's "later, only if misses remain".
- Per-page generations in `ListPageStore` (from the issue). The change log's id stamps already make a racing fill safe (#2808).
- Any change to the store choice, the Strato cron, or the warm on deploy.

## Anti-goals

- Serving a page that misses a change the reader made. A wrong `None` is worse than a needless miss, so every doubtful route is `ReaderWide`.
- Making a write request on Strato slower. Strato's cgi-fcgi cannot send the response early, so nothing is rebuilt inside a Strato write.
- A route that ships without a declared effect.

## Constraints

- Both engines (MySQL and SQLite) and all three stores (Redis, filesystem, Off). With Off, recording still happens, because `user_change` is general, and rebuilds do nothing.
- The iOS-client constraint is unaffected: nothing changes in requests or responses.
- Domain code knows no HTTP. Services record through `UserChanges` or a `Service/Library/ListCache` interface, never through request attributes.
- `user_change` has one user index since #2808. A new kind needs no index.

## Approaches

1. **Attribute only.** Every write action carries `#[ListCacheEffect]`, and the listener logs the change from the route. This gives full coverage, enforced by a test. But writes whose effect only the service knows (mark-read by scope, "is this entry muted") stay full misses.
2. **Services log their own changes.** This is exact, but it touches about 149 call sites, and nothing stops a new route from forgetting. No test can guard coverage.
3. **Both, split by who knows (chosen).** Every route declares its effect with the attribute, and the router test enforces it. The few routes whose effect depends on data only the service has declare `RecordedByService`, and the service records exactly what changed.

**Why 3:** it keeps approach 1's guarantee and spends approach 2's precision only where the request lacks the data. Lars handed the how to me ("Continue with your recommendations", 2026-12-10).

## Design

### 1. The declaration

- A PHP attribute `#[ListCacheEffect(ListCacheWriteEffect::…)]` goes on each controller action that serves an unsafe `/api/` route. The enum has four cases:
  - **`None`:** nothing a cached page reads changes. This also covers the routes that are not the reader's own list writes: login, register, setup, password reset, and admin actions on *other* users (suspend, approve, reject, trial, limit, reset password, delete).
  - **`ReadState`:** the request carries the entry ids and the flags (`api_entries_state` when only `isHidden`/`isViewed` change, and `api_entries_mark_read_batch`). The listener parses and records them, as today.
  - **`RecordedByService`:** the service records what changed (section 3).
  - **`ReaderWide`:** every page of the caller misses (today's unclassified change).
- `NEUTRAL_ROUTES` and the listener's `match ($route)` go away. `api_refresh` keeps its own handling (completed slice → rebuild after the response), declared with its own case or a dedicated attribute value; the builder picks whichever reads clearer.
- `api_entries_state` with a change beyond read state (favourite, kept) falls under `RecordedByService` (section 3). The listener's read-state parse stays for the pure read-state case.
- The listener reads the attribute through Symfony's controller attribute support (`ControllerEvent::getAttributes()` / `ControllerArgumentsEvent::getAttributes()`) and keeps it on the request for `kernel.response`.
- **Router test:** it walks every route whose path starts with `/api/` and whose methods include an unsafe one, resolves `_controller` to its method, and fails unless that method carries exactly one `#[ListCacheEffect]`. It names the routes that fail.

### 2. The classification

Every route not listed below is `None`. The full research table, with file:line evidence, is `docs/superpowers/plans/2026-12-10-list-cache-write-effects-routes.md`. The builder re-checks each listed route against the code.

| Effect | Routes |
|---|---|
| `ReadState` | `api_entries_mark_read_batch`, `api_entries_state` (read-state fields only) |
| `RecordedByService` | Read state by scope: `api_entries_for_you_mark_read`, `api_entries_search_mark_read`, `api_entries_saved_searches_mark_read`, `api_entries_saved_search_one_mark_read`, `api_entries_trending_story_mark_read`, `api_entries_your_stream_mark_read`. Mute exemption: `api_entries_state` (favourite/kept), `api_entries_like`, `api_entries_unlike`, `api_entries_vote`, `api_entries_repost`, `api_entries_social_quote`, `api_entry_labels_attach`, `api_entry_labels_detach`, `api_labels_delete` |
| `ReaderWide` | `api_entries_mark_read` (advances `markedReadUntil` by scope; no id list exists), `api_entries_delete_post`, `api_muted_terms_create`, `api_muted_terms_delete`, `api_exclude_network`, `api_include_network`, `api_onboarding_subscribe`, `api_opml_import`, `api_me_social_accounts_import`, `api_me_social_accounts_connect_*`, `api_me_social_accounts_disconnect`, `api_account_restore_start`, `api_account_restore_entries`, `api_subscriptions_*` (create, update, move, bulk update, bulk unsubscribe, delete, search query), `api_tags_update`, `api_tags_delete` |
| `None`, with a reason in a code comment | `api_entries_complete` (shared content only; the content token covers every reader), `api_admin_retention_update` (stores windows; the sweep deletes later and sets the content token), `api_me_delete` (`ListCacheAccountRemovalListener` handles it) |

My call: `api_exclude_network` and `api_include_network` are `ReaderWide` even though only the `all-items` surface matters. They are rare, and the attribute has no per-parameter form.

### 3. What services record

`UserChanges` gains `recordReaderWide(int $userId)`, the renamed `recordUnclassified` (the `Unclassified` kind can keep its stored value). It also gains whatever the builder needs to record a batch of entry states from a service. The services:

- **Read state by scope (6 routes).** The service already has the id list it marks read. It records an `EntryState` (hidden) row per id. Above 500 ids it records `ReaderWide` instead, because the patch cost on every later read grows with the log (my call; 500 matches the insert chunk).
- **Copies.** `CopyReadStatePropagator` (`spreadRead`, `spreadChange`) changes the read state of copies in other feeds, and today returns nothing. It reports the copy ids it changed, and the caller records them as `EntryState` rows with the same flags. This applies to the listener's `ReadState` routes as well, so a patch never leaves a copy's row stale. `spreadSweep`, used by the scope-wide `api_entries_mark_read`, needs nothing, because that route is `ReaderWide`. If returning ids is impractical in a repository method, recording `ReaderWide` whenever a spread changed rows is the safe fallback. The builder chooses and records why.
- **Mute exemptions (9 routes).** Favourite, kept, like, network like, upvote, share, repost, quote and label all exempt an entry from the reader's mutes (`MutedEntryDql.php:72-86`). Such a write changes a page only when the entry, or for canonical-item effects one of its copies, is muted for the reader. The service records `ReaderWide` exactly when a `muted_entry` row exists for (reader, any affected entry). Otherwise it records nothing. `api_labels_delete` records `ReaderWide` when any entry carrying the label is muted.
- **Entries created or deleted for the reader.** A `RecordedByService` path that deletes or creates an entry the reader's pages can show records `ReaderWide`, muted or not. One example: removing favourite or kept through `api_entries_state` can discard a saved post (`SavedPostDiscard::deleteIfUnprotected`, answered as `isDeleted`). The builder audits every `RecordedByService` route for such paths (my call; the anti-goal decides it).
- **Background writers of per-reader tables** (the muted-term backfill, worker and CLI writes) record nothing new. They keep setting the content token as today (section 4). Recording `ReaderWide` on top would only add misses while the token still rebuilds everyone (my call). Narrowing the backfill's install-wide rebuild is out of scope.

### 4. The content token stops covering request-declared reader writes

- `ListContentWrites` splits `WATCHED_TABLES` in two:
  - **Shared tables:** content any reader's page can show, for example `entry`, `feed`, `canonical_item`, `link_card`, `lemmy_post`, `entry_category`, `saved_entry_origin`, `share_enrichment`, `shared_link`.
  - **Per-reader tables:** rows owned by one reader, for example `entry_state`, `entry_label`, `label`, `entry_share`, `muted_entry`, `network_exclusion`, `social_like`, `discussion_vote`, `subscription`, `subscription_tag`, `tag`, `social_account`, `social_feed`.
- The builder verifies each table's ownership in its entity. A table that holds shared and per-reader data is shared.
- Inside a main request whose route declared its effect, a write to a per-reader table does **not** set the token at write time. The observer notes it in a small request-scoped holder instead. The listener sets and resets the holder; it implements `ResetInterface`, holds no `Request`, and keeps the domain free of HTTP.
- **The decision is made at response time** (my call, from the builder check):
  - On a successful response, the declared effect covers the write.
  - On a failed response, an exception included, after a per-reader write, the listener records `ReaderWide` for the caller. Some services commit more than once (`EntryStateUpdater::apply` flushes, spreads to copies, then may delete), so a failure can leave committed changes that no declared effect recorded.
  - The token is not set in either case: other readers' pages don't read the caller's rows.
- **`canonical_item` count and score writes made inside a declared request do not set the token** (my call). A network like (`LiveLikeCounts::record`) and a vote (`DiscussionVotes.php:193`) write counts and scores to `canonical_item`. Those values reach only the uncached state part of a row (`stateRow`), and leaving them watched would keep the install-wide rebuild on every like and upvote. The builder verifies that no request-path write changes a `canonical_item` column a list page reads (its id, `crossPostHash`). If one does, it moves that write out of the exemption, for example with a dedicated repository method the observer recognises.
- Outside a declared main request (worker, CLI, maintenance tick, cron), every watched table sets the token, as today. Background writers stay correct without being enumerated.

### 5. Serving and rebuilding

- **Serving.** No change in `CachedEntryListPages`. A page misses on any non-`EntryState` change after its stamp and is patched on `EntryState`-only changes. Fewer misses come from fewer recorded changes.
- **Rebuild after the response (PHP-FPM).** When a request recorded `ReaderWide`, or a read-state change that includes a mark-unread (`isHidden: false`), and `EarlyResponseInterface::allowsWorkAfterResponse()` is true, `kernel.terminate` rebuilds that reader's **stale** opened views. Rebuilding only the stale views is new:
  - before building a view, the rebuilder reads its stored page and the log since its stamp;
  - it builds the view only if the read would miss: no page, a non-`EntryState` change, or a mark-unread that the Unread patch can't apply;
  - a hit or a patchable page is left alone.

  The time limit is extended as the refresh slice does (`REBUILD_SECONDS`).
- **No early response (Strato cgi-fcgi).** Nothing is rebuilt inside the write. The reader is marked dirty. The cron sweep rebuilds dirty readers' stale views, and a page the reader opens first fills on that open.
- **The worker tick and cron sweep.** The dirty path uses the same stale-only rebuild. The content-token path (shared content changed) keeps rebuilding every opened view of every reader with opens.

### 6. Tests the builder must keep green or add

- The router test (section 1), shown to fail by removing one attribute.
- For each of the four effect cases, a functional test over a real route asserts what lands in `user_change`.
- Mute exemption: labelling an entry that is not muted keeps the page a hit (`X-List-Source: cache`). Labelling a muted entry makes it miss.
- Scope mark-read records patchable states, and the page is served `cache-patched`. Above the threshold the write is reader-wide.
- Copy propagation: marking an entry read patches its copy's row on another view. Before the fix, that view served the copy stale.
- Content token: a per-reader table written inside a declared request leaves the token alone, and the same write in a console command sets it.
- A declared request that writes a per-reader table and then fails records `ReaderWide`, and the token stays unset.
- A network like or upvote inside a request leaves the token unset.
- Removing favourite from a saved post that is then discarded makes the page miss.
- Stale-only rebuild: a view that would hit is not rebuilt (its build count stays 0), and a view that would miss is rebuilt.
- The issue's done-when, as functional tests: after an admin-settings save, notifications seen, a label change on an unmuted entry, or a mark-unread, an opened list is served from the cache (`cache` or `cache-patched`), or from a page rebuilt in that write's `terminate` when early responses are on (`StubEarlyResponse`).

## Framework check

**Installed:** Symfony HttpKernel's controller attributes (`ControllerEvent::getAttributes()`, available in 8.1): using them to read `#[ListCacheEffect]`, rather than routing defaults or a route-name map. `kernel.terminate` after an FPM response: using it, as #2803 and #2808 do. Symfony Messenger (installed, a worker on Docker): does not fit the after-response rebuild, because Strato has no consumer and `terminate` already gives Docker the same timing without a queue hop. Symfony's `ResetInterface`: using it for the request-scoped "declared effect" holder.

**Not installed:** nothing considered. No Symfony component or maintained bundle declares a per-route cache effect. This is application metadata over the router, which the framework's own attribute support covers.

## Left to the builder

- Exact class and enum names (house verbs and role folders apply), and how the listener stores the effect on the request.
- Whether `api_refresh` gets its own enum case or stays a special case beside the attribute.
- Copy-id reporting from the propagator, versus the `ReaderWide` fallback (section 3).
- The ownership list of watched tables, after checking each entity (section 4).
- How the stale-only check shares code with `CachedEntryListPages::findCurrentPage`. It must be one decision, not two copies.
- Where the 500-id threshold lives (one constant).
