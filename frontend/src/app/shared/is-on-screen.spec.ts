import { isOnScreen } from './is-on-screen';

describe('isOnScreen', () => {
  const height = window.innerHeight;

  it.each([
    ['within the window', { top: 10, bottom: 20 }],
    ['taller than the window', { top: -10, bottom: height + 10 }],
    ['reaching in from above', { top: -10, bottom: 1 }],
    ['reaching in from below', { top: height - 1, bottom: height + 10 }],
  ])('counts a box %s', (_, box) => {
    expect(isOnScreen(box)).toBe(true);
  });

  it.each([
    ['ending at the top edge', { top: -10, bottom: 0 }],
    ['starting at the bottom edge', { top: height, bottom: height + 10 }],
  ])('leaves out a box %s', (_, box) => {
    expect(isOnScreen(box)).toBe(false);
  });
});
