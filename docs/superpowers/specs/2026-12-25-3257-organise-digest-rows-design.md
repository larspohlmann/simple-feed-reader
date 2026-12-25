# Saved searches and followed stories in organise mode, folders collapsed — design (#3257)

## Intent

Lars wants to switch the email digest on for a followed story from organise mode on his phone. Organise mode leaves out
followed stories and saved searches today, and forces most folders open.

## Goals

- Organise mode lists saved searches and followed stories, with their digest switch.
- Every folder in organise mode starts collapsed and opens on a tap.

## Non-goals

- Reordering saved searches or stories: both lists sort by unread.
- Any change to the drawer outside organise mode, to Settings → Email digest, or to the backend.

## Decided by Lars

- Both lists, not only followed stories.
- Folders start collapsed and expand by tap.

## Approaches

- **The row's ⋯.** The drawer's popup menu is less code. **Picked: the bottom sheet**, as every other ⋯ in organise mode
  opens one.
- **Open state.** Closing the drawer's own toggles would lose what the reader left open there, and part of it is stored.
  A signal in each component would need the same reset several times. **Proposed: one small service on the sidebar** that
  holds the open folders of organise mode and is emptied each time the mode starts.

## The lists

```
Organise                          Done
[ Favorites               ⋯  >  ]
[ Kept                    ⋯  >  ]
[ Labels                  ⋯  >  ]

[ Saved searches             >  ]
[ Followed stories           v  ]
[   Headline one       ✉     ⋯  ]
[   Headline two             ⋯  ]

[ Tags                    ⋯  >  ]
[ Feeds                      >  ]
[ Bluesky                 ⋯  >  ]
```

- One card after Favorites, Kept and Labels; saved searches first, as in the drawer. A list without rows shows no head,
  and with both empty there is no card.
- An open list shows every row, without "Show more", counts, links or a highlight for the open one. Rows have no handle.
- The ⋯ sheet has "Include in digest" as a check, then "Unfollow story" or "Remove saved search" (which asks first, as
  today). The envelope marks included rows.
- With mail or the account's digest off, the check and the envelope are gone and the removal stays, as in the drawer.
- Offline the card is inert, as in the drawer.

## The folders

- It covers Favorites, Kept, Labels, Saved searches, Followed stories, Tags, every tag, Feeds, the networks and the feed
  groups inside a network. The folder of the list that is open behind the drawer starts collapsed too.
- A tap on the head or its chevron toggles the folder. The handle still drags, and the ⋯ still opens the sheet. A feed
  group's title opens its list today; in organise mode it toggles like the rest.
- Each start of organise mode begins with everything collapsed. After Done the drawer shows its folders as before.
- A collection without label folders keeps no chevron.
- Dragging: a feed can be dropped on a collapsed tag. A feed dragged from a tag still opens Feeds while it moves, as
  today. To drag a feed from Feeds to a tag, Tags has to be open. A tag dropped into another opens that one.

## Left to the builder

Names, file split and tests; `docs/design-language.md` (Collection blocks, Digest rows, Phone) changes with it.

## Framework check

**Installed:** using the app's `ActionSheet` on the CDK dialog for the row sheets, and Angular signals for the open state.
`@angular/cdk/accordion` does not fit because it keeps the state in directives on the page, while the drop lists and the
tag tree read it from the component.
**Not installed:** nothing applies; the change is one set of open folders.
