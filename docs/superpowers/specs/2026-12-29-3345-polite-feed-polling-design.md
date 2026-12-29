# Polite feed polling (#3345)

## Why

https://www.earth.org.uk/RSS-efficiency.html lists what a feed reader should do to spare publishers. We already send
conditional requests, accept gzip, honour `Retry-After` on a 429, back off on failures and cap requests per host. The
numbers below come from the dev database (883 active RSS/Atom feeds, about 22,700 requests a day).

## Behaviour

- **ETags ending in `-gzip`.** Apache adds the suffix and then often does not recognise its own ETag. We send both
  forms: `If-None-Match: "abc-gzip", "abc"`. Of 36 such feeds, 12 answer 304 today and 29 with both forms; one gets
  worse. The stored ETag stays as received.
- **503 with `Retry-After`.** Handled like a 429: no failure counted, no retry over another route, next fetch when the
  site said. A 503 whose `Retry-After` is missing, unreadable, past or under a minute stays a failure: error pages carry
  a few seconds by default, and a dead site must keep running into our growing back-off.
- **Host waits.** While a host's wait runs, a scheduled refresh sends nothing to any RSS/Atom feed on that host. A feed
  held back waits until the host's wait ends, and at least its own interval, counted at most as 2 hours: with the host's
  minute alone, hundreds of held feeds would come due every minute and crowd other hosts out of the batch. No failure is
  counted. The host that answered is the one that waits, so a feed redirected elsewhere does not hold back its own
  host. A manual refresh still asks (#304).
- **Taking turns.** Feeds due at the same moment are asked longest unfetched first, then by id. When a host's wait ends,
  its feeds come due together; by id alone, a host that answers only a few of them answered the same few every time. In
  a run of six busy feeds with two answers per ten minutes, two feeds got all 48 answers in four hours; now each gets 8.
- **Publisher's minimum wait.** The next fetch is never earlier than the freshness the answer states: `Cache-Control:
  max-age`, else `Expires` minus `Date`, less `Age`; `no-cache` and `no-store` mean none, `s-maxage` is for shared
  caches and ignored. An RSS `<ttl>` (minutes) is a lower bound for the interval. Both are capped at 24 hours: some
  sites announce a year.
- **Quiet feeds.** The slowest interval depends on the last new entry:

  | Last new entry | Slowest interval |
  |---|---|
  | within 3 days, or never | 2 hours (today's value) |
  | more than 3 days ago | 6 hours |
  | more than 7 days ago | 12 hours |

  The interval still grows by half per empty fetch, and a new entry still resets it to the floor. This saves about 25%
  of all requests. A post that ends a quiet spell can appear up to 6 or 12 hours late.
  The back-off after a failure, and the wait after a 429 without `Retry-After`, count from at most 2 hours, as today:
  one bad answer must not silence a quiet feed for a day.

## Rulings

- The quiet steps apply to every kind of feed with the 2-hour ceiling, private lists, authors, tags and searches
  included. Home, local, all and trending timelines keep 15 minutes.
- A busy feed with a `<ttl>` or `max-age` of an hour is asked hourly, not every 5 minutes. That is what the publisher asks.
- A 304 carries no `<ttl>`, and we store none: a `<ttl>` above the feed's ceiling holds only until the next 304. 3 of
  379 feeds state one above 2 hours; a column and a migration are not worth that.
- Longest unfetched first, not a random order: it guarantees each feed its turn, stays testable, and random sorting has no
  DQL function and differs between MySQL and SQLite.
- A site that answers 503 with `Retry-After` forever never turns "erroring", as with a 429 today.
- The document read while subscribing brings its `<ttl>` but not its freshness: one early request.

## Not included

`skipHours` and `skipDays` (one feed of 379 sends them), WebSub, `sy:updatePeriod` (WordPress says "hourly" by
default).

## Approaches

- **Chosen:** our scheduler reads the headers and moves `nextFetchAt`. No new column, no new request.
- Symfony's `CachingHttpClient` in front of the fetcher: a fetch would still run every interval and be answered from the
  cache, so the feed's body is stored and parsed again, and it knows neither `<ttl>` nor host waits.
- Only the shortened ETag: breaks 6 of 36 feeds that work today.

## Framework check

**Installed:** `symfony/http-client` 8.1 has `CachingHttpClient` (RFC 9111); it does not fit, see Approaches, and its
header parsing is private. `HeaderUtils` in HttpFoundation splits directives, but `DomainKnowsNoHttpRule` keeps
HttpFoundation out of services. The host wait uses the existing `HostThrottle` on `symfony/cache`.
**Not installed:** nothing applies; a package for two header fields is not worth the dependency.

## Tests

Unit tests per rule, the edge values named in the plan, and one refresh through the real engine per new path. No schema
change; the only query change is the order of `FeedRepository::findDue()`.
