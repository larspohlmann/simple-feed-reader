import { join } from 'node:path';
import { compileScssFile, compileScssSource, cssRules, rulesBySelector } from './sass-testing';

const THEME = __dirname;

const SPRING_380_26 =
  'linear(0, 0.045, 0.156, 0.299, 0.451, 0.597, 0.725, 0.832, 0.915, 0.976, 1.018, 1.044, ' +
  '1.057, 1.06, 1.057, 1.051, 1.042, 1.033, 1.024, 1.016, 1.01, 1.005, 1.001, 0.999, 0.997, ' +
  '0.997, 0.996, 0.997, 0.997, 0.997, 0.998, 0.999, 1)';

const SPRUNG = 'var(--spring-duration) var(--spring)';

const declarationsFor = (file: string, selector: string) =>
  cssRules(compileScssFile(join(THEME, '..', file), [THEME]))
    .filter((rule) => rule.selector.split(', ').includes(selector))
    .map(({ declarations }) => declarations);

const unpadded = (value: string) => value.replace(/\(\s+/g, '(').replace(/\s+\)/g, ')');

const stripOf = (side: string, colour: string) =>
  rulesBySelector(
    compileScssSource(`@use 'spring'; .panel { @include spring.edge-strip(${side}, ${colour}); }`, [
      THEME,
    ]),
  )['.panel'];

describe('spring easing', () => {
  it('declares spring(380, 26) as the --spring token', () => {
    const root = Object.assign(
      {},
      ...cssRules(compileScssFile(join(THEME, 'tokens.scss'), [THEME]))
        .filter(
          ({ selector, declarations }) =>
            selector === ':root' && !declarations['--spring']?.startsWith('cubic'),
        )
        .map(({ declarations }) => declarations),
    );

    expect(unpadded(root['--spring'])).toBe(SPRING_380_26);
    expect(root['--spring-duration']).toBe('0.53s');
  });

  it('falls back to an ease-out where linear() is unsupported', () => {
    const css = compileScssFile(join(THEME, 'tokens.scss'), [THEME]).replace(/\s+/g, ' ');

    expect(css).toContain(
      '@supports not (transition-timing-function: linear(0, 1)) { :root { ' +
        '--spring: cubic-bezier(0.22, 1, 0.36, 1); --spring-duration: 0.28s; } }',
    );
  });

  it('paints a strip beyond the right edge without layout', () => {
    expect(stripOf('right', 'var(--surface-0)')).toEqual({
      'box-shadow': '7vw 0 0 0 var(--surface-0)',
    });
  });

  it('measures how far the sheet overflows its column', () => {
    const rules = rulesBySelector(
      compileScssSource(
        `@use 'list-chrome'; .probe { width: list-chrome.sheet-overflow(var(--m), 100cqw); }`,
        [THEME],
      ),
    );

    expect(rules['.probe']).toEqual({ width: 'calc(var(--m) + 4 * var(--space-5) - 100cqw)' });
  });

  it('shows the sheet strip only while the sheet overflows, over a page strip', () => {
    const rules = rulesBySelector(
      compileScssSource(
        `@use 'spring'; .panel { @include spring.sheet-edge-strip(var(--sheet), var(--surface-0), var(--overflow)); }`,
        [THEME],
      ),
    );

    expect(rules['.panel']).toEqual({
      'box-shadow':
        '7vw 0 0 clamp(-100vw, var(--overflow) * 1000, 0px) var(--sheet), 7vw 0 0 0 var(--surface-0)',
    });
  });

  it('paints a strip beyond the bottom edge without layout', () => {
    expect(stripOf('bottom', 'var(--surface-2)')).toEqual({
      'box-shadow': '0 7vh 0 0 var(--surface-2)',
    });
  });

  describe('panels spring in', () => {
    const SHELL = 'reader/shell/reader-shell.component.scss';
    const SHEET = 'shared/action-sheet/action-sheet.component.scss';
    const PLAYER = 'reader/shell/audio-player-bar/big-player/big-player.component.scss';
    const DARK = ':host-context([data-theme=dark])';

    it.each([
      [SHELL, '.article-overlay', `article-enter ${SPRUNG}`],
      [SHELL, '.main.split > .story-overlay > app-story-layer', `article-enter ${SPRUNG}`],
      [SHELL, '.link-overlay', `article-enter ${SPRUNG}`],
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
    const SHEET_FILLS =
      'clamp(-100vw, calc(var(--sheet-measure, var(--magazine-measure)) + 4 * var(--space-5) - 100cqw) * 1000, 0px)';
    const STORY_SHEET_FILLS =
      'clamp(-100vw, calc(var(--magazine-measure) + 4 * var(--space-5) - var(--list-column-width, 100vw)) * 1000, 0px)';

    it.each([
      [ARTICLE, ':host', `7vw 0 0 ${SHEET_FILLS} var(--sheet), 7vw 0 0 0 var(--surface-0)`],
      [ARTICLE, ':host([data-reading-width=full])', '7vw 0 0 0 var(--sheet)'],
      [ARTICLE, ':host([data-reading-width=full])', '7vw 0 0 0 var(--surface-0)'],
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
      [
        'reader/article/article-page/article-page.component.scss',
        ':host',
        { container: 'article-page/inline-size' },
      ],
    ])('%s %s declares %o', (file, selector, declaration) => {
      expect(declarationsFor(file, selector)).toContainEqual(expect.objectContaining(declaration));
    });

    it('leaves the overlays to the layers they hold, so the shell paints no strip', () => {
      const shadows = cssRules(compileScssFile(join(THEME, '..', SHELL), [THEME]))
        .filter((rule) =>
          rule.selector.split(', ').some((part) => /overlay|app-story-layer/.test(part)),
        )
        .map(({ declarations }) => declarations['box-shadow']);

      expect(shadows.filter(Boolean)).toEqual([]);
    });

    it.each([
      [SHELL, '.link-overlay'],
      [SHEET, ':host'],
      [PLAYER, ':host'],
    ])('%s %s still drops its animation under reduced motion', (file, selector) => {
      expect(declarationsFor(file, selector)).toContainEqual({ animation: 'none' });
    });
  });

  describe('controls settle on the spring', () => {
    const probe = (source: string, selector: string) =>
      cssRules(compileScssSource(source, [THEME, join(THEME, '..', 'reader/shell/sidebar')]))
        .filter((rule) => rule.selector === selector)
        .map(({ declarations }) => declarations);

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
