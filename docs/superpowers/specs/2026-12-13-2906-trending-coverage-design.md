# Trending counts sources by site and ranks by coverage (#2906, step 3)

## Intent

A story's source count today counts each article **feed**: one broadcaster with five section feeds (news, politics,
culture…) counts as five sources and pushes its stories up the list. Readers read the count as "how many outlets
report this". Step 3 of #2906 counts article sources by publisher **site** and ranks the list by that coverage first,
with social buzz as the tie-breaker. Lars handed the step-3 design calls to me while away; each carries its reason.

## Goals

- **Sources by site.** In `TrendingSourcesSql`, the article part of a story's sources counts distinct
  `trending_story_entry.article_site` among article members (members whose feed has no `network`); a member without
  a site counts by its feed, so nothing that counts today stops counting. The social part (distinct accounts sharing a
  story card) is unchanged. This feeds every place that shows or filters on the count: the list (`rankedForUser`),
  the reader's minimum, and the story page (`TrendingStoryEntryListRepository`).
- **Rank by coverage, then buzz.** `rankedForUser` orders by article sources (coverage) descending, then sharing
  accounts (buzz) descending, then `last_seen`, then id. Today it orders by the summed count.

## Non-goals

- The build's own outlet counts (`TrendingStoryModel::outletCount()`, the ≥ 2-feed story filter, the saga's
  ≥ 3-outlet rule) stay per feed (my call: they decide what is grouped, and a site count there would drop two posts
  from different accounts sharing one article; the measurements behind steps 1–2 used feeds).
- The "rising" mark (3 sources within ~2 h) and incremental builds: not in this step (see the final report).
- An aggregator feed whose entries link to different publishers counts once per linked site, not once per feed.
- A story carried only by social posts has coverage 0 and ranks after every article story.
- Subdomains stay distinct sites: `HostKey` folds only `www.`, case and port.
- The reader's relaxed minimum takes the smallest source count among the top `STORIES_WORTH_SHOWING` stories by
  coverage (still capped by the preferred minimum), because the ranking is no longer in order of the summed count; the
  top five by coverage therefore always show, and the threshold stays on the summed count.
- UI changes: the card already shows the count; only its value and the order change.

## Anti-goals

- A story losing visibility only because its outlets share a site with nothing else changed: the existing
  "two article feeds or two sites" floor keeps working with the site count.

## Approaches

1. **Site count in the shared SQL fragment** (picked): one change in `TrendingSourcesSql`, every reader-facing count
   follows. `article_site` is already stored per member (#2229).
2. **Site count in PHP after the query**: would need the member rows in PHP for every candidate story. Dropped.
3. **A stored per-story source count**: a migration and write path for a value one `COUNT(DISTINCT …)` gives. Dropped.

## Framework check

**Installed:** native SQL fragments in `src/Repository`, as today; nothing in Doctrine covers it.
**Not installed:** nothing applies.

## Left to the builder

- Column aliases and fragment names; tests and fixtures (feeds of one site, a member without a site, a story whose
  buzz breaks a coverage tie).
