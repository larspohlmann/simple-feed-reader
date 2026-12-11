import { anEntry } from '../../../testing/entry-testing';
import { OfflineArticle, OfflineBody, OfflineItem } from '../library/offline-records';
import { collectEntryImageUrls } from './entry-image-urls';

function itemWith(entry: Partial<OfflineItem['entry']>): OfflineItem {
  return { entryId: 1, entry: anEntry({ id: 1, ...entry }), enteredAt: 1 };
}

function body(contentHtml: string | null): OfflineBody {
  return { entryId: 1, detail: { contentHtml, chapters: [], transcript: null } };
}

function article(contentHtml: string): OfflineArticle {
  return { entryId: 1, content: { contentHtml } as never, readerVersion: null };
}

describe('collectEntryImageUrls', () => {
  it('collects the lead image, the media images and every img src of body and article, once each', () => {
    const item = itemWith({
      imageUrl: 'https://img.test/lead.jpg',
      media: [
        { url: 'https://img.test/lead.jpg', kind: 'image' },
        { url: 'https://img.test/second.jpg', kind: 'image' },
        { url: 'https://video.test/clip.mp4', kind: 'video' },
      ],
    });

    const urls = collectEntryImageUrls(
      item,
      body('<p><img src="https://img.test/body.png"><img src="https://img.test/second.jpg"></p>'),
      article('<figure><img src="https://img.test/article.webp"></figure>'),
    );

    expect(urls).toEqual([
      'https://img.test/lead.jpg',
      'https://img.test/second.jpg',
      'https://img.test/body.png',
      'https://img.test/article.webp',
    ]);
  });

  it('collects the stored article’s original-feed hero', () => {
    const stored: OfflineArticle = {
      entryId: 1,
      content: {
        contentHtml: '<img src="https://img.test/body.png">',
        originalHero: { url: 'https://img.test/hero.jpg', width: null, height: null },
      } as never,
      readerVersion: null,
    };

    expect(collectEntryImageUrls(itemWith({}), null, stored)).toEqual([
      'https://img.test/body.png',
      'https://img.test/hero.jpg',
    ]);
  });

  it('takes the narrowest lead rendition at least 640 wide', () => {
    const item = itemWith({
      imageUrl: 'https://img.test/full.jpg',
      imageRenditions: [
        { url: 'https://img.test/320.jpg', width: 320 },
        { url: 'https://img.test/640.jpg', width: 640 },
        { url: 'https://img.test/1280.jpg', width: 1280 },
      ],
    });

    expect(collectEntryImageUrls(item, null, null)).toEqual(['https://img.test/640.jpg']);
  });

  it('keeps the lead image when no rendition is wide enough', () => {
    const item = itemWith({
      imageUrl: 'https://img.test/full.jpg',
      imageRenditions: [{ url: 'https://img.test/320.jpg', width: 320 }],
    });

    expect(collectEntryImageUrls(item, null, null)).toEqual(['https://img.test/full.jpg']);
  });

  it('skips data urls, relative sources and data-srcset', () => {
    const urls = collectEntryImageUrls(
      itemWith({}),
      body(
        '<img src="data:image/png;base64,AAAA" data-srcset="https://img.test/lazy.jpg 2x">' +
          '<img src="/relative.png"><img>',
      ),
      null,
    );

    expect(urls).toEqual([]);
  });
});
