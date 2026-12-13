# #2906 step 4: rising stories in Trending

## Intent

A story that is gaining sources fast is news the reader wants to see early. The issue asks to "mark a story as
rising when it reaches 3 sources within ~2 h". Lars wants both: a label on the card, and rising stories higher in
the list ("Both, go ahead").

## Rule

A story is **rising** when at least **3** of its sources first appear in it within the **last 2 hours** before the
list is read.

- Sources count exactly as the list counts them since step 3 (`TrendingSourcesSql`): each article site (else feed),
  plus each social account whose post shares a story card, over the window's placed, visible members with no
  earlier copies.
- A source "first appears" at the `effective_date` of its earliest counted member. New sources = all sources minus
  the sources that already have a member older than the cutoff. In SQL that is the source count minus the same
  count restricted to members with `member_entry.effective_date < :risingSince`, one aggregate, no subquery.
- `effective_date`, not `joined_at`: a rebuild from empty stamps every join with the build time (seen on Strato
  2026-12-13), which would make every story rising.
- This covers a new story that reaches 3 sources within 2 h (the issue's case) and an older story that gains 3 new
  sources within 2 h. A story whose existing sources merely post again is not rising.
- A source "first appears" within the window's placed members. In the 24 h window an ongoing story whose outlets
  publish fresh follow-ups can therefore be rising again; the week window sees their older members and does not.
- Constants: `RISING_SOURCES = 3`, `RISING_HOURS = 2` (or seconds), on the Trending side that owns ranking.

Measured on Strato (user 4, read-only, Sat–Sun 2026-12-12/13, every 3 h over 48 h): 0–9 rising stories at a time,
usually 2–5, against 73–108 stories with 3+ sources in the day. Rising-first therefore cannot swamp the list.

## Ranking

- Rising stories come first, in both windows, then the rest; within each group the step-3 order stays
  (`coverage DESC, sharing_accounts DESC, last_seen DESC, id DESC`).
- A rising story always shows, even below the reader's relaxed minimum (it has at least 3 sources, above
  `MULTIPLE_SOURCES`).
- The relaxed minimum (`ReaderWindows::relaxedMinimum`, top `STORIES_WORTH_SHOWING`) is computed over the
  **non-rising** stories only, so a 3-source rising story at the top does not lower the minimum for the whole list.
- The week window rarely has rising stories (the day window takes recent stories); the same rule applies anyway.
- Rising is computed at read time from the clock (`NaiveUtcClock`), not stored at build time: it must lapse on its
  own two hours later. No new column, no migration.

## API

- The Trending list story (`TrendingJson::story`, `TrendingStoryDto`) gains `rising: bool`.
- The story's own page does not carry it (its card has no ranking); non-goal.
- Additive field: the iOS client constraint holds.

## Card

- The story foot shows a "Rising" label after the source and share counts when `rising` is true, with an upward
  icon, in the existing count style (`app-story-source-count` line). Follow `docs/design-language.md` for tokens;
  the label must read as a quiet marker, not a badge that competes with the title.
- The label is text, readable by assistive tech (not `aria-hidden`).
- Translations, all four UI languages: en "Rising", de "Im Aufwind", fr "En hausse", es "En auge".
- `app-story-title` is shared with the story page; there the label never shows (input defaults to false).

## Non-goals

- No stored rising state, no notification, no sidebar badge change.
- No change to the build, story grouping or source counting.
- Incremental builds: a separate project, next.

## Framework check

**Installed:** Rising is a native SQL aggregate in the existing `TrendingStoryRepository` list query and a clock
read through the existing `NaiveUtcClock`; the label is an Angular signal input and a Transloco key. Nothing in
Symfony or Angular offers a ranking or a time-decay mechanism that would replace one `CASE` in a query.

**Not installed:** Nothing applies: a search or ranking engine (Elasticsearch, Meilisearch) would be a large
dependency for one ordering term.
