import { countWords } from './count-words';

describe('countWords', () => {
  it('counts runs of non-space', () => {
    expect(countWords(' Größe two\nwords ')).toBe(3);
    expect(countWords('  ')).toBe(0);
  });

  it('stops counting at the cap', () => {
    expect(countWords('one two three four', 2)).toBe(2);
    expect(countWords('one', 2)).toBe(1);
  });
});
