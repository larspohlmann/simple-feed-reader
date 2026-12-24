# A story's total number of posts in its header — design (#3214)

Status: approved by Lars in conversation 2026-12-24.

## Intent

The header of a Trending story shows how many of its posts are unread. Lars also wants to see how many posts the story
has in total.

## Goals

- Every story header names the story's total number of posts.

## Non-goals

- No change to the top line: the icon and the unread number, or the icon alone when everything is read.
- No change to "Last 24 h: 13 sources · 6 shares", which covers the window, not the whole story.

## Approaches

Look: eight variants were drawn, among them "15 (24)", "15 of 24", "15 / 24", "15 unread · 24 posts", a progress line
and a ring. Lars picked H, the total in the date line.

Where the number comes from:

- **On the story card** (picked): one grouped count per Trending load, and the list and the story's page read one field.
- **With the unread counts** (`GET /api/trending/unread`): counted again after every read, which never changes the
  total, and the story's page would need its own path.
- **Counting the card's own articles and shares:** no query, but the card holds only the window's posts.

## Decided

- **Look:** the date line starts with the total, "24 posts · created yesterday · last article 35 min. ago", in the
  line's muted style.
- **Number:** the total on the story's page (`memberCount`): read and unread, duplicates counted once, muted entries
  and unsubscribed feeds left out. The unread number is a part of it, and the "Story (24)" pill shows the same count.
- **Where:** wherever the story header shows: the Trending list in every layout, and the story's own page.
- **Wording:** en "24 posts", de "24 Beiträge", fr "24 articles", es "24 entradas", each with a singular. The German,
  French and Spanish nouns are those of `reader.titleCountItems`.

## My calls

- On a phone the line may wrap, centred in the magazine.
- No total for a count of 0, which only a story changed between two queries can have.

## Shape

- **API:** a story card gains `memberCount: int`, in `GET /api/trending` and as `story.memberCount` on the story's page,
  whose top-level `memberCount` stays for other clients. Bearer auth and plain JSON, so a native iOS client can use it.
- **Query:** `TrendingStoryEntryListRepository::countMembersByStory()`, once per Trending load for all shown stories.
  Its cost is judged on MySQL and SQLite.

## Framework check

**Installed:** using Doctrine ORM with the existing grouped count, Angular signals and Transloco. No new mechanism is
needed.
**Not installed:** nothing applies; one field and one phrase need no package.
