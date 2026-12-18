# Bookmarklet: open the current web page in the reader (#3001)

Status: rulings below decided in the session on 2026-12-18 under the standing autonomy rule; open to Lars's review.

## Intent

From any web page in a desktop browser, one click on a bookmark opens that page in the reader. It builds on the address
`/?open=<encoded url>` from #2999, which already opens a page, survives the login redirect and replaces itself in the
history.

Lars asked on 2026-12-18 for a second bookmarklet that opens feed discovery for the current page.

## Rulings

- **Address: `/?open=` as it is.** #2999 left open whether the bookmarklet should keep the page's address out of the web
  server's access log (a fragment instead of a query). Log exposure was accepted as an edge in #2999; the bookmarklet
  uses the existing address and adds no second one.
- **New tab, both bookmarklets (Lars, 2026-12-18; first ruled same tab).** `window.open(address, '_blank',
  'noopener')`: the page stays open. `noopener` keeps the page from holding a handle to the reader tab, which its
  script could later send to a lookalike login. The price: a blocked new tab cannot be detected, so there is no same-tab
  fallback; the help text says to allow pop-ups for the page. A bookmarklet click counts as a user action, so desktop
  blockers let it through.
- **Second bookmarklet: `/?subscribe=<encoded url>`.** It opens the add-feed dialog with the page's address and
  starts discovery at once. Same pattern as `?open=`: it survives the login redirect (any `/?…` reader address does) and
  replaces itself in the history, so back or a reload never opens the dialog again. An empty value is just removed.
  The dialog opened by a dropped link keeps today's behaviour (prefilled, no automatic discovery).
- **Discovery climbs to the site (Lars, 2026-12-18: "the feed discovery URL lands at the correct depth" = website
  level).** The bookmarklet sends the page's address; discovery itself handles the depth, for every caller (a typed
  article URL in add-feed has the same gap). When the entered page advertises and offers no feed and its path is not
  `/`, discovery fetches the site's home page (`<origin>/`) and takes the feeds it advertises or offers, before the
  conventional-path probe and the scrape. They are listed first; with the scrape fallback on, the entered page's own
  scraped candidate follows them, so a section page someone means to scrape keeps that choice. A home page that fails
  to load changes nothing (today's path continues); a 429 from it ends discovery as a 429 from the page does.
- **Only the page's address travels.** The code holds the install's absolute address and reads `location.href`; no
  token, no title, no page content. Signed out, the login comes first and the page opens after it (#2999).

## Behaviour

- **Settings section "Bookmarklet"** (icon `bookmark_add`, general group, after "Import and export").
- **Two groups**, titled "Read the page" and "Find the page's feeds" (translated), each with its drag link and its code.
- **Drag link.** A button-styled link labelled "Open in Feed Reader" (translated); its text becomes the bookmark's name.
  A click on it in settings does not run it: it shows a toast "Drag this link to your bookmarks bar".
- **Second drag link** "Subscribe in Feed Reader" for discovery, in its own group with its own Copy. Distinct names
  matter for Chrome on Android, where a bookmarklet runs by typing its name.
- **Copy.** Each code in a read-only monospace field with a "Copy" button (CDK `Clipboard`, the same confirmation toast
  as the summary's copy).
- **Explanations below the controls** (design-language rule for long explanations), one short entry per browser:
  - On a phone, first: "Open a web page" → "Paste and open" in the reader is easier.
  - Desktop: drag a link to the bookmarks bar.
  - Chrome on Android: save any bookmark, replace its address with the copied code, then type the bookmark's name in
    the address bar and tap the suggestion.
  - Safari on iPhone and iPad: save any bookmark, edit it, replace its address with the copied code.
  - Firefox for Android: may not run bookmarklets; use "Open a web page" there.
  - Signed out: you sign in first, then the page opens.
  - If nothing opens: the browser blocked the new tab; allow pop-ups for the page you are on.
- Texts in en, de, fr, es.

## Design

- **`buildBookmarkletCode(readerAddress)`** (pure function, `settings/bookmarklet/`): returns
  `javascript:void(window.open(<JSON string of address>+encodeURIComponent(location.href),"_blank","noopener"))` with every `%` in the
  result written as `%25`, because a browser percent-decodes a `javascript:` URL before running it. `JSON.stringify`
  escapes quotes and backslashes; a subpath with percent-escapes survives the decode.
- **`?subscribe=` in the reader.** A shell-scoped service reads the parameter, removes it with `replaceUrl`, and calls
  `RefreshActions.addFeed(url)` with discovery started; `AddFeedDialogData` gains `startDiscovery?: boolean`, and the
  dialog submits once on init when it is true. Subscribing then behaves exactly as from the dialog today.
- **The discovery address** is `new URL('?subscribe=', document.baseURI)`, built like the open address below.
- **The open address** is `new URL('?open=', document.baseURI)`, computed in the browser, never from server config:
  an install reached through Tailscale, a Cloudflare tunnel or a LAN name gets a bookmarklet for the host the settings
  page was opened on, and `<base href>` carries the subpath (`/reader/` on Strato). A user who reaches the install under
  two hosts gets the one they made the bookmarklet from.
- **The narrow sanitizer bypass.** Angular rewrites a bound `javascript:` href to `unsafe:javascript:`. A directive
  `[appBookmarkletHref]` sets the attribute through `Renderer2.setAttribute` and accepts only a value that starts with
  `javascript:void(window.open(`, throwing otherwise, so it cannot become a general bypass. `DomSanitizer` is banned by
  the lint rule from #2711, and this keeps that ban untouched.
- No new endpoint, so §6 of the native-client checklist does not apply. The one backend change is in `FeedDiscovery`.

## Not included

- Phone share targets (#3002).
- A fragment address to keep the page out of the access log (see Rulings).

## Testing

- Unit: the code for a root install and a subpath, a subpath with a percent-escape and a quote; the code run through
  `decodeURIComponent` and `new Function` calls `window.open` with the expected address, `_blank` and `noopener` (against stubs).
- `?subscribe=`: opens the dialog with the address and discovery started, removes the parameter with history
  replaced, ignores an empty value; the dialog without `startDiscovery` does not discover on open.
- Discovery: an article page without feed links whose home page advertises one lists the home page's feed; with the
  scrape fallback on, the article's scraped candidate follows it; a page at `/` fetches no second page; a failing home
  page leaves today's result; a 429 from the home page throws as for the page; a page that advertises its own feed never
  fetches the home page.
- Component: each link's `href` is the code (not `unsafe:`), a click is prevented and shows the toast, Copy copies the
  code and confirms; the directive refuses another `javascript:` value.
- Live: desktop, run the code on an external page and on a site with a strict Content-Security-Policy, signed in and
  signed out; a look at the section on desktop and phone.
- **On devices (Lars):** Safari on iPhone/iPad, Chrome on Android, Firefox for Android.

## Framework check

**Installed:** using CDK `Clipboard` for the copy and `Renderer2` for the one attribute write. `DomSanitizer
.bypassSecurityTrustUrl` does not fit: its import is banned app-wide by the ESLint rule from #2711, and a directive that
only accepts the bookmarklet's own shape is narrower than a trusted value that could be bound anywhere.
**Not installed:** nothing applies; a bookmarklet is a string, no library builds it better.
