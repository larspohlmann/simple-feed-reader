import { pickTitleStep } from './title-step';

describe('pickTitleStep (#3287)', () => {
  it.each([
    { lines: [3, 3, 3, 3], step: 0 },
    { lines: [4, 3, 3, 3], step: 1 },
    { lines: [5, 4, 3, 3], step: 2 },
    { lines: [5, 4, 4, 3], step: 3 },
    { lines: [6, 5, 5, 4], step: 3 },
  ])('takes step $step of three for lines $lines', ({ lines, step }) => {
    expect(pickTitleStep(3, (tried) => lines[tried])).toBe(step);
  });

  it.each([
    { lines: [3, 3, 3], step: 0 },
    { lines: [4, 3, 3], step: 1 },
    { lines: [5, 4, 3], step: 2 },
    { lines: [6, 5, 4], step: 2 },
  ])('takes step $step of two for lines $lines', ({ lines, step }) => {
    expect(pickTitleStep(2, (tried) => lines[tried])).toBe(step);
  });

  it('counts no smaller step once one fits', () => {
    const countLines = jest.fn<number, [number]>(() => 3);

    pickTitleStep(3, countLines);

    expect(countLines.mock.calls).toEqual([[0]]);
  });
});
