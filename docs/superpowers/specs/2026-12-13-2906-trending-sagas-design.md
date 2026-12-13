# Trending sagas: the 7-day view links events across days (#2906, step 2)

## Intent

One saga (an election, a trial, a strike) today yields many 7-day stories: each day's development shares too few
headline words with the previous day's to link, and `ProfileMerges` only merges within the 48 h link gap. Readers see
5–7 near-duplicate cards at once, and a follow on Monday's story misses Friday's development. Step 2 of #2906 links
the week's stories into sagas by their word profiles, with no time limit inside the window. Ruling for all of #2906:
merging what belongs together matters more than a rare false merge. Lars handed all step-2 design calls to me while
away; each call below carries its reason.

## Goals

- In the **week build only**, after grouping, stories whose group profiles are similar join into one story (a saga),
  whatever the time between them inside the 7-day window.
- Measured rule, as in the lab (Strato 7-day: 83 sagas absorbing 191 stories):
  - only stories spanning **at least 3 outlets** take part (smaller ones stay as they are);
  - two stories link when `GroupProfileModel::computeSimilarity()` of their `GroupProfiles::build()` profiles is
    **≥ 0.20**;
  - single linkage over the fixed profiles (a union-find): A–B and B–C put A, B and C in one saga;
  - only pairs sharing at least one profile stem are compared.
- Everything downstream is unchanged and carries the saga: `StoryMatching::reshape` merges the stored stories a saga
  covers (follows and hides move to the survivor), titles pick from the newest 12 h of outlet headlines (step 1), the
  LLM re-titles when members double. A follow on any event of a saga therefore follows the saga.

## Non-goals

- The 24 h window: stays events. Its `attach` already lets a day group join the stored story it overlaps best, so a
  day event inside a saga shows under the saga's story id (one identity across windows, my call: already how
  `attach` works; changing it would split identities).
- Incremental builds (#2906 item 4): a separate step with its own design.
- UI changes: a saga is a story; the card, follow and detail page work unchanged.

## Anti-goals

- Topic blobs: stories joined only by a generic phrase. The 0.20 cutoff is the measured clean end; 0.15 joined more
  real sagas but made ~4 of the 14 largest threads blobs.
- Any rule keyed to words or names in the news. No LLM.

## Approaches

1. **Saga as a story: an extra week-only merge pass** (picked). Uses the measured algorithm and every existing
   mechanism (matching, merges, follows, titles, UI) unchanged. Cost: a hide on one event hides the saga, and the day
   view shows one card when two events of a saga both fall in the last 24 h — consistent with the recall ruling.
2. **A saga layer above stories** (`saga_id` on `trending_story`, week list grouped by saga, follow extended to the
   saga): keeps events intact everywhere but needs a migration, list SQL, JSON and UI changes and a second identity.
   Dropped: far more surface for the same reader outcome.
3. **Lower `ProfileMerges` thresholds / drop its gap in the week**: its greedy merge rebuilds profiles after each
   merge and adds the link-density rule; not what was measured. Dropped.

## Calls I made (Lars to review)

- Cutoff 0.20, not 0.15 (cleaner; Lars chose "start at 0.20, label later"). A labelling page of the pairs between
  0.15 and 0.20 goes to `.superpowers/trending-lab/` so he can settle it; the cutoff is one constant.
- Minimum 3 outlets per participating story (the lab's setting).
- The explain command keeps showing link-level groups; sagas are a week-build step after them.
- Code name `StorySagas`, not "threads": "thread" already means social reply threads in this codebase
  (`ThreadRootSql`).

## Framework check

**Installed:** nothing in Symfony covers text clustering; the pass reuses the module's own `GroupProfiles` and
`GroupProfileModel`.
**Not installed:** a clustering library would add a dependency for a 40-line union-find over existing profiles; does
not fit.

## Left to the builder

- Where the union-find lives (private methods of `StorySagas` are fine).
- Test fixtures and names.
