# Follow the story from the related articles header (#2975)

Status: approved by Lars in conversation 2026-12-15.

## Intent

Following a developing story from the article being read, without opening the story in Trending first.

## Decided behaviour (Lars)

- The control sits at the bottom of the article, in the related articles section's header, beside the disclosure
  button. Nothing new goes into the meta line at the top.
- It shows the bell icon and "Follow story" / "Unfollow story". On a phone (`bp.$bp-sm`) only the bell.
- It shows whether the list is expanded or collapsed, and toggling it neither expands nor collapses the list.
- It shows wherever the section does: the reader view and the link reader, with Trending on.
- An article in several stories: the control acts on the story an article joined most recently. No picker (52 of about
  21,700 dev entries are in more than one).
- The state flips at once; a failed request puts it back.

## Approaches

- (Picked) The two `story-related` responses name the story: `story: {id, followed} | null`. The server has already
  resolved the stories, and an iOS client reads the same field.
- A route answering "which story is this entry in": a second request per article for the same lookup.
- The meta-line link first asked for: replaced by the header placement.

## Design

- **Backend.** `RelatedStoryEntriesModel` carries the story that gained an article last (`last_joined_at`, then the
  higher id) with whether the reader follows it; null where the page is empty for want of a story. No migration.
- **Frontend.** `RelatedArticles` holds the story from the count answer and from every page. A child component of the
  section toggles it through the existing `TrendingFollowAction`, so the sidebar and a Trending card agree with it, and
  a failure also raises the list's error banner with its retry, as on Trending.
- **Look.** `appListAction` with `mobile-icon-only`; icons `notification_add` and filled `notifications_active`, as on
  Trending cards. The accessible name is always the full label.
- Existing translations only (`reader.followStory`, `reader.unfollowStory`, `reader.actionHint.*`).

## Framework check

**Installed:** using Angular signals and the app's own follow store, follow action and list-action button; the server
side is one DBAL read in an existing repository. No Symfony or CDK component applies to one extra field and one button.
**Not installed:** nothing applies; no mechanism is being designed.
