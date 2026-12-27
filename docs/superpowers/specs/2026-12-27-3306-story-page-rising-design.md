# The story page shows that and why a story is rising — design (#3306)

## Intent

On Trending a rising story wears the flame and "+3 in 2 h"; its own page shows neither. Lars: "the story header should
work the same way. it should be the same component. also the '+3 in 2 h' should be marked somehow in the story page."
He first chose a divider in the list, then dropped it because "Since your last visit" already parts it. Settled: the
header, and the time of the posts from those 2 hours in the flame's colour.

Both pages already use `app-story-title`. The story page's API leaves the data out, which #2906 and #3287 had decided;
this replaces that non-goal.

## Header

- Both endpoints send one story card with the same fields. `GET /api/entries/trending-stories/{id}` gains in `story`,
  and the Trending list keeps: `rising: bool`, `newSourceCount: int`. New on both: `newSourcesSince`, the ISO instant
  the two hours began.
- The page then shows the flame and "+3 in 2 h" through the shared component, with no code of its own.
- The page counts new sources over the **24 h window's** placed members, as the 24 h list does, so the two agree. Over
  the whole story a source that wrote about it two days ago would not be new, and the flame would vanish on tap.
  A saga in the 7 day list is judged by the 24 h window on its page as well.
- "15 sources · 9 shares" still count the whole story there, without "Last 24 h:" (#3104), and the synopsis stays open.
- Fields are additive: an iOS client is not affected. No migration.

## Time of the new posts

On a rising story's page every listed post whose effective date is at or after `newSourcesSince` shows its time
("1 hr. ago") in `--warning`, the flame's and "+3 in 2 h"'s colour.

- The effective date is what the count and the list's order go by: a post published between two fetches of its feed
  counts from the fetch. Judged by the published date, a replay of a day's rising stories left 24 % of the moments with
  fewer coloured posts than "+N". So a coloured time can read "2 hr. ago".
- Each row of the story page carries it as `effectiveAt`, beside `joinedAt`.

- In every layout: the list row and every magazine card, whatever the sort order or the unread filter.
- It marks every post of the 2 hours, also those of sources the story already had, so there can be more than 3.
- Only the time takes the colour, not the source, the separator or the unread dot.
- A copy inside "Also published as" is not listed and stays plain.
- Colour alone is enough: the time's own text says how recent the post is, for assistive tech too.
- On a picture card the time stays readable: the photo's text colours get a warning tone of their own.
- "Since your last visit" and "Before your last visit" stay as they are.

## Non-goals

- What makes a story rising, the ranking, and the Trending list's look do not change.
- No divider, no new label, no mark in the Trending list, the article view or its "Related articles".

## Framework check

**Installed:** using the existing native source-counting SQL (`TrendingSourcesSql`), `NaiveUtcClock`,
Angular's dependency injection and signals, and the theme's tokens. Symfony and Angular have nothing for either part.
**Not installed:** nothing applies; no package counts our sources or colours our times.
