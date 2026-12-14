import { join } from 'node:path';
import { compileScssFile, compileScssSource, cssRules, rulesBySelector } from './sass-testing';

const THEME = __dirname;

const SPRING_380_26 =
  'linear(0, 0.045, 0.156, 0.299, 0.451, 0.597, 0.725, 0.832, 0.915, 0.976, 1.018, 1.044, ' +
  '1.057, 1.06, 1.057, 1.051, 1.042, 1.033, 1.024, 1.016, 1.01, 1.005, 1.001, 0.999, 0.997, ' +
  '0.997, 0.996, 0.997, 0.997, 0.997, 0.998, 0.999, 1)';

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
        .filter(({ selector }) => selector === ':root')
        .map(({ declarations }) => declarations),
    );

    expect(unpadded(root['--spring'])).toBe(SPRING_380_26);
    expect(root['--spring-duration']).toBe('0.53s');
  });

  it('paints a strip beyond the right edge without layout', () => {
    expect(stripOf('right', 'var(--surface-0)')).toEqual({
      'box-shadow': '20vw 0 0 0 var(--surface-0)',
    });
  });

  it('paints a strip beyond the bottom edge without layout', () => {
    expect(stripOf('bottom', 'var(--surface-2)')).toEqual({
      'box-shadow': '0 20vh 0 0 var(--surface-2)',
    });
  });
});
