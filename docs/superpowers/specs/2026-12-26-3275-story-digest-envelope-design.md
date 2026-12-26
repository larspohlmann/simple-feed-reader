# Digest envelope in the story header — design (#3275)

## Intent

Whether a followed story goes into the digest mail is switched in the sidebar's ⋯ menu only (#3200). Lars wants to
switch it where he follows the story: in the story's own header.

## The row

```
not following:              [ Hide ]  [ Follow ]
following, not in digest:   [ Hide ]  [ Unfollow ]  [ envelope, muted grey ]
following, in digest:       [ Hide ]  [ Unfollow ]  [ envelope, accent ]
```

- The envelope is the third button, after the bell, on the story page and on the Trending cards.
- It is the sidebar's envelope, the outlined `mail` glyph, in both states. In the digest it has the sidebar marker's
  `--accent`; otherwise the `--text-muted` of the other inactive buttons. It is never filled and never struck through.
- A click switches it at once; the sidebar's envelope and menu follow.
- Tooltip: "Include in digest" when off, "In the digest" when on.
- Hide and the bell do not change: a story can leave Trending and still be followed.

## When there is no envelope

- The story is not followed.
- Mail or the account's digest is off, as in the sidebar.

A story just followed has its envelope at once, in grey, as a new follow starts outside the digest (#3277). A choice
made before the follow is saved shows at once and goes out once the story's row is loaded; a failed follow drops both.

## Approaches

- **Picked: a third button**, shown for followed stories only.
- The envelope in place of Hide: a story could no longer be hidden from Trending and still be followed.
- A struck-through envelope for "not in the digest": misleading.

## Shape

- Frontend only: `FollowedStoriesStore.setIncludeInDigest()` already saves the choice and puts it back when it fails.
- One small service answers for both places whether a story has the switch and how it stands; both providers of
  `STORY_ACTIONS` use it.
- No new text: `reader.digest.include` and `reader.digest.included` exist in all four languages.
- `docs/features.md` and `docs/design-language.md` follow.

## Framework check

**Installed:** using Angular signals and the shared icon button and flag toggle that are in place.
**Not installed:** nothing applies; the change adds one button to a row.
