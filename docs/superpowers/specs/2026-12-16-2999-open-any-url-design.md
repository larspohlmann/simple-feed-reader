# Open any URL in the reader (#2999)

Status: approved by Lars 2026-12-16. Placement (approach B) picked by Lars 2026-12-16. Storage per user and the page load
by POST approved by Lars 2026-12-16, replacing the shared row of the first version.

## Intent

A signed-in user reads any web page in the reader, not only feed articles and link cards. The bookmarklet (#3001) and
phone sharing (#3002) build on the address this adds. It has to work for every user: desktop, mobile browser and
installed app.

## Approaches

- (Picked) **B, an own sidebar button with a small dialog.** Add-feed and dropping a link stay as they are. Cost: one
  more icon, which narrows the desktop search field by one button.
- A, one dialog for feeds and pages behind the "+": one place for a URL, but a busier add-feed dialog.
- C, in the search field: no new button, but hardly discoverable.

## Behaviour

- **Button.** In the sidebar tools directly after "Add feed", on desktop and in the phone's drawer. Label "Open a web
  page". Inert while offline, like its neighbours. The button narrows the desktop search field, so its hint is
  shortened from "Search articles" to "Search".
- **Dialog.** Title "Open a web page", one address field with focus, "Paste and open" at full width below it, and
  "Cancel" and "Open" in the footer. Enter in the field opens the typed address. A bare host gets `https://`. An
  invalid address shows its error at the field and the dialog stays open.
- **Paste and open.** Reads the clipboard and opens the address in one tap. Hidden where the browser has no clipboard
  read (plain http included). A refused permission or a clipboard holding no web address shows a message at the field.
- **Result.** The article opens over the current list; back returns to that list.
  - The URL is an article of a feed the user subscribes to: that article opens, with all its actions. With copies in
    several feeds, the newest one.
  - Otherwise the link reader opens the page. A page that cannot be extracted shows its existing failure state.
- **Address.** `/?open=<encoded url>` does the same without the dialog. It survives the login redirect, and is replaced
  in the history, so back never opens the page a second time. A refused address shows the problem as a toast and leaves
  the list.

## Design

**Backend**

- `POST /api/reader/open` with `{url}`, answering `{entryId, link}`: exactly one is set, `link` being
  `{url, readerToken}`. POST keeps the address out of the access log of this request. A refused URL is a 422 problem.
- Same URL rules as add-feed (`EnteredUrl`, `Assert\Url` with http/https and a TLD), up to `LinkCardContent::URL_MAX`.
- The entry is found by `UrlNormalizer::hash()` on `entry.url_hash` (indexed) among root entries of the user's
  subscriptions.
- The URL is signed as entered. Stripping tracking parameters first can name another page (see `PostedUrlCheck`).
- It fetches nothing, so it has no rate limit of its own. The page load is `POST /api/reader`, with its per-user
  limit (60 in 5 minutes) and `UrlGuard`.
- `ReaderUrlSignature` now also vouches for URLs a signed-in user entered; its docblock says so.
- **An opened page belongs to one user.** A token can sit anywhere in an address, so an opened page never creates a
  `shared_link` row. It gets a row in `opened_page`: user, address, URL hash, title, language, time last loaded, unique
  by user and hash. Loading it again updates the row. Nobody else's request ever reads it.
- **An opened page's link works for its user alone** (Lars, 2026-12-16). The token of `POST /api/reader/open` is bound
  to the user who opened the page. Another signed-in user sending the same URL and token to `POST /api/reader` or
  `POST /api/reader/summary` gets the `404` of a wrong token; nothing is fetched and no row is written. A link card's
  token stays valid for every user, because cards and their cached list pages are shared. A check accepts the URL's card
  token or the caller's own. The two kinds are signed with separate keys, so neither can be passed off as the other.
- **Returning after a sign-in.** When a session ends, the address to return to is kept with its account, and another
  account signing in next does not get it. An address opened signed out goes to whoever signs in.
- **Link cards.** A `shared_link` row is refreshed only when its address is exactly the opened one. Any other spelling
  (other tracking parameters, a fragment) is an opened page.
- **AI summary.** It hangs on the user's `opened_page` row, or on the link card when the opened address is exactly the
  card's and the user has no row for it. A video page stores no row, as before.
- **Cleanup.** The row and its summary go 30 days after the server last loaded the page, or with the account. A reopen
  out of the browser's cache does not count. Keeping a page for good is #3000.
- **Page load by POST.** `POST /api/reader` with `{url, token, for}` replaces `GET /api/reader?url=…`, so the address
  stays out of the web server's access log. The offline download of link cards moves with it, and so do
  the link page's related-stories request (`POST /api/entries/story-related`) and the composer that shares it
  (`POST /api/social/link-composer`). A browser request for
  `/?open=…` or a reload of `/?link=…` still names the address to the web server; #3001 decides about that.
  Image requests can still carry part of a page's address (`GET /api/image-proxy?url=…`); that is accepted.
- One migration, for MySQL and SQLite.

**Frontend**

- `OpenUrlDialogComponent` in the reader; the button emits from the sidebar as "Add feed" does.
- One shell service turns a URL into navigation, for the dialog and for `?open=`. It sets `entry` or `link` and clears
  the other and `open` in the same navigation.
- Texts in en, de, fr and es.

## Not included

- Pages behind a login or paywall; the server has no browser session.
- Favorite and Keep on such a page (#3000), the bookmarklet (#3001), sharing from a phone (#3002).
- Following redirects to find a matching feed article: a short link opens as a page.

## Native client

Checklist of `docs/architecture.md` §6: bearer token, stateless, JSON both ways, no browser-only input, no redirect.
The answer names an entry id or a signed URL, both of which a native client can already open.

## Testing

- Functional: own entry found, also with tracking parameters; another user's entry not found; newest of several copies;
  unknown URL signed and accepted by `POST /api/reader`; bare host; refused scheme and missing TLD; signed out.
- The page row is created once on success, never on a failure, and no `shared_link` row with it. Two users opening one
  address get two rows and two summaries. A card under another spelling of the address stays untouched. The sweep keeps a
  page loaded 29 days ago and deletes one loaded 31 days ago, with its summary.
- Frontend: dialog, clipboard states, `?open=` including history and failure, login return.
- A look at the real page, desktop and phone, before the PR.

## Framework check

**Installed:** using Symfony's `#[MapRequestPayload]` with the Validator's `Url` constraint, Angular Router and CDK
Dialog. Symfony's `UriSigner` does not fit because the reader already has its own signature, carried by every link
card. CDK Clipboard does not fit because it only writes; reading uses the browser's `navigator.clipboard.readText()`.
**Not installed:** nothing applies; no new mechanism is being designed.
