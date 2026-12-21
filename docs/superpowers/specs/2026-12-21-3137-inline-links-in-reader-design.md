# Open an article's inline links in the reader — design

Issue: #3137. Approved by Lars on 2026-12-21.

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
- Works in the text of comments under an article, and in a thread's further posts (Lars, 2026-12-21).

## Non-goals

- No setting that makes a plain tap open the reader.
- No links outside an open article's text and comments: lists, summaries, quoted posts and link cards stay as they are,
  and so do a comment's author and time links.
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
the mark-read confirmation, marked "Experimental" like the scraping setting (Lars), with a short description under its
title (Lars):

| | Title | Description |
|---|---|---|
| en | Open links in articles and comments in the reader | Hold a link on a touch screen, or point at it with the mouse, to get “Open in reader”. A normal tap or click still opens the original page. |
| de | Links in Artikeln und Kommentaren im Reader öffnen | Halte einen Link auf dem Touchscreen gedrückt oder zeige mit der Maus darauf, um „Im Reader öffnen“ zu erhalten. Normales Tippen oder Klicken öffnet weiterhin die Originalseite. |
| fr | Ouvrir les liens des articles et commentaires dans le lecteur | Maintenez le doigt sur un lien, ou survolez-le avec la souris, pour afficher « Ouvrir dans le lecteur ». Un appui ou un clic normal ouvre toujours la page d'origine. |
| es | Abrir los enlaces de artículos y comentarios en el lector | Mantén pulsado un enlace en la pantalla táctil, o pasa el ratón por encima, para ver «Abrir en el lector». Un toque o clic normal sigue abriendo la página original. |

**Where.** Article body, comments and thread posts are separate server-HTML elements, so each is marked as a region with a
directive, the way `appSelectionRegion` marks text for the selection menu. One service per article page owns the
hold, the sheet and the bubble for all regions; listeners sit on the region, so reloaded comments need no rewiring.

**Which links.** `http(s)` links in those regions. Hashtags and mentions (link text that is one word starting with `#`
or `@`, so "#1 reason to switch" is an ordinary link) lead to profile and tag pages the reader cannot show: they get
the sheet without *Open in reader*, since the phone's own menu is off for them too, and no bubble. Left out, with the
phone's own menu intact: links with a picture in them (the lightbox owns those), jumps within the page, and other
schemes. The style that turns the phone's menu off covers exactly the links that get the sheet.

**Which address.** With a Mastodon or Lemmy account connected, article links are rewritten to the user's own instance. The
sheet's title, *Open in reader*, *Copy link*, *Share* and the bubble use the article's own address; *Open original* goes
where a tap goes.

**Touch.** A hold of about 500 ms opens the sheet, titled with the link's host. Moving, scrolling or a second finger
cancels it, so the back-swipe and scrolling win. The click after a hold is swallowed. Safari's own callout is
suppressed on these links only while the preference is on. Android's `contextmenu` is prevented for touch only; a
mouse right-click keeps the browser's menu.

**Fine pointer.** One bubble per article page, not one per link, anchored to the hovered line of a wrapped link. It appears after a
short delay, stays while the pointer moves onto it, and closes on leave, Escape and scroll. It yields to the selection bubble.
The first hovered line of a wrapped link counts: the bubble does not jump to another line of the same link.

**Opening.** The address goes to the existing `POST /api/reader/open`.
- A page the user has no article for opens as a layer over the article, as a comment's link card does. The article and
  its loaded comments stay in place beneath, so back lands on the same comment.
- From a link page, or when the user has an article of the address, it is the next stop of `RelatedTrail`, recorded right
  before the navigation. Back returns at the remembered position; the comment thread comes from its one-hour cache.
- A refused address shows the existing problem toast. Offline, *Open in reader* is not offered.

**No new endpoint**, so nothing changes for an iOS client beyond one more preference field.

## The hold on an iPhone (probed 2026-12-21, Brave on iOS 26.5)

Lars tested eight variants on his iPhone and picked the one below ("H is best"). The sheet opens at 500 ms; about 150 ms
later iOS starts its own text selection and takes the nearest selectable text, even in the sheet that has just opened.
What works, and all of it is needed:

- links in a region have no callout, cannot be selected and cannot be dragged;
- from the hold until 300 ms after the finger lifts, nothing on the page can be selected.

No click followed any hold on iOS. The click is still swallowed, for browsers that send one.

Unselectable links would drop out of copied text. So links become selectable again as soon as the page has a selection
(`ArticleSelection.offer`). This last part was not probed and is checked on the iPhone before the merge, together
with Safari itself.

## Testing

- Unit: which links qualify; hold, cancel and swallowed click; bubble lifetime; nothing attached while the preference is off.
- Backend: the preference's default, patch, profile and backup round trip; the migration on both engines.
- Playwright, with a stubbed article: open from a link, then back to the article; the same from a comment far down the page.
- Live: iPhone in portrait, Android emulator, desktop.

## Framework check

- **Installed:** using the CDK overlay for the bubble, `ActionSheet` (CDK Dialog) for the sheet, and Angular Router through
  `UrlOpener`, `LinkReaderNavigation` and `RelatedTrail`. The CDK has no hold gesture; its drag delay does not fit, because nothing is dragged.
  Backend: the validated payload and Doctrine column the other preferences use.
- **Not installed:** a gesture library such as Hammer.js does not fit: one hold timer is less than a dependency.
