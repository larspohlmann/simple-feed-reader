import { EnvironmentInjector, createEnvironmentInjector } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { articleHost } from '../../../../testing/article-host-testing';
import { ImageLightbox } from '../../../shared/lightbox/image-lightbox.service';
import { PhotoSwipeLoadFailedError } from '../../../shared/lightbox/photoswipe-loader';
import { LightboxGallery } from '../../../shared/lightbox/lightbox-slide';
import { PostMediaLightbox } from '../../../shared/lightbox/post-media-lightbox';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { EntryMediumDto } from '../../entry-medium';
import { ArticleLightbox } from './article-lightbox.service';
import { fakeStoredImages } from '../../../../testing/stored-images-testing';

const STORED = 'https://x.test/stored.jpg';

const BODY =
  '<img class="reader-fill" src="https://x.test/a.jpg">' +
  '<img class="reader-fill" src="https://x.test/b.jpg">';

function loaded(image: HTMLImageElement): HTMLImageElement {
  Object.defineProperty(image, 'complete', { configurable: true, value: true });
  Object.defineProperty(image, 'naturalWidth', { configurable: true, value: 800 });
  Object.defineProperty(image, 'naturalHeight', { configurable: true, value: 600 });
  return image;
}

function loadedBody(html: string): HTMLElement {
  const host = articleHost(html);
  host.querySelectorAll('img').forEach(loaded);
  document.body.append(host);
  return host;
}

function leadImage(url = 'https://x.test/lead.jpg'): HTMLImageElement {
  const image = loaded(document.createElement('img'));
  image.src = url;
  document.body.append(image);
  return image;
}

function settle(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve));
}

describe('ArticleLightbox', () => {
  let galleries: LightboxGallery[];
  let sessions: { close: jest.Mock; closed: Promise<void>; destroy: () => void }[];
  let recovered: Map<HTMLImageElement, Blob | null>;
  let injector: EnvironmentInjector;
  let lightbox: ArticleLightbox;
  let loadFailure: Error | null;
  let stored: ReturnType<typeof fakeStoredImages>;

  beforeEach(() => {
    galleries = [];
    loadFailure = null;
    sessions = [];
    recovered = new Map();
    stored = fakeStoredImages({ [STORED]: 'blob:app/stored' });
    TestBed.configureTestingModule({
      providers: [
        {
          provide: ImageLightbox,
          useValue: {
            open: (gallery: LightboxGallery) => {
              galleries.push(gallery);
              if (loadFailure !== null) return Promise.reject(loadFailure);
              let destroy = (): void => undefined;
              const closed = new Promise<void>((resolve) => (destroy = resolve));
              const session = { close: jest.fn(), closed, destroy };
              sessions.push(session);
              return Promise.resolve(session);
            },
          },
        },
        {
          provide: ImageProxyService,
          useValue: {
            isRecovered: (image: HTMLImageElement) => recovered.has(image),
            fetchRecoveredBytes: (image: HTMLImageElement) =>
              Promise.resolve(recovered.get(image) ?? null),
          },
        },
        stored.provider,
      ],
    });
    injector = createEnvironmentInjector(
      [ArticleLightbox, { provide: PostMediaLightbox, useExisting: ArticleLightbox }],
      TestBed.inject(EnvironmentInjector),
    );
    lightbox = injector.get(ArticleLightbox);
  });

  afterEach(() => {
    if (!injector.destroyed) injector.destroy();
    document.body.replaceChildren();
  });

  it('opens the body gallery at the clicked picture with the lead first', async () => {
    const host = loadedBody(BODY);
    lightbox.showLead(leadImage(), []);
    lightbox.showBody(host);

    lightbox.openArticleAt(host.querySelectorAll('img')[1]);
    await settle();

    expect(galleries).toHaveLength(1);
    expect(galleries[0].slides).toHaveLength(3);
    expect(galleries[0].index).toBe(2);
    expect(galleries[0].slides[0].caption).toBeNull();
    expect(galleries[0].slides.map(({ src }) => src)).toEqual([
      'https://x.test/lead.jpg',
      'https://x.test/a.jpg',
      'https://x.test/b.jpg',
    ]);
  });

  it('opens at the body picture without a lead', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);

    lightbox.openArticleAt(host.querySelectorAll('img')[1]);
    await settle();

    expect(galleries[0].slides).toHaveLength(2);
    expect(galleries[0].index).toBe(1);
  });

  it('leaves out a lead that is no longer on the page', async () => {
    const host = loadedBody(BODY);
    const lead = leadImage();
    lightbox.showLead(lead, []);
    lead.remove();
    lightbox.showBody(host);

    lightbox.openArticleAt(host.querySelector('img')!);
    await settle();

    expect(galleries[0].slides).toHaveLength(2);
    expect(galleries[0].index).toBe(0);
  });

  it('opens the lead alone when the body has no pictures', async () => {
    const host = loadedBody('<p>Text only</p>');
    const lead = leadImage();
    lightbox.showLead(lead, []);
    lightbox.showBody(host);

    lightbox.openArticleAt(lead);
    await settle();

    expect(galleries[0].slides).toHaveLength(1);
    expect(galleries[0].index).toBe(0);
  });

  it('opens a proxied picture from its bytes, fetched at open', async () => {
    const host = loadedBody('<img class="reader-fill" src="blob:https://app.test/1">');
    const picture = host.querySelector('img')!;
    const bytes = new Blob(['jpeg']);
    recovered.set(picture, bytes);
    lightbox.showBody(host);

    lightbox.openArticleAt(picture);
    await settle();

    const { src } = galleries[0].slides[0];
    expect(typeof src).toBe('function');
    await expect(typeof src === 'function' ? src() : null).resolves.toBe(bytes);
  });

  it('opens a stored body picture from its stored bytes, without its remote versions', async () => {
    const host = loadedBody(
      `<img class="reader-fill" src="blob:app/stored" data-stored-src="${STORED}"` +
        ' data-srcset="https://x.test/stored-1600.jpg 1600w">',
    );
    lightbox.showBody(host);

    lightbox.openArticleAt(host.querySelector('img')!);
    await settle();

    const { src, srcset } = galleries[0].slides[0];
    expect(srcset).toBeNull();
    expect(typeof src).toBe('function');
    const bytes = await (typeof src === 'function' ? src() : null);
    await expect(bytes?.text()).resolves.toBe(`bytes of ${STORED}`);
  });

  it('keeps opening a shown compressed copy from its bytes once the app is back online', async () => {
    stored.fake.isStored = () => false;
    stored.fake.isShown = () => true;
    const host = loadedBody(
      `<img class="reader-fill" src="blob:app/stored" data-stored-src="${STORED}">`,
    );
    lightbox.showBody(host);

    lightbox.openArticleAt(host.querySelector('img')!);
    await settle();

    const { src } = galleries[0].slides[0];
    const bytes = await (typeof src === 'function' ? src() : null);
    await expect(bytes?.text()).resolves.toBe(`bytes of ${STORED}`);
  });

  it('opens a re-rendered online original from the network, not the held copy', async () => {
    stored.fake.isStored = () => false;
    stored.fake.isShown = () => false;
    const host = loadedBody(
      `<img class="reader-fill" src="${STORED}" data-stored-src="${STORED}">`,
    );
    lightbox.showBody(host);

    lightbox.openArticleAt(host.querySelector('img')!);
    await settle();

    expect(galleries[0].slides[0].src).toBe(STORED);
  });

  it('opens a stored lead from its stored bytes, without its remote renditions', async () => {
    const lead = leadImage('blob:app/stored');
    lead.setAttribute('data-stored-src', STORED);
    lightbox.showLead(lead, [{ url: 'https://x.test/lead-800.jpg', width: 800 }]);

    lightbox.openArticleAt(lead);
    await settle();

    const { src, srcset } = galleries[0].slides[0];
    expect(srcset).toBeNull();
    expect(typeof src).toBe('function');
  });

  it('opens nothing for a body picture before a body is shown', async () => {
    const host = loadedBody(BODY);

    expect(lightbox.openArticleAt(host.querySelector('img')!)).toBe(false);
    expect(galleries).toEqual([]);
  });

  it('opens a gallery of just the lead before any body is shown', async () => {
    const lead = leadImage();
    lightbox.showLead(lead, [{ url: 'https://x.test/lead-800.jpg', width: 800 }]);

    expect(lightbox.openArticleAt(lead)).toBe(true);
    await settle();

    expect(galleries).toHaveLength(1);
    expect(galleries[0].slides.map(({ origin }) => origin)).toEqual([lead]);
    expect(galleries[0].slides[0].srcset).toContain('https://x.test/lead-800.jpg 800w');
  });

  it('opens a post-media block as its own gallery', async () => {
    const images = [leadImage('https://x.test/p1.jpg'), leadImage('https://x.test/p2.jpg')];
    const media: EntryMediumDto[] = [
      { url: 'https://x.test/1.jpg', kind: 'image', width: 1200, height: 800, alt: 'One' },
      { url: 'https://x.test/2.jpg', kind: 'image', width: 900, height: 900 },
    ];

    await injector.get(PostMediaLightbox).openPostMedia(images, media, 1);

    expect(galleries[0].index).toBe(1);
    expect(
      galleries[0].slides.map(({ src, caption, origin }) => ({ src, caption, origin })),
    ).toEqual([
      { src: 'https://x.test/1.jpg', caption: 'One', origin: images[0] },
      { src: 'https://x.test/2.jpg', caption: null, origin: images[1] },
    ]);
  });

  it('closes the open lightbox when the body is forgotten', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);
    lightbox.openArticleAt(host.querySelector('img')!);
    await settle();

    lightbox.forgetBody(host);

    expect(sessions[0].close).toHaveBeenCalled();
  });

  it('keeps an open post-media lightbox when the body is forgotten', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);
    const media: EntryMediumDto[] = [{ url: 'https://x.test/1.jpg', kind: 'image' }];
    await lightbox.openPostMedia([leadImage()], media, 0);

    lightbox.forgetBody(host);

    expect(sessions[0].close).not.toHaveBeenCalled();
  });

  it('closes a lightbox that opens after its body was forgotten', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);
    lightbox.openArticleAt(host.querySelector('img')!);

    lightbox.forgetBody(host);
    await settle();

    expect(sessions[0].close).toHaveBeenCalled();
  });

  it('closes a lightbox that opens after its body re-rendered into the same host', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);
    lightbox.openArticleAt(host.querySelector('img')!);

    lightbox.forgetBody(host);
    lightbox.showBody(host);
    await settle();

    expect(sessions[0].close).toHaveBeenCalled();
  });

  it('forgets a gallery once its lightbox closes', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);
    lightbox.openArticleAt(host.querySelector('img')!);
    await settle();

    sessions[0].destroy();
    await settle();
    lightbox.forgetBody(host);

    expect(sessions[0].close).not.toHaveBeenCalled();
  });

  it('keeps a lightbox open that its own render opened', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);

    expect(lightbox.openArticleAt(host.querySelector('img')!)).toBe(true);
    await settle();

    expect(sessions[0].close).not.toHaveBeenCalled();
  });

  it('opens nothing for a picture that broke', () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);
    const broken = host.querySelector('img')!;
    Object.defineProperty(broken, 'naturalWidth', { value: 0 });

    expect(lightbox.openArticleAt(broken)).toBe(false);
    expect(galleries).toEqual([]);
  });

  describe('when PhotoSwipe fails to load', () => {
    let unhandled: jest.Mock;

    beforeEach(() => {
      loadFailure = new PhotoSwipeLoadFailedError(new Error('Loading chunk failed'));
      unhandled = jest.fn();
      process.on('unhandledRejection', unhandled);
    });

    afterEach(() => {
      process.off('unhandledRejection', unhandled);
    });

    it('lets no rejection escape a body picture’s open', async () => {
      const host = loadedBody(BODY);
      lightbox.showBody(host);

      expect(lightbox.openArticleAt(host.querySelector('img')!)).toBe(true);
      await settle();

      expect(galleries).toHaveLength(1);
      expect(unhandled).not.toHaveBeenCalled();
    });

    it('settles a post-media open without a rejection', async () => {
      const media: EntryMediumDto[] = [{ url: 'https://x.test/1.jpg', kind: 'image' }];

      await expect(lightbox.openPostMedia([leadImage()], media, 0)).resolves.toBeUndefined();
      await settle();

      expect(unhandled).not.toHaveBeenCalled();
    });
  });

  describe('when the page moves to another article', () => {
    it('closes an open body gallery', async () => {
      const host = loadedBody(BODY);
      lightbox.showBody(host);
      lightbox.openArticleAt(host.querySelector('img')!);
      await settle();

      lightbox.forgetArticle();

      expect(sessions[0].close).toHaveBeenCalled();
    });

    it('closes an open lead-only gallery', async () => {
      const lead = leadImage();
      lightbox.showLead(lead, []);
      lightbox.openArticleAt(lead);
      await settle();

      lightbox.forgetArticle();

      expect(sessions[0].close).toHaveBeenCalled();
    });

    it('closes an open post-media gallery', async () => {
      const media: EntryMediumDto[] = [{ url: 'https://x.test/1.jpg', kind: 'image' }];
      await lightbox.openPostMedia([leadImage()], media, 0);

      lightbox.forgetArticle();

      expect(sessions[0].close).toHaveBeenCalled();
    });

    it('closes a post-media gallery that opens after the move', async () => {
      const media: EntryMediumDto[] = [{ url: 'https://x.test/1.jpg', kind: 'image' }];
      const opening = lightbox.openPostMedia([leadImage()], media, 0);

      lightbox.forgetArticle();
      await opening;

      expect(sessions[0].close).toHaveBeenCalled();
    });

    it('keeps a gallery the new article opens', async () => {
      lightbox.forgetArticle();
      const media: EntryMediumDto[] = [{ url: 'https://x.test/1.jpg', kind: 'image' }];
      await lightbox.openPostMedia([leadImage()], media, 0);

      expect(sessions[0].close).not.toHaveBeenCalled();
    });
  });

  it('swallows no failure other than loading PhotoSwipe', async () => {
    loadFailure = new Error('PhotoSwipe failed to initialise');
    const media: EntryMediumDto[] = [{ url: 'https://x.test/1.jpg', kind: 'image' }];

    await expect(lightbox.openPostMedia([leadImage()], media, 0)).rejects.toBe(loadFailure);
  });

  it('closes it when the article view goes', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);
    lightbox.openArticleAt(host.querySelector('img')!);
    await settle();

    injector.destroy();

    expect(sessions[0].close).toHaveBeenCalled();
  });

  it('closes a lightbox that opens after the article view went', async () => {
    const host = loadedBody(BODY);
    lightbox.showBody(host);
    lightbox.openArticleAt(host.querySelector('img')!);

    injector.destroy();
    await settle();

    expect(sessions[0].close).toHaveBeenCalled();
  });
});
