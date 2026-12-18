# Bookmarklet: open the current web page in the reader (#3001)

Status: rulings below decided in the session on 2026-12-18 under the standing autonomy rule; open to Lars's review.

## Intent

From any web page in a desktop browser, one click on a bookmark opens that page in the reader. It builds on the address
`/?open=<encoded url>` from #2999, which already opens a page, survives the login redirect and replaces itself in the
history.

## Rulings

- **Address: `/?open=` as it is.** #2999 left open whether the bookmarklet should keep the page's address out of the web
  server's access log (a fragment instead of a query). Log exposure was accepted as an edge in #2999; the bookmarklet
  uses the existing address and adds no second one.
- **Same tab.** `location.href = …`: no popup blocker, works the same from the bookmarks bar, the Chrome address bar and
  Safari's bookmark list. Back from the reader returns to the page, as `?open=` replaces itself.
- **Only the page's address travels.** The code holds the install's absolute address and reads `location.href`; no
  token, no title, no page content. Signed out, the login comes first and the page opens after it (#2999).

## Behaviour

- **Settings section "Bookmarklet"** (icon `bookmark_add`, general group, after "Import and export").
- **Drag link.** A button-styled link labelled "Open in Feed Reader" (translated); its text becomes the bookmark's name.
  A click on it in settings does not run it: it shows a toast "Drag this link to your bookmarks bar".
- **Copy.** The code in a read-only monospace field with a "Copy" button (CDK `Clipboard`, the same confirmation toast
  as the summary's copy).
- **Explanations below the controls** (design-language rule for long explanations), one short entry per browser:
  - On a phone, first: "Open a web page" → "Paste and open" in the reader is easier.
  - Desktop: drag the link to the bookmarks bar.
  - Chrome on Android: save any bookmark, replace its address with the copied code, then type the bookmark's name in
    the address bar and tap the suggestion.
  - Safari on iPhone and iPad: save any bookmark, edit it, replace its address with the copied code.
  - Firefox for Android: may not run bookmarklets; use "Open a web page" there.
- Texts in en, de, fr, es.

## Design

- **`buildBookmarkletCode(openAddress)`** (pure function, `settings/bookmarklet/`): returns
  `javascript:void(location.href=<JSON string of openAddress>+encodeURIComponent(location.href))` with every `%` in the
  result written as `%25`, because a browser percent-decodes a `javascript:` URL before running it. `JSON.stringify`
  escapes quotes and backslashes; a subpath with percent-escapes survives the decode.
- **The open address** is `new URL('?open=', document.baseURI)`, computed in the browser, never from server config:
  an install reached through Tailscale, a Cloudflare tunnel or a LAN name gets a bookmarklet for the host the settings
  page was opened on, and `<base href>` carries the subpath (`/reader/` on Strato). A user who reaches the install under
  two hosts gets the one they made the bookmarklet from.
- **The narrow sanitizer bypass.** Angular rewrites a bound `javascript:` href to `unsafe:javascript:`. A directive
  `[appBookmarkletHref]` sets the attribute through `Renderer2.setAttribute` and accepts only a value that starts with
  `javascript:void(location.href=`, throwing otherwise, so it cannot become a general bypass. `DomSanitizer` is banned by
  the lint rule from #2711, and this keeps that ban untouched.
- Frontend only. No backend endpoint, so §6 of the native-client checklist does not apply.

## Not included

- Phone share targets (#3002).
- A fragment address to keep the page out of the access log (see Rulings).

## Testing

- Unit: the code for a root install and a subpath, a subpath with a percent-escape and a quote; the code run through
  `decodeURIComponent` and `new Function` sets `location.href` to the expected address (against a stub `location`).
- Component: the link's `href` is the code (not `unsafe:`), a click is prevented and shows the toast, Copy copies the
  code and confirms; the directive refuses another `javascript:` value.
- Live: desktop, run the code on an external page and on a site with a strict Content-Security-Policy, signed in and
  signed out; a look at the section on desktop and phone.
- **On devices (Lars):** Safari on iPhone/iPad, Chrome on Android, Firefox for Android.

## Framework check

**Installed:** using CDK `Clipboard` for the copy and `Renderer2` for the one attribute write. `DomSanitizer
.bypassSecurityTrustUrl` does not fit: its import is banned app-wide by the ESLint rule from #2711, and a directive that
only accepts the bookmarklet's own shape is narrower than a trusted value that could be bound anywhere.
**Not installed:** nothing applies; a bookmarklet is a string, no library builds it better.
