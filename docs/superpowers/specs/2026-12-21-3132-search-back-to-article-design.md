# Back to the article a search started from — design

Issue: #3132. Approved by Lars on 2026-12-21.

## Intent

A search started from a selection in an article (#3064) already keeps the way back in the URL
(`fromEntry`/`fromLink`), but only clearing the search field leads there and nothing on the page says so.
A reader who looks something up wants one obvious tap back to the article.

## Goals

- A back arrow in the search list's header in place of the title's magnifying glass (Lars, 2026-12-21), labelled "Back to article" (`reader.backToArticle`, already in all four languages).
- It closes the search and reopens the article, or the link page, at the remembered reading position.
- It stays while the term is edited, a result is opened and closed, or the page reloads. Choosing another list drops it.

## Non-goals

- No arrow on a typed or sidebar search.
- No change to the ✕ of the search field, to the phone's swipe (it opens the drawer), or to the URL.

## Approaches

- **Arrow in the list header, closing the search** (picked): the same step as the ✕, so both lead to one place.
- **Browser back:** goes one step back, which after an edit of the term is the previous term.
- **A bar above the results:** takes a row from the list for the same job.

## Design

- `query/search-navigation.service.ts` owns the two parameters: it exports the question whether a URL names an
  article to return to, and gets a `close()` that `search('')` shares.
- `ReaderRouteState.searchedFromArticle` answers it for the URL on screen, for a `search` selection only.
- `reader-shell.component.html` hands its `app-entry-list` the arrow as `titleLead`, which the list header renders in
  the title's glyph slot, so it follows the first line of a wrapping title. The notification list and the story layer keep what they have.

## Framework check

- **Installed:** Angular Router's query parameters already carry the return address; `Location.back()` does not fit,
  because an edited term adds history entries.
- **Not installed:** nothing applies; this is one button over existing navigation.
