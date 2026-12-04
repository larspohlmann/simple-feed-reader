import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { listFiles } from '../../testing/list-files';
import { compileScssFile, cssRules } from './sass-testing';

const CLASSIC = ':root[data-theme-name=classic]';

const CLASSIC_TYPE = {
  '--font-text': '"Literata Classic", georgia, serif',
  '--title-weight': '600',
  '--text-tracking': '0.014em',
  '--title-tracking': '0.004em',
  '--title-lh': '1.34',
  '--summary-lh': '1.55',
  '--read-heading-weight': '650',
  '--app-name-weight': '700',
  '--app-name-size': '1.2em',
};

const THEME_ONLY = Object.keys(CLASSIC_TYPE).filter((token) => token !== '--font-text');

const SRC = join(__dirname, '..', '..');

describe('classic type tokens', () => {
  const rules = cssRules(compileScssFile(join(__dirname, 'tokens.scss')));
  const classic = rules.filter((rule) => rule.selector === CLASSIC);
  const otherStylesheets = listFiles(
    SRC,
    (path) => path.endsWith('.scss') && path !== 'app/theme/tokens.scss',
  ).map((path) => ({ path, source: readFileSync(join(SRC, path), 'utf8') }));

  it('declares the type in one mode-independent classic block', () => {
    expect(classic).toHaveLength(1);
  });

  it.each(Object.entries(CLASSIC_TYPE))('sets %s to %s under classic', (token, value) => {
    expect(classic[0]?.declarations[token]).toBe(value);
  });

  it('leaves the article line height to the component', () => {
    expect(classic[0]?.declarations).not.toHaveProperty('--read-lh');
  });

  it.each(THEME_ONLY)('declares %s nowhere else in the tokens', (token) => {
    const elsewhere = rules.filter(
      (rule) => rule.selector !== CLASSIC && token in rule.declarations,
    );
    expect(elsewhere.map((rule) => rule.selector)).toEqual([]);
  });

  it.each(THEME_ONLY)('declares %s in no other stylesheet', (token) => {
    const declaring = otherStylesheets
      .filter(({ source }) => new RegExp(`${token}\\s*:`).test(source))
      .map(({ path }) => path);
    expect(declaring).toEqual([]);
  });
});

describe('graphite type tokens', () => {
  const rules = cssRules(compileScssFile(join(__dirname, 'tokens.scss')));

  it('sets --font-text to Inrond Soft over the system stack', () => {
    const root = rules.find(
      (rule) => rule.selector === ':root' && '--font-text' in rule.declarations,
    );
    expect(root?.declarations['--font-text']).toBe(
      '"Inrond Soft", system-ui, -apple-system, "Segoe UI", roboto, sans-serif',
    );
  });
});
