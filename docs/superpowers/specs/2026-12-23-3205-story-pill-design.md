# A "Story (x)" pill on list entries — design (#3205)

Status: approved by Lars in conversation 2026-12-23.

## Intent

While scanning a list, see that an entry is part of a Trending story and how big that story is, and get to the rest
of its coverage in one click. (The why is my reading of the request, put to Lars with the design.)

## Goals

- An entry that is part of a story shows a pill "Story (x)", x being the number of entries in that story.

## Non-goals

- No change to Trending, story pages, or what belongs to a story.
- No pill in the article view, which has "Related articles".

## Approaches

- **With the row's per-user state** (`POST /api/entries/state`, picked): it already carries the saved-search and label
  pills and is never cached, so the number is current and the cached list pages stay as they are.
- **In the cached list pages:** every Trending build would invalidate them.
- **One request per row:** up to 100 requests a page.

## Decided

- **Look:** the compact pill of tags and saved searches, with the Trending icon, after the saved searches and before
  the labels.
- **Click:** opens the story's page over the list, as a Trending card's title does. A saved search is named by its
  path, which the story's path replaces, so the story's URL names it as `?savedSearch=<slug>` (or `all`), and closing
  the story goes back to that saved search.
- **Number:** the total on the story's page (`memberCount`): read and unread, this entry included, duplicates counted
  once, muted entries and unsubscribed feeds left out.
- **Where:** the list layout and both magazines, wherever an entry has its pill line. Entries grouped under one source
  have none.
- **Not shown:** for a story with only this one entry; in Trending, on a story's own page and under "Related
  articles"; with Trending switched off.
- **Several stories:** one pill, for the story that got a new article most recently.
- **Hidden stories** still get a pill, as they count for "Related articles".

## My calls

- With several stories, those of one entry are skipped before the most recent is picked, so a lone newer story does
  not take the pill away.
- Rows under an open story layer keep their pills, so the list does not shift behind it.
- Wording uses each dictionary's existing word: en/de "Story ({{count}})", fr "Sujet ({{count}})",
  es "Noticia ({{count}})".

## Shape

- **API:** each row of `POST /api/entries/state`, and the entry detail, gains
  `story: {"id": int, "entryCount": int} | null`. Bearer auth and plain JSON, so a native iOS client can use it.
- **Queries:** one for the page's stories, one grouped count over them. No query per row or per story.

## Framework check

**Installed:** using Doctrine DBAL/ORM with the existing collapse and mute helpers, and Angular signals, `RouterLink`
and the shared `[appPill]`. No new mechanism is needed.
**Not installed:** nothing applies; one field and one pill need no package.
