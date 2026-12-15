# A new saved search is filled from its search result (#2987)

## Intent

A reader saves a search they are looking at and finds it empty for minutes. The saved search must hold the
newest matches as soon as the save answers.

## Cause

`SavedSearchEditor::create()` runs `SavedSearchMembershipSweep::sweepOne()` for 8 seconds. The walk goes from the
oldest entry to the newest, because a search stores one high-water mark. On the Strato test server (about 136,000
entries, no worker) the budget ends before the newest entries; the next maintenance tick, every 5 minutes, adds them.
Measured on 2026-12-15: one search got 0 of 14 matches during the save, another 24 older ones but not its newest 6.

## Design

A new service, `Service/Library/Search/Membership/SavedSearchResultFill`, runs on create, before the sweep:

1. Run the search through `EntrySearchInterface`: the owner's id, the saved terms and mode, newest first,
   `EntryQuery::MAX_LIMIT` (100) rows, read and unread. Only feeds that saved searches show count
   (`FeedRepository::idsInSavedSearchesForUser()`): a social network is off until the reader includes it, and its posts would
   otherwise take the 100 places and leave the saved search empty.
2. Ask `SavedSearchMatcherInterface` which of those entries the search matches. The interactive search falls back to
   the database when the engine is down; the matcher never does, so the table keeps one matcher's recall.
3. Store the matches with `SavedSearchMembershipWriterInterface::insertMissing()`.

The sweep then runs unchanged, with its 8-second budget and its mark starting at 0. It skips stored rows and adds
what the search result leaves out: matches past the first 100, duplicates the list collapses, muted entries.

`SearchEngineUnavailableException` is logged as a warning and the save succeeds. Any other exception propagates.

## Non-goals

- A shorter save. It still takes up to 8 seconds, plus one search.
- Every match at once: a search with more than 100 can miss older ones until the next sweep.
- Filling when an already saved term is saved again; that row has been swept.
- No migration, no frontend change, no API change. The iOS client gets this for free.

## Approaches

- **Fill from the search result on the server (chosen).** One bounded query; the same rows the reader is looking at.
- **Walk newest first.** One high-water mark cannot say "the top is done", so the next sweep would redo everything,
  and a rare term could still run out of budget.
- **The client sends the result's ids.** The server has to check them anyway, and every client has to do it.

## Framework check

**Installed:** considered `symfony/messenger` to run the whole fill after the response. It does not fit: Strato has no
worker, so a queued fill waits for the same tick. Using the app's own search, matcher and writer interfaces.
**Not installed:** nothing applies; no mechanism is being designed.
