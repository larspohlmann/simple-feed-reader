# Entry traits behind "hide this" preferences — design (#3285)

## Intent

Lars wants the new column on entries "to be more general, so other 'hide this' features will be able to use it as well
in the future". Today `entry.is_short` and `user_reading_settings.hide_shorts` (#3283) serve Shorts only.

## Behaviour

- Nothing a reader sees changes: the same switch, "Hide YouTube Shorts", off by default, with the same exemptions.
- A post can have several traits. It is hidden when its reader hides at least one of them, unless they picked it.

## Approaches

- **Picked by Lars: A, several traits per post.** One number per entry and one per account, compared by overlap. New
  traits need no new column, filter or index. The number is hard to read in the database; code and API use names.
- B, one kind per post: a readable word, but a sponsored Short would count as one or the other.
- Ruled out: a table of traits per post, an extra lookup per entry in every list and count.

## Shape

- **Trait:** an enum in `App\Enum`, one case so far, YouTube Short. Each case has a fixed bit and a fixed name for the
  API, `youtube_short`. A bit is never reused or renumbered, since it is stored. 31 fit a signed INT.
- **Entry:** `entry.traits`, INT, 0 by default, replaces `is_short`, in `idx_entry_feed_root` as well.
- **Account:** `user_reading_settings.hidden_traits`, INT, 0 by default, replaces `hide_shorts`.
- **Recognition:** one place decides an entry's traits. Ingest, saved pages and the restore ask it, instead of each
  asking whether the address is a Short.
- **Filter:** the shared condition hides an entry whose traits overlap its reader's hidden ones. Entries without traits
  skip the lookup.
- **API:** `hideShorts` becomes `hiddenTraits: {"youtube_short": false}` in `GET /api/me`, naming every trait. `PATCH`
  takes the same map and changes only the traits it names, so two switches, or an older app, never undo each other. An
  unknown name or a value that is no boolean is refused.
- **Backup:** `hideShorts` becomes a list of hidden trait names; a name this version does not know is skipped. An
  entry's traits are worked out again on restore.
- **List cache:** as today, but for a change to any hidden trait.
- **Frontend:** one signal and one setter take the trait's name. The row in Preferences and its texts stay.

## Migrations

The two of #3283 are replaced by two with new version numbers; no install has run the old ones but the dev database.
There, the old two are rolled back first and the new ones run after. Until this is merged, the dev database fits this
branch and not `develop`.

They mark stored Shorts through the feeds of YouTube only, as Lars asked for a fast migration: on 173,570 entries that
reads 9,711 of them, 0.27 s instead of 1.6 s on MySQL. A stored Short that came through another feed stays unmarked; the
dev data has none, and new ones are marked wherever they come from.

## Query cost

One more bit test for entries that have a trait. `composer perf` holds the plans. The counts and lists are timed on MySQL
against `develop` again, as `traits` is wider than `is_short` in the index.

## Tests that matter

- An entry with two traits hides when either is hidden, and shows when a third is: DQL and SQL alike. The enum has one
  case, so these tests store the numbers directly.
- Changing one trait through the API leaves another hidden one as it is.
- Every test of #3283 keeps passing with the new names.
- The migration marks stored Shorts on both engines.

## Not in this

- A second "hide this" preference, and a choice per feed or tag.
- A generic page of hide switches: each new preference decides its own row and wording.

## Left to the builder

Class and method names, and where the recognition lives.

## Framework check

**Installed:** using Doctrine's `BIT_AND()` in DQL, checked on MySQL and SQLite, and its embeddables for the set.
`Types::SIMPLE_ARRAY` and MySQL's `SET` do not fit: the first cannot be compared in an index, the second is MySQL only.
**Not installed:** a bitmask-enum package would save a few lines; not worth a dependency.
