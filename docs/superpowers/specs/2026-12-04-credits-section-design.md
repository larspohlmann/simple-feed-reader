# Credits section — design

## Intent

Credit the outside work the app ships with: each source gets its name, licence and a link. Every
user can see it, because CC BY 3.0 (Majestic, Google Books Ngram) and GDELT ask for attribution
the people using the data can see.

## Goals

- A new **Credits** section in the user (`general`) settings group, at `/settings/credits`, after
  Statistics. Every signed-in user sees it.
- Four groups, each entry a row. The name on the left links to the project's homepage (its GitHub
  page when it has none) and opens in a new tab. The licence on the right is plain muted text (Lars).
- The admin About page gets one row, "Credits", that routes to the new section.

## Non-goals

- Every library. Only the main ones count (Lars), and Symfony, Angular and Doctrine are left
  out (Lars).
- About stays admin-only, as #1947 decided (Lars picked a separate section over reopening it).
- No generated list, no licence texts in the app, no backend endpoint.

## Entries

| Group | Name | Licence | Link |
|---|---|---|---|
| Libraries | Readability.php | Apache-2.0 | https://github.com/fivefilters/readability.php |
| Libraries | league/commonmark | BSD-3-Clause | https://commonmark.thephpleague.com |
| Libraries | highlight.js | BSD-3-Clause | https://highlightjs.org |
| Libraries | hls.js | Apache-2.0 | https://github.com/video-dev/hls.js |
| Libraries | PhotoSwipe | MIT | https://photoswipe.com |
| Fonts | Newsreader | OFL-1.1 | https://www.productiontype.com/family/newsreader |
| Fonts | Inrond Soft | OFL-1.1 | https://inrond.hairlineui.com |
| Icons | Material Symbols | Apache-2.0 | https://fonts.google.com/icons |
| Icons | Simple Icons | CC0-1.0 | https://simpleicons.org |
| Data | InfoBubble World RSS Database | ODbL-1.0 | https://infobubble.github.io/infobubble-support/ |
| Data | The GDELT Project | citation | https://www.gdeltproject.org |
| Data | Tranco | citation | https://tranco-list.eu |
| Data | Majestic Million | CC BY 3.0 | https://majestic.com/reports/majestic-million |
| Data | Google Books Ngram | CC BY 3.0 | https://books.google.com/ngrams |
| Data | Snowball stopwords | BSD-3-Clause | https://snowballstem.org |

Licences and links were checked against each package's manifest and the NOTICE/ABOUT/OFL files in
`backend/resources/` and `frontend/public/fonts/`.

## Approaches

1. Reopen About for everyone, with the version rows admin-only. Rejected: it reverses #1947.
2. **A separate Credits section in the user settings (picked by Lars).** One section entry and one
   route, About untouched apart from a link row.

## Calls left to the builder (mine, correctable)

- The entries are a typed constant next to the component (`credits.ts`). Names and licence IDs
  stay untranslated. Group titles, the section title, a one-line intro and the About row are
  translated in en/de/fr/es.
- Icon `license`. Group icons: `code`, `font_download`, `interests`, `database`.
- For GDELT and Tranco the right-hand text is the host name, since neither is a licence.
- The components come from the shared settings catalog (stack, group, row) and the About page's
  link styling. There is no new visual pattern.
- Tests: a component spec that renders one row per entry, each with an `https` link opening with
  `rel="noopener noreferrer"`, plus section/route spec updates.
