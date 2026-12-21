import { backdropSizes } from './rendition-sizes';

describe('backdropSizes', () => {
  it.each([
    [0.7, '(max-width: 520px) calc(100vw - 24px), (max-width: 728px) calc(100vw - 24px), 680px'],
    [
      1,
      '(max-width: 520px) calc((100vw - 24px) * 1.25), (max-width: 728px) calc(100vw - 24px), 680px',
    ],
    [
      1.6,
      '(max-width: 520px) calc((100vw - 24px) * 2), (max-width: 728px) calc((100vw - 24px) * 1.07), 726px',
    ],
    [
      2,
      '(max-width: 520px) calc((100vw - 24px) * 2.5), (max-width: 728px) calc((100vw - 24px) * 1.34), 907px',
    ],
  ])('sizes a %s:1 picture by the width it is drawn at', (ratio, sizes) => {
    expect(backdropSizes(ratio)).toBe(sizes);
  });
});
