# Trending quick wins (#2906, step 1)

## Intent

Step 1 of #2906: the small, local Trending fixes that the measurements on Strato, ganesh and dev back, shipped
before the larger work (events and threads with incremental builds; sources by site and ranking). Ruling for all of
#2906: merging stories that belong together matters more than avoiding a rare false merge. No LLM involvement, no
word lists tied to the current news cycle.

## Goals

1. **Merge more.** `HeadlineLinks::MIN_SHARE_OF_LIGHTER` goes from 0.40 to 0.30, both windows (one constant; the
   7-day window's drift toward topics is answered by threads in step 2, deployed together).
2. **Created date follows the members (#2905).** Saving a story sets its join times from its members' joins: a new
   story gets `first_joined_at = MIN(joined_at)` and `last_joined_at = MAX(joined_at)` of its members; a stored story
   that gained or claimed members only ever moves `first_joined_at` earlier. A data migration moves stored stories'
   `first_joined_at` back to their earliest member join. Detailed in the #2905 plan, kept as written.
3. **Fresher fallback titles** (the title a story shows without an LLM title):
   - Candidates: outlet members whose effective time lies within 12 h of the story's newest member, in the reader's
     UI language when at least 2 of the story's outlet members use it, otherwise in today's majority language. When
     that leaves no member, every outlet member in that language competes.
   - Re-pick: both windows re-pick a stored story's fallback title when its current title entry is not among the
     12 h candidates. Today the day build never re-picks a titled story and the week build only when the members
     change.
   - The keep rule (`FallbackChoice::STEADY_SHARE` 0.8) stays, applied to fresh titles only, so titles don't flicker.
   - Stories without outlet members keep the most-shared link card title (unchanged).
   - The reader's UI language is the user's `locale`, passed into the build.
4. **Explain rounding.** The explain output prints the share of the lighter entry with 3 decimals, so a rejected
   pair can no longer read "0.40 < 0.4".

## Non-goals

- Threads, incremental builds, counting sources by site, ranking by coverage: later steps of #2906.
- Retitling LLM-titled stories.

## Anti-goals

- A title that changes on every build while the story is stable.
- Any rule keyed to names or words in the current news.

## Approaches

- **0.30 for both windows** (picked: least work, Lars: "whatever is less work") vs. 0.30 for the day window only
  until threads exist.
- **Created date fixed now in the full rebuild** (picked) vs. waiting for incremental builds to replace that code:
  the fix is small and step 2 is weeks away.
- **Titles: recency pool plus re-pick on staleness** (picked, measured: every title the recency pick changed was
  newer and more accurate) vs. only lowering `STEADY_SHARE`, which still never re-picks day stories.

## Framework check

**Installed:** nothing in Symfony or Doctrine covers headline grouping, title choice or the explain output; the
created-date fix is native DBAL SQL in the existing repository, the repair a Doctrine migration.
**Not installed:** nothing applies; no package offers this domain logic.

## Left to the builder

- How the locale reaches `FallbackTitles` (through the run, the build model or the policy).
- Test fixtures and names.
