import { backdropSizes } from './rendition-sizes';

describe('backdropSizes', () => {
  it.each([
    [1, '(max-width: 728px) calc((100vw - 24px) * 1.25), 680px'],
    [1.6, '(max-width: 728px) calc((100vw - 24px) * 2), 726px'],
    [2, '(max-width: 728px) calc((100vw - 24px) * 2.5), 907px'],
  ])('sizes a %s:1 picture by the width it is drawn at', (ratio, sizes) => {
    expect(backdropSizes(ratio)).toBe(sizes);
  });
});
