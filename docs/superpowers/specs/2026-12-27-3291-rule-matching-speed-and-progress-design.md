# A rule on all feeds matches within seconds and shows its progress — design (#3291)

## Intent

A rule on all feeds stays on "Matching…" for a long time on an install the maintenance tick drives. On the Strato test
server the rule "epub" was saved at 09:07:32 and finished at 09:22 on 2026-12-27: three ticks, five minutes apart,
for about 20 s of work. The reader sees three dots and cannot tell whether anything happens.

Three causes add up:

- A rule on all feeds is left to the sweep; only a rule on chosen feeds is matched in the request that saves it.
- The sweep steps through 2,000 entry ids at a time. Ids are sparse (148,000 entries over 1.9 million ids on Strato),
  so the walk took 964 steps. A step costs about 21 ms whatever its range holds: the queries of all 964 steps add up
  to 1.1 s, the rest is the lock, the read of the rule and the flush around each.
- The tick arrives every 5 minutes and gives rules 10 s.

## Goals

- A rule on all feeds is matched in the request that saves it, as far as the time limit of 10 s reaches.
- The walk takes as many steps as the entries need, not as the ids span.
- While a rule is matching, the rules page shows how far it is.
- The label pill of a rule opens the label's posts.
- The envelope of a label rule switches "Include in digest", and shows grey while the rule is not included.

## Non-goals

- No ETA. With the faster walk little is left to estimate, and an honest one needs the tick cadence.
- No percentage next to the ring.
- Background tasks keeps showing the rules task as it does: it has no count of waiting rules and records a sweep
  that ran out of time as kept up.
- The tick's cadence and its 10 s for rules stay.

## Approaches

1. **Ring and faster matching (chosen).** Removes most of the wait and shows the rest.
2. **Ring and an ETA on today's walk.** The ring would have stood at 0 % for 4.5 minutes, 48 % for 5 and 98 % for 5;
   an ETA from the time passed would have said 5 minutes when 10 were left. More code than the ring for a number
   that is wrong on a tick-driven install.
3. **Faster matching alone.** Leaves a large install, where a rule still takes several sweeps, with three dots.

## The walk steps by entries

`RuleBackfill::ID_SPAN` becomes `ENTRY_SPAN = 2000`. For a rule on all feeds or on more than
`WHOLE_RANGE_MAX_FEEDS` feeds, the end of the next range is the id of the 2,000th entry after the rule's position, or
the ceiling when fewer are left. `RuleCandidateRepository` gains the query for it: the entry ids above a position in
id order, the one at offset `ENTRY_SPAN - 1`. A rule on few feeds keeps its whole range. `BATCH_SIZE` stays 500, and
a range with a full batch is still walked in several slices.

Measured on Strato with SELECTs only, for "epub" over the whole table:

| Walk | Steps | Query time |
|---|---|---|
| by 2,000 ids (today) | 964 | 1.10 s |
| by 2,000 entries | 74 | 0.57 s, slowest step 12 ms |
| by 5,000 entries | 30 | 0.54 s, slowest step 30 ms |

With today's 20 ms around each step that is about 2 s for the table. 5,000 saves nothing worth a longer step.

## The saving request matches every rule

`RuleBackfill::matchChosenFeedsNow()` becomes `matchNow()` and no longer returns early for a rule on all feeds: it
walks the rule until `SAVE_SECONDS`, and the sweep finishes what is left. `RuleController::create()` and `change()`
call it as they do today.

## Progress

A matching rule's progress is the share of stored entries the walk has passed: the entries with an id up to the
rule's position, out of the entries with an id up to its ceiling. Ids alone would mislead: on Strato 48 % of the ids
hold 2.5 % of the entries. While the ceiling is open (no slice has run) the progress is 0.

- A service in `Service/Library/Rule` builds the shares for the rules that are matching; the count is a query in
  `RuleCandidateRepository`, one per matching rule, none when no rule is matching.
- `RuleJson` adds `progress` to a rule: a number from 0 to 1 while `matching` is true, `null` otherwise. `matching`
  stays. `list()`, `create()` and `change()` all carry it.

The rules page polls every 5 s while a rule is matching (`WatchedList`), so the ring moves at that pace. On a
tick-driven install it moves once per tick.

## The ring

A new shared component `<app-progress-ring [value]>` in `frontend/src/app/shared/progress-ring/`:

- An SVG of two circles, a track and an arc, both drawn in `currentColor`, the track at a lower opacity. The arc
  starts at 12 o'clock and runs clockwise.
- The size of the `sm` icon slot, like `<app-pending-dots>`.
- The arc glides to a new value; no motion under `prefers-reduced-motion`.
- `role="progressbar"` with `aria-valuemin="0"`, `aria-valuemax="100"`, `aria-valuenow` and an `ariaLabel` input.

In the rule's line it takes the place of the three dots after "Matching…", in the row's own text colour. It gets its
entry in `docs/design-language.md` next to `<app-pending-dots>`.

**My call, yours to correct:** the place (where the dots are), the size (the dots' slot) and no number beside it.
The look is signed off on a screenshot of the real page with a stubbed matching rule, desktop and phone, before the PR.

## The label pill

On a label rule the pill (`rule-result`) becomes a link to the label's posts: `/` with `view=labeled` and the label's
id, the target the "N labelled" count already has. It keeps the `chip` pill look and takes the pill's hover and
focus styles. The pill of a mute rule stays plain text. The Edit button keeps describing itself by the pill's id.

**My call, yours to correct:** the target. The other candidate is the label's own settings.

## The envelope switches the digest

The envelope and the pill trade places: the row's right side reads pill, envelope, Edit.

On a label rule, with mail and the account's digest on, the envelope becomes a switch for
"Include in digest": a `button[appFlagToggle]` with the outlined `mail` glyph in both states, `--accent` while the
rule is included and muted grey while it is not. It is the switch a followed story's header has (#3275), with the
same labels (`reader.digest.include`, `reader.digest.included`), at the size the envelope has today. A click calls
`RulesStore.setIncludeInDigest()`, which flips the row at once and saves through `PATCH /api/me/rules/{id}`; both exist.

A mute rule shows no envelope, and with mail or the account's digest off none shows at all, as today.

**My call, yours to correct:** while envelopes show, a mute rule's row keeps the envelope's slot empty, so the right
edges of all pills line up in the "All" list. Without the slot a mute pill sits one envelope further right. The rule
dialog keeps its "Include in digest" line. `<app-digest-marker>` stays for the sidebar rows; the rules page no
longer uses it.

## Tests

- `RuleBackfillTest`: a rule on all feeds over sparse ids takes the steps the entries need; a range with fewer than
  `ENTRY_SPAN` entries left ends at the ceiling; `matchNow()` walks a rule on all feeds.
- `RuleCandidateRepositoryTest`: the range end and the progress count, on both engines.
- A functional test of `POST /api/me/rules`: a rule on all feeds comes back with `matching` false and `progress` null.
- Jest: the ring's arc and ARIA values; the rule row shows the ring with the rule's progress; the label pill links;
  the envelope shows for a label rule in both states and a click flips it.
- `composer perf` runs, as queries change.

## Framework check

**Installed:** using Symfony Lock as `RuleLock` already does, Doctrine's QueryBuilder with `setFirstResult()` for the
range end, and Angular's `RouterLink` for the pill. Messenger and Scheduler do not fit for moving the match off the
request: a tick-driven install has no consumer but the tick, which is the wait this change removes. The CDK ships no
progress indicator.
**Not installed:** `@angular/material`'s progress spinner would draw the ring; it does not fit, a UI library and its
theming for one SVG circle.
