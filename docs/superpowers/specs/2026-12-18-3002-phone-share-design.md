# Share a web page to the reader from a phone (#3002)

## Intent

On a phone, a page found in another app or the browser should reach the reader from the share
sheet: to read it, or to find its feeds. This works like the two bookmarklets from #3001, which cover
the desktop. #2999 built `/?open=<url>`, #3001 built `/?subscribe=<url>`; this issue only gets a
shared address to one of them.

## Goals

- **Android:** the installed app appears in the share sheet. Sharing opens the app with a choice:
  "Read the page" / "Find its feeds".
- **iPhone/iPad:** Safari supports no share target
  ([WebKit 194593](https://bugs.webkit.org/show_bug.cgi?id=194593)), so the settings explain how to
  build two Shortcuts by hand, "Open in Feed Reader" and "Subscribe in Feed Reader", with this
  install's address filled in.
- **Settings:** the Bookmarklet section becomes one section that shows only what fits the device:
  bookmarklets on desktop, the share sheet on Android, Shortcuts on iPhone/iPad.

## Non-goals

- No signed `.shortcut` file and no iCloud link (decided: option 3, written instructions).
- No backend change: `?open=` and `?subscribe=` already do the work.
- No switch to view another device's instructions.
- No share target for files or images; only `title`, `text` and `url`.

## Decided

| Question | Decision |
|---|---|
| Shortcut delivery | Step-by-step instructions with the install's address and a Copy button (no file, no iCloud link) |
| Feed discovery | Included on both platforms, as with the bookmarklets |
| Android with one share target | Sharing asks each time: "Read the page" / "Find its feeds" |
| Settings | One section that shows only the current device's instructions |
| Section title | "Send to reader", route `send-to-reader` (my call; Lars asked for shorter than "Send pages to the reader") |

## Design

### Android share target

- `manifest.webmanifest` gains
  `"share_target": { "action": "./", "method": "GET", "params": { "title": "share_title", "text": "share_text", "url": "share_url" } }`.
  The prefixed names keep them apart from the app's own query parameters.
- A frontend service, provided where `UrlOpener` is, reacts to any of the three parameters. It takes the
  first `http://` or `https://` address it finds, checking `share_url` first, then `share_text`, then
  `share_title`. It also finds an address inside surrounding text ("Look at this https://… via app").
- It removes the share parameters from the address (replace, not push), then opens a small dialog with
  the page's address and two buttons: "Read the page" navigates with `open=<url>`, "Find its feeds"
  with `subscribe=<url>`. Both then follow the existing flows, the login return and error toasts included.
  Closing the dialog does nothing.
- Nothing usable shared: a toast "No web address in what was shared", and the parameters are removed.
- Signed out: the share parameters survive the login the way `open` does, and the dialog appears after sign-in.
- Works only in the installed app on Chromium browsers.

### iPhone/iPad Shortcuts

Instructions for each of the two Shortcuts, in short numbered steps:

1. In Shortcuts, create a new shortcut and turn on "Show in Share Sheet" (accepting URLs and Safari web pages).
2. Add "URL Encode" with the Shortcut Input.
3. Add "Text" with the copied address followed by the encoded result:
   `<install>/?open=` or `<install>/?subscribe=`, with a Copy button for the prefix.
4. Add "Open URLs" with that text.
5. Name it "Open in Feed Reader" / "Subscribe in Feed Reader".

The install's address comes from `document.baseURI`, as for the bookmarklets, so tailnet, tunnel and subpath installs work.
The notes below the controls say that the Shortcut opens Safari, which keeps its own login, so Home Screen
users sign in once more there, and that "Open a web page" → "Paste and open" in the app is the alternative.

### Settings section

- The section is renamed "Send to reader" and its route moves from `bookmarklet` to `send-to-reader`; `/settings/bookmarklet` redirects to it.
- Device: `isAppleMobile(navigator)` → iPhone/iPad; `/Android/` in the user agent → Android; else desktop.
- Desktop: today's bookmarklet content, unchanged.
- Android: a short explanation: install the app ("Add to Home screen" / "Install app"), then share a page
  and pick Feed Reader. Firefox for Android has no share target: use "Open a web page" there.
- iPhone/iPad: the two Shortcut groups and the notes.
- Long explanations go in the untitled group below the controls, as a definition list (standing UI ruling).
- New strings in en, de, fr, es.

## Framework check

**Installed:** Angular router query params (via `injectQueryParameters`), CDK `Dialog` for the choice,
CDK `Clipboard` for the Copy buttons, Transloco for the strings, all already used by `UrlOpener` and the
Bookmarklet section. The Web Share Target API is a manifest entry, no code library.
**Not installed:** nothing applies. A UA-parsing package would only replace two existing regexes.

## Left to the builder

- Exact strings and the section's icon.
- Whether the share receiver is a separate service or part of `UrlOpener`.
- How the share parameters survive the login, following what `open` does today.
