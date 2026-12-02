import {
  formatSrcset,
  renditionCandidates,
  vettedCandidates,
  widestCandidateWidth,
} from './vetted-srcset';

const vetSrcset = (srcset: string | null): string | null => formatSrcset(vettedCandidates(srcset));

describe('vetSrcset', () => {
  it('keeps a normal list of width candidates', () => {
    expect(vetSrcset(' https://x.test/a-800.jpg 800w ,\n https://x.test/a-2000.jpg  2000w ')).toBe(
      'https://x.test/a-800.jpg 800w, https://x.test/a-2000.jpg 2000w',
    );
  });

  it('reads a comma inside a URL as part of that one URL', () => {
    expect(vetSrcset('https://x.test/a.jpg,javascript:alert(1) 800w')).toBe(
      'https://x.test/a.jpg,javascript:alert(1) 800w',
    );
  });

  it('keeps a Cloudinary transform whole', () => {
    expect(
      vetSrcset('https://x.test/w_400,c_limit/a.jpg 400w, https://x.test/w_800/a.jpg 800w'),
    ).toBe('https://x.test/w_400,c_limit/a.jpg 400w, https://x.test/w_800/a.jpg 800w');
  });

  it('drops a javascript or data candidate', () => {
    expect(
      vetSrcset(
        'javascript:alert(1) 400w, data:image/png;base64,AAAA 600w, https://x.test/a.jpg 800w',
      ),
    ).toBe('https://x.test/a.jpg 800w');
  });

  it('drops a protocol-relative candidate', () => {
    expect(vetSrcset('//x.test/a.jpg 400w, HTTP://x.test/b.jpg 800w')).toBe(
      'HTTP://x.test/b.jpg 800w',
    );
  });

  it('drops a candidate without a descriptor or with one that states nothing', () => {
    expect(
      vetSrcset('https://x.test/a.jpg, https://x.test/b.jpg 0w, https://x.test/c.jpg 50h'),
    ).toBeNull();
  });

  it('keeps density candidates', () => {
    expect(vetSrcset('https://x.test/a.jpg 1x, https://x.test/b.jpg 1.5x')).toBe(
      'https://x.test/a.jpg 1x, https://x.test/b.jpg 1.5x',
    );
  });

  it('keeps only the width candidates of a mixed list', () => {
    expect(vetSrcset('https://x.test/a.jpg 2x, https://x.test/b.jpg 800w')).toBe(
      'https://x.test/b.jpg 800w',
    );
  });

  it('is null when nothing survives or nothing is given', () => {
    expect(vetSrcset('/relative.jpg 400w')).toBeNull();
    expect(vetSrcset('   ')).toBeNull();
    expect(vetSrcset(null)).toBeNull();
  });
});

describe('renditionCandidates', () => {
  it('keeps the http(s) renditions of a whole positive width that stay one list token', () => {
    const candidates = renditionCandidates([
      { url: 'https://x.test/a.jpg', width: 800 },
      { url: 'https://x.test/a 1.jpg', width: 900 },
      { url: 'https://x.test/a,', width: 1000 },
      { url: 'javascript:alert(1)', width: 1200 },
      { url: 'https://x.test/b.jpg', width: 0 },
      { url: 'https://x.test/c.jpg', width: 1.5 },
      { url: 'HTTP://x.test/d.jpg', width: 1600 },
    ]);

    expect(formatSrcset(candidates)).toBe('https://x.test/a.jpg 800w, HTTP://x.test/d.jpg 1600w');
    expect(candidates.map(({ width }) => width)).toEqual([800, 1600]);
  });
});

describe('widestCandidateWidth', () => {
  it('reads the largest width descriptor', () => {
    expect(
      widestCandidateWidth(
        vettedCandidates('https://x.test/b.jpg 1600w, https://x.test/a.jpg 800w'),
      ),
    ).toBe(1600);
  });

  it('is null for density candidates or no list', () => {
    expect(widestCandidateWidth(vettedCandidates('https://x.test/a.jpg 2x'))).toBeNull();
    expect(widestCandidateWidth(vettedCandidates(null))).toBeNull();
  });
});
