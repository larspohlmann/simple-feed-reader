# The browser tab shows an amber dot while new posts wait — design (#3299)

## Intent

The new posts pill (#3295) is only seen with the reader's tab in front. Lars wants the browser tab to show it too, "like
we see for new network notifications, but in a different color".

## Behaviour

- **When:** the tab icon carries an amber dot exactly while the open list has new posts waiting (`NewPostsWatch.pending`).
  Loading them, closing the pill or leaving the list removes it.
- **Both at once:** the red dot of an unseen notification (#2515) wins. Amber follows once the notifications are seen.
- **In the background:** a hidden tab looks for new posts too, but only until it has found some. What arrives after that
  is read when the reader is back. That is one or two page reads per absence, and none when nothing arrived in the list.
  Only while the reads find nothing (they fail, or the posts are dated too old for the first page) does each further
  arrival cost two more.
- **Delay:** for its first 30 minutes a hidden tab keeps the rhythm of an open one (#3302): it reads the change marker
  every 30 seconds and fetches the counts when it moved, or after five minutes at the latest. From then on it fetches
  the counts every five minutes, so the dot can come that much later than the posts. A browser may slow the timers of a
  hidden tab further; Chrome runs them once a minute, after five hidden
  minutes at the latest.
- A home-screen app has no tab and shows nothing.

## Look

The dot of `favicon-unseen.svg`, same place, size and ring; only the fill differs: `#c98a1b` on a light browser,
`#e6b75c` on a dark one. The 32 px PNG, for browsers without SVG icons, carries the light colours.

## Approaches

1. **The dot follows the pill, and a hidden tab reads the page until it finds posts (chosen).** The dot never promises
   posts the pill does not offer.
2. **The dot follows the counts alone.** No page read, but it could light with no pill waiting on the return: a post
   dated too old for the first page moves the count as well.
3. **Two dots, one per kind.** Nothing hides anything, but the icon is crowded at 16 px.

## Decided by Lars

Amber, from three colours at tab size; the rest as proposed with them.

## Framework check

**Installed:** using the two existing services, the icon swap of #2515 and `NewPostsWatch`. Angular has no favicon API;
`Title` sets text only.
**Not installed:** nothing applies. The Badging API marks installed apps, not tabs.
