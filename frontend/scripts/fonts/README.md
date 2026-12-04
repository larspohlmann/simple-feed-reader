# Classic theme fonts

`public/fonts/literata-classic-*.woff2` are Literata (OFL-1.1, licence in `public/fonts/OFL.txt`),
corrected so classic's text has an x-height of 0.5em and sits where graphite's does against the icons.
Safari supports neither `size-adjust` nor the `*-override` descriptors, so the correction is in the files.

## Rebuild

From `frontend/`, after `npm ci` (the only input is the dev dependency `@fontsource-variable/literata`):

```bash
python3 scripts/fonts/build-literata.py
```

Needs Python 3 with `fontTools` and `brotli`. It writes six files: Latin, Latin Extended and Vietnamese, each
roman and italic, with the package's own subsets. The output is deterministic: with `@fontsource-variable/literata` 5.3.0,
fontTools 4.65.0 and brotli 1.2.0 (the versions the shipped files were built with), an unchanged script
rebuilds byte-identical files; another version may compress differently.

The files are neither hashed nor versioned, so a browser's heuristic cache can serve a stale one after a
constant changes. The first time the constants change after a release, give the URLs a version: a `?v=` on
every URL in `theme/_fonts.scss`, on the preload in `index.html` and on the wildcard under
`externalDependencies` in `angular.json`, or new file names in the first two and in `FACES` that still match
that wildcard (`fonts/literata-classic-*.woff2`).

## The constants

At the top of `build-literata.py`:

- `X_HEIGHT_TARGET` (0.5): the files' `unitsPerEm` is set to the face's own x-height (OS/2 `sxHeight`) divided
  by it, so Literata's 0.507em x-height draws at 0.5em, about 1.4% smaller (the italic's at about 0.514em).
  Literata's x-height is flat at 0.507 across optical sizes 11 to 24, so one scale holds at every size; the
  measuring script prints 11, 13 and 24px beside the 15px line.
- `WEIGHTS` (400 to 700): the weight axis is cut to the weights the app sets, about a quarter off each file;
  `_fonts.scss` declares the same range.
- `ASCENT` (0.974), `DESCENT` (0.23): the line metrics (hhea, OS/2 typo and win), as fractions of the CSS font
  size, line gap 0 and `USE_TYPO_METRICS` on. They decide where the baseline sits in a line box, so where the
  x-height's centre sits against an icon centred beside it. In a line box of height L the baseline sits
  L/2 + (ascent − descent)/2 from the top: these put it at L/2 + 0.372em, Literata's own 1.177 / 0.308 at
  L/2 + 0.4345em, about 0.06em (0.9px on a 15px line) lower.

Variation deltas for the line metrics (MVAR) are dropped, the x-height's kept. The licence declares no Reserved
Font Name; if a new version does, the script stops, as the faces must then be renamed inside the files.

## Measure

With the Docker stack up and the dev server on `http://localhost:4200` (or set `BASE_URL`):

```bash
node scripts/fonts/measure-metrics.mjs --browser chromium
node scripts/fonts/measure-metrics.mjs --browser webkit
```

Every API read is stubbed (`e2e/support/icon-rows.ts`); the script sets and removes `data-theme-name` itself.
For the tag pill, the vote pill, Reply, "Add comment" and a sidebar row at 100% text size it prints the text's
x-height centre minus the icon's centre under graphite and classic, then the x-height at 11, 13, 15 and 24px
in both. It exits non-zero when an offset difference exceeds 0.25px or classic's 15px line's x-height is more
than 0.2px from 0.5em (7.5px), and lists the font files each theme requested.

The fixtures are bundled with `esbuild`, which `@angular/build` brings in, not a dependency of its own.

Graphite's offsets come from Apple's system face: run it on macOS. Tune by changing a constant, rebuilding and measuring
again in both browsers; the line box rounds to whole pixels, so a step moves the result in jumps.
