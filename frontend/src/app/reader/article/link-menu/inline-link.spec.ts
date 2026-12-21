import { findInlineLink, leadsToReadablePage } from './inline-link';

describe('findInlineLink', () => {
  let region: HTMLElement;

  beforeEach(() => {
    region = document.createElement('div');
    document.body.append(region);
  });

  afterEach(() => region.remove());

  function render(html: string): void {
    region.innerHTML = html;
  }

  it.each([
    ['the link itself', '<a class="hit" href="https://a.test/x">text</a>'],
    ['emphasis inside a link', '<a href="https://a.test/x">a <em class="hit">text</em></a>'],
    ['code inside a link', '<a href="http://a.test/x"><code class="hit">text</code></a>'],
    ['a hashtag', '<a class="hit" href="https://a.test/tags/rust">#rust</a>'],
    ['a mention in parts', '<a href="https://a.test/@alice">@<span class="hit">alice</span></a>'],
  ])('finds the link from %s', (_, html) => {
    render(html);

    expect(findInlineLink(region.querySelector('.hit'), region)).toBe(region.querySelector('a'));
  });

  it.each([
    ['a jump within the page', '<a class="hit" href="#part">text</a>'],
    ['a mail address', '<a class="hit" href="mailto:a@b.test">text</a>'],
    ['a phone number', '<a class="hit" href="tel:1">text</a>'],
    ['a script', '<a class="hit" href="javascript:void 0">text</a>'],
    ['a picture', '<a href="https://a.test"><img class="hit"></a>'],
    [
      'a link inside an island',
      '<div class="reader-island"><a class="hit" href="https://a.test">text</a></div>',
    ],
    ['plain text', '<p class="hit">text</p>'],
  ])('leaves out %s', (_, html) => {
    render(html);

    expect(findInlineLink(region.querySelector('.hit'), region)).toBeNull();
  });

  it('leaves out a link outside the region', () => {
    const outside = document.createElement('a');
    outside.href = 'https://a.test/x';
    outside.textContent = 'text';

    expect(findInlineLink(outside, region)).toBeNull();
  });

  it('finds nothing without a target', () => {
    expect(findInlineLink(null, region)).toBeNull();
  });
});

describe('leadsToReadablePage', () => {
  it.each([
    ['text', true],
    ['issue #12 by @alice', true],
    ['#1 reason to switch', true],
    ['@media queries explained', true],
    ['#rust', false],
    ['@alice', false],
    ['@user@host', false],
    [' @alice@m.test ', false],
  ])('reads “%s” as %s', (text, readable) => {
    const link = document.createElement('a');
    link.textContent = text;

    expect(leadsToReadablePage(link)).toBe(readable);
  });
});
