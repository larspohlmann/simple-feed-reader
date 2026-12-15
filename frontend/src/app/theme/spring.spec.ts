import { join } from 'node:path';
import { compileScssFile, compileScssSource, cssRules, declarationsMatching } from './sass-testing';

const THEME = __dirname;
const LOAD_PATHS = [THEME, join(THEME, '..', 'reader/shell/sidebar')];

const SPRING_380_26 =
  'linear(0, 0.045, 0.156, 0.299, 0.451, 0.597, 0.725, 0.832, 0.915, 0.976, 1.018, 1.044, ' +
  '1.057, 1.06, 1.057, 1.051, 1.042, 1.033, 1.024, 1.016, 1.01, 1.005, 1.001, 0.999, 0.997, ' +
  '0.997, 0.996, 0.997, 0.997, 0.997, 0.998, 0.999, 1)';

const SPRING_380_26_IMPULSE =
  'linear(0, 0.557, 0.87, 1, 0.999, 0.914, 0.781, 0.629, 0.477, 0.338, 0.219, 0.123, 0.051, ' +
  '-0.001, -0.034, -0.053, -0.06, -0.06, -0.055, -0.047, -0.038, -0.029, -0.02, -0.013, -0.007, ' +
  '-0.003, 0, 0.002, 0.003, 0.004, 0.004, 0.003, 0)';

const SPRING_1400_60 =
  'linear(0, 0.034, 0.116, 0.225, 0.342, 0.459, 0.567, 0.664, 0.746, 0.815, 0.871, 0.914, ' +
  '0.947, 0.972, 0.989, 1.001, 1.008, 1.013, 1.014, 1.015, 1.014, 1.013, 1.011, 1.009, ' +
  '1.008, 1.006, 1.005, 1.003, 1.002, 1.002, 1.001, 1.001, 1)';

const SPRING_700_40 =
  'linear(0, 0.031, 0.107, 0.209, 0.323, 0.438, 0.548, 0.647, 0.734, 0.807, 0.867, 0.916, ' +
  '0.953, 0.98, 1, 1.013, 1.021, 1.025, 1.027, 1.026, 1.024, 1.021, 1.018, 1.015, 1.012, ' +
  '1.01, 1.007, 1.005, 1.004, 1.002, 1.001, 1.001, 1)';

const SPRUNG = 'var(--spring-duration) var(--spring)';
const PANEL_SPRUNG = 'var(--spring-panel-duration) var(--spring-panel)';

const compiled = new Map<string, string>();
const cssOf = (file: string) => {
  if (!compiled.has(file)) compiled.set(file, compileScssFile(join(THEME, '..', file), [THEME]));
  return compiled.get(file)!;
};

const declarationsFor = (file: string, selector: string) =>
  declarationsMatching(cssOf(file), selector);
const probe = (source: string, selector: string) =>
  declarationsMatching(compileScssSource(source, LOAD_PATHS), selector);

describe('spring easing', () => {
  const tokens = () =>
    cssOf('theme/tokens.scss').replace(/\s+/g, ' ').replace(/\( /g, '(').replace(/ \)/g, ')');

  it('declares spring(380, 26) as the --spring token', () => {
    expect(tokens()).toContain(`--spring: ${SPRING_380_26}; --spring-duration: 0.53s;`);
  });

  it('declares the same spring struck from rest as --spring-impulse, ending where it began', () => {
    expect(tokens()).toContain(`--spring-impulse: ${SPRING_380_26_IMPULSE};`);
  });

  it('declares the speed the impulse of spring(380, 26) leaves rest at (#2970)', () => {
    const decay = 26 / 2;
    const frequency = Math.sqrt(380 - decay ** 2);
    const peakAt = Math.atan(frequency / decay) / frequency;
    const peakPerUnitSpeed = (Math.exp(-decay * peakAt) * Math.sin(frequency * peakAt)) / frequency;

    expect(tokens()).toContain(`--spring-impulse-launch: ${(1 / peakPerUnitSpeed).toFixed(1)};`);
  });

  it('declares the spring(700, 40) a sliding panel takes as --spring-panel (#2966)', () => {
    expect(tokens()).toContain(`--spring-panel: ${SPRING_700_40}; --spring-panel-duration: 0.32s;`);
  });

  it('declares the firmer spring(1400, 60) a closing gap glides on as --spring-glide (#2966)', () => {
    expect(tokens()).toContain(
      `--spring-glide: ${SPRING_1400_60}; --spring-glide-duration: 0.24s;`,
    );
  });

  it('falls back to an ease-out where linear() is unsupported', () => {
    expect(tokens()).toContain(
      '@supports not (transition-timing-function: linear(0, 1)) { :root { ' +
        '--spring: cubic-bezier(0.22, 1, 0.36, 1); --spring-duration: 0.28s; ' +
        '--spring-panel: cubic-bezier(0.22, 1, 0.36, 1); --spring-panel-duration: 0.28s; ' +
        '--spring-glide: cubic-bezier(0.22, 1, 0.36, 1); --spring-glide-duration: 0.28s; ' +
        '--spring-impulse-launch: 0; } }',
    );
  });

  it.each([
    ['edge-strip-right(var(--surface-0))', '7vw 0 0 0 var(--surface-0)'],
    ['edge-strip-bottom(var(--surface-2))', '0 7vh 0 0 var(--surface-2)'],
    [
      'sheet-edge-strip(var(--sheet), var(--m), 100cqw)',
      '7vw 0 0 clamp(-100vw, (var(--m) + 4 * var(--space-5) - 100cqw - 1px) * 1000, 0px) var(--sheet), ' +
        '7vw 0 0 0 var(--surface-0)',
    ],
  ])('spring.%s paints %s', (call, shadow) => {
    expect(probe(`@use 'spring'; .panel { @include spring.${call}; }`, '.panel')).toEqual([
      { 'box-shadow': shadow },
    ]);
  });

  it('names a strip beyond the left edge, to sit beside other shadows', () => {
    expect(
      probe(`@use 'spring'; .panel { box-shadow: spring.strip-left(var(--fill)); }`, '.panel'),
    ).toEqual([{ 'box-shadow': '-7vw 0 0 0 var(--fill)' }]);
  });

  it('measures how far the sheet overflows its column', () => {
    expect(
      probe(
        `@use 'list-chrome'; .probe { width: list-chrome.sheet-overflow(var(--m), 100cqw); }`,
        '.probe',
      ),
    ).toEqual([{ width: 'calc(var(--m) + 4 * var(--space-5) - 100cqw)' }]);
  });

  describe('panels spring in', () => {
    const SHELL = 'reader/shell/reader-shell.component.scss';
    const SHEET = 'shared/action-sheet/action-sheet.component.scss';
    const PLAYER = 'reader/shell/audio-player-bar/big-player/big-player.component.scss';
    const DARK = ':host-context([data-theme=dark])';

    it.each([
      [SHELL, '.article-overlay', `article-enter ${PANEL_SPRUNG}`],
      [SHELL, '.main.split > .story-overlay > app-story-layer', `article-enter ${PANEL_SPRUNG}`],
      [SHELL, '.link-overlay', `article-enter ${PANEL_SPRUNG}`],
      [SHEET, ':host', `sheet-enter ${SPRUNG}`],
      [PLAYER, ':host', `big-player-rise ${SPRUNG}`],
      [
        SHELL,
        '.main:not(.split) > .article-overlay.article-leave',
        'article-leave 0.22s ease-in forwards',
      ],
      [SHELL, '.main.split > .story-overlay.article-leave', 'story-column-hold 0.22s linear'],
      [
        SHELL,
        '.main.split > .story-overlay.article-leave > app-story-layer',
        'article-leave 0.22s ease-in forwards',
      ],
    ])('%s %s animates as %s', (file, selector, animation) => {
      expect(declarationsFor(file, selector)).toContainEqual(
        expect.objectContaining({ animation }),
      );
    });

    const ARTICLE = 'reader/article/article-layer/article-layer.component.scss';
    const STORY = 'reader/shell/story-layer/story-layer.component.scss';
    const PAGE = 'reader/article/article-page/article-page.component.scss';
    const SHEET_FILLS =
      'clamp(-100vw, (var(--sheet-measure, var(--magazine-measure)) + 4 * var(--space-5) - 100cqw - 1px) * 1000, 0px)';
    const STORY_SHEET_FILLS =
      'clamp(-100vw, (var(--magazine-measure) + 4 * var(--space-5) - var(--list-column-width, 100vw) - 1px) * 1000, 0px)';

    it.each([
      [ARTICLE, ':host', `7vw 0 0 ${SHEET_FILLS} var(--sheet), 7vw 0 0 0 var(--surface-0)`],
      [STORY, ':host', '7vw 0 0 0 var(--surface-0)'],
      [
        STORY,
        ':host(.airy)',
        `7vw 0 0 ${STORY_SHEET_FILLS} var(--story-sheet), 7vw 0 0 0 var(--surface-0)`,
      ],
      [SHEET, ':host', '0 7vh 0 0 var(--surface-2)'],
      [PLAYER, ':host', '0 7vh 0 0 var(--surface-0)'],
    ])('%s %s fills its overshoot gap with %s', (file, selector, shadow) => {
      expect(declarationsFor(file, selector)).toContainEqual(
        expect.objectContaining({ 'box-shadow': shadow }),
      );
    });

    it.each([
      [ARTICLE, ':host', { '--sheet': 'var(--surface-2)' }],
      [ARTICLE, DARK, { '--sheet': 'var(--surface-read)' }],
      [STORY, ':host', { '--story-sheet': 'var(--surface-2)' }],
      [STORY, DARK, { '--story-sheet': 'var(--surface-read)' }],
      [PAGE, ':host', { container: 'article-page/inline-size' }],
      [PAGE, 'app-article-layer[data-reading-width=full]', { '--sheet-measure': '100cqw' }],
      [
        PAGE,
        'app-article-layer[data-reading-width=full]',
        { '--sheet-measure': 'calc(100cqw - 4 * var(--space-5))' },
      ],
    ])('%s %s declares %o', (file, selector, declaration) => {
      expect(declarationsFor(file, selector)).toContainEqual(expect.objectContaining(declaration));
    });

    it('leaves the overlays to the layers they hold, so the shell paints no strip', () => {
      const shadows = cssRules(cssOf(SHELL))
        .filter((rule) =>
          rule.selector.split(', ').some((part) => /overlay|app-story-layer/.test(part)),
        )
        .map(({ declarations }) => declarations['box-shadow']);

      expect(shadows.filter(Boolean)).toEqual([]);
    });

    describe('the sidebar drawer (#2930)', () => {
      const DRAWER = '.body.is-narrow .sidebar';

      it('springs open on the panel spring (#2963, #2966)', () => {
        expect(declarationsFor(SHELL, `${DRAWER}.open`)).toContainEqual(
          expect.objectContaining({ transition: `transform ${PANEL_SPRUNG}` }),
        );
      });

      it('closes on its plain ease, as exits do', () => {
        expect(declarationsFor(SHELL, DRAWER)).toContainEqual(
          expect.objectContaining({ transition: 'transform 0.2s ease' }),
        );
      });

      it('fills the gap at the left edge in its own colour, beside its shadow', () => {
        expect(declarationsFor(SHELL, DRAWER)).toContainEqual(
          expect.objectContaining({
            'box-shadow': '-7vw 0 0 0 var(--airy-sheet, var(--surface-0)), var(--drawer-shadow)',
          }),
        );
      });
    });

    it.each([
      [SHELL, '.link-overlay'],
      [SHEET, ':host'],
      [PLAYER, ':host'],
    ])('%s %s still drops its animation under reduced motion', (file, selector) => {
      expect(declarationsFor(file, selector)).toContainEqual({ animation: 'none' });
    });
  });

  describe('pull-to-refresh settles on the spring (#2938)', () => {
    const LIST = 'reader/list/entry-list/entry-list.component.scss';

    it.each([
      ['.rows', `transform ${SPRUNG}`],
      ['.rows.reloading', `transform ${SPRUNG}, opacity 0.2s ease`],
      ['.pull-indicator', `transform ${SPRUNG}, translate var(--bar-slide) ease`],
    ])('%s returns to rest on the spring', (selector, transition) => {
      expect(declarationsFor(LIST, selector)).toContainEqual(
        expect.objectContaining({ transition }),
      );
    });

    it.each([
      ['.rows.dragging', 'none'],
      ['.pull-indicator.dragging', 'translate var(--bar-slide) ease'],
    ])('%s still follows the finger exactly', (selector, transition) => {
      expect(declarationsFor(LIST, selector)).toContainEqual(
        expect.objectContaining({ transition }),
      );
    });
  });

  describe('the loading overlay card grows in on the spring (#2943)', () => {
    const OVERLAY = 'shared/loading-overlay/loading-overlay.component.scss';

    it('waits small, shrinking back on a plain ease as the veil fades out', () => {
      expect(declarationsFor(OVERLAY, '.card')).toContainEqual(
        expect.objectContaining({ transform: 'scale(0.2)', transition: 'transform 0.2s ease' }),
      );
    });

    it('grows to full size on the spring when shown', () => {
      expect(declarationsFor(OVERLAY, ':host(.shown) .card')).toContainEqual({
        transform: 'none',
        transition: `transform ${SPRUNG}`,
      });
    });

    it('does not grow under reduced motion', () => {
      expect(declarationsFor(OVERLAY, ':host(.shown) .card')).toContainEqual({
        transition: 'none',
      });
    });
  });

  describe('controls settle on the spring', () => {
    it('pops the corner circle buttons in on the spring', () => {
      expect(
        probe(
          `@use 'corner-circle-button' as circle; .button { @include circle.corner-circle-button; }`,
          '.button',
        ),
      ).toContainEqual(expect.objectContaining({ animation: `corner-circle-in ${SPRUNG}` }));
    });

    it('fills the stepper bar on the spring', () => {
      expect(probe(`@use 'segmented'; @include segmented.stepper-bar;`, '.fill')).toContainEqual(
        expect.objectContaining({ transition: `inline-size ${SPRUNG}` }),
      );
    });

    it('settles a dropped sidebar row on the spring', () => {
      expect(
        probe(`@use 'sidebar-row' as row; .row { @include row.drag-settle; }`, '.row'),
      ).toContainEqual({ transition: `transform ${SPRUNG}` });
    });

    it.each([
      ['shared/toggle/toggle.component.scss', '.thumb'],
      ['shared/disclosure/disclosure.component.scss', 'summary::before'],
      [
        'reader/shell/audio-player-bar/audio-playlist/audio-playlist.component.scss',
        '.rows.cdk-drop-list-dragging .row:not(.cdk-drag-placeholder)',
      ],
    ])('%s %s moves on the spring', (file, selector) => {
      expect(declarationsFor(file, selector)).toContainEqual(
        expect.objectContaining({ transition: `transform ${SPRUNG}` }),
      );
    });

    it('keeps the toggle track a plain colour fade', () => {
      expect(declarationsFor('shared/toggle/toggle.component.scss', '.track')).toContainEqual(
        expect.objectContaining({ transition: 'background 0.15s' }),
      );
    });
  });
});
