# Label any article, and a Labels entry in the sidebar — design (#3215)

Status: approved by Lars in conversation 2026-12-24.

## Intent

Lars wants to label any article. Today only a favorite or kept one can carry a label (#2581), and the button stays
hidden on everything else.

## Goals

- The label button always shows: list rows, magazine cards, article header, action row, corner buttons.
- A Labels block below Kept in the sidebar leads to everything that is labelled.
- A label keeps its article, as Favorite and Keep do.

## Non-goals

- The label folders and "Unlabeled" under Favorites and Kept do not change. Lars chose to keep them in all three places.
- A web page opened in the reader without being saved gets no label button: it is no entry until Keep or Favorite saves
  it.
- Labels are not a signal for For You, and are not synced for offline reading.
- Compact magazine tiles still show no label pills.

## Design

**Button and pills.** `isLabellable` and every check on it go. Pills show on any labelled article. In a Favorites or
Kept list a pill still opens that collection's folder; everywhere else it opens the folder under Labels.

**Sidebar.** Labels is a third block of the existing sidebar collection component, below Kept, also while organising.

- The block shows only while at least one article has a label, while organising too (Lars, 2026-12-24).
- The head lists every labelled article and shows how many there are; an article with two labels counts once.
- The folders keep today's drag order, edit, export, delete and "Show more". There is no "Unlabeled" folder here.
- Labels without articles are listed too, without a number, so an unused label can be renamed or deleted. Favorites
  and Kept still list only labels in use there.
- The delete question counts every article with the label.

**List.** `GET /api/entries?view=labeled`, optionally with `label=<id>`; `label=unlabeled` is a validation error there.
Newest label first: the whole list sorts by the article's latest label, a folder by when that label was added. Taking
off the last label, or in a folder that label, removes the row from the list, as elsewhere. Muted words do not hide
labelled articles, as today.

**The date.** `entry_label` gets `labeled_at`, stamped when the label is added; adding it again keeps the date. The
migration (MySQL and SQLite) fills existing rows with the later of the favorite and kept dates, or the article's
publish date when it has neither.

**Keeping the article.** A label by any user protects an entry from the clean-up, and unsubscribing rescues labelled
articles into the saved feed with label and date. Taking off the last label ends the protection.

**API.** `GET /api/labels` gains the total of labelled articles, and `articleCount` counts every article with the label.
Existing fields keep their meaning. Export accepts `view=labeled`.

**Backups.** They carry each label's date. A backup hangs an article's labels on its reading state, so adding a label
creates that state when the article has none, still read or unread as before. Older files restore by the migration's
rule.

## What Lars will notice at first

A label stays on an article that leaves Favorites or Kept, hidden until now. Those articles appear under Labels, unless
the clean-up has already deleted them.

## Approaches

- **A new `labeled` view and a third sidebar block** (Claude's pick): reuses the list paging, sidebar block, label menu
  and export as they are.
- **`label=` on the All view:** no new view, but the list would sort by publish date and hide muted articles, and
  "every labelled article" would have no address.
- **Labelling also keeps the article:** almost no server work, but every labelled article would land in Kept.

## Left to the builder

The query for the sort date on both engines and the field names. Judge the list's query cost on MySQL and SQLite.

## Framework check

**Installed:** Doctrine ORM and Migrations, Symfony Clock, Angular CDK drag and drop; using those, all already wired
for labels and marks.
**Not installed:** a timestampable extension (gedmo/stof) does not fit, for the reason given in #3129: domain code sets
the date. Nothing else applies.
