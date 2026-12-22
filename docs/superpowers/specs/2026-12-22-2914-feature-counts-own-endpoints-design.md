# Feature counts leave the sidebar counts endpoints (#2914)

Approved by Lars on 2026-12-22.

## Intent

The For you, Your stream and notification counts each belong to their own feature. The subscription module stops
reading three other features' repositories, and a failure in one of them no longer turns the sidebar into a 500.

## Goals

- `GET /api/subscriptions` and `GET /api/subscriptions/counts` read only subscription and entry-state tables.
- Each count has one endpoint in its feature and one frontend store.
- A caller reloads only the counts its action moves.
- Every badge updates at least as promptly as today.

## Non-goals

- `socialAccounts` and `lemmyHosts` stay in `GET /api/subscriptions`.
- The subscription module's own query time stays as it is.
- Hidden-tab polling keeps its cadence and still fetches every count; polling only notifications there needs its
  own ruling.
- No placeholder fields for old clients (see Consequences).

## Approaches

1. **Endpoint and store per feature, with one service for the counts that reading moves (picked).** The callers of
   the common case make one call; every other caller names the stores it affects.
2. **Endpoint and store per feature, every caller names its stores.** The same three calls repeated at each
   mark-read site, where forgetting one leaves a stale badge.
3. **Keep the bundle and catch each feature's failure.** Fixes the 500 but leaves the ownership wrong, which is the
   reason for the issue.

## Backend

| Endpoint | Answer | Owner |
|---|---|---|
| `GET /api/recommendations/count` | `{"unreadCount": int}` | Curation/Recommendation |
| `GET /api/entries/your-stream/count` | `{"available": bool, "unreadCount": int, "entryCount": int}` | Curation/YourStream |
| `GET /api/me/notifications/count` | `{"networks": [{"network": string, "unseenCount": int}]}` | Social/Notification |

- `YourStreamTallyModel` and the availability logic of `SubscriptionTallyReader::countStream()` move into
  `Service/Curation/YourStream`. A switched-off stream still answers "unavailable" after one settings query.
- `SubscriptionTalliesModel`, `UnreadTotalsModel`, `SubscriptionCountsJson`, `UnreadTotalsJson` and
  `SubscriptionJson` drop the three fields, and `SubscriptionTallyReader` its five foreign repositories.
- Bearer auth, JSON, no parameters: the endpoints pass the iOS checklist as they are.

## Frontend

Three stores follow `TrendingCountStore`: one load at a time, the last value kept on failure, cleared when the
account changes. None has a switch known at boot, so each always asks.

- The For you and Your stream stores own their optimistic drop to zero on mark-all-read. An answer to a request
  sent before the drop is discarded; the recount after the write asks again.
- `SocialSection` drops `notificationsUnseen`; the sidebar takes the notification counts beside the sections.
- `SubscriptionsStore` keeps no state of the three features.

### Reload rule

| Trigger | Subscription counts | For you | Your stream | Notifications |
|---|---|---|---|---|
| An entry read, a post gone, mark read, muted terms | yes | yes | yes | no |
| Recommendation run completed, recommendations purged | no | yes | no | no |
| Network switch | All items only | For you only | Your stream only | no |
| Inclusion switch of a feed or tag | full list | if that surface changed | if that surface changed | no |
| Subscribe, unsubscribe, import, restore, a feed or tag moved, a tag deleted | full list | yes | yes | no |
| Refresh finished | full list | yes | yes | yes |
| Social account connected or disconnected | full list | yes | yes | yes |
| Your stream switched on or off | no | no | yes | no |
| Notifications marked seen or refreshed | no | no | no | yes |
| Boot, poll tick, tab regained | yes | yes | yes | yes |
| Another list opened, once stale | yes | yes | yes | yes |

This corrects two rows of the issue's table: a completed run moves only For you, and a network switch only its own
surface. The last row keeps today's behaviour; without it a notification badge could lag by the poll's five-minute
floor.

## Consequences

- A mark-read sends three parallel requests where it sent one. Marking notifications seen, purging recommendations
  and switching Your stream no longer request `/api/subscriptions/counts`.
- An installed app still on the previous build: on a cold start its feeds show, the total badges stay at 0 and later
  count reloads are skipped. In an already open tab the total badges and the notification counts keep their last value;
  opening another list still updates the feeds' own counts. Each failed load writes a TypeError to the client-error
  log. It ends once the app moves to the new build. Accepted.

## Framework check

**Installed:** plain Symfony routing with `#[CurrentUser]` and Angular signals with `HttpClient`, as the Trending
count uses them. Angular's `httpResource` does not fit: these stores need the freshness gate, the superseding load and
the optimistic drop that `StaleGatedLoad` already gives the other sidebar stores.
**Not installed:** nothing applies; the change moves existing queries and state between modules.

## Tests

- Per feature: with its count throwing, both subscription endpoints answer 200.
- Per endpoint: its counts, an account with none, and an anonymous request.
- Per store: load, failure keeps the last value, account change clears it, the freshness gate; for the two optimistic
  stores also the overtaken answer.
- Per row of the reload rule: which stores are asked, and which are not.
- The existing bundled-count tests move to the endpoint that now owns the count.
