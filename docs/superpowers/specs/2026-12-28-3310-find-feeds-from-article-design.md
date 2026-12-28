# Find feeds for the site of an article — design (#3310)

## Intent

Lars: "when i open an article in the reader, which is not part of a subscription (e.g. through a link-card or the
bookmarklet) i want a button in the header which lets me discover feeds for that site"; then "include articles i open
from e.g. bubbles". A good article should lead to its site's feed in one press.

## Approaches

- (Picked) **A button that opens the add-feed dialog** for the article's address and starts looking at once. Discovery
  already checks a page, its site's home page and the usual feed paths.
- Looking in the background and showing the button only when a feed exists: extra requests to a site for every article.
- A small popover of its own: a copy of the dialog.

## Where it shows

| Article | Button |
|---|---|
| Page opened from a link card or by address (link reader), also when it could not be loaded | yes |
| Article in "Saved articles" | yes |
| Article a feed links to on another site (the byline's "Site · via Feed": Bubbles, Hacker News) | yes, for the article's own site |
| Article of its site's own feed, post of a social feed | no |

A site already subscribed to keeps the button: the dialog says "Already subscribed — open feed".

## Behaviour

- `rss_feed` icon, chosen by Lars, and "Find feeds" (de "Feeds finden", fr "Trouver des flux", es "Buscar feeds"), first
  of the bar's flags: before Labels, Keep and Favorite. Icon only on a phone, like its neighbours. Disabled offline.
- Subscribing opens the new feed, as everywhere else. Closing the dialog leaves the article as it was.
- **Icons by pane width.** The article bar shows icons only while its pane is 51rem (816px) or narrower, as the list header
  goes by its own width (#1127); until now it went by the window (560px). Measured in one line, French needs 811px with
  seven buttons, and an iPad in portrait leaves the pane 428px, where Favorite was cut off before this change. Lars chose
  this over an icon-only Find feeds, knowing that a 1024px split view then shows icons on every article.
- **Narrow pane.** An entry's bar holds six 44px buttons, 356px of a 375px screen; a seventh needs 404px. Where the button
  joins an entry's bar and the pane is a phone's width (`$bp-sm`) or less, Share leaves the bar; the Share disc in the
  corner stays.

## Not built

- No backend change, no new endpoint, no setting, no check whether the site has a feed.

## Framework check

**Installed:** the CDK `Dialog` through `RefreshActions.discoverFeeds()`, `appListAction`, `appNeedsServer`.
**Not installed:** nothing applies; the feature joins two existing parts.

## iOS client

Nothing changes on the wire: `POST /api/feeds/discover` and the entry's `articleSite` exist.
