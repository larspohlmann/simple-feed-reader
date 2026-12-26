# Hide YouTube Shorts in every list — design (#3283)

## Intent

Lars wants to exclude Shorts from his YouTube lists, with an option in Preferences. Asked how far it reaches, he said
"everywhere". Channels that post many Shorts crowd out their regular videos.

## Behaviour

- Settings → Preferences gets a switch, "Hide YouTube Shorts". It is per account and off by default.
- On, a Short is gone from All items, feed and tag lists, search, saved searches, labels, Viewed, For you, Your stream,
  Trending, related stories and the email digest, and from every count that goes with them.
- It covers Shorts already stored and new ones. Both directions take effect at once: open lists and the sidebar counts
  reload after the switch, as they do after a rule changes.
- As with a mute, a Short the reader favorited, kept, liked, shared or labelled by hand stays visible.
- A channel that posts only Shorts stays subscribed and looks empty.
- Hidden is not deleted or read: a Short opened by its own link still opens, and an unread one comes back unread.

## What counts as a Short

An entry whose own address is a YouTube `/shorts/` address, by the existing `YouTubeUrl::isShort()`. A regular post that
only links to a Short is not one.

## Approaches

- **Picked by Lars: A, mark each Short.** A stored mark and a plain preference. Instant both ways and no special case
  in the rules; costs a column on `entry` and a check in every list and count query.
- B, a mute rule behind the switch: list queries stay as they are, but older Shorts go only as the backfill reaches
  them, rules would need a kind without a term, and two places would control one thing.
- Ruled out: not storing Shorts (feeds are shared between accounts) and matching the address in each query (reads the
  address of every entry for each count).

## Shape

- **Mark:** `entry.is_short`, false by default, set wherever an entry is created: ingest, saved pages and the backup
  restore, which computes it from the address as it does `url_hash`. The entity takes the value; it imports no service.
- **Migration:** adds both columns and marks stored Shorts, on MySQL and SQLite. A SQLite rebuild of `entry` reinstalls
  the search index triggers and the partial parent index (CLAUDE.md, Gotchas).
- **Preference:** `user_reading_settings.hide_shorts`, sent as `hideShorts` through `PATCH /api/me/preferences` and
  `GET /api/me`, and carried in the backup. An older backup without it restores as off.
- **Filter:** the shared "not hidden" condition, `MutedEntryDql` and its native twin `MutedEntrySql`, also leaves out
  marked entries while the reader's preference is on, with the same exemptions. Every list and count goes through these
  two. A rule's own list and count of hidden posts stay about rules and do not include Shorts.
- **List cache:** a changed `hideShorts` drops the reader's cached pages; other preferences still leave them alone. A
  favourite, keep, like, share or hand label on a hidden Short has to refresh them too, as it does for a muted post.
- **Frontend:** a row in Preferences beside the existing switches, with the usual save-failed banner, in en, de, fr, es.
- `docs/features.md` gets a line.

The row, as proposed text:

```
Hide YouTube Shorts                                                    [ o]
Leaves Shorts out of every list, search and unread count.
Favorites, kept, liked, shared and labelled ones stay.
```

## Query cost

The unread count reads its columns from an index today, and the mark is not in it. Measure lists and counts with the
switch on and off, on MySQL and on SQLite, and extend an index where the plan needs it. `composer perf` pins the result.

## Tests that matter

- Each surface above leaves a Short out with the switch on and shows it with it off; another account is unaffected.
- Each exemption keeps a Short visible; the parity test covers the DQL and native conditions together.
- The migration marks stored Shorts on both engines. No other test runs a migration.
- A cached page shows no Short right after the switch.

## Not in this

- A choice per feed or tag, a list of the hidden Shorts, and vertical videos from other sites.

## Left to the builder

Class and method names, whether the shared condition is renamed now that it covers more than mutes, and the index.

## Framework check

**Installed:** using Doctrine ORM and Migrations for the columns, and the existing preferences request with its
validation. A Doctrine SQL filter does not fit: it would also hide Shorts from ingest, retention and backup.
**Not installed:** nothing applies; the mark is one boolean.
