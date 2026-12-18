import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { anEntry } from '../../../../testing/entry-testing';
import { AudioPlayerService } from '../../audio-player.service';
import { ListenLauncher } from '../../audio/listen-launcher';
import { EntryDto, HeroImageDto } from '../../models';
import { OwnInstanceLinks } from '../../own-instance/own-instance-links.service';
import { ArticleSource } from '../content/article-source.service';
import { ReaderModeService } from '../content/reader-mode.service';
import { EntryArticlePage } from './entry-article-page';

const RENDITIONS = [{ url: 'https://x.test/l-800.jpg', width: 800 }];

describe('EntryArticlePage', () => {
  const entry = signal<EntryDto>(anEntry());
  const hero = signal<HeroImageDto | null>(null);

  function page(): EntryArticlePage {
    TestBed.configureTestingModule({
      providers: [
        EntryArticlePage,
        { provide: ArticleSource, useValue: { entry, hero, chapters: signal([]) } },
        { provide: ReaderModeService, useValue: { mode: signal('reader') } },
        { provide: OwnInstanceLinks, useValue: {} },
        { provide: AudioPlayerService, useValue: {} },
        { provide: ListenLauncher, useValue: {} },
      ],
    });
    return TestBed.inject(EntryArticlePage);
  }

  it('offers the entry’s renditions for its own lead image', () => {
    entry.set(anEntry({ imageUrl: 'https://x.test/lead.jpg', imageRenditions: RENDITIONS }));
    hero.set({ url: 'https://x.test/lead.jpg', width: null, height: null });

    expect(page().leadVersions()).toEqual(RENDITIONS);
  });

  it('offers none for another lead image', () => {
    entry.set(anEntry({ imageUrl: 'https://x.test/lead.jpg', imageRenditions: RENDITIONS }));
    hero.set({ url: 'https://x.test/other.jpg', width: null, height: null });

    expect(page().leadVersions()).toEqual([]);
  });

  describe('loading', () => {
    function pageWhile(parts: { loading: boolean; awaitingFeedBody: boolean }): EntryArticlePage {
      TestBed.configureTestingModule({
        providers: [
          EntryArticlePage,
          {
            provide: ArticleSource,
            useValue: {
              entry,
              hero,
              chapters: signal([]),
              loading: signal(parts.loading),
              awaitingFeedBody: signal(parts.awaitingFeedBody),
            },
          },
          { provide: ReaderModeService, useValue: { mode: signal('original') } },
          { provide: OwnInstanceLinks, useValue: {} },
          { provide: AudioPlayerService, useValue: {} },
          { provide: ListenLauncher, useValue: {} },
        ],
      });
      return TestBed.inject(EntryArticlePage);
    }

    it('is while the feed body it shows still loads', () => {
      expect(pageWhile({ loading: false, awaitingFeedBody: true }).loading()).toBe(true);
    });

    it('is while the reader article loads', () => {
      expect(pageWhile({ loading: true, awaitingFeedBody: false }).loading()).toBe(true);
    });

    it('is not once both are there', () => {
      expect(pageWhile({ loading: false, awaitingFeedBody: false }).loading()).toBe(false);
    });
  });

  describe('the lead it expects before the article loads', () => {
    it('expects none when the entry has no image', () => {
      entry.set(anEntry({ imageUrl: null }));

      expect(page().expectedLeadRatio()).toBeNull();
    });

    it('expects none for a post, whose picture shows below its text', () => {
      entry.set(
        anEntry({
          imageUrl: 'https://x.test/lead.jpg',
          url: 'https://x.test/a',
          titleDerived: true,
        }),
      );

      expect(page().expectedLeadRatio()).toBeNull();
    });

    it('expects none for an entry without a page to read', () => {
      entry.set(anEntry({ imageUrl: 'https://x.test/lead.jpg', url: null }));

      expect(page().expectedLeadRatio()).toBeNull();
    });

    it('falls back to a wide picture when the shown ratio is zero', () => {
      entry.set(
        anEntry({
          imageUrl: 'https://x.test/lead.jpg',
          url: 'https://x.test/a',
          imageAspectRatio: 0,
        }),
      );

      expect(page().expectedLeadRatio()).toBe(16 / 9);
    });

    it('expects the shown picture’s ratio first', () => {
      entry.set(
        anEntry({
          imageUrl: 'https://x.test/lead.jpg',
          url: 'https://x.test/a',
          imageWidth: 400,
          imageHeight: 300,
          imageAspectRatio: 9 / 16,
        }),
      );

      expect(page().expectedLeadRatio()).toBe(9 / 16);
    });

    it('expects the declared size’s ratio', () => {
      entry.set(
        anEntry({
          imageUrl: 'https://x.test/lead.jpg',
          url: 'https://x.test/a',
          imageWidth: 400,
          imageHeight: 200,
          imageAspectRatio: null,
        }),
      );

      expect(page().expectedLeadRatio()).toBe(2);
    });

    it('expects a wide picture when the size is unknown', () => {
      entry.set(
        anEntry({
          imageUrl: 'https://x.test/lead.jpg',
          url: 'https://x.test/a',
          imageWidth: 400,
          imageHeight: 0,
          imageAspectRatio: null,
        }),
      );

      expect(page().expectedLeadRatio()).toBe(16 / 9);
    });
  });

  it('writes a summary for the entry from the text the page shows', () => {
    entry.set(anEntry({ id: 42 }));
    TestBed.configureTestingModule({
      providers: [
        EntryArticlePage,
        {
          provide: ArticleSource,
          useValue: {
            entry,
            hero,
            chapters: signal([]),
            shownSource: signal('original'),
            savedSummary: signal(null),
          },
        },
        { provide: ReaderModeService, useValue: { mode: signal('reader') } },
        { provide: OwnInstanceLinks, useValue: {} },
        { provide: AudioPlayerService, useValue: {} },
        { provide: ListenLauncher, useValue: {} },
      ],
    });

    expect(TestBed.inject(EntryArticlePage).summaryTarget()).toEqual({
      kind: 'entry',
      entryId: 42,
      source: 'original',
    });
  });

  describe('a failure (#2830)', () => {
    const lostConnection = signal(false);

    function failingPage(): EntryArticlePage {
      TestBed.configureTestingModule({
        providers: [
          EntryArticlePage,
          {
            provide: ArticleSource,
            useValue: {
              entry,
              hero,
              chapters: signal([]),
              failed: signal(true),
              failureReason: signal(null),
              pageHoldsNoArticle: signal(false),
              errorDetail: signal('Http failure response for https://x: 0 Unknown Error'),
              lostConnection,
            },
          },
          { provide: ReaderModeService, useValue: { mode: signal('original') } },
          { provide: OwnInstanceLinks, useValue: {} },
          { provide: AudioPlayerService, useValue: {} },
          { provide: ListenLauncher, useValue: {} },
        ],
      });
      return TestBed.inject(EntryArticlePage);
    }

    it('says when the article could not load for a lost connection', () => {
      entry.set(anEntry());
      lostConnection.set(true);
      expect(failingPage().failure()?.lostConnection).toBe(true);
    });

    it('does not for any other transport failure', () => {
      entry.set(anEntry());
      lostConnection.set(false);
      expect(failingPage().failure()?.lostConnection).toBe(false);
    });
  });
});
