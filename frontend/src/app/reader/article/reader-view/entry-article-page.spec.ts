import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { anEntry } from '../../../../testing/entry-testing';
import { AudioPlayerService } from '../../audio-player.service';
import { ListenLauncher } from '../../audio/listen-launcher';
import { EntryDto, HeroImageDto } from '../../models';
import { OwnInstanceLinks } from '../../own-instance/own-instance-links.service';
import { ArticleSource } from '../content/article-source.service';
import { EntryBodyService } from '../content/entry-body.service';
import { ReaderModeService } from '../content/reader-mode.service';
import { EntryArticlePage } from './entry-article-page';

const RENDITIONS = [{ url: 'https://x.test/l-800.jpg', width: 800 }];

describe('EntryArticlePage', () => {
  const entry = signal<EntryDto>(anEntry());
  const hero = signal<HeroImageDto | null>(null);

  function page(bodies: Partial<EntryBodyService> = {}): EntryArticlePage {
    TestBed.configureTestingModule({
      providers: [
        EntryArticlePage,
        { provide: EntryBodyService, useValue: bodies },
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

  it('keeps a written summary with the entry it is of', () => {
    const keepSummary = jest.fn();
    const saved = {
      text: 'Saved.',
      source: 'reader' as const,
      model: null,
      createdAt: '2026-12-12T10:00:00Z',
    };
    entry.set(anEntry({ id: 42 }));

    const shown = page({ keepSummary });
    shown.keepSummary({ kind: 'entry', entryId: 7, source: 'reader' }, saved);
    shown.keepSummary({ kind: 'link', url: 'https://news.test/a', token: 'tok' }, saved);

    expect(keepSummary).toHaveBeenCalledTimes(1);
    expect(keepSummary).toHaveBeenCalledWith(7, saved);
  });

  it('writes a summary for the entry from the text the page shows', () => {
    entry.set(anEntry({ id: 42 }));
    TestBed.configureTestingModule({
      providers: [
        EntryArticlePage,
        { provide: EntryBodyService, useValue: {} },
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
          { provide: EntryBodyService, useValue: {} },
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
