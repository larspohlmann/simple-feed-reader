# A story card's posts without an article — design (#3237)

Status: direction approved by Lars in conversation 2026-12-25 ("Show them", and the button's wording). The look is
signed off on a real render before the PR.

## Intent

A Trending card says "14 posts" and offers "1 more", while the story's page lists every post. Part of the gap is posts
of the same window that the story holds without an article: they link none, or their link card came after they joined
the story. #2229 left them out ("never shown"). In 16 of the 25 live 24h stories with the
most articles at least one post is missing this way.

## Goals

- The magazine card's dropdown shows the window's posts without an article, below the other articles.
- Its button counts everything the dropdown lists and names the window: "2 more in the past 24h".

## Non-goals

- Sources, shares, ranking and "Last 24 h: 5 sources · 5 shares" stay as they are: these posts are not counted as sources.
- The story's older posts stay on its page; the card covers its window.
- An entry only the week's grouping puts in the story stays out of the 24h card: the windows are grouped separately.
- The list layout's "Also covered by" footer is unchanged; whether it should name these posts is a question for Lars.

## Decided

- **Button:** other articles plus posts. The accounts under an article are not counted; they show as its pills.
- **Wording:** each with a singular.

  | | 24h | 7 days |
  |---|---|---|
  | en | 2 more in the past 24h | 2 more in the past 7 days |
  | de | 2 weitere in den letzten 24 Std. | 2 weitere in den letzten 7 Tagen |
  | fr | 2 autres au cours des dernières 24 h | 2 autres au cours des 7 derniers jours |
  | es | 2 más en las últimas 24 h | 2 más en los últimos 7 días |

## My calls

- **A post whose link card came late** is listed as a post and counted as one, although it shares an article. The story
  stores a post's article only when the post joins: on 2026-12-25 that held for 506 of the 547 Lemmy posts with a card
  but no article in the live 24h stories. Storing the article later would move sources, shares and ranking, so it is a
  change of its own; these posts then turn into the article's accounts by themselves.
- **A post's text is cut at four lines** in its mini card; the live maximum is about 500 characters.
- **A story with no other article but with posts** gets the button too.
- **A small "Posts" heading** stands above the posts' mini cards. A post's mini card is an article's, with the poster's
  avatar and the network's logo in its byline; a click opens the post.
- **Three posts show at first**, then the existing "+N more" pill shows the rest. The live maximum is 21 per story, so
  the server sends them all: 68 rows beside 223 on a full 24h page, 133 beside 1,025 on the week.
- **Each post once:** timeline copies and cross-posts count as the one row the entry list keeps, and a copy of a post
  that already shares one of the card's articles is left out.
- **Opening such a post marks the story viewed** at once, as the server does on the next load.
- **A story whose only visible rows are such posts still gets no card**, and the sidebar's count does not change.

## Shape

- **API:** a story in `GET /api/trending` gains `posts: EntryListRow[]`, newest first, empty when there are none. The
  field is additive; bearer auth and plain JSON, so a native iOS client can use it.
- **Query:** one more read, `TrendingStoryEntryListRepository::findPostIdsWithoutArticleByStory()`, over the shown
  stories' placed members, then their rows in a load of their own: loaded with the articles' rows, a plain copy could
  displace a post that shares an article. Both are enriched together. Its cost is judged on MySQL and SQLite.

## Framework check

**Installed:** using Doctrine DBAL, Angular signals and Transloco as the card already does; no new mechanism is needed.
**Not installed:** nothing applies; one field and one list need no package.
