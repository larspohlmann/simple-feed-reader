# Search a selection from the article's selection overlay (#3064)

## Intent

A reader who selects one to ten words in an article can search their feeds for them straight
from the overlay that already offers quoting and sharing. One word searches that word (whole
word), two to ten words search the exact phrase.

## Goals

- Selecting 1–10 words in an article body offers a search, in the phone bar and in the desktop bubble.
- 1 word → whole-word search (`word `, trailing space); 2–10 words → phrase search (`"two words"`).
- The search runs as if typed into the search box: the same `q` navigation the shell's `onSearch` does, leaving the article.
- It fits a 360 px phone with all three networks connected.

## Coming back to the article

Lars, 2026-12-19: "make sure that I come back to the original article when I close the search".

- A search started from a selection remembers the article it came from: its `entry` param, or `link` for the link
  reader. The URL carries it as `fromEntry` or `fromLink`, because the phone's resume-reload would lose anything kept
  only in memory.
- **Closing the search** (the field's clear/close, which emits an empty term) reopens that article instead of the
  bare list. It removes `q`, `fromEntry` and `fromLink`, and puts back `entry` or `link`. The list underneath is the one
  the search was started from, as today.
- The article comes back at the spot where the reader left it, through the existing article scroll memory
  (`ListScrollMemory.saveArticle`/`readArticle`, `ArticleScrollRestore`).
- **These keep the way back:** changing the search term in the box, opening a result, and coming back from a result.
  Closing the search still returns to the original article.
- **These drop the way back:** any navigation that picks another list (sidebar, tag, view). The new params join
  `SELECTION_PARAM_NAMES`, so every `selectionQueryParams` link clears them. Browser Back works as it does today.
- A search typed into the box, not started from a selection, behaves exactly as today.

## Non-goals

- No search for more than 10 words. Those selections keep today's bar unchanged, with no search button.
- No change to quoting: quotes still need 3 words.
- No new search mode, backend change or API.

## Layout: option A

Chosen by Lars from the mockups (2026-12-19).

- **3–10 words:** a search icon button (magnifier, `appIconButton`) leads the row, then a thin divider, then the
  quote buttons per network and the share button, spread across the bar. The phone bar's "N words selected"
  count goes, since the search button takes its slot.
- **1–2 words:** quoting is not offered, so the bar holds only the search button, followed by the label
  `Search for word` / `Search for "two words"`. The whole bar row is the tap target.
- **More than 10 words:** exactly today's bar (count, quote buttons, share).
- **Desktop bubble:** the same arrangement. It shows search, the divider, the networks and share for 3–10 words, and the
  search button with its label for 1–2 words.
- The search button's `aria-label`/`title` reads `Search for "…"` (translated in en, de, fr, es).

## Constraints

- **The backend's 3-character minimum** (`MIN_SEARCH_LENGTH`): a selection whose trimmed term is shorter
  (`EU`) offers no search. For 1–2 words, that means no overlay at all.
- **Offline:** the overlay already hides offline. Search needs the server, so nothing changes here.
- **Phone:** tapping search releases the page selection, as quoting does, so the native callout doesn't
  float over the result list.
- **iOS client:** this is frontend only, with no new endpoint.

## Approaches

- **A, search icon in the row (picked).** It's the most compact and keeps one row. The target text shows only in
  the button's label and, for 1–2 words, in the visible label.
- **B, the count becomes a search pill with the selected text.** Dropped: the text is cut to "only n…" at
  390 px and to "o…" at 360 px.
- **C, search on its own row above sharing.** It shows the full term, but the bar is one row taller. Not picked.

## Framework check

**Installed:** the Angular Router, through the same `q` query-param navigation the reader shell's `onSearch`
uses; the existing `search-term.ts` vocabulary (`isSearchableTerm`, phrase quoting, whole-word trailing space);
the CDK connected overlay the bubble already uses. Using all of these, with nothing new.
**Not installed:** nothing applies. It's a button and a navigation, and no package would simplify it.

## Left to the builder

- How `ArticleSelection` exposes the searchable term next to the quote (today `quoteIn` returns null under
  3 words, which hides the overlay). The overlay shows when either a quote or a search is available.
- Where the term is built (one word → trailing space, 2–10 → quoted) and where the navigation lives. Reuse
  `search-term.ts` helpers, and don't duplicate the shell's navigation.
- Tests: the term building (1 word, 2 words, 10, 11, a too-short word, a selection across blocks), what the bar shows
  per word count, and that the button navigates with the right `q`.
