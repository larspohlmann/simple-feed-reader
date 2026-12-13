# Related articles from an article's Trending stories (#2919)

Status: approved by Lars in conversation 2026-12-13 (approach 1 + A).

## Intent

Catching up on a developing story. When the article view shows something that belongs to one or more Trending
stories, the reader can see every other article of those stories, newest first, without going back through Trending.

## Decided behaviour (Lars)

- Applies to every article view, whatever list it was opened from: an entry's reader view **and** the link reader
  (`?link=`), whose link card articles can be in stories.
- **Hidden stories count**; hiding a story does not hide this section.
- An article in **several stories** shows the articles of **all** of them, merged.
- **All** members, **newest first**, paged with "Load more"; never a capped pick.
- A section at the end of the article, **collapsed by default**, drawn as a **magazine list**.
- When there is at least one related article, a **link at the top** of the article scrolls to the section's start and
  expands it.
- **Stepping back through a chain** (added 2026-12-13): after jumping A → B → C through related articles, the back
  swipe **and** the back arrow step back one article (C → B → A); on the chain's first article they return to the list
  as today. The sidebar buttons keep opening the sidebar and never step back.

## Approaches

- **Backend.** (1, picked) Two dedicated routes, `GET /api/entries/{id}/story-related` and
  `GET /api/entries/story-related?url=<url>`, with one response shape: an entries page like the `storyId` list, with
  keyset paging, read state, duplicate folding, link cards and `memberCount`, which an iOS client reads the same way.
  (2) A `?relatedTo=` query kind on the entry list endpoint: loads that controller with a lookup that is not a list
  filter. (3) A flat array: duplicates the list's shaping and has no paging for a hundred-member saga.
- **Frontend.** (A, picked) Run the existing magazine planner over the loaded items and render `app-magazine-block`s
  in the section. (B) Embed `app-entry-list`: drags list chrome and page-scroll assumptions into the article.
  (C) A new card grid in the magazine card style: a look-alike, not the magazine view.

## Design

- **Membership.** For an entry: every `trending_story_entry` row of the entry for the current reader (stories are
  per user). For a link: stories with a member whose `shared_link_id` is the link's shared link, plus stories with a
  member entry whose own URL hash is the link's. Both lookups use existing indexes (`entry_id`, `shared_link_id`,
  the entry URL hash).
- **Rows.** The union of those stories' members, deduplicated, under the same reader scope and duplicate collapse as
  the story list (`TrendingStoryEntryListRepository`), newest first, keyset-paged. The page carries `memberCount`,
  the total over all pages, for the section header.
- **Excluded:** the entry being read and what collapses with it (same URL hash, same canonical item); for a link,
  entries whose own URL is the link and posts whose story link is that link. *(Builder's call: those are the article
  itself, not other coverage.)*
- **Section.** At the end of the article, after categories and before comments, in both the reader view and the link
  reader. Header: "Related articles · N", a disclosure button; collapsed per article, not remembered. Expanded: the
  planned magazine blocks, then "Load more" while pages remain. Tapping a card opens that article in the article view.
- **Top link.** In the article's page meta, next to the existing discussion link (`app-entry-discussion-link`'s jump
  is the model), shown only when N > 0; it expands the section and scrolls to its start.
- **Loading.** The first page loads with the article (the link and N need it); no section, no link while loading or
  when N is 0. A failed load shows nothing rather than an error banner. *(Builder's call.)*
- Opening or expanding the section marks nothing read.
- **Chain.** A shell-scoped trail records the route (`entry`, `link`) the reader left each time a related card opens
  an article. Back (swipe or arrow, entry view and link reader alike) pops the trail and returns to that route; with an
  empty trail it closes as today. Any navigation that is not a related jump or a step back (a list click, a sidebar
  view, closing to the list) clears the trail. The trail lives in memory only. The browser's own history is unchanged.
- Translations: en, de, fr, es.

## Framework check

**Installed:** the two routes reuse the entry list's page mapper (`EntryPage`), row enricher, keyset cursors
(`src/Pagination`) and the story list repository's scope and collapse helpers; the disclosure is a native button with
Angular signals, and the scroll is `Element.scrollIntoView` on the reader's scroll host, as the discussion link does.
Angular CDK's accordion adds nothing over one disclosure button.
**Not installed:** nothing applies; a single collapsible section and a paged list need no new component library.

## Left to the builder

Names of the query objects and repository methods, how the link reader and the reader view share the section
component, and the planner's `grouping` flag for this list (a story list is mixed-source; `true` is the expected
value).
