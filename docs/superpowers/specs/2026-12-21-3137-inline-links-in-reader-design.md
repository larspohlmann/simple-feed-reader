# Open an article's inline links in the reader — design

Issue: #3137. Direction chosen by Lars on 2026-12-21; this document awaits approval.

## Intent

Lars wants the option to open any inline link of an article in the app's reader, without cluttering the page, and
working well on a phone. The choice is made per link; a plain tap or click keeps opening the original.

## Goals

- A preference, **off by default** (Lars). Off means no listener, no style and no change to any link.
- Touch: holding a link opens the action sheet with *Open in reader*, *Open original*, *Copy link*, *Share*
  (*Share* only where the system offers it).
- Fine pointer: hovering or keyboard-focusing a link shows an "Open in reader" bubble beside it.
- Back returns to the article the link was in, at its reading position.
- Works in every article body: feed articles in reader and original mode, and link pages, so links can be followed onward.

## Non-goals

- No setting that makes a plain tap open the reader.
- No links outside the article body: lists, comments, summaries and link cards stay as they are.
- No visible mark on links, and no hint that teaches the gesture beyond the preference's description.

## Approaches

- **Hold on touch, bubble on hover** (picked by Lars): a choice per link and nothing on the page at rest. Costs
  discoverability, which the opt-in preference answers, and replaces the phone's own link menu.
- **A setting that sends every tap to the reader:** no gesture, but all or nothing; shops and web apps read badly there.
- **A tap asks:** easy to find, but one more tap on every link.
- **An icon after each link:** always visible, clutters link-heavy text, too small to hit.

## Design

**Preference.** `articleLinkMenu`, a boolean stored on the account like `confirmMarkRead` and changed through the same
`PATCH /api/me/preferences`: `ReadingSettings`, its change object, request, `MeJson`, the backup line and
`docs/backup.md`, plus a migration (default false) for MySQL and SQLite. It is a toggle in Settings → Preferences, below
the mark-read confirmation, with a short description under its title (Lars):

| | Title | Description |
|---|---|---|
| en | Open article links in the reader | Hold a link on a touch screen, or point at it with the mouse, to get “Open in reader”. A normal tap or click still opens the original page. |
| de | Artikel-Links im Reader öffnen | Halte einen Link auf dem Touchscreen gedrückt oder zeige mit der Maus darauf, um „Im Reader öffnen“ zu erhalten. Normales Tippen oder Klicken öffnet weiterhin die Originalseite. |
| fr | Ouvrir les liens des articles dans le lecteur | Maintenez le doigt sur un lien, ou survolez-le avec la souris, pour afficher « Ouvrir dans le lecteur ». Un appui ou un clic normal ouvre toujours la page d'origine. |
| es | Abrir los enlaces de los artículos en el lector | Mantén pulsado un enlace en la pantalla táctil, o pasa el ratón por encima, para ver «Abrir en el lector». Un toque o clic normal sigue abriendo la página original. |

**Which links.** `http(s)` links in the body. Left out: links around a picture (the lightbox owns those), jumps within
the page, and other schemes. One pure function decides, for both pointers.

**Touch.** A hold of about 500 ms opens the sheet, titled with the link's host. Moving, scrolling or a second finger
cancels it, so the back-swipe and scrolling win. The click after a hold is swallowed. Safari's own callout is
suppressed on these links only while the preference is on. Android's `contextmenu` is prevented for touch only; a
mouse right-click keeps the browser's menu.

**Fine pointer.** One bubble per article, not one per link, anchored to the hovered line of a wrapped link. It appears after a
short delay, stays while the pointer moves onto it, and closes on leave, Escape and scroll. It yields to the selection bubble.

**Opening.** `UrlOpener.open()` as it is: the user's own article if there is one, else the page in the link
reader. The jump is recorded in `RelatedTrail` right before the navigation, so back steps to the article. A refused
address shows the existing problem toast. Offline, *Open in reader* is not offered.

**No new endpoint**, so nothing changes for an iOS client beyond one more preference field.

## Risk, checked first

Holding a link on an iPhone may still start a text selection or show Safari's callout. The first step is a throwaway
probe on a real iPhone. If the hold does not feel right there, work stops and Lars decides; the fallback is a tap that asks,
on touch only.

## Testing

- Unit: which links qualify; hold, cancel and swallowed click; bubble lifetime; nothing attached while the preference is off.
- Backend: the preference's default, patch, profile and backup round trip; the migration on both engines.
- Playwright, with a stubbed article: open from a link, then back to the article.
- Live: iPhone in portrait, Android emulator, desktop.

## Framework check

- **Installed:** using the CDK overlay for the bubble, `ActionSheet` (CDK Dialog) for the sheet, and Angular Router through
  `UrlOpener` and `RelatedTrail`. The CDK has no hold gesture; its drag delay does not fit, because nothing is dragged.
  Backend: the validated payload and Doctrine column the other preferences use.
- **Not installed:** a gesture library such as Hammer.js does not fit: one hold timer is less than a dependency.
