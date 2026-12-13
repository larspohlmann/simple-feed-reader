# Discussion link from the entry body (#2911)

## Intent

Aggregator feeds such as Bubbles (`bubbles.town`) give each entry the shared article as its URL and link their own
post, where you vote and comment, only inside the entry body:
`<p><a href="https://bubbles.town/entry/44838426">🫧 Open on Bubbles</a></p>`. They publish no RSS `<comments>` and
no Atom `rel="replies"`, so the entry gets no discussion URL. Article view shows the fetched article, the aggregator
post is unreachable, and the list preview starts with "🫧 Open on Bubbles". Lars wants to reach the post to vote and
still read the full article, and wants the fix to be general, not limited to Bubbles.

## Goals

1. **Discussion link from the body.** At ingest, when all of these hold, the body link becomes the entry's
   discussion page (the existing "Discussion ↗" link in the reader meta line, opened in a new tab):
   - the parsed entry has no discussion page (an explicit `<comments>` or `rel="replies"` link always wins);
   - the entry URL's host is not the feed's own site host;
   - the body links to an absolute http(s) page on the feed's own site host that is neither the site root nor the
     entry URL. The first such link counts.

   Hosts compare without case, port or a leading `www.`. The feed's own site is
   `FeedWebsite::resolveWebsite($feed->getUrl(), $feed->getSiteUrl())`.
2. **No link-only paragraph in the body.** When goal 1 takes a link, a block (`<p>` or `<div>`) whose only content
   is that one anchor, plus whitespace, is removed from the content HTML and from a feed-supplied summary. The
   preview is derived from the body when the feed sends no summary (Bubbles sends none), so it then starts with the
   real text.
3. **Stored entries catch up on refresh.** `StoredEntryRefresher` runs the same rule. A stored entry that has no
   discussion URL and gains one gets the link, the cleaned content and the re-derived summary. Only entries the feed
   still serves catch up; nothing else is backfilled (the data is develop- and Strato-only, so no migration).

4. **The article's own site in article view.** When an entry of a non-social feed has a URL on another host than
   the feed's own site, the article view's byline leads with that site, linked to the entry URL, and names the feed
   after it:

   ```
   [site icon] Models and Risk - Blog · via [feed icon] Bubbles — 2+ votes · 3 hr. ago
   ```

   - **Name:** the entry's author when the author URL's host is the article's host (Bubbles sends
     `<author><name>Models and Risk - Blog</name><uri>https://modelsandrisk.org</uri>`), otherwise the article's
     host without `www.`. The byline's separate "· author" part is then dropped, so the name does not show twice.
   - **Icon (Lars chose the favicon):** the server resolves it once per host with the existing `FaviconResolver`,
     which applies the same SSRF boundary and egress proxy as feed icons do, and stores it in a `site_icon` table
     keyed by host. Lookups happen during refresh, in one concurrent batch per run, for the new entries' hosts the
     table does not hold yet. Rendering never fetches. While a host has no row yet, the byline shows the name alone.
     A public favicon service is ruled out because it tells a third party what Lars reads.
   - **Delivery:** the site (name, URL, icon) arrives with the response the article view already loads for one
     entry, not with list rows, so lists pay nothing for it.

## Non-goals

- Frontend changes for the Discussion link: it already renders whenever `discussionUrl` is set and differs from
  `url`.
- The article site in list rows, magazine cards or the two-pane list: article view only.
- Refreshing a stored site icon: a host keeps its first icon; a later issue can add a re-check.
- Comment threads or vote counts from Bubbles.
- Changing entries that already have a discussion link, Hacker News among them.

## Anti-goals

- A rule keyed to `bubbles.town` or any other named host.
- Dropping text the publisher wrote: a link inside a sentence keeps its sentence, and a paragraph with any text
  outside the anchor stays.
- Treating an ordinary blog's links to its own other posts as a discussion: that blog's entry URLs are on its own
  host, which goal 1 excludes.

## Constraints

- Two engines (SQLite, MySQL): goals 1–3 need no schema change and work on parsed values only. Goal 4 adds the
  `site_icon` table: one migration per engine, verified by the migrate-from-empty CI leg.
- The iOS client keeps working unchanged: it already gets `discussionUrl` in the entry JSON, and the article site
  is a plain JSON object it can render or ignore.
- The icon lookup stays inside the refresh run's budget; on Strato a refresh worker is capped near 200 MB.
- Content still goes through `EntrySanitizer` after the rule. The rule only removes nodes and never adds markup.

## Approaches

- **A generic ingest rule driven by the feed's own host (chosen).** It needs the feed's site, which
  `PlatformEntryRuleInterface` does not receive, so it runs as its own step beside the platform rules in
  `EntryIngestor` and `StoredEntryRefresher`. It covers Bubbles and link blogs alike.
- **A Bubbles-only platform rule.** It fits the existing rule pattern but goes against the "general solution" brief.
- **Extract the link on the frontend.** That would mean sending summary HTML to the client and would leave the iOS
  client without the link.

A survey of Lars's subscriptions on Strato (the latest 15 entries per feed) found three feeds whose entries point
off-site while the body links back to the feed's own site: Bubbles 2+, Bubbles 5+, and Hacker News. Hacker News
already has `<comments>` and stays unchanged.

## Framework check

**Installed:** PHP's `\Dom\HTMLDocument` through the project's `HtmlDocumentParser` for reading and pruning the body;
Symfony HtmlSanitizer (behind `EntrySanitizer`) still cleans the result, but it cannot remove a block based on its
content, so it does not fit the pruning itself. `HostKey` and `FeedWebsite` cover host folding and the feed's site.
The project's `FaviconResolver` (over the batch fetcher and its SSRF boundary) finds site icons. A `symfony/cache`
pool was considered for the icons and does not fit: rendering must never fetch, so a cache in front of the resolver
would either fetch on a miss in the request or be a store in disguise that a cache clear on deploy wipes; a table
keeps them.
**Not installed:** nothing applies. Finding one link and removing one node needs no new library, and a third-party
favicon service is ruled out for privacy.

## Left to the builder

- The class name and module for the step (Ingestion/Ingest), and whether host folding reuses `HostKey` (which lives
  in `Outbound/Fetch`) or gets a home both modules can use. No module cycle is allowed.
- How the refresher rebuilds the summary, preferably by reusing the factory's text path rather than a second copy.
- Where the per-refresh icon lookup hooks in (beside `MissingFaviconResolver` in the refresh run is the obvious
  place) and how the article-view response carries the site (the single-entry or the reader-content response).
- Test fixtures: the Bubbles Atom entry above, an ordinary blog post linking its own archive (untouched), an entry
  with `<comments>` (untouched), and a link inside a sentence (link taken, text kept).
