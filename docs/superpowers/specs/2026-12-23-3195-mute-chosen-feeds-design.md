# Muted terms for chosen feeds — design

Issue: #3195. Status: approved by Lars on 2026-12-23. The behaviour was agreed with Lars question by
question; what Claude filled in is listed under "Claude's calls".

## Intent

A muted term (#2649) hides matching posts in every feed. Most of Lars's terms are aimed at one feed, such as the title
"Tagesschau". A term should be able to apply to chosen subscriptions only, so a word that is noise in one feed stays
visible in the others.

This reverses the non-goal "No per-feed scoping of a term" of
[the muted terms design](2026-11-29-muted-terms-design.md). Everything else in that design still holds: the
exemptions (starred, kept, liked, shared, labelled), matching once instead of on every read, and a mute hiding only the
copy that matched.

## Goals

- A term applies to **all feeds** (the default, and what every existing term keeps) or to **only the chosen feeds**, one
  or more of the user's subscriptions. All four kinds: Words, Account, Title, Category.
- The feeds of an existing term can be changed. Its text and kind cannot.
- Dropping a feed brings its posts back at once, unless another term also mutes them. Adding a feed matches its older
  posts in the background, with the "Matching" state a new term shows today.
- Unsubscribing takes the feed out of the term. Subscribing again does not put it back.
- A term with no feed left stays in Settings, says so, and hides nothing.
- Settings → Muted terms is the only place to set it.
- The API and the account backup carry the restriction.

## Non-goals

- Tags or networks as a target; "everywhere except these feeds"; a shortcut in a feed's menu or edit dialog.
- Changing a term's text or kind.
- Merging feeds when a term is added twice: it stays "muted already" (409), whatever feeds either one names.
- A limit on feeds per term. The limit of 100 terms per user stays.
- The "Muted posts" pages stay as they are; each row already names its feed.

## Anti-goals

- **A restricted term that turns into a mute for everything.** "No feeds" must never be read as "all feeds": not in the
  database, the API, the matcher, a restore or the picker.
- **A mute that comes back by itself** when the user subscribes to a feed again.
- **Slower lists.** No list or count query may change.

## Approaches

- **A. Decide at match time (picked, because it is what the agreed behaviour describes).** The term stores its feeds, and
  the matcher writes a `muted_entry` row only for a post in one of them. Reads stay untouched. Cost: changing a term's
  feeds has to correct the rows already written.
- **B. Decide at read time.** Keep matching everywhere and join the term's feeds into every list and count query. Changing
  feeds would be instant both ways, but `MutedEntryDql` and `MutedEntrySql` sit in every read path on both databases. It
  also breaks attribution: a post has one row, naming the first matching term, so a second term that does cover the feed
  would be lost.
- **C. One term per feed.** No link table, but five feeds would be five entries in the list and five of the 100 terms,
  and "change the feeds" would mean adding and removing terms.

## Data

- `muted_term` gains `all_feeds`, a boolean, default true. Existing rows need no backfill.
- A link table, `muted_term_subscription` (`muted_term_id`, `subscription_id`, both the primary key, both cascading on
  delete, `subscription_id` indexed), holds the chosen feeds. It is only read when `all_feeds` is false.
- The link points to the **subscription**, not the feed. Unsubscribing removes it on every path, the hourly sync of
  private lists included, with no cleanup code. A feed that changes its address keeps it.
- **When the app itself replaces a subscription, the term follows.** `HiddenProfileMove` swaps a refused Bluesky RSS feed
  for an author feed of the same person, and `PrivateFeeds::subscribeKeepingSettings` carries title, tags and switches
  over. The chosen-feed links are copied there too, in the same transaction and before the new feed's first fetch.
  Otherwise the mute would stop without the user having done anything.
- `all_feeds = false` without a link is a valid state: the term with no feed left.
- The unique key (user, kind, normalised term) stays.
- One migration for MySQL and SQLite. Adding a column with a default needs no table rebuild on SQLite.

## Matching (backend, `Service/Library/Mute`)

One rule in one place: a term applies to a post when it covers all feeds or the post's feed is among its chosen ones.
`MutedTermModel` carries the feed ids (null for all feeds, an empty list for none) and `MatchableEntryModel` the feed id,
so arrival, backfill, re-match and the walk on subscribing all pass through the same check in `MutedEntryMatcher`.

1. **Arrival** (`matchArrived`, `rematch`). The chosen feeds of all terms loaded for a batch come in one query, never one
   per term or post.
2. **Backfill** (`MutedTermBackfill::sweep`). `findCandidates` narrows a restricted term to its feeds in SQL. **A slice that
   began under the old choice must not count:** today `walkNextSlice()` loads the term, matches, then flushes its own mark,
   which would overwrite the restart a change of feeds just made and skip the added feed's older posts for good. If the
   feeds changed since the slice began, its rows and its mark are discarded and the slice runs again.
3. **Subscribing** (`matchFeedsForUser`). Unsubscribing leaves the user's `muted_entry` rows behind while someone else
   follows the feed; the subscription join hides them today. With a restricted term those rows would mute the feed's old
   posts again after subscribing again. So the walk first deletes the user's rows for these feeds, then matches.
4. **Changing the feeds** (new, in `MutedTermEditor`):
   - **Feeds dropped** (also: from all feeds to some). Delete the term's rows for posts outside the new feeds and match
     those posts again against the user's terms, synchronously, as `remove()` does.
   - **Feeds added** (also: from some feeds to all). Restart the backfill up to the newest entry id, as `add()` does.
   - Both can happen in one change. An unchanged selection does neither.

Which term a post names: arrival and re-match pick the lowest id among the terms that apply to its feed, as today. A
backfill never takes over a post another term already mutes (`insertMissing` keeps the stored row), so an older term that
gains a feed counts only the posts nobody muted there before. The same posts are hidden either way.

`Library/Subscription` already depends on `Library/Mute`, so `Mute` cannot use `OwnedSubscriptions`
(`ServiceModuleCycleRule`). It resolves the ids through `SubscriptionRepository::findAllByIdsForUser` and throws
`MutedTermUnknownFeedException` (422, type `muted_term_unknown_feed`) for foreign, unknown or repeated ids.

## API

Bearer, JSON in, `application/problem+json` out; nothing browser-bound, so the iOS constraint holds.

- Every term in a response gains `allFeeds` (bool) and `subscriptionIds` (ids of the chosen feeds; empty when `allFeeds`
  is true).
- `POST /api/me/muted-terms` accepts both, optional: a body without them mutes in all feeds, as today.
- `PATCH /api/me/muted-terms/{id}` takes `{allFeeds, subscriptionIds}` and answers 200 with the term, its current
  `mutedCount` included. `allFeeds` is required, so a forgotten field cannot widen a term. Another user's term is a 404.
- `allFeeds: false` without an id, and `allFeeds: true` with ids, are a 422. The "no feed left" state only comes from
  unsubscribing or a restore.
- The new route carries `ListCacheEffect(ReaderWide)`, like add and remove.

## Settings → Muted terms (frontend)

Lars approved a clickable mockup of the layout and wording on 2026-12-23. Its colours were not the app's; the look is
signed off on the real page, desktop and phone, before the PR.

**Add form.** Under the input: "Applies to: All feeds", the second part a quiet link that opens the picker. After a choice
it names the feeds like a row does. The choice stays for the next terms and goes back to "All feeds" when the kind tab
changes or the page is left.

**Row.** The line under the term starts with its feeds, a quiet link to the same picker, then the hidden count:

| Term | Line |
|---|---|
| All feeds | All feeds · 31 hidden |
| One or two feeds | Golem, Heise · 12 hidden |
| More | Golem, Heise +3 · 12 hidden |
| Matching | Golem · Matching… |
| No feed left | None of its feeds are left (in the warning colour, no count) |

The hidden count keeps its link to the muted posts. The feed names come from the loaded subscriptions
(`SubscriptionRows`), in alphabetical order; until those have loaded, the line shows the count alone.

**Picker.** One dialog for the form and the rows, an `app-overlay-panel` that fills the screen on phones:

- Heading "Feeds for the new term" or "Feeds for “{{term}}”".
- A choice of "All feeds" or "Only these feeds". Only the second shows the rest.
- The chosen feeds as removable chips, a search box, then a checkbox list in alphabetical order. A feed shows its icon,
  its title, and its site's host or its network, because titles repeat ("Home" on three networks, "Politico" on several
  sites). The search matches the title and that second text.
- For an Account term only social feeds are listed: nothing else can match one.
- Save and Cancel. Save is off while "Only these feeds" has nothing checked. From the form, Save only sets the line. From
  a row it sends the change; the dialog stays open with the error if that fails.

After a change on a row the open lists and counts reload and the "Matching" poll runs, as after adding a term. All texts
in en, de, fr and es; the section's caption mentions that a term can apply to chosen feeds.

## Backup

- An entry of `mutedTerms` gains `feeds`, the addresses of the chosen feeds. It is left out for a term that covers all
  feeds, and is an empty list for one with no feed left. A file without it restores the term for all feeds, so older
  backups read as before.
- The address is the one the feed's own line carries (`ExportedFeeds`), not the raw `feed.url`: an author feed is exported
  under its public RSS address. Private timelines, lists and custom feeds are never in a backup (`PrivateFeedRefusal`), so
  they are left out here too. A term that names only such feeds is written with an empty list, never without `feeds`.
- The `account` line comes before the subscriptions, so the restore holds the addresses and links the feeds once the
  subscriptions exist, in the same flush as the terms. A later flush would let the worker run the term without its feeds
  and mark it finished.
- An address without a restored subscription is dropped. If none is left, the term is restored with no feed left. A `feeds`
  value that is not a list of strings drops the term, like any other entry the app could not have saved.
- The backup version stays 3: raising it would make the app refuse every existing file. An older app therefore ignores
  `feeds` and restores the term for all feeds. `docs/backup.md` says so.

## Framework check

**Installed:** Doctrine ORM 3.6 maps the link as a unidirectional many-to-many; its docs confirm that with
`onDelete: 'CASCADE'` the database clears the join rows when a subscription goes, and `SqliteConnectionSetupDriver` turns
foreign keys on for SQLite. `symfony/validator` checks the request, and the existing worker and maintenance tick run the
backfill. Angular CDK `Dialog` (behind `app-overlay-panel`) carries the picker. `cdk-virtual-scroll-viewport` would suit a
900-row list but needs a fixed row height; it is the fallback if the plain list opens slowly on a phone.
**Not installed:** nothing would simplify this. A multi-select component library would bring its own look and a dependency
for one dialog.

## Tests

- **Matcher, on every path** (arrival, text change, backfill, subscribing, change of feeds): a restricted term mutes in its
  feed and not in another; a term with no feed left mutes nothing.
- **Changing feeds:** a dropped feed's posts return; one that another term also mutes stays hidden under that term; an
  added feed backfills; an unchanged selection starts nothing; all → some and some → all.
- **Unsubscribe and subscribe again**, with a second user keeping the feed alive: the old posts are visible.
- **A hidden Bluesky profile's move** keeps the term on the new feed.
- **A change of feeds during a backfill slice:** the added feed's older posts are matched, the dropped feed's are not hidden.
- **API:** both 422 cases, foreign and repeated ids, another user's term, a POST without the new fields, the list-cache
  effect.
- **Backup:** round trip, no feed left, an address that is not restored, an author feed, a term naming only private feeds,
  an old file; `BackupSchemaCoverageTest` declares the new fields.
- **Migration** on both databases, up and down, and `composer perf` for the changed candidate query.
- **Frontend:** the five row states, the form's choice staying and resetting, Save off without a feed, only social feeds
  for Account, search by host. One Playwright case that stubs its own terms and feeds.

## Docs

`docs/features.md`, `docs/backup.md`, `docs/design-language.md` if a shared component comes out of the picker, and a line in
the #2649 design that this one supersedes its non-goal.

## Claude's calls (overrule in review)

- Two feed names, each cut at a word after at most 28 characters, then "+N"; the full names are in the tooltip and the label.
- "None of its feeds are left" and the other new texts.
- "Saved from …" feeds are not offered in the picker: their posts are kept, and a mute never hides those.
- `allFeeds` as its own field instead of a null or empty list, in the database and the API.
- A term follows when the app replaces a subscription by itself; "subscribing again does not bring it back" is about the
  user leaving a feed.
- A backfill does not take over posts from a newer term, so hidden counts can differ from "lowest id wins".
- **An accepted gap:** a post that arrives at the very moment its feed is dropped can still be hidden by the old choice.
  Choosing the feed again and dropping it clears that. Locking the term on every arrival is not worth the code.

## Left to the builder

- Class, method and column names; whether the link is a many-to-many or an entity of its own.
- How a backfill slice notices that the feeds changed: a condition on the update, a row lock, or Doctrine's version column.
- Where the copy of the links on a replaced subscription lives, without a module cycle (`ServiceModuleCycleRule`).
- Whether the picker reuses the feed directory's `ScopeChecklist` (filter, picks and chips, today typed to countries and
  languages) by lifting it to `shared/`. Reuse is preferred to a second copy.
- The chips: the shared pill of #2877 if it has landed by then, otherwise the look of the tag picker's chips.
- Whether 900 checkbox rows need virtual scrolling, decided by measuring on a phone-sized screen.
