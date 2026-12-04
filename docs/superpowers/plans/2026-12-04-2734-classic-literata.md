# Classic in Literata Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Classic's text is set in Literata at an x-height of 0.5em, self-hosted, replacing Newsreader Classic (#2734).

**Architecture:** Same shape as Newsreader today: a Python build script turns `@fontsource-variable/literata`'s opsz files into six corrected woff2 faces in `public/fonts/` (size and line metrics in the files, because Safari lacks the `*-override` descriptors); `_fonts.scss` declares them as `'Literata Classic'`, `tokens.scss` names the family. Newsreader's files, script and dependency go.

**Tech Stack:** Python 3 + fontTools + brotli, Angular 20 SCSS, Jest, Playwright.

**Spec:** issue #2734 and Lars's pick in the phone audit: Literata, "0.5 em" on the switcher's x-height row (`font-size-adjust: 0.5`).

## Global Constraints

- Family name in CSS: `'Literata Classic'`; `--font-text: 'Literata Classic', georgia, serif`.
- Files: `public/fonts/literata-classic-{latin,latin-ext,vietnamese}-{roman,italic}.woff2`, licence `public/fonts/OFL.txt` (Literata's).
- Source: `@fontsource-variable/literata` `5.3.0` (devDependency, exact), files `literata-<subset>-opsz-<normal|italic>.woff2`; axes opsz 7–72, wght 200–900.
- Literata's measured x-height is 0.507em at every opsz from 11 to 24 (roman; italic 0.521): `SIZE_MATCH = 0.986` (0.5 / 0.507) lands the roman on 0.500em.
- Starting line metrics: `ASCENT = 0.974`, `DESCENT = 0.23` (keeps the x-height centre where Newsreader Classic's sits in any line box: ascent − descent = 0.744); Task 3 tunes them by measurement.
- New file names, so no `?v=` cache-busting is needed.
- No request to another origin; no font fetched under graphite beyond its own Inrond preload.
- Comments: default none, one line max (CLAUDE.md).

## Review Focus

- A heading at weight 650 and a title at 600 must render from the variable face, not synthesised bold — check `wght` survives the build (fontTools keeps `fvar`/`gvar`).
- Italic x-height is 0.521 → ~0.514em after scaling; fine, but the docs must not claim 0.5 for italic.
- Descenders: Literata's reach 0.23em × 0.986 ≈ 0.227em, shallower than Newsreader's 0.312 — the e2e descender test must read the served face, not a hard-coded name.
- A cached classic's first paint still preloads exactly the Latin roman file once (preload URL == stylesheet URL).
- `measure-metrics.mjs` must judge classic's x-height against 0.5em, not graphite's (Inrond's), or it fails by design.

---

### Task 1: Build the Literata faces

**Files:**
- Rename + modify: `frontend/scripts/fonts/build-newsreader.py` → `frontend/scripts/fonts/build-literata.py`
- Modify: `frontend/package.json` (`@fontsource-variable/newsreader` → `@fontsource-variable/literata: "5.3.0"`), `frontend/package-lock.json` (via `npm install`)
- Create: `frontend/public/fonts/literata-classic-*.woff2` (6), replace `frontend/public/fonts/OFL.txt`
- Delete: `frontend/public/fonts/newsreader-classic-*.woff2` (6)

**Interfaces:**
- Produces: the six file names above, family-agnostic (the CSS name comes from `_fonts.scss`).

- [ ] **Step 1:** `git mv` the script; set `SIZE_MATCH = 0.986`, `ASCENT = 0.974`, `DESCENT = 0.23`, `PACKAGE = …/@fontsource-variable/literata`, `FACES` to the `literata-classic-*` names, source `literata-{subset}-opsz-{style}.woff2`; docstring names Literata.
- [ ] **Step 2:** Swap the dependency: `npm uninstall @fontsource-variable/newsreader && npm install -D -E @fontsource-variable/literata@5.3.0` (from `frontend/`).
- [ ] **Step 3:** Run `python3 scripts/fonts/build-literata.py`. Expected: six `literata-classic-… <- literata-…-opsz-….woff2` lines, exit 0.
- [ ] **Step 4:** Verify with fontTools (instancer at opsz 15, wght 400): roman `x` top / unitsPerEm = 0.500 ± 0.003; `hhea.ascent/upm` = 0.974 ± 0.002, `-hhea.descent/upm` = 0.23 ± 0.002; `fvar` still has `opsz` and `wght`.
- [ ] **Step 5:** `git rm` the six Newsreader files; commit `feat(#2734): build classic's Literata faces`.

### Task 2: Set classic in Literata

**Files:**
- Modify: `frontend/src/app/theme/_fonts.scss:1-68` (six faces → `'Literata Classic'`, same `font-weight: 400 700`→ **`200 900`**, same unicode-ranges taken from the package's `index.css` for the three subsets), `frontend/src/app/theme/tokens.scss:84`, `frontend/src/index.html:43`, `frontend/angular.json:32` (wildcard `fonts/literata-classic-*.woff2`), `frontend/src/app/settings/credits/credits.ts:38-42` (`{ name: 'Literata', license: 'OFL-1.1', url: 'https://github.com/googlefonts/literata' }`), `frontend/scripts/fonts/measure-metrics.mjs:17` (`"16px 'Literata Classic'"`)
- Test: `frontend/src/app/theme/type-tokens.spec.ts:9`, `frontend/src/app/settings/credits/credits.spec.ts` (if it pins the font list), `frontend/e2e/classic-theme.spec.ts`

- [ ] **Step 1: Failing test.** `type-tokens.spec.ts`: `'--font-text': '"Literata Classic", georgia, serif'`. Run Jest on it in the one-off container (note at the end) → FAIL on `--font-text`.
- [ ] **Step 2:** Make the SCSS, token, preload, wildcard, credits and measure-script edits above.
- [ ] **Step 3:** Jest on `type-tokens.spec.ts` and `credits*.spec.ts` → PASS.
- [ ] **Step 4: e2e spec.** In `classic-theme.spec.ts`: `ROMAN_FILE = 'fonts/literata-classic-latin-roman.woff2'`; family regex `/^"?Literata Classic"?, /`; `not.toContain('Literata')` for symbols; `document.fonts.check("16px 'Literata Classic'")` (two places); test title "set in Literata"; `descenderDepth` reads `getComputedStyle(document.body).fontFamily` instead of a literal and its doc line says "the face classic renders in".
- [ ] **Step 5:** Commit `feat(#2734): set classic in Literata`.

### Task 3: Tune the line metrics by measurement

- [ ] **Step 1:** `measure-metrics.mjs`: judge classic's 15px x-height against `0.5 * 15` px (constant `X_HEIGHT_TARGET = 0.5`), not graphite's; header line and FAIL message say so.
- [ ] **Step 2:** Serve the worktree natively (`ng serve --port 4210`, `BASE_URL` from `process.env.BASE_URL ?? 'http://localhost:4200'`), run `node scripts/fonts/measure-metrics.mjs --browser chromium` and `--browser webkit` with `BASE_URL=http://localhost:4210`.
- [ ] **Step 3:** If an offset difference exceeds 0.25px, move `ASCENT`/`DESCENT` (keep their sum ≥ 1.2) by 0.01 steps, rebuild, remeasure, until both browsers pass. Record final values and the printed table in the commit body.
- [ ] **Step 4:** Commit `fix(#2734): seat Literata against the icons`.

### Task 4: Docs and the e2e run

**Files:** `frontend/scripts/fonts/README.md` (Literata, script name, constants and their meaning, package), `docs/design-language.md:280,293,307-335` (family, files, size 0.5em with the italic's ~0.514em, descenders 0.227em, wildcard), `docs/features.md:236`, `docs/homepage/index.html:292`, `docs/screenshots.md:49` ("the Literata serif").

- [ ] **Step 1:** Edit the docs.
- [ ] **Step 2:** Run `npx playwright test e2e/classic-theme.spec.ts` against `:4210` (a throwaway config with `baseURL` 4210 and no `globalSetup`, every API read is stubbed; delete the config afterwards). Compare with the same spec on `origin/develop`'s files: graphite's "no font file / no preload" and "first paint … not a theme" tests already fail there since Inrond's preload (#2719). The classic tests must pass; fix the pre-existing graphite failures in a separate `test(#2734): …` commit (boy-scout) by expecting Inrond's single preload under graphite.
- [ ] **Step 3:** Commit `docs(#2734): classic is set in Literata`.

Note for every Jest run: the Docker `frontend` container mounts the main checkout, so run Jest in a one-off container: `docker run --rm -v /Users/lars/Documents/work/eigenes/sfr-2734/frontend:/app -v simple-feed-reader_frontend-node-modules:/app/node_modules:ro -w /app node:22-slim npx jest <spec>`.
