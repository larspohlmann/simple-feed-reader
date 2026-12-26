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

Lars: "Lines shouldn't break when the envelope appears." The counts and the buttons share one line, before and after a
follow, on rising stories and all others. The row takes the first form that fits beside the buttons it shows:

```
long:          Last 24 h: ↗ 7 sources · +4 in 2 h · < 3 shares   [Hide] [Follow]
short-window:  24h ↗ 7 sources · +4 in 2 h · < 3 shares          [Hide] [Follow]
numbers:       24h ↗ 7 · +4 in 2 h · < 3                         [Hide] [Follow] [envelope]
bare-numbers:  ↗ 7 · +4 in 2 h · < 3                             [Hide] [Follow] [envelope]
```

- "+4 in 2 h" always keeps its words.
- This replaces the rule of #3279 that a row too long for the short label breaks from the start. Measured before the
  change: at 360 px and 120 % text size stories with 15 sources and 19 shares stood on two lines.
- `bare-numbers` leaves out "24h", which the page's own header names. Assistive tech still reads the full label. The list
  layout needs it: at 360 px and 120 % text size a rising story's `numbers` take 149 px beside three buttons, and the
  row has 142.
- Where not even `bare-numbers` fits, the row shows it and wraps. Only three-digit counts on a rising story reach that.

## Headline size

A long story headline shrinks until it fits three lines. This holds for both magazines, in the list and on the
story page.

| step | size | taken when |
|---|---|---|
| 0 | today's: 28 px (`--fs-2xl`), on a phone 26 px (midway to `--fs-xl`) | the title fits 3 lines |
| 1 | 24 px (`--fs-xl`) | step 0 needs more than 3 lines |
| 2 | 22 px (new `--fs-title`) | step 1 needs more than 3 lines |
| 3 | 20 px (new `--fs-title-sm`) | step 2 needs more than 3 lines |

- Step 3 is the smallest: a title still longer wraps on, and nothing is cut off. Lars asked for it after seeing step 2 on
  his phone.
- The rule counts the lines the title really takes, not its characters, so it follows the reader's text size, the
  column width, the font and the language. It is judged again when one of them changes.
- From step 2 on the headline is smaller than a hero's title (24 px), which #3093 had ruled out; Lars accepted that. It
  still leads by weight (700 to 500) and by its centred front.
- The list layout's headline does not change.

Measured on 270 titles from Strato at 120 % text size, in a phone's column of 352 px: with 22 px as the smallest size 78
titles take four or more lines, with 20 px 26 do.

## Article cards with the biggest title

Lars, on a hero card whose title took five lines: "A similar algorithm should be used for the cards with the biggest
title size." Three blocks set their title at `--fs-xl`: hero, backdrop and link cover. Their titles follow the same
rule, three lines and the same triggers, with these sizes:

| step | size |
|---|---|
| 0 | 24 px (`--fs-xl`), today's |
| 1 | 22 px (`--fs-title`) |
| 2 | 20 px (`--fs-title-sm`), the smallest |

- It holds wherever these blocks show: every magazine list and "Related articles", not Trending alone.
- 20 px stays above the 18 px (`--fs-lg`) of the next smaller cards, so the large cards still lead.
- One shared directive fits all of these titles and the story headline; no second copy of the measuring.
- A title that fits at step 0 costs one read of the layout and no write, as these cards appear in long lists.

## API

A Trending story gains `newSourceCount: int`, sent for every story. `rising` stays. The field is additive, so an iOS
client is not affected. No migration.

## Non-goals

- What makes a story rising, how sources are counted, and the ranking do not change.
- No group headings in the list.
- For you keeps its picture-first opener.

## Framework check

**Installed:** using the existing native ranking query, Angular signal inputs and Transloco keys; the planner is our
own code and gains one input. CSS has no rule that sizes text by its line count, so the headline is measured with the
existing `observeResize` and `afterRenderEffect`, as the counts' label is.
**Not installed:** nothing applies; no package decides the order of our magazine blocks.
