import { vetSrcset } from './vetted-srcset';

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
