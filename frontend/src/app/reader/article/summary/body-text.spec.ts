import { countWords, plainTextOf } from './body-text';

describe('body text', () => {
  it('turns html into collapsed plain text', () => {
    expect(plainTextOf('<p>Größe</p><p>two words</p>')).toBe('Größe two words');
  });

  it('counts words', () => {
    expect(countWords('Größe two words')).toBe(3);
    expect(countWords('  ')).toBe(0);
  });
});
