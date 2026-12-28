# Organise page: a group per network — design (#3311)

## Intent

On Settings › Organise every untagged Bluesky, Mastodon and Lemmy feed sits in "Untagged", between the RSS feeds. Lars
wants them better organised. The sidebar and Settings › Visibility already give each network its own section; Organise
follows them.

## Behaviour

- **Groups:** tags, then one group per network that has feeds (Bluesky, Mastodon, Lemmy), then Untagged. A network holds
  its subgroups, Searches and Feeds (Communities on Lemmy), each only while it has feeds, and below them the account
  feeds and the saved feed. A network without feeds has no group.
  A closed network is one line; its subgroups show once it is open.
- **Untagged** holds the feeds with no tag and no network.
- **A tagged network feed** shows under its tag and in its network, as in the sidebar.
- **Every feed is somewhere:** an empty saved feed of a network stays listed, in its network, though the sidebar hides it.
- **Count and checkbox** of a network cover all its feeds, the subgroups' included. A tag's stay its own feeds only.
- **Order** in a network is the sidebar's and fixed: no arrows on rows or heads, and no sorting by drag.
- **Drag:** a network feed dropped on a tag gets the tag and stays in its network. A network takes no drops. Untagged
  takes no network feed.
- **Tags filter** lists the networks that have feeds, after "Untagged" and before the tags. Its "Untagged" means the
  same as the group. A title or tag filter hides groups and subgroups without a match, as it does for tags.
  A ticked network keeps its box when its last feed goes.
- **Expand all, collapse all** and the remembered open groups cover networks and subgroups.
- **Look:** the tag panel as it is. A network is led by its logo, a subgroup by its sidebar glyph. For screen readers a
  subgroup's controls name the network too: "Bluesky – Searches".

## Drop position on Untagged

`FeedTagMove` places a feed dropped on the untagged list by an index among all untagged feeds, network feeds included.
The sidebar's Feeds list leaves those out, so a drop there can already land in the wrong place, and Organise would now
do the same. The move counts only feeds without a network, as `FeedGroupDql` defines the Feeds list.

The position counts the feeds below the pinned Saved articles. Every client shows that feed first whatever its stored
position, where it usually stands last, so an index counting it would place the drop one feed too low. The server
leaves it out of the list it splices into, and the client subtracts its row from the drop index. Sorting it first on
the server is not enough: the sidebar hides an empty saved feed that Organise lists.

## Approaches

1. **Network groups derived from the feeds (chosen).** Same grouping on all three surfaces, nothing stored.
2. **A real tag per network, made automatically.** Would clutter the tags everywhere else.
3. **One "Social" group for all three.** Does not match the sidebar.

## Decided by Lars

Approach 1 with the behaviour above, approved in chat. The builder's calls: the filter's order, the screen reader names,
keeping the empty saved feed listed (it is on the page today), and the drop position fix.

## Framework check

**Installed:** using `@angular/cdk/drag-drop` as the page does: `cdkDropListEnterPredicate` for what a group takes,
`cdkDropListSortingDisabled` for the fixed order. The grouping is `buildSocialSections`, already in the reader.
**Not installed:** nothing applies.
