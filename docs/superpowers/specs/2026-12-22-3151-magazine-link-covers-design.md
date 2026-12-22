# Link cards with the text over the picture, and more full-image cards: design

Issue: #3151, follow-up to #3148. Look chosen by Lars on 2026-12-22 from rendered mockups of his own posts.

## Intent

Full-image cards should come more often, and some link cards should be shown the same way (Lars). The text of the post
that shares the link is not part of the card: it stays above it, in full (Lars).

## Design

**Card.** Only the link card inside the post changes: the shared page's picture fills it at 4:5 (3:2 from a 480px card), with
the site, headline and two lines of description over the foot on the Backdrop's ink scrim. Tapping it opens the shared
page, tapping the post's text opens the post, and the "open in reader" button stays. Boxed rounds the card, airy draws it
square. If the picture fails, today's link card comes back without a picture.

**Which links.** Any link share outside Trending may be dealt a cover, whatever its card holds: the card arrives after the
post, and a plan that read it would reshuffle the list. A card without a picture, or with a headline over 110 characters,
stays plain in its place. The API
does not know the picture's size; of 95 pictures in Lars's list on 2026-12-22, 92 were at least 800px wide and of a fitting shape.

**How often.** A backdrop or link cover when the last is 4–5 blocks back (backdrops alone were 6–7), a hero when the last
large card is 3–4 back (was 4–5). Measured on 2026-12-22, blocks per full-image card, before → after:

| List | Before | After |
|---|---|---|
| Local, All items | 16.6 | 10.7 |
| Local, Tags | 12.3 | 8.7 |
| Strato, All items | 15.5 | 9.6 |
| Strato, Tags | 12.1 | 8.8 |

## Approaches

- **Tall (4:5) with the description** (picked), **square**: shorter, less of the picture's effect.
- **The post's text on the picture:** ruled out by Lars; it stays above the card.
- **Photo posts as full-image cards:** built, then left out. In 59 of 81 photo posts that would qualify, text
  recognition found writing in the picture: cartoons, screenshots, tables. The post's text would cover it, and nothing in the
  data tells such a picture from a photo.

## Framework check

**Installed:** container queries, `aspect-ratio` and CSS gradients cover the look; `ProxiedImageDirective` loads the picture as
the link card does.
**Not installed:** nothing applies; no dependency would shorten this.

## Verification

Browser tests over a pure white picture: site, headline and description at 4.5:1 or more in both themes, light and dark, at normal and
lowest brightness; the post's text whole and above the card; growth instead of clipping; the plain card after a failed picture.
