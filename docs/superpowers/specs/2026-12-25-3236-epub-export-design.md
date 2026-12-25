# EPUB export, generated in the background — design (#3236)

## Intent

Lars wants to read the articles of a label on an e-reader, as one EPUB with the full text. Reading every page takes too
long for one request, so the book is queued, built in the background and collected from a settings page.

"Lars" marks what he decided, "agreed" what he approved in the ticket or this design, "call" what the builder may
still be told to change.

## Goals

- EPUB is a third format in the Export dialog, for every list the dialog opens for: Favorites, Kept, Labels, one label,
  Unlabeled.
- A settings page lists all exports, running ones included, with download, retry and delete (Lars).
- The worker or the maintenance tick builds the books (Lars).
- The export tasks show under Admin → Background tasks (Lars).

## Non-goals

- Sending to Kindle, scheduled books, custom covers.
- Mail or notification when a book is ready.
- Exports in the account backup: a book can be exported again (call).
- A cap on the size of a book or on images per article (call).

## Approaches

- **Where the work runs.** One resumable sweep that the worker and the tick both call, versus one Messenger message per
  article. **Picked: the sweep** (agreed). An install without a worker needs the tick anyway, so messages would be a
  second path to the same result.
- **Where books live.** Files beside the cache pools, versus blobs in the database. **Picked: files** (agreed). Books of
  many megabytes would bloat both engines and every database dump.
- **Who writes the EPUB.** A small writer on PHP's ZipArchive, versus a package. **Picked: our own** (agreed).

## Framework check

- **Installed:** using `symfony/lock` (on the database) so one sweep runs at a time, `symfony/scheduler` for the worker
  task, `symfony/filesystem` for atomic writes, `symfony/translation` for the book's headings, HttpFoundation's
  `BinaryFileResponse` for the download, PHP's `Dom` classes for XHTML, and `ZipArchive` for the container.
  `maennchen/zipstream-php` does not fit there: it writes an extra field to `mimetype`, which EPUB forbids.
  Messenger does not fit, because installs without a worker consume no messages. A cache pool does not fit, because it
  loads whole values into memory and may drop them.
- **Not installed:** `rampmaster/phpepub` is maintained but has one star and is LGPL; `wallabag/phpepub`,
  `hi-folks/phpepub` and `grandt/phpepub` had their last release in 2022, 2023 and 2016. A Flysystem bundle would add an
  abstraction over one local directory. None is added.

## The dialog

```
Export Labels – Reading list
  ( ) Bookmarks
  ( ) Google Reader JSON
  (•) EPUB – read it on an e-reader
        Articles from the last  [7 days v]     1 day, 7 days, 30 days, any age
        At most                 [25 v]         10, 25, 50 articles
                                   [Cancel] [Export]
```

- The two choices show only while EPUB is picked. They start at 7 days and 25 every time (agreed).
- Age goes by the article's own date, the one lists sort by: when it was published, or fetched if that is unknown.
- After Export the dialog says that the book is being prepared, with a link to Settings → EPUB exports and Close.
- When no article fits, the dialog says so and queues nothing (agreed).
- With 25 exports queued or running, the dialog says that one must finish or be deleted first (agreed).

## The settings page

```
EPUB exports
  Reading list   25 articles · today 10:40       Preparing 8 of 25   [Delete]
  Tech           50 articles · yesterday         4.2 MB   [Download] [Delete]
  Longreads      10 articles · 21 Dec            Failed      [Retry] [Delete]
```

- It is at `/settings/epub-exports`, next to Import and export in the Feeds group (call). Newest first.
- The page asks the server again every 5 seconds while an export is queued or preparing, and only while it is open.
- Delete works at once, without a question (call): a book can be exported again. Deleting an unfinished one cancels it.
- An empty page says where to start an export.
- The name is the label's; for Favorites, Kept and Labels the list's name in the account language; for a folder in
  Favorites or Kept both, as in "Kept – Reading list". It is fixed when the export is queued (call).

## Queueing

- The articles are picked in the request: the list's own filters, no older than the chosen age, newest published first,
  up to the chosen number. Copies of an article count once, as in the list.
- An export starts as queued, turns to preparing with its first article, and ends ready or failed.
- **The newest 25 per user stay** (Lars). Queueing removes the oldest finished exports beyond that, never a queued or
  preparing one. Ready and failed both count as finished.
- An article that is deleted before the book is built is missing from it, and the count follows (call). That is rare: the
  clean-up spares favorites, kept and hand-labelled articles, but not those that only a rule labelled.

## Building a book

- **One sweep at a time.** A database lock keeps the worker and the tick apart; a sweep that does not get it reports
  nothing to do. The oldest unfinished export goes first, whoever owns it.
- **Steps.** A sweep repeats small steps until its time is over: read one article, load one image, or write the book.
  Each step's result is a file, and a later run skips what is there. So a run can stop between any two images (agreed).
- **Time.** The worker takes at most 20 seconds each minute, so its other tasks are not held up (call). The tick gives
  what is left of its window. A step starts only with 5 seconds left; a very slow page or image can run past the end, as
  one page load may take 20 seconds (call). In the dev log a page took about one second.
- **Order in the tick:** last (call). A book takes all the time it gets, so any task after it would starve while one waits.
- **Progress** counts finished articles.
- **Failure** (agreed). An unreadable page or image never fails a book. A crash or a storage error leaves the step
  undone, and the next run tries again. The third start of the same step takes the feed's text instead of the page, or
  leaves the image out; when that does not finish either, the export fails. Retry queues it again and keeps what is already prepared.
- **Cancelling.** A sweep checks after each step that its export still exists, and otherwise removes its files.

## The book

- EPUB 3, plus the contents list of EPUB 2 for older e-readers (agreed).
- Title: the export's name and its date, as in "Reading list – 2026-12-25", so two books of one label tell apart on the
  shelf (call). Headings, notes and `dc:language` use the account language.
- A contents page, then the articles by feed, feeds alphabetical, the newest article first in each (agreed). Feeds carry
  the name the reader gave them. A feed is a heading in the contents, linked to its first article, and has no page of its
  own (#3253). The contents page is the marked start page, as Apple Books otherwise skips it (#3253).
- Each article has its title, feed, author, date and a link to the original.
- A post without a title is listed by its author, or its feed, and the date (call).
- **Text.** The reader's full text. When the page can't be read, the feed's text with a note (agreed). A paywalled
  article gets its free preview and a note (agreed). A post, a thread or a player page has no text to fetch, so its feed
  text goes in without a note.
- **Threads and quotes.** A thread goes in whole: the author's follow-up posts come after the first one. A quoted post
  goes in as a quotation with its author and a link (call).
- **Shared links.** A link a post shares goes in as its title, linked to its address, unless the text links it already
  (call).
- **Pictures.** All images in the text, at most 1200 px wide, as JPEG in colour. One that can't be loaded is left out
  (agreed). When the feed's text is used, the article's picture is added, and to a post its own pictures, as the reader
  shows them (call).
- **Video and audio** become links. An embedded player becomes the word "Video" or "Audio" below its poster; a YouTube
  one links the video's page, as its player address does not open on its own (call).
- Nothing is marked as read or viewed.

## API

All with a bearer token alone, JSON in and out, errors as `application/problem+json`.

| Request | Answer |
|---|---|
| `POST /api/exports/epub` with `{view, label, maxAgeDays, maxArticles}` | `201` with the export; `422` for a wrong value, `422 epub_export_empty` when no article fits, `409 epub_exports_waiting` with 25 unfinished |
| `GET /api/exports/epub` | `200` with all exports of the user, newest first |
| `GET /api/exports/epub/{id}/file` | the book as `application/epub+zip`, `404` unless ready |
| `POST /api/exports/epub/{id}/retry` | `200` with the export; `409 epub_export_not_failed` otherwise |
| `DELETE /api/exports/epub/{id}` | `204` |

- `maxAgeDays` is 1, 7, 30 or null for any age; `maxArticles` is 10, 25 or 50. `view` and `label` mean what they mean in
  the other two exports.
- An export: `id`, `name`, `status`, `articleCount`, `preparedCount`, `sizeBytes`, `createdAt`.
- Someone else's export is a `404`.

## Architecture

- **Module `Library/EpubExport`.** It uses `Library/SavedListExport` for the scope, `Content/Reader` for the full text and
  `Outbound/Image` for images. The worker task, the tick sweep, account deletion and account reset use it.
- **Two tables.** `epub_export` holds one row per export. `epub_export_article` holds the picked articles of an unfinished
  export; its rows go when the book is ready, so later clean-ups of articles don't touch a finished export.
- **Files** lie in `CACHE_DIRECTORY` with `-epub-exports`, one directory per user and export. That directory survives
  deployments on Docker, where the worker and the web server mount the same volume, and on Strato. No setting is added.
- **Account deletion and reset** remove the user's files explicitly, as the database only removes rows.
- **Images** come through the image proxy service the reader uses, so hosts that want cookies work here too.
- **Container.** `ZipArchive` packs the book, so `ext-zip` is a required extension. Images are stored from their files,
  texts are deflated.
- **XHTML.** The text is already sanitised. The writer keeps only what EPUB allows: it drops `data-` attributes, `loading`,
  `target` and unknown elements, and links with an address that is not http, https or mailto.
  An address is written as a strict URI, with the characters one may not hold percent-encoded; one that still is none is
  left out and its text stays. Every element then goes where XHTML lets it stand: a stray child of a list becomes an item,
  or joins the one before it when it is a list itself; a caption away from the edge of its figure becomes a small muted
  block, a paragraph around a block a `div`, and an inline element around a block goes. No text is lost.
- **Background task.** `epub_exports`, once a minute, with its queue (waiting exports, age of the oldest; an old one alone is
  no warning, as a long book takes longer than the limit) and a check that
  hides and idles it while no user has an export.

## Texts and docs

English, German, French and Spanish for the app, and for the book's headings and notes. `docs/features.md`,
`docs/architecture.md` (module table, files beside the pools) and `docs/backup.md` (left out).

## Testing and done

- **Backend:**
  - Scope, both limits, copies, ownership, the 25 rule, and every error answer.
  - A sweep that stops between two images and goes on, one that crashes, one cancelled halfway, two at the same time.
  - The book itself: `mimetype` first, stored, without extra fields; every file listed; all XML well-formed; escaping.
- **Migration** from empty on MySQL and SQLite.
- **Perf suite:** cases for picking the articles and for the sweep's queries.
- **Frontend:** the dialog's choices and answers, the page's states, polling that stops.
- **Live, before the PR:** a real label exported through the worker, the book checked with EPUBCheck and opened in a
  reader app; one export built by the tick with the default 25-second window.

## Left to the builder

- Names, file split and test layout.
- Whether picking the articles needs an index, measured on both engines.
