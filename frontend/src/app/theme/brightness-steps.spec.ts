import { join } from 'node:path';
import { BRIGHTNESS_MAX, BRIGHTNESS_MIN } from './brightness';
import { compileScssFile, compileScssSource, cssRules, declarationsMatching } from './sass-testing';

type Palette = Record<string, string>;
type Rgb = [number, number, number];
type Theme = 'light' | 'dark';

/** Today's palette, verbatim: step 0 must never drift from it (#832). */
const TODAY: Record<Theme, Palette> = {
  light: {
    'surface-0': '#f5f5f4',
    'surface-1': '#fff',
    'surface-2': '#fff',
    'surface-read': '#f5f5f4',
    'surface-sunken': '#f2f2f0',
    border: '#e4e4e2',
    'border-strong': '#d4d4d1',
    'text-primary': '#2a2a2a',
    'text-secondary': '#5f5f5c',
    'text-muted': '#8f8f8b',
    accent: '#3f8676',
    'accent-soft': '#e9f1ef',
    'on-accent': '#fff',
    danger: '#b3403a',
    'bg-danger': '#f7e9e8',
    'border-danger': '#cf7a75',
    success: '#3f7a52',
    'bg-success': '#e9f1ec',
    warning: '#8a5a00',
    'bg-warning': '#fbf0d9',
    'border-warning': '#c99a3a',
    'favicon-backdrop': 'transparent',
  },
  dark: {
    'surface-0': '#161616',
    'surface-1': '#1c1c1c',
    'surface-2': '#242424',
    'surface-read': '#1e1e1e',
    'surface-sunken': '#171717',
    border: '#2a2a2a',
    'border-strong': '#383836',
    'text-primary': '#c2c2c0',
    'text-secondary': '#9a9a97',
    'text-muted': '#6a6a67',
    accent: '#5aa694',
    'accent-soft': '#20302c',
    'on-accent': '#0f1a17',
    danger: '#d98a86',
    'bg-danger': '#2a1e1d',
    'border-danger': '#6b3a36',
    success: '#7faf8c',
    'bg-success': '#1c2620',
    warning: '#e6b768',
    'bg-warning': '#302611',
    'border-warning': '#5a4a22',
    'favicon-backdrop': '#e8e8e6',
  },
};

interface Block {
  selector: string;
  tokens: Palette;
}

function compileBlocks(): Block[] {
  return cssRules(compileScssFile(join(__dirname, 'tokens.scss'))).map(
    ({ selector, declarations }) => ({
      selector,
      tokens: Object.fromEntries(
        Object.entries(declarations)
          .filter(([name]) => name.startsWith('--'))
          .map(([name, value]) => [name.slice(2), value]),
      ),
    }),
  );
}

const ALL_BLOCKS = compileBlocks();
const BLOCKS = ALL_BLOCKS.filter((block) => !block.selector.includes('data-theme-name'));
const CLASSIC_BLOCKS = ALL_BLOCKS.filter((block) =>
  block.selector.includes('[data-theme-name=classic]'),
);

function findBlock(blocks: Block[], theme: Theme, step: number): Block | undefined {
  return blocks.find((candidate) =>
    step === 0
      ? candidate.selector.includes(`[data-theme=${theme}]`) &&
        !candidate.selector.includes('data-brightness')
      : candidate.selector.includes(`[data-theme=${theme}][data-brightness="${step}"]`),
  );
}

function paletteAt(theme: Theme, step: number): Palette {
  const block = findBlock(BLOCKS, theme, step);
  if (!block) throw new Error(`No block for ${theme} step ${step}`);
  return block.tokens;
}

function rgb(value: string): Rgb {
  const hex = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(value);
  if (hex) {
    const digits =
      hex[1].length === 3 ? [...hex[1]].map((digit) => digit + digit).join('') : hex[1];
    return [0, 2, 4].map((offset) => parseInt(digits.slice(offset, offset + 2), 16)) as Rgb;
  }
  const rgbMatch = /^rgb\(([\d.]+),\s*([\d.]+),\s*([\d.]+)\)$/.exec(value);
  if (rgbMatch) return [Number(rgbMatch[1]), Number(rgbMatch[2]), Number(rgbMatch[3])];
  throw new Error(`Not a colour: ${value}`);
}

describe.each(['light', 'dark'] as const)('%s step 0', (theme) => {
  it('is today’s palette, byte for byte', () => {
    const base = paletteAt(theme, 0);
    for (const token of Object.keys(TODAY[theme])) {
      expect(`${token}: ${base[token]}`).toBe(`${token}: ${TODAY[theme][token]}`);
    }
  });
});

/** Every step of the theme's range except 0, which is the base block. */
function stepsOf(theme: Theme): number[] {
  const steps: number[] = [];
  for (let step = BRIGHTNESS_MIN[theme]; step <= BRIGHTNESS_MAX[theme]; step++) {
    if (step !== 0) steps.push(step);
  }
  return steps;
}

const STEPS: Record<Theme, readonly number[]> = { light: stepsOf('light'), dark: stepsOf('dark') };
const SURFACES = ['surface-0', 'surface-1', 'surface-2', 'surface-read'];
// Every colour token is scaled; only favicon-backdrop is not.
const SCALED = Object.keys(TODAY.light).filter((token) => token !== 'favicon-backdrop');
const TEXT = ['text-primary', 'text-secondary', 'text-muted'];
const BRAND_MARKS = ['brand-bluesky', 'brand-mastodon'];
const MEDIA: Record<Theme, Partial<Record<number, string>>> = {
  light: { [-1]: '0.92', [-2]: '0.84', [-3]: '0.76', [-4]: '0.68', [-5]: '0.6', [-6]: '0.52' },
  dark: { 0: '0.85', [-1]: '0.65', [-2]: '0.45', [-3]: '0.25' },
};
const USER_COLOUR: Partial<Record<number, string>> = {
  [-1]: '0.92',
  [-2]: '0.84',
  [-3]: '0.76',
  [-4]: '0.68',
  [-5]: '0.6',
  [-6]: '0.52',
};
const TOLERANCE = 0.02;

const BRAND_MARKS_TODAY: Palette = { 'brand-bluesky': '#1185fe', 'brand-mastodon': '#6364ff' };

const linear = (channel: number): number => {
  const normalized = channel / 255;
  return normalized <= 0.04045 ? normalized / 12.92 : ((normalized + 0.055) / 1.055) ** 2.4;
};
const luminance = ([red, green, blue]: Rgb): number =>
  0.2126 * linear(red) + 0.7152 * linear(green) + 0.0722 * linear(blue);
const contrastBetween = (foreground: Rgb, background: Rgb): number => {
  const [high, low] = [luminance(foreground), luminance(background)].sort((x, y) => y - x);
  return (high + 0.05) / (low + 0.05);
};
const contrast = (foreground: string, background: string): number =>
  contrastBetween(rgb(foreground), rgb(background));
const weakest = (token: string, palette: Palette): number =>
  Math.min(...SURFACES.map((surface) => contrast(palette[token], palette[surface])));

function emittedSteps(theme: Theme): number[] {
  return BLOCKS.flatMap((block) => {
    const match = new RegExp(`\\[data-theme=${theme}\\]\\[data-brightness="?(-?\\d)"?\\]`).exec(
      block.selector,
    );
    return match ? [Number(match[1])] : [];
  }).sort((left, right) => left - right);
}

describe.each(['light', 'dark'] as const)('%s brightness steps', (theme) => {
  const base = paletteAt(theme, 0);

  it('emits exactly the steps brightness.ts declares', () => {
    expect(emittedSteps(theme)).toEqual([...STEPS[theme]]);
  });

  it('carries the resting media factor at step 0', () => {
    expect(base['media-brightness']).toBe(MEDIA[theme][0]);
  });

  it.each(STEPS[theme])('step %i redefines every colour token and nothing else', (step) => {
    const mediaToken =
      step < 0 ? ['media-brightness', 'on-media-scrim', 'user-colour-brightness'] : [];
    expect(Object.keys(paletteAt(theme, step)).sort()).toEqual(
      [...SCALED, ...BRAND_MARKS, 'rim-light', ...mediaToken].sort(),
    );
  });

  it.each(STEPS[theme])('step %i moves the network brand marks with the step', (step) => {
    const palette = paletteAt(theme, step);
    for (const token of BRAND_MARKS) {
      const now = luminance(rgb(palette[token]));
      const today = luminance(rgb(BRAND_MARKS_TODAY[token]));
      if (step < 0) expect(now).toBeLessThan(today);
      else expect(now).toBeGreaterThan(today);
    }
  });

  it.each(STEPS[theme])('step %i moves the canvas and the text with the step', (step) => {
    const palette = paletteAt(theme, step);
    for (const token of ['surface-0', ...TEXT]) {
      const now = luminance(rgb(palette[token]));
      const today = luminance(rgb(base[token]));
      if (step < 0) expect(now).toBeLessThan(today);
      else expect(now).toBeGreaterThan(today);
    }
  });

  it.each(STEPS[theme])(
    'step %i eases the body-text contrast when dimming, strengthens it when brightening',
    (step) => {
      const now = weakest('text-primary', paletteAt(theme, step));
      const today = weakest('text-primary', base);
      if (step < 0) expect(now).toBeLessThanOrEqual(today + TOLERANCE);
      else expect(now).toBeGreaterThanOrEqual(today - TOLERANCE);
    },
  );

  it.each(STEPS[theme])(
    'step %i holds the rim highlight at surface-1 in light, and in dark at white when brightening, below white when dimming',
    (step) => {
      const palette = paletteAt(theme, step);
      if (theme === 'light') {
        expect(rgb(palette['rim-light'])).toEqual(rgb(palette['surface-1']));
      } else if (step > 0) {
        expect(rgb(palette['rim-light'])).toEqual([255, 255, 255]);
      } else {
        expect(luminance(rgb(palette['rim-light']))).toBeLessThan(1);
      }
    },
  );

  it('keeps the rim highlight white at step 0', () => {
    expect(base['rim-light']).toBe('white');
  });

  it.each(STEPS[theme])('step %i dims media only when dimming', (step) => {
    expect(paletteAt(theme, step)['media-brightness']).toBe(MEDIA[theme][step]);
  });

  it.each(STEPS[theme].filter((step) => step < 0))(
    'step %i dims the label over a picture with the picture',
    (step) => {
      const white = Math.round(255 * Number(MEDIA[theme][step]));
      expect(paletteAt(theme, step)['on-media-scrim']).toBe(
        `rgba(${white}, ${white}, ${white}, 0.92)`,
      );
    },
  );

  it.each(STEPS[theme])('step %i dims user colours 8 %% per dimming step', (step) => {
    expect(paletteAt(theme, step)['user-colour-brightness']).toBe(USER_COLOUR[step]);
  });
});

it('turns the body text pure white at the brightest dark step', () => {
  expect(rgb(paletteAt('dark', 3)['text-primary'])).toEqual([255, 255, 255]);
});

it('turns all light text pure black halfway down, before the surface has sunk far', () => {
  const palette = paletteAt('light', -3);
  for (const name of TEXT) expect(rgb(palette[name])).toEqual([0, 0, 0]);
});

/** The classic palette as ruled; accent-soft is derived and checked on its own. */
const CLASSIC: Record<Theme, Palette> = {
  light: {
    'surface-0': '#f2ecdd',
    'surface-1': '#faf6ea',
    'surface-2': '#fefbf2',
    'surface-read': '#faf6ea',
    'surface-sunken': '#eee7d6',
    border: '#e4dcc9',
    'border-strong': '#d0c7b0',
    'text-primary': '#26231d',
    'text-secondary': '#5c574b',
    'text-muted': '#8e8878',
    accent: '#2f6f62',
    'on-accent': '#fff',
    'favicon-backdrop': 'transparent',
  },
  dark: {
    'surface-0': '#161511',
    'surface-1': '#1d1b16',
    'surface-2': '#25231d',
    'surface-read': '#1f1d18',
    'surface-sunken': '#17160f',
    border: '#2c2a22',
    'border-strong': '#3b382e',
    'text-primary': '#cbc6b6',
    'text-secondary': '#9e9988',
    'text-muted': '#6d695b',
    accent: '#6aa998',
    'on-accent': '#0f1a17',
    'favicon-backdrop': '#e8e4da',
  },
};

const CLASSIC_ACCENT_SOFT = { light: 'rgb(229, 232, 220)', dark: 'rgb(43, 49, 42)' };

describe.each(['light', 'dark'] as const)('classic %s', (theme) => {
  const base = findBlock(CLASSIC_BLOCKS, theme, 0);

  it('declares the ruled palette in its base block', () => {
    if (!base) throw new Error(`No classic base block for ${theme}`);
    for (const token of Object.keys(CLASSIC[theme])) {
      expect(`${token}: ${base.tokens[token]}`).toBe(`${token}: ${CLASSIC[theme][token]}`);
    }
  });

  it('declares the same 22 keys as graphite and nothing else', () => {
    expect(Object.keys(base?.tokens ?? {}).sort()).toEqual(Object.keys(TODAY[theme]).sort());
  });

  it('copies graphite’s danger, success and warning colours', () => {
    for (const token of Object.keys(TODAY[theme]).filter((key) =>
      /danger|success|warning/.test(key),
    )) {
      expect(`${token}: ${base?.tokens[token]}`).toBe(`${token}: ${TODAY[theme][token]}`);
    }
  });

  it('mixes accent-soft into its compiled colour', () => {
    expect(base?.tokens['accent-soft']).toBe(CLASSIC_ACCENT_SOFT[theme]);
  });

  it.each(STEPS[theme])('step %i has its own block, dimmer or brighter than graphite’s', (step) => {
    const classic = findBlock(CLASSIC_BLOCKS, theme, step);
    if (!classic) throw new Error(`No classic block for ${theme} step ${step}`);
    expect(classic.tokens['surface-0']).not.toBe(paletteAt(theme, step)['surface-0']);
  });

  it('emits exactly the steps brightness.ts declares', () => {
    const steps = CLASSIC_BLOCKS.flatMap((block) => {
      const match = new RegExp(`\\[data-theme=${theme}\\]\\[data-brightness="(-?\\d)"\\]`).exec(
        block.selector,
      );
      return match ? [Number(match[1])] : [];
    }).sort((left, right) => left - right);
    expect(steps).toEqual([...STEPS[theme]]);
  });
});

it('emits the network brand marks unscaled outside the steps', () => {
  const invariant = ALL_BLOCKS.find(
    (block) => block.selector === ':root' && 'brand-bluesky' in block.tokens,
  );
  for (const token of BRAND_MARKS) expect(invariant?.tokens[token]).toBe(BRAND_MARKS_TODAY[token]);
});

describe('text on the photo ink', () => {
  const READABLE_CONTRAST = 4.5;
  const VISIBLE_CONTRAST = 3;

  const channels = (value: string): number[] => (value.match(/[\d.]+/g) ?? []).map(Number);
  const mix = (top: number[], alpha: number, bottom: number[]): Rgb =>
    [0, 1, 2].map((index) => top[index] * alpha + bottom[index] * (1 - alpha)) as Rgb;
  const invariantToken = (selector: string, token: string): string => {
    const block = ALL_BLOCKS.find(
      (candidate) => candidate.selector === selector && token in candidate.tokens,
    );
    if (!block) throw new Error(`No ${token} in ${selector}`);
    return block.tokens[token];
  };

  const backdropCard = compileScssFile(
    join(__dirname, '../reader/list/magazine/blocks/entry-backdrop/entry-backdrop.component.scss'),
  );
  const mixedShare = (value: string, pattern: RegExp): number => {
    const share = pattern.exec(value);
    if (!share) throw new Error(`Not the expected mix: ${value}`);
    return Number(share[1]) / 100;
  };
  const pillFillShare = mixedShare(
    declarationsMatching(backdropCard, '.body')[0]['--border'],
    /^color-mix\(in srgb, var\(--on-photo-ink\) (\d+)%, transparent\)$/,
  );
  const accentShare = mixedShare(
    invariantToken(':root', 'on-photo-accent'),
    /^color-mix\(in srgb, var\(--accent\) (\d+)%, var\(--on-photo-ink\)\)$/,
  );

  const scrim = declarationsMatching(backdropCard, '.body::before')[0];
  const scrimStops = Array.from(
    scrim['background'].matchAll(
      /color-mix\(in srgb, var\(--photo-ink\) (\d+)%, transparent\) ([\d.]+(?:rem|%)?)/g,
    ),
    ([, share, offset]) => ({ opacity: Number(share) / 100, offset }),
  );
  const [firstLineStop, footStop] = scrimStops.slice(-2);

  it('reaches the first line of text at its first-line opacity, and the foot at its last', () => {
    expect(scrim['inset']).toBe(`-${firstLineStop.offset} 0 0`);
    expect(footStop.offset).toBe('100%');
  });

  const themes = [
    { name: 'graphite', blocks: BLOCKS },
    { name: 'classic', blocks: CLASSIC_BLOCKS },
  ];
  const cases = themes.flatMap(({ name, blocks }) =>
    (['light', 'dark'] as const).flatMap((mode) =>
      [0, ...STEPS[mode]].map((step) => ({ name, mode, step, blocks })),
    ),
  );

  const labelAt = (blocks: Block[], mode: Theme, step: number): Rgb => {
    const tokens = findBlock(blocks, mode, step)?.tokens;
    if (!tokens) throw new Error(`No block for ${mode} step ${step}`);
    return rgb(tokens[mode === 'dark' ? 'text-primary' : 'surface-0']);
  };

  const overWhitePicture = (
    { mode, step, blocks }: (typeof cases)[number],
    scrimOpacity: number,
  ): Rgb => {
    const media = Number(
      findBlock(blocks, mode, step)?.tokens['media-brightness'] ?? MEDIA[mode][0] ?? 1,
    );
    const white = Array<number>(3).fill(255 * media);
    return mix(channels(invariantToken(':root', 'photo-ink')), scrimOpacity, white);
  };

  // Dimming eases the contrast on purpose, as it does for the text on the page.
  const undimmed = cases.filter(({ step }) => step >= 0);

  it('takes the text colour of the theme in dark, and its page background in light', () => {
    expect(paletteAt('dark', 0)['on-photo-ink']).toBe('var(--text-primary)');
    expect(paletteAt('light', 0)['on-photo-ink']).toBe('var(--surface-0)');
  });

  it.each(undimmed)('stays readable over a white picture in $name $mode step $step', (testCase) => {
    const backdrop = overWhitePicture(testCase, firstLineStop.opacity);
    const label = labelAt(testCase.blocks, testCase.mode, testCase.step);

    expect(contrastBetween(label, backdrop)).toBeGreaterThanOrEqual(READABLE_CONTRAST);
  });

  it.each(undimmed)(
    'stays readable on a resting pill in $name $mode step $step',
    ({ mode, step, blocks }) => {
      const label = labelAt(blocks, mode, step);
      const ink = channels(invariantToken(':root', 'photo-ink'));
      const pill = mix(label, pillFillShare, ink);

      expect(contrastBetween(label, pill)).toBeGreaterThanOrEqual(READABLE_CONTRAST);
    },
  );

  /** `label` with the chroma and hue of the photo's warning tone, as a browser clips it to sRGB. */
  const warningTone = (label: Rgb): Rgb => {
    const tone = /^oklch\(from var\(--on-photo-ink\) l ([\d.]+) ([\d.]+)deg\)$/.exec(
      invariantToken(':root', 'on-photo-warning'),
    );
    if (!tone) throw new Error('--on-photo-warning does not keep the lightness of the photo text');
    const [, chroma, hue] = tone;
    const compiled = compileScssSource(
      `@use 'sass:color';
      @use 'brightness';
      $label: rgb(${label.join(', ')});
      $tone: color.change($label, $chroma: ${chroma}, $hue: ${hue}deg, $space: oklch);
      a { color: #{brightness.rounded($tone)}; }`,
      [__dirname],
    );
    return rgb(declarationsMatching(compiled, 'a')[0]['color']);
  };

  it.each(undimmed)(
    'keeps the time of a rising post readable in $name $mode step $step',
    (testCase) => {
      const { blocks, mode, step } = testCase;
      const backdrop = overWhitePicture(testCase, firstLineStop.opacity);
      const tone = warningTone(labelAt(blocks, mode, step));

      expect(contrastBetween(tone, backdrop)).toBeGreaterThanOrEqual(READABLE_CONTRAST);
    },
  );

  it.each(undimmed)('keeps an active toggle visible in $name $mode step $step', (testCase) => {
    const { blocks, mode, step } = testCase;
    const themeAccent = findBlock(blocks, mode, step)?.tokens['accent'];
    if (!themeAccent) throw new Error(`No accent for ${mode} step ${step}`);
    const backdrop = overWhitePicture(testCase, footStop.opacity);
    const label = labelAt(blocks, mode, step);
    const tint = mix(rgb(themeAccent), accentShare, label);

    expect(contrastBetween(tint, backdrop)).toBeGreaterThanOrEqual(VISIBLE_CONTRAST);
  });
});
