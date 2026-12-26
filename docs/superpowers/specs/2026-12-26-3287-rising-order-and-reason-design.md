# Trending keeps its order and says why a story is rising — design (#3287)

## Intent

On Strato a rising story (7 sources) showed second, below one with 13 sources, and nothing on its card said why it
wore the flame. Lars wants the server's order on screen, and "+4 in 2 h" beside the source count in the flame's
colour: "This makes clear why it is one".

## Order

The API ranks rising stories first. The magazine planner then moves entries in two places:

- `leadWithImage` pulls the first entry with a picture of at least 300 px to the top;
- `assign` lets a page's tallest slot take an entry from up to two places further down.

In Trending neither happens: the magazine shows the stories in the order the API sent. A story whose picture is too
small for its slot gets a smaller block, as it already does further down the page. Every other list, and "Related
articles", keeps today's behaviour.

## Reason

```
rising:      Last 24 h: ↗ 7 sources · +4 in 2 h · < 3 shares   [Hide] [Follow]
not rising:  Last 24 h: ↗ 13 sources · < 6 shares              [Hide] [Follow]
```

- "+4 in 2 h" stands right after the sources, as it counts sources: those first seen in the story in the last 2 hours.
- It shows on rising stories only, in `--warning`, the flame's token.
- Its tooltip and its screen-reader text are the full sentence: "4 new sources in the last 2 hours".
- It shows in both windows and in every list layout, not on the story's own page, which has no flame either.
- "2 h" is written in the four translations; it repeats `TrendingWindow::RISING_SECONDS`.

| | short | full |
|---|---|---|
| en | `+{{count}} in 2 h` | `{{count}} new sources in the last 2 hours` |
| de | `+{{count}} in 2 Std.` | `{{count}} neue Quellen in den letzten 2 Stunden` |
| fr | `+{{count}} en 2 h` | `{{count}} nouvelles sources ces 2 dernières heures` |
| es | `+{{count}} en 2 h` | `{{count}} fuentes nuevas en las últimas 2 horas` |

## One line on a phone

Since #3279 "Last 24 h:" shortens to "24h" where the counts and buttons need the room. The new part is about as wide
as that saves, so a rising story gets one more step: where the short label is not enough, sources and shares drop
their words and keep glyph and number, as narrow columns already show them.

```
24h ↗ 7 · +4 in 2 h · < 3   [Hide] [Follow] [envelope]
```

"+4 in 2 h" always keeps its words. Stories that are not rising behave exactly as today.

## Headline size

The story headline of both magazines, in the list and on the story page, goes one step down:

| | today | new |
|---|---|---|
| desktop | 28 px (`--fs-2xl`) | 26 px |
| phone | 26 px (midway to `--fs-xl`) | 24 px (`--fs-xl`) |

Only this headline uses `--fs-2xl`, so the token becomes 26 px and the phone rule names `--fs-xl`. On a phone the
headline is then as large as a hero's title, which #3093 had ruled out; it still leads by weight (700 to 500) and by
its centred front. The list layout's headline does not change.

## API

A Trending story gains `newSourceCount: int`, sent for every story. `rising` stays. The field is additive, so an iOS
client is not affected. No migration.

## Non-goals

- What makes a story rising, how sources are counted, and the ranking do not change.
- No group headings in the list.
- For you keeps its picture-first opener.

## Framework check

**Installed:** using the existing native ranking query, Angular signal inputs and Transloco keys; the planner is our
own code and gains one input.
**Not installed:** nothing applies; no package decides the order of our magazine blocks.
