import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { fakeStoredImages } from '../../../testing/stored-images-testing';
import { deferStoredImages, storedImageSource } from './stored-image-source';

const STORED = 'https://img.test/stored.jpg';
const OTHER_STORED = 'https://img.test/other.jpg';
const REMOTE = 'https://img.test/remote.jpg';

async function settle(): Promise<void> {
  TestBed.tick();
  await new Promise((resolve) => setTimeout(resolve));
}

describe('storedImageSource', () => {
  let stored: ReturnType<typeof fakeStoredImages>;
  const source = signal<string | null>(null);

  function mount() {
    return TestBed.runInInjectionContext(() => storedImageSource(source));
  }

  beforeEach(() => {
    stored = fakeStoredImages({ [STORED]: 'blob:app/1', [OTHER_STORED]: 'blob:app/2' });
    TestBed.configureTestingModule({ providers: [stored.provider] });
    source.set(null);
  });

  it('shows an unstored url as it is', () => {
    source.set(REMOTE);

    expect(mount()()).toBe(REMOTE);
  });

  it('shows nothing for no url', () => {
    expect(mount()()).toBeNull();
  });

  it('shows nothing while a stored image resolves, then its object URL', async () => {
    source.set(STORED);
    const shown = mount();

    expect(shown()).toBeNull();
    await settle();
    expect(shown()).toBe('blob:app/1');
  });

  it('never shows the previous image’s object URL for the next stored url', async () => {
    source.set(STORED);
    const shown = mount();
    await settle();

    source.set(OTHER_STORED);

    expect(shown()).toBeNull();
    await settle();
    expect(shown()).toBe('blob:app/2');
  });

  it('switches to the remote url once the image leaves the library', async () => {
    source.set(STORED);
    const shown = mount();
    await settle();

    stored.fake.stored.set({});

    expect(shown()).toBe(STORED);
  });
});

describe('deferStoredImages', () => {
  const stored = new Set([STORED]);

  afterEach(() => jest.restoreAllMocks());

  it('moves a stored image’s src aside so the browser requests nothing', () => {
    const html = deferStoredImages(`<p><img alt="a" src="${STORED}"></p>`, stored);

    const image = new DOMParser().parseFromString(html, 'text/html').querySelector('img')!;
    expect(image.hasAttribute('src')).toBe(false);
    expect(image.getAttribute('data-stored-src')).toBe(STORED);
    expect(image.alt).toBe('a');
  });

  it('leaves an unstored image alone', () => {
    const html = `<p><img src="${REMOTE}"><img src="${STORED}"></p>`;

    const images = new DOMParser()
      .parseFromString(deferStoredImages(html, stored), 'text/html')
      .querySelectorAll('img');
    expect(images[0].getAttribute('src')).toBe(REMOTE);
    expect(images[0].hasAttribute('data-stored-src')).toBe(false);
    expect(images[1].hasAttribute('src')).toBe(false);
  });

  it('returns the html untouched when it shows no stored image', () => {
    const html = `<p>Text <img src="${REMOTE}" ></p>`;

    expect(deferStoredImages(html, stored)).toBe(html);
  });

  it('parses nothing while the device holds no image', () => {
    const parse = jest.spyOn(DOMParser.prototype, 'parseFromString');
    const html = `<p><img src="${STORED}"></p>`;

    expect(deferStoredImages(html, new Set())).toBe(html);
    expect(parse).not.toHaveBeenCalled();
  });

  it('parses nothing when no stored url appears in the html', () => {
    const parse = jest.spyOn(DOMParser.prototype, 'parseFromString');

    deferStoredImages(`<p><img src="${REMOTE}"></p>`, stored);

    expect(parse).not.toHaveBeenCalled();
  });

  it('finds a stored url whose other characters the server escapes (#3000)', () => {
    const url = 'https://img.test/a+b.jpg?w=640&by=@ada';
    const html = deferStoredImages(
      '<img src="https://img.test/a&#43;b.jpg?w&#61;640&amp;by&#61;&#64;ada">',
      new Set([url]),
    );

    expect(html).toContain('data-stored-src');
  });

  it('finds a stored url whose ampersand the html escapes', () => {
    const url = 'https://img.test/a.jpg?w=640&h=480';
    const html = deferStoredImages(
      '<img src="https://img.test/a.jpg?w=640&amp;h=480">',
      new Set([url]),
    );

    expect(html).toContain('data-stored-src');
  });
});
