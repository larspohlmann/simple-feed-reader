import { pickRunStatusTone } from './run-status-tone';

describe('pickRunStatusTone', () => {
  it.each([
    ['completed', 'success'],
    ['failed', 'danger'],
    ['cancelled', 'danger'],
    ['running', 'filled'],
    ['pending', 'filled'],
  ])('shows a %s run as %s', (status, tone) => {
    expect(pickRunStatusTone(status)).toBe(tone);
  });
});
