# A pill offers the posts that arrived while a list is open — design (#3295)

## Intent

While a list is open, posts keep arriving: the worker sweeps the feeds, another device refreshes. Today only the
sidebar counts move, and the list shows what it loaded. Lars wants "a small overlay at the top which lets me update
the list", which he "can also close without updating the list".

## What the reader sees

```
┌ All items  125442                 Refresh  Newest first  All posts  Mark all read ┐
└───────────────────────────────────────────────────────────────────────────────────┘
                            ╭───────────────────┬─────╮
                            │  ↑  12 new posts  │  ✕  │
                            ╰───────────────────┴─────╯
   ZDFheute Nachrichten · 1 hr. ago
   Good News 2026: Das hat euch glücklich gemacht
```

- The pill hangs under the list header, centred in the list column, over the rows.
- A tap on "12 new posts" puts those posts above the list and lands at the top; the rows below stay as they are. A
  divider labelled "Earlier posts" parts the two (#3300, see "New posts above the list").
- A tap on ✕ closes the pill for as long as the reader stays in that list, and leaves the list alone.
- It never closes on a timer.

## Look

Lars picked variant A of the visual round, the quiet pill, with the plain rim (not the accent hairline). The mockups
were injected into the real reader; the sign-off is on the real component.

| Property | Value |
|---|---|
| Box | one round-ended box (`--radius-pill`) holding two buttons |
| Fill | `--surface-2` |
| Rim | the neutral pill's: `glass-rim.filled(var(--surface-2), var(--border), control)` |
| Shadow | `0 4px 16px rgb(0 0 0 / 16%)` |
| Text | `--fs-sm`, `--lh-normal`, `--text-primary`, weight 400 |
| Show button | `arrow_upward` at `--icon-sm` in `--accent`, `--space-2` before the text; padding `--space-2` block, `--space-4` start, `--space-3` end |
| Close button | `close` at `--icon-sm` in `--text-muted` at 75 % opacity; padding `--space-2` block, `--space-3` start, `--space-4` end |
| Divider | 1px `--border` between the two buttons, flat |
| Place | centred in the list column, `--space-3` below the list header's lower edge |
| Layer | over the rows, under the list header |

The mockup drew a bare 1px border; the app gives every full border the glass rim, so the pill takes the neutral
pill's rim. The pill is not an `[appPill]`: that is one word or one action, and this box holds two.

It follows the header's lower edge as the refresh pill does: when the bars retract on a scrolled phone, it rides up
with them. A coarse pointer keeps the drawn size and gets the `--tap-target` hit area on both buttons.

Not in the mockups, so shown at sign-off as proposals:

- Each button tints on hover (`--text-primary` at 7 %), on links-and-buttons terms as the `filled` pill does.
- The pill drops in from under the header on `--spring` and leaves on a plain 0.15 s fade; no motion under
  `prefers-reduced-motion`.

## Behaviour

- **Which lists:** every time-ordered list on the route: All items, one feed, a tag, a group, a network, Favorites,
  Kept, labels, Shared, Liked, Viewed, Your stream, the saved searches and one saved search; in the list layout and
  both magazine layouts. Not For you, Trending, a Trending story's page, notifications or search results.
- **Only newest first.** In oldest-first order new posts join the far end, where paging reaches them.
- **Only a list that shows rows.** An empty list already reloads itself when its count rises (`EmptyListReload`).
- **What counts as new:** a row of the fresh first page that holds a post with a higher id than every post the list
  shows. Ids rise with arrival, so a post that merely moved onto the first page (because the reader read others) is
  as a rule not counted, nor is an old post favourited on another device; the third limit under Detection is the
  exception.
- **The count** is rows. A fresh page full of new rows with more behind it reads "100+ new posts".
- **Hidden while** the list loads, a refresh runs, the pull-to-refresh tray is out, the list's error banner shows
  or the reader is offline.
- **Gone after** its own tap, any reload of the list or a switch to another list.
- **Closed means closed for the stay.** However many posts arrive, the pill stays away through a reload, a refresh, a
  change of order or of the unread switch, and an article opened over the list; the reader reads no page meanwhile.
  Going to another list and coming back offers again. Nothing is stored beyond the session.
- **Accessibility:** the box is a polite status region, as the toast is. The show button's name is its text; the
  close button is named "Dismiss". After either button, focus moves to the list title.

## New posts above the list

A reload plans the whole magazine anew, and the planner may fold a new post into a source group, where the reader who
asked for it does not see it. So a tap reloads nothing (#3300):

- **The rows of the page already read** go above the list, without a request, and carry the account's read and saved
  marks as every row does. A row below that shows the same post or article goes, so nothing is listed twice.
- **The new posts are laid out on their own** and never folded into a source group, however many come from one feed.
  The rows below keep their layout and stay in the page.
- **One divider**, "Earlier posts", in the look of `<app-list-divider>`, in the list and both magazine layouts. After a
  second tap it stands under the latest posts, and the ones before belong to what is earlier. It goes when "Mark
  above read" leaves nothing above or below it. When the only new row leaves by itself, un-favourited for instance, it
  stays until the next reload, as the other dividers of the list do.
- **"Mark all read" covers the new posts**: the list counts as loaded when their page was read.
- **In a network's list or a network feed's the page read takes the list's place** (#3326, #3328): it goes by publish
  time, so a new post can sort past that page, and only the page's cursor leads there. The list is not fetched again, so in an
  unread list a post read since that page was taken still shows, as a read row. All its
  new posts go on top of the divider, also one that belongs further down: on Bluesky an older post is often published
  after the ones that just arrived (#3334). The next reload sorts them in.
- **"100+ new posts" does the same.** More posts than one page holds would leave a gap between the new ones and the
  old, and nothing in the list would say so.
- **Any reload of the list** (a refresh, another order, coming back later) lays everything out as one list again,
  without the divider.

## Detection

The counts poll already fetches what the sidebar and the list header show (#708), and the trigger comes with it:

- **A list drawn from feeds** (All items, a feed, a tag, a group, a network): the id of the newest post in any of its
  feeds. It moves with every arrival. The feeds' total does not: a feed keeps at most 2,000 posts, so in a full one
  every arrival pushes an old post out and the count stands (#3297).
- **Every other list:** its total number of posts, read ones included, since the unread number falls while Lars reads.

When the trigger moves after the list has loaded, the reader fetches the list's first page again, with the request the
list itself makes, and compares it with the rows on screen. The first counts to arrive are no move.

The main lists' first page comes from the list cache, which an import does not invalidate and the worker rebuilds each
minute; measured, the new posts showed up about a minute after the import. So the reader reads the page at once, and
once more 90 seconds later. A further change starts both reads over; a load of the list, a refresh, going offline or
closing the pill cancels them. A hidden tab reads until it has found posts, for its icon's dot (#3299); what arrives
after that is read when the reader is back.

- An import that adds nothing to the open list costs no request; one that does costs at most two.
- The reader's own marks on Favorites, Kept, Liked and Viewed move the total too, and counts that land after the list
  on a manual refresh move either trigger. Each costs up to two reads that find nothing.
- A first page is about 38 KB on the wire (188 KB of JSON).
- The page read serves the count and the tap, which does not fetch the list again.
- The first six pictures of the new posts load while the pill shows (#3328).
- A failed read changes nothing on screen; the second read or the next change tries again. Only when both
  reads of a change fail does the pill go.

Four limits:

- In a list not drawn from feeds, a clean-up that removes exactly as many posts as arrived in the same poll leaves the
  total as it was, and hides that change until the next one.
- A list opened within the minute the cache lags behind an import learns of those posts at the next change.
- A post imported late with an old date can sit beyond the loaded rows with the highest id. If it moves onto the first
  page, the next change counts it as new.
- Favorites, Kept, Liked, Viewed, Shared and labels are ordered by the mark. An old post marked on another device since
  the list loaded is not counted, and a tap leaves it out; the next reload shows it.

## Approaches

1. **Read the first page again when the counts say that posts arrived (chosen).** The same for every list, the count
   capped at the page size. The trigger comes with the counts poll and costs no request; an arrival costs up to two
   page downloads.
2. **A count endpoint.** Exact count and a tiny payload, but a new route and a query per list family (main lists,
   saved searches, Your stream) on both database engines.
3. **The sidebar's unread counts alone.** No page read at all, but reading lowers those counts while arrivals raise
   them, so the pill could not carry a number. The triggers of 1 do not fall by reading, but they say only that
   something arrived, so the number comes from the page.

Lars chose 1 for the small amount of code and because one rule covers every list.

## Wording

| | several | one | a full page |
|---|---|---|---|
| en | `{{count}} new posts` | `1 new post` | `{{count}}+ new posts` |
| de | `{{count}} neue Beiträge` | `1 neuer Beitrag` | `{{count}}+ neue Beiträge` |
| fr | `{{count}} nouveaux articles` | `1 nouvel article` | `{{count}}+ nouveaux articles` |
| es | `{{count}} entradas nuevas` | `1 entrada nueva` | `{{count}}+ entradas nuevas` |

The nouns are the ones the "All posts" switch uses in each language. The close button reuses `reader.dismiss`. The
divider reads "Earlier posts", "Frühere Beiträge", "Articles précédents", "Entradas anteriores".

## Decided by Lars

Variant A; the plain rim; reading the first page again; a trigger from the counts the reader polls anyway, not every
import; the newest post id in the counts response, for full feeds (#3297); a tap jumps to the top and puts the new
posts above the current list, with a divider, so that the planner cannot hide them (#3300); closing lasts for the stay
in the list; all time-ordered lists.

## My calls, to confirm at sign-off

Newest-first only; rows as the unit and "100+"; what hides it; the hover tint and the motion; the wording. For #3300:
the divider's label and look, one divider only, no folding among the new posts, the reload at "100+".

## Non-goals

- No new endpoint, no new dependency, no request beside the counts poll and the page reads.
- The list never reloads on its own while it shows rows.
- No setting to turn the pill off.
- The rest of the fresh page is not merged into the rows below; only its new rows are used.

## Framework check

**Installed:** using `rxResource` (`@angular/core/rxjs-interop`, public API since 22.0) for the read: it runs a
request per change of its params, takes the second answer of the same stream, and cancels what is still out. Using the
existing counts poll, `injectTabHidden`, `injectOffline`, `animate.enter`/`animate.leave`, Transloco and the
`tap-target` and `glass-rim` mixins. The CDK overlay and the `ToastService` do not fit: the toast is one slot at the
foot of the viewport, and this pill belongs to the list column and moves with its header.
**Not installed:** nothing applies; no package tells a list that its server copy moved, and the app has no push
channel to hang one on.
