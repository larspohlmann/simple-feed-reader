# Removing a label rule: choose whether its labels stay (#3250)

Removing a rule that labels posts takes its labels off, always. Lars wants that to be a choice in the confirm dialog.
A label that stays needs an owner, and that raised what a label protects. His ruling: **only favorites and kept posts
are safe from the clean-up.** No label is, by hand or by a rule, and no share.

## Goals

**The remove dialog of a label rule**

```
Remove rule
Remove "crypto"?

[ ] Also take the label off posts that only this rule labelled

                             Cancel   Remove
```

- The box starts unticked. Unticked, the labels stay and become the reader's own, with the date they have.
- Where another rule sets the same label on a post, the label stays that rule's, ticked or not.
- Ticked, the labels only this rule set go, as today. A label the reader set by hand always stays.
- A mute rule keeps its dialog without a box.

**What is safe**

- The clean-up skips favorites and kept posts of any reader, and each feed's newest 20, as before. Nothing else.
- Unsubscribing moves only favorites and kept posts to a Saved feed. What moves still takes its share, labels and read
  marks along.
- Editing a social search keeps only favorites and kept posts that no longer match.
- In a Saved feed, a post that loses its last favorite or kept mark goes at once, even if it is shared or labelled.
- The texts and docs that name labelled or shared posts as safe change, in all four languages.

## Non-goals

- Mutes stay as they are: a post the reader labelled, liked or shared is not hidden. So keeping a rule's labels shows
  posts again that a mute was hiding. Lars was told.
- Editing a rule, dropping one of its feeds and deleting a label still take the rule's labels off.
- No choice for a mute rule: a post cannot stay hidden without a rule.

## What readers will notice

The first clean-up after the update deletes shared and labelled posts past the age limit that are neither favorites nor
kept, and those in Saved feeds at once. That cannot be undone. v1.17.0 promised labelled posts were safe, so the
release notes have to say it.

## Approaches

- **Kept labels become the reader's own** (picked by Lars): no migration, and it already happens to a label that moves
  where its rule does not reach. With labels no longer protecting anything, a broad rule leaves no pile of undeletable
  posts.
- **Kept labels as leftovers of a rule:** clean-up and mutes would treat them as before, but it needs a third kind of
  label, a migration, and a change wherever a label no rule holds is deleted.

## How

- **API.** `DELETE /api/me/rules/{id}` takes `keepLabels=1`. Without it, the labels go as before, so a client that does
  not know it sees no change. For a mute rule it does nothing. Bearer token, no body: fine for a native client.
- **Rule module.** `RuleActionHandlerInterface` gains one method beside `withdraw()`: give up all a rule did, and leave
  to the reader what can stay without it. Label turns its labels into hand labels; Mute withdraws. `RuleEditor` has two
  named methods, no flag.
- **One statement changes.** Both ways clear the rule's rows under the same locks, in the same order. Then the labels
  nothing else holds are either deleted or marked `by_hand`.
- **Protection** is one condition: a favorite or kept mark. The label and share branches go from the clean-up, the
  rescue and the "is a protection removed" question.
- **Dialog.** `ConfirmService.askWithCheckbox()` exists already.

## Framework check

**Installed:** `#[MapQueryParameter]` reads the query flag; the CDK dialog behind `ConfirmService` has the checkbox.
**Not installed:** nothing applies; this is a choice on an existing endpoint and fewer conditions in existing queries.
