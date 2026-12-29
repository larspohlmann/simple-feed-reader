import { matchesSearch } from './rule-search';

const none = { feedTitles: [], labelName: null };

describe('matchesSearch', () => {
  it('finds the text in the term, case ignored', () => {
    expect(matchesSearch({ term: 'Tagesschau' }, 'tages', none)).toBe(true);
    expect(matchesSearch({ term: 'Tagesschau' }, 'TAGES', none)).toBe(true);
  });

  it('finds it in a feed name or the label name', () => {
    const feeds = { feedTitles: ['Heise online'], labelName: null };

    expect(matchesSearch({ term: 'x' }, 'heise', feeds)).toBe(true);
    expect(matchesSearch({ term: 'x' }, 'ener', { feedTitles: [], labelName: 'Energy' })).toBe(
      true,
    );
  });

  it('keeps every rule for blank text', () => {
    expect(matchesSearch({ term: 'x' }, '   ', none)).toBe(true);
  });

  it('takes the text literally', () => {
    expect(matchesSearch({ term: '*ball*' }, '*', none)).toBe(true);
    expect(matchesSearch({ term: 'ball' }, '*', none)).toBe(false);
    expect(matchesSearch({ term: '(g+)' }, '(g+', none)).toBe(true);
  });

  it('says no when nothing holds the text', () => {
    expect(matchesSearch({ term: 'x' }, 'y', none)).toBe(false);
  });
});
