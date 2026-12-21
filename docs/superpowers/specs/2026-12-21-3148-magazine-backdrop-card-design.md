# Magazine cards with the text over the full image — design

Issue: #3148. Look chosen by Lars on 2026-12-21 from rendered mockups ("go with your picks").

## Intent

Some magazine entries should be the whole image, with every element laid over it (Lars). The text must be readable on
any image, in every theme and in light and dark, and the card must look polished. It must not be considerably slower
than today, and it does not rely on sampling the image (Lars).

## Goals

- A new block kind, `backdrop`: image across the card; source line, headline, tags and actions at its foot.
- Text contrast of at least 4.5:1 on any image, a pure white one included.
- Appears now and then, in both magazine styles, always on.

## Non-goals

- No setting, no API or database change, no image analysis, no `backdrop-filter`.
- Not for Trending stories, social posts or portrait pictures in this version.
- Today's blocks do not change.

## Approaches

- **Ink scrim** (picked): a near-black tone per theme, nearly solid behind the text. Lowest contrast measured in the
  mockups 8.2:1. Hides more of the photo's foot.
- **Black scrim:** lighter, shows more photo (5.7:1), but lettering in a photo shows through the headline.
- **Caption plate:** a solid theme-coloured panel. Covers half the photo, and its source line keeps today's grey (2.9:1).
- **Progressive blur:** 2.7:1 as drawn, and re-blurs while scrolling. Ruled out by the speed limit.
- **Colour taken from the image:** ruled out by Lars.

## Design

**Card.** 4:5 where the magazine column is narrower than 480px, 3:2 from there up, decided by the card's own width (container
query). The ratio is a minimum: a long headline or a large text size makes the card grow, never clip. No summary. Radius
follows the magazine style; a faint light hairline keeps the edge visible on the dark sheet. The image is cropped to fill,
anchored a little above its middle, where faces usually are.

**Readability.** The scrim belongs to the text block, not to the card: it is as tall as the text plus a fade above it, so a
longer headline gets a taller scrim. At the top line of text the ink is at least 82% opaque, 97% at the foot. All text and
icons are white or near-white in every theme and mode; tags are a translucent pill of the text colour (12%, 24% hovered).
An active action (liked, favourite, kept, read) takes a light tint of the theme's accent, because the read tick has no
filled icon. New tokens beside `--media-scrim` hold the ink per theme (`--photo-ink`) and the text colour
(`--on-photo-ink`), which dims half as fast as the pictures so that the text stays readable at every brightness step.

**Without the image.** The card's own background is the ink, so the text is readable before the image arrives. If
the image fails, the card shrinks to its text on ink.

**Which entries.** All of these must hold:
- the picture's known width is at least 800px and its shape is between about square and 2:1, by the existing
  portrait test;
- the headline is at most 90 characters;
- it is not a social post, community post or Short, and carries no story, sharers, thread or "Also in" line.

Of the latest 600 entries in Lars's list on 2026-12-21, 197 pass.

**How often.** After a page is laid out, a slot that ended as `hero` turns into `backdrop` for about every second qualifying
one, by the planner's existing seeded chance. So there is at most one per page (about one and a half phone screens), the
plan stays the same as more entries load, and the list gets no longer: a 4:5 card is about as tall as a hero. The kind is
never written into a template and is not on the demotion ladder.

**Image size and speed.** One `<img>`, lazy, through `RenditionsDirective` like the other blocks. Because the crop
follows the card's height, the `sizes` value is the width the uncropped picture is drawn at (up to 2.5 times the card for a 2:1
picture on a phone), in three steps: 4:5 card, 3:2 card, full column. So the browser picks a sharp file from those the
feed offers. An entry without renditions loads the same file as today.

## Framework check

**Installed:** CSS gradients, `aspect-ratio` and container queries cover the look; Angular's `NgOptimizedImage` does not fit
because the images are third-party URLs already served through `RenditionsDirective`.
**Not installed:** colour-extraction libraries (Color Thief and similar) do not fit because sampling is ruled out.

## Verification

- Planner tests: each entry condition, at most one per page, a stable plan as entries load, no page over its height cap.
- Component tests: image failure, links and actions still work over the image.
- Contrast measured on the real component over a pure white image, both themes, light and dark.
- List scrolling compared with `develop` on the same entries, before the PR.
- Screenshots of the real component, phone and desktop, for Lars's sign-off before the PR.
- `docs/design-language.md` §5 gets the block's row, its `sizes` and the new tokens.

## Left to the builder

The exact fade curve, the ink values (mockups: `rgb(30 25 21)` Classic, `rgb(21 28 27)` Graphite) and the token names.
