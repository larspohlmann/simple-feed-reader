# The story page shows that and why a story is rising — design (#3306)

## Intent

On Trending a rising story wears the flame and "+3 in 2 h"; its own page shows neither. Lars: "the story header should
work the same way. it should be the same component. also the '+3 in 2 h' should be marked somehow in the story page."
Of three variants he chose the header plus a divider in the list.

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

## Divider

```
──── 🔥 Last 2 hours ────      posts published at or after newSourcesSince
──── Earlier posts ────        the rest
```

- Only for a rising story, only newest first, and only with posts on both sides, as "Since your last visit" does.
- The group holds every post of the 2 hours, also those of sources the story already had, so it can hold more than 3.
- The flame is the header's: filled, `--warning`, decorative for assistive tech; the label names the separator.
- The house divider stays as it is: label at the start, line after it.

| | rise | tail |
|---|---|---|
| en | `Last 2 hours` | `reader.earlierPosts` (exists) |
| de | `Letzte 2 Stunden` | |
| fr | `2 dernières heures` | |
| es | `Últimas 2 horas` | |

### With "Since your last visit"

A followed story can have both. Each divider names the shorter stretch it closes; the last one names what lies before
the longer stretch. No post stands under two dividers.

| | dividers, top to bottom |
|---|---|
| last visit before the 2 hours | Last 2 hours · Since your last visit · Before your last visit |
| last visit within the 2 hours | Since your last visit · Last 2 hours · Earlier posts |
| both end at the same post | Last 2 hours · Earlier posts |

When "mark above as read" empties a group, its divider goes; once a single group is left, the last one goes too.

## Non-goals

- What makes a story rising, the ranking, and the Trending list's look do not change.
- No mark on single posts, no divider in the article view's "Related articles".

## Framework check

**Installed:** using the existing native source-counting SQL (`TrendingSourcesSql`), `NaiveUtcClock`, the list's own
segments and `<app-list-divider>`, Angular signals and Transloco. Symfony and Angular have nothing for either part.
**Not installed:** nothing applies; no package counts our sources or parts our list.
