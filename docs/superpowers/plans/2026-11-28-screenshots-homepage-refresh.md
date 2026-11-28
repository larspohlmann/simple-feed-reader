# Screenshots, tour and homepage refresh Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Retake every screenshot and both tour videos in airy, add Classic and new-feature shots, and update the homepage, README, gallery and features list to match (#2630).

**Architecture:** The capture scripts in `frontend/scripts/screenshots/` gain one merged `/api/me` preferences stub (airy on every shot, Classic per shot), a label borrow/return script, and new shot entries. The homepage gets two feature cards and a Themes section; it reads `docs/screenshots` through its `screenshots` symlink, so a retake needs no copy. Capture runs last, once the other session's in-flight work is on `develop`.

**Tech Stack:** Node 22 + Playwright (Chromium) scripts, `cwebp`, `ffmpeg`, static HTML/CSS homepage, Markdown docs.

**Spec:** `docs/superpowers/specs/2026-11-28-screenshots-homepage-refresh-design.md`

## Global Constraints

- Branch `feature/2630-screenshots-homepage-refresh`; PR into `develop` with `Closes #2630`; no Claude attribution.
- Capture against `http://localhost:4200`, from this checkout (the one that ran `docker compose up`).
- Demo account `jamie.park@example.com`, signed in with the credentials already in `frontend/.env.screenshots`. Only if that sign-in fails does Lars reset the password (the agent never runs `app:user:reset-password`).
- No violent or distressing story or picture in any shot or tour scene; look at every image.
- No lead article repeated across shots.
- Social accounts are borrowed via `social-setup.mjs` and torn down afterwards; Lars's home timeline never appears in All items.
- Trending news feeds are borrowed only for `trending-light`, `story-light`, `mobile-trending-light` and the tour.
- The demo account is left exactly as found: 19 feeds, 6 tags, 3 saved searches, its own favorites, kept and labels.
- Homepage copy names only Your stream, labels/export and Classic as new; every other new feature goes to `docs/features.md` only. The For you card stays as it is.
- Feature claims in copy come from the issue body or the code (`#2524`, `#2581`, `#2585`, `#2601`), never from a title alone.
- Frontend-only/docs-only branch: the backend gates are skipped.

## Review Focus

- A shot's own `/api/me` stub (the feed-directory scope) registered after the airy one replaces it, since `stubPreferences` fulfils without falling back: the directory shot comes out boxed. Task 1 merges both into one stub.
- Your stream can be empty on the demo account (its word list is built from favourites, kept, liked and shared articles): an empty-state shot is worthless. Task 5 checks `GET /api/entries/your-stream` before shooting.
- The label teardown must leave the demo's favorites and kept untouched: it deletes only the labels it created, by id from its own state file, and a rerun of `setup` must not create a second set.
- The Themes section's picture follows the visitor's colour scheme the way the hero's `<picture>` does, and the page's own theme toggle (`theme.js`) must swap it too, not only `prefers-color-scheme`. Task 3 checks both.
- Classic in a shot needs both `sfr.themeName` (paint cache, avoids a graphite flash) and `preferences.theme` (the account record that overwrites the cache): one without the other shows graphite. Task 1 sets both and Task 5 looks at the result.

---

### Task 1: One preferences stub per shot; airy everywhere; Classic shots

**Files:**
- Modify: `frontend/scripts/screenshots/lib.mjs` (`seedSettings`)
- Modify: `frontend/scripts/screenshots/shots.mjs` (`SETS.public`, `stubDirectoryScope`, `capture`)

**Interfaces:**
- Produces: shot field `preferences` (object merged into `/api/me` `preferences`); shot field `themeName` (`'classic'`); `seedSettings({ theme, layout, themeName })` sets `sfr.themeName` when given and removes it otherwise.

- [ ] **Step 1:** In `seedSettings`, write `localStorage.setItem('sfr.themeName', themeName)` when `themeName` is set, else `localStorage.removeItem('sfr.themeName')`.
- [ ] **Step 2:** In `capture()`, replace the per-shot airy stub with one call: `stubPreferences(page, { magazineStyle: 'airy', ...(shot.themeName ? { theme: shot.themeName } : {}), ...shot.preferences })`, before `shot.stub`. Pass `themeName` to `seedSettings`.
- [ ] **Step 3:** Turn `stubDirectoryScope` into the shot field `preferences: { feedDirectoryScope: { countries: ['US', 'GB'], languages: ['en'] } }` on `settings-directory-light`; delete the function and the `stubAiryStyle` import from `shots.mjs` (`tour.mjs` keeps it).
- [ ] **Step 4:** Remove the `magazine-airy-dark` entry. Add, in `SETS.public`:
  - `desktop('magazine-classic-light', '/', { ...magazine, themeName: 'classic', tag: <a tag not led by magazine-light's Science> })`
  - `desktop('magazine-classic-dark', '/', { ...magazine, theme: 'dark', themeName: 'classic', tag: … })`
  - `desktop('reader-classic-light', '/', { themeName: 'classic', before: openArticleFrom(<a source other than reader-dark's>) })`
  - `desktop('reader-classic-dark', …)` likewise with `theme: 'dark'`
  - `phone('mobile-magazine-classic-light', '/', { ...magazine, themeName: 'classic', startAt: <unused offset> })`
  - `phone('mobile-magazine-classic-dark', …)` likewise with `theme: 'dark'`
- [ ] **Step 5:** Verify syntax: `node --check frontend/scripts/screenshots/shots.mjs && node --check frontend/scripts/screenshots/lib.mjs` → no output; `grep -c "stubAiryStyle\|stubDirectoryScope" frontend/scripts/screenshots/shots.mjs` → `0`. The script captures at top level, so the real check is Task 5's look at the images.
- [ ] **Step 6: Commit** `feat(#2630): one preferences stub per shot, airy on every shot, Classic shots`

### Task 2: Label borrow/return and the new-feature shots

**Files:**
- Create: `frontend/scripts/screenshots/labels-setup.mjs`
- Modify: `frontend/scripts/screenshots/shots.mjs` (new `SETS.collections`, a `label` path resolver like `tagPath`)
- Modify: `frontend/scripts/screenshots/README.md` (a "Labels" paragraph beside the Trending/Listening ones)

**Interfaces:**
- Consumes: `signIn`, `apiGet`, `BASE` from `lib.mjs`; `POST/DELETE /api/labels`, `PUT /api/entries/{id}/labels/{labelId}`, `GET /api/labels`.
- Produces: `labels-setup.mjs setup|teardown`; state file `join(tmpdir(), 'sfr-screenshots', 'labels.json')` holding `{ labelIds: number[] }`; shot field `label: '<name>'` resolved to `/?view=favorites&label=<id>`.

- [ ] **Step 1:** `labels-setup.mjs setup`: refuse when the state file exists (`Labels already borrowed; run teardown first`). Create three labels with plain names (`Read later`, `Recipes`, `Long reads` — builder may pick others), attach each to two or three of the demo's existing favorites and one to a kept entry, write the ids to the state file. When the demo has fewer than four favorites, stop with that message instead of favouriting anything.
- [ ] **Step 2:** `teardown`: `DELETE /api/labels/{id}` for each id in the state file, then delete the file. A missing file prints `Nothing borrowed` and exits 0.
- [ ] **Step 3:** New set `collections` in `SETS` (not in `public`; the labels shot resolves its path at capture time and throws `The collections set needs labels-setup.mjs setup` when the state file is missing, the way `podcastTag()` throws without `PODCAST_TAG`):
  - `desktop('your-stream-light', '/?view=your-stream', magazine)`
  - `phone('mobile-your-stream-light', '/?view=your-stream', magazine)`
  - `desktop('settings-your-stream-light', '/settings/your-stream')`
  - `desktop('favorites-labels-light', …, { ...magazine, label: 'Read later' })` with the Favorites section's label subfolders expanded in the sidebar
  - `desktop('export-light', '/?view=favorites', { before: <open the Favorites row menu, click its Export item> })` — the menu is in `frontend/src/app/reader/shell/sidebar/sidebar-collection.component.html:39`; select by role and accessible name, not by class.
- [ ] **Step 4:** README: how to borrow labels, shoot `collections`, and return them; that teardown deletes only the labels setup created.
- [ ] **Step 5:** `node --check` on both files → no output.
- [ ] **Step 6: Commit** `feat(#2630): label borrow script and shots for Your stream, labels and export`

### Task 3: Homepage — two cards and a Themes section

**Files:**
- Modify: `docs/homepage/index.html` (features grid ~line 306; new section after `#layouts` ~line 281; layouts strip line 277)
- Modify: `docs/homepage/base.css` only if the split layout needs a picture variant it lacks

**Interfaces:**
- Consumes: shot files from Tasks 1–2 (`magazine-classic-light.webp`, `magazine-classic-dark.webp`, `magazine-light.webp`).

- [ ] **Step 1:** Add two `.card`s to the features grid in the existing markup pattern (icon SVG, `h3`, text): "Your stream" right after the For you card — a stream of new articles matched against words drawn from what you favourite, keep, like and share, and from your saved searches; works without AI; its own settings (on/off, precision, the word list) — and "Favorites & Kept" — labels you sort them with, shown as sidebar subfolders and as pills; export a list or one label as `bookmarks.html` or Google Reader JSON. Check each claim against #2581, #2585, #2601 and their code before keeping it.
- [ ] **Step 2:** Add `<section id="themes">` after `#layouts`, built like `#trending` (`.wrap.split`, eyebrow "Themes", `h2` "Airy or Classic.", 3–4 `li` bullets from #2524: ivory paper and deep teal, Newsreader serif throughout, light and dark, picked in Settings → Preferences and kept with the account). The shot is a `<picture>` with a dark `source` (`magazine-classic-dark.webp`) and a light `img` (`magazine-classic-light.webp`), wrapped in `.shot > a.zoom`, mirroring the hero at lines 229–230 including how `theme.js` switches it.
- [ ] **Step 3:** Layouts strip: the `magazine-airy-dark` figure (line 277) points to `magazine-dark.webp` with alt text for the airy magazine, dark theme; check its caption still reads true.
- [ ] **Step 4:** If a "Themes" anchor belongs in the page's nav, add it where the other section anchors are.
- [ ] **Step 5:** Verify: `grep -c 'magazine-airy-dark' docs/homepage/index.html` → `0`; open the page from the checkout and check the new section in light, dark, and with the page's toggle (images may still be old/missing until Task 5).
- [ ] **Step 6: Commit** `docs(#2630): homepage cards for Your stream and Favorites & Kept, a Themes section for Classic`

### Task 4: README, gallery and features list

**Files:**
- Modify: `README.md` (line 17 `magazine-airy-dark`; add a Classic row and a Your stream/labels row)
- Modify: `docs/screenshots.md` (drop the airy-dark image at line 22; add Classic, Your stream, labels and export entries in their sections)
- Modify: `docs/features.md`

- [ ] **Step 1:** README and gallery: every image path exists in Tasks 1–2's shot list; alt texts describe what each shot shows; `grep -rn 'magazine-airy-dark' README.md docs/screenshots.md` → nothing.
- [ ] **Step 2:** `docs/features.md`: one bullet each, in the section it belongs to, written from the issue body or code: sidebar text post to Bluesky/Mastodon (#2474), thumbs-up where no network takes the like (#2587), OPML import dialog — pick feeds, parent tag, folders, bulk tagging (#2531, #2541), Lemmy/Mastodon links open on your own instance (#2496), unseen notifications as a favicon dot (#2515), full reading width with a side margin (#2592, #2619), Classic theme (#2524), airy sidebar (#2493), Your stream (#2601, its own section or beside For you, saying it needs no AI), label subfolders in the sidebar (#2581, extend the existing labels bullet), export to bookmarks.html / Google Reader JSON (#2585, beside the account-backup bullet).
- [ ] **Step 3: Commit** `docs(#2630): README, gallery and features list for the new shots and features`

### Task 5: Capture, review, tour

Starts only once the other session's work is merged into `develop` and merged into this branch.

- [ ] **Step 1:** `git merge origin/develop`; `docker compose up -d`; wait for :4200. `frontend/.env.screenshots` already holds the demo sign-in and the social credentials from the last refresh; only if a sign-in fails, ask Lars.
- [ ] **Step 2:** If the magazine default on `develop` is now airy (`backend/src/Entity/ReadingSettings.php` `MagazineStyle::Airy`), drop `magazineStyle: 'airy'` from Task 1's stub and `stubAiryStyle` from `tour.mjs`.
- [ ] **Step 3:** Check Your stream has entries: `GET /api/entries/your-stream` as the demo returns at least 8 items. If not, stop and ask Lars.
- [ ] **Step 4:** Follow `frontend/scripts/screenshots/README.md`: social setup (Bluesky, Mastodon, Lemmy), `labels-setup.mjs setup`, shoot `public`, `social`, `collections`; borrow Trending feeds and shoot the Trending shots; borrow podcasts and shoot `listening`; tear everything down. Delete `docs/screenshots/magazine-airy-dark.webp`.
- [ ] **Step 5:** Look at every new `.webp` (Read tool): airy magazine, airy sidebar, no distressing headline or picture, no repeated lead, Classic shots actually Classic (serif, ivory/teal), no hover underline, no mid-scroll FABs. Retake any that fail with `shots.mjs <name>`.
- [ ] **Step 6:** Tour: `node --env-file=.env.screenshots scripts/screenshots/tour.mjs`; contact sheet per theme (`ffmpeg -i docs/homepage/tour-light.mp4 -vf "fps=1,scale=200:-1,tile=10x6" -frames:v 1 <scratchpad>/sheet-light.png`) and look at both: airy magazine, bars fold, list video plays, no distressing frame.
- [ ] **Step 7:** `node scripts/homepage-share-image.mjs` (per `docs/homepage/README.md`) to rebuild `share.png`.
- [ ] **Step 8:** Verify the demo is as found: 19 feeds, 6 tags, 3 saved searches, no borrowed labels (`GET /api/labels` lists none of the three names), no social account connected.
- [ ] **Step 9:** Open `docs/homepage/index.html` in the browser in light and dark and with the toggle: every image loads, Themes section swaps, both tours play. Show Lars the shots and the page before committing.
- [ ] **Step 10: Commit** `docs(#2630): retake the screenshots and tour in airy, with Classic and the new features`
