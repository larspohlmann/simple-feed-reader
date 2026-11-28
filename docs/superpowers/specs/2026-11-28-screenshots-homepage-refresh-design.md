# Screenshots, tour and homepage refresh (#2630)

## Why

The last retake (#2452, v1.10.0) predates the airy sidebar, the regrouped sidebar views, the
Classic theme, Your stream, labels for Favorites and Kept, and the bookmarks export. Every shot with
a sidebar is out of date, and the homepage does not mention the new features.

## Goals

- Every shot in `docs/screenshots` retaken, airy as the main look.
- Classic light and dark shots, and Classic featured on the homepage.
- Both homepage tour videos re-recorded.
- The homepage names Your stream, labels and export; `docs/features.md` names everything else.

## Non-goals

- No other new homepage copy. The smaller features (sidebar text post, local thumbs-up, OPML import
  dialog, own-instance links, favicon notification dot, full reading width, airy sidebar) go to
  `docs/features.md` only.
- No change to the tour's scenes.
- The existing For you card stays. For you ranking still exists; Your stream is a separate feature
  that needs no AI.

## Decisions (Lars)

- Airy throughout; extra Classic light/dark shots.
- Tour: the same seven scenes, in airy.
- Homepage: a "Your stream" card, a "Favorites & Kept" card (labels, export), and Classic featured.

## Approaches for Classic on the homepage

1. **Own "Themes" section after Layouts** (chosen): the split layout the Trending section uses, bullets
   on one side, the Classic desktop magazine on the other, light or dark following the visitor's
   colour scheme like the hero. Gives Classic a heading and text of its own.
2. Swap a Classic shot into the Layouts strip: no copy, so the theme shows without being named.
3. Gallery and README only: Lars wants it featured, so this does not fit.

## Design

**Stills** (`frontend/scripts/screenshots/shots.mjs`)
- Every shot that shows the magazine stubs `magazineStyle: 'airy'` (today only `magazine-airy-dark`
  does). `magazine-airy-dark` is dropped as redundant; its homepage and README slots take the new
  airy shot. On `develop` the magazine default is still `boxed`
  (`ReadingSettings.php:26`); if it changes to airy before capture, the stub goes.
- Classic: magazine desktop light/dark, reader desktop light/dark, magazine phone light/dark. Set via
  `sfr.themeName = 'classic'` in the init script and `preferences.theme: 'classic'` in the /api/me stub.
- New-feature shots: Your stream list (desktop and phone) and Settings → Your stream; Favorites with
  label subfolders in the sidebar and label pills on the rows; the export control on the
  Favorites/Kept page.
- The rulings from #2452 hold: no violent or distressing story, no lead article repeated across shots,
  social accounts borrowed and disconnected, Trending feeds borrowed only for the Trending shots, the
  demo account left as found.

**Tour**: `tour.mjs` unchanged (it already stubs airy), both themes, checked with a contact sheet.

**Homepage** (`docs/homepage/index.html`)
- Two cards in the features grid, "Your stream" next to "For you", and "Favorites & Kept": eight cards.
- A "Themes" section after Layouts, copy written from #2524 and the theme code.
- Every screenshot slot repointed to the new files.

**Docs**: `README.md` and `docs/screenshots.md` follow the new file set; `docs/features.md` gets a
line for each smaller feature, plus Your stream, label subfolders and the export.

## Timing

Copy and script changes now; capture waits until the other session's in-flight work is merged.

## Left to the builder

Card and bullet wording, card icons, which article leads each shot, the exact shot list for the new
features within the scope above.
