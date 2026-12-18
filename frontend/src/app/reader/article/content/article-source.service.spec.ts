import { signal } from '@angular/core';
import { NEVER, Observable, of, throwError } from 'rxjs';
import { TestBed } from '@angular/core/testing';
import { anEntry } from '../../../../testing/entry-testing';
import { ArticleSiteDto, ChapterDto, ReaderContent, TranscriptDto } from '../../models';
import { aReaderArticle } from '../../../../testing/reader-content-testing';
import { ArticleSource } from './article-source.service';
import { EntryBodyService, EntryBodyState } from './entry-body.service';
import { ReaderContentService } from './reader-content.service';
import { ReaderModeService } from './reader-mode.service';
import { fakeStoredImages } from '../../../../testing/stored-images-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

describe('ArticleSource chapters', () => {
  const chapters: ChapterDto[] = [{ startSeconds: 30, title: 'Intro' }];

  function sourceWith(body: EntryBodyState): ArticleSource {
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        ArticleSource,
        { provide: ReaderContentService, useValue: { load: () => NEVER } },
        {
          provide: ReaderModeService,
          useValue: { mode: () => 'original', reset: jest.fn(), setOriginalOnly: jest.fn() },
        },
        { provide: EntryBodyService, useValue: { body: () => signal(body) } },
      ],
    });
    const source = TestBed.inject(ArticleSource);
    source.show(anEntry({ id: 1 }));
    return source;
  }

  it('serves the chapters of a loaded body', () => {
    expect(
      sourceWith({
        status: 'ok',
        html: '<p>x</p>',
        chapters,
        transcript: null,
        summary: null,
        articleSite: null,
      }).chapters(),
    ).toEqual(chapters);
  });

  it('serves none while the body loads', () => {
    expect(sourceWith({ status: 'loading' }).chapters()).toEqual([]);
  });

  it('shows the plain-text summary as text while the body loads, never as markup', () => {
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        ArticleSource,
        { provide: ReaderContentService, useValue: { load: () => NEVER } },
        {
          provide: ReaderModeService,
          useValue: { mode: () => 'original', reset: jest.fn(), setOriginalOnly: jest.fn() },
        },
        { provide: EntryBodyService, useValue: { body: () => signal({ status: 'loading' }) } },
      ],
    });
    const source = TestBed.inject(ArticleSource);
    source.show(anEntry({ id: 1, summary: '<img src=x onerror=alert(1)> & more' }));

    expect(source.displayHtml()).toBe('&lt;img src=x onerror=alert(1)&gt; &amp; more');
  });

  describe('stored images', () => {
    const STORED = 'https://img.test/stored.jpg';
    const LATER = 'https://img.test/later.jpg';
    const BODY = `<p><img src="${STORED}"><img src="${LATER}"></p>`;
    let stored: ReturnType<typeof fakeStoredImages>;

    function showBody(storedAtStart: Record<string, string> = { [STORED]: 'blob:app/stored' }) {
      stored = fakeStoredImages(storedAtStart);
      TestBed.configureTestingModule({
        providers: [
          provideConnectivityForTest(),
          ArticleSource,
          stored.provider,
          { provide: ReaderContentService, useValue: { load: () => NEVER } },
          {
            provide: ReaderModeService,
            useValue: { mode: () => 'original', reset: jest.fn(), setOriginalOnly: jest.fn() },
          },
          {
            provide: EntryBodyService,
            useValue: {
              body: () =>
                signal({ status: 'ok', html: BODY, chapters: [], transcript: null, summary: null }),
            },
          },
        ],
      });
      const source = TestBed.inject(ArticleSource);
      source.show(anEntry({ id: 1 }));
      return source;
    }

    it('defers a stored body image to its device copy', () => {
      const html = showBody().displayHtml();

      expect(html).toContain(`data-stored-src="${STORED}"`);
      expect(html).toContain(`src="${LATER}"`);
    });

    it('defers the stored images once the library’s first load lands on a cold start', () => {
      const source = showBody({});
      stored.fake.ready.set(false);
      expect(source.displayHtml()).toContain(`src="${STORED}"`);

      stored.fake.stored.set({ [STORED]: 'blob:app/stored' });
      stored.fake.ready.set(true);
      const loaded = source.displayHtml();
      expect(loaded).toContain(`data-stored-src="${STORED}"`);

      stored.fake.stored.set({ [STORED]: 'blob:app/stored', [LATER]: 'blob:app/later' });
      expect(source.displayHtml()).toBe(loaded);
    });

    it('keeps the shown html when sync stores another of its images', () => {
      const source = showBody();
      const shown = source.displayHtml();

      stored.fake.stored.set({ [STORED]: 'blob:app/stored', [LATER]: 'blob:app/later' });

      expect(source.displayHtml()).toBe(shown);
    });
  });

  describe('transcript', () => {
    const transcript: TranscriptDto = {
      language: 'en',
      paragraphs: [{ startSeconds: 5, speaker: 'Ada', text: 'Hello' }],
    };

    const okBody = (html: string | null): EntryBodyState => ({
      status: 'ok',
      html,
      chapters: [],
      transcript,
      summary: null,
      articleSite: null,
    });

    it('serves the transcript of a loaded body', () => {
      expect(sourceWith(okBody('<p>x</p>')).transcript()).toEqual(transcript);
    });

    it('serves none while the body loads', () => {
      expect(sourceWith({ status: 'loading' }).transcript()).toBeNull();
    });

    it('is the body when the show notes hold no text', () => {
      expect(sourceWith(okBody('<p> </p>')).transcriptIsTheBody()).toBe(true);
    });

    it('is the body when there are no show notes at all', () => {
      expect(sourceWith(okBody(null)).transcriptIsTheBody()).toBe(true);
    });

    it('is not the body when the show notes hold text', () => {
      expect(sourceWith(okBody('<p>Show notes</p>')).transcriptIsTheBody()).toBe(false);
    });

    it('is not the body while the body loads', () => {
      expect(sourceWith({ status: 'loading' }).transcriptIsTheBody()).toBe(false);
    });

    it('is what a summary is written from when it is the body', () => {
      expect(sourceWith(okBody(null)).shownSource()).toBe('transcript');
    });

    it('summarises the transcript when it is the body', () => {
      expect(sourceWith(okBody(null)).summaryText()).toBe('Hello');
    });

    it('summarises the shown show notes otherwise', () => {
      expect(sourceWith(okBody('<p>Show notes</p>')).summaryText()).toBe('Show notes');
    });

    it('leaves the shown original to a summary when there are show notes', () => {
      expect(sourceWith(okBody('<p>Show notes</p>')).shownSource()).toBe('original');
    });
  });

  it('serves the saved summary the body brought', () => {
    const saved = {
      text: 'Saved.',
      source: 'reader' as const,
      model: 'Mistral Small',
      createdAt: '2026-12-12T10:00:00Z',
    };
    const body: EntryBodyState = {
      status: 'ok',
      html: '<p>x</p>',
      chapters: [],
      transcript: null,
      summary: saved,
      articleSite: null,
    };

    expect(sourceWith(body).savedSummary()).toEqual(saved);
  });
});

describe('ArticleSource showing an entry', () => {
  it('takes a new object of the shown entry without loading it again', () => {
    const load = jest.fn(() => NEVER);
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        ArticleSource,
        { provide: ReaderContentService, useValue: { load } },
        { provide: ReaderModeService, useValue: { mode: () => 'reader', reset: jest.fn() } },
        { provide: EntryBodyService, useValue: { body: () => signal({ status: 'loading' }) } },
      ],
    });
    const source = TestBed.inject(ArticleSource);
    source.show(anEntry({ id: 1, url: 'https://news.test/story' }));

    const kept = anEntry({ id: 1, url: 'https://news.test/story', isKept: true });
    source.show(kept);

    expect(source.entry()).toBe(kept);
    expect(load).toHaveBeenCalledTimes(1);
  });
});

describe('ArticleSource articleSite', () => {
  const detailSite: ArticleSiteDto = {
    name: 'Detail Site',
    url: 'https://blog.test/',
    iconUrl: 'https://blog.test/detail.ico',
  };

  function sourceWith(articleSite: ArticleSiteDto | null, reader: Observable<ReaderContent>) {
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        ArticleSource,
        {
          provide: ReaderContentService,
          useValue: { load: () => reader },
        },
        {
          provide: ReaderModeService,
          useValue: {
            mode: () => 'reader',
            reset: jest.fn(),
            setOriginalOnly: jest.fn(),
            enableToggle: jest.fn(),
          },
        },
        {
          provide: EntryBodyService,
          useValue: {
            body: () =>
              signal<EntryBodyState>({
                status: 'ok',
                html: null,
                chapters: [],
                transcript: null,
                summary: null,
                articleSite,
              }),
          },
        },
      ],
    });
    const source = TestBed.inject(ArticleSource);
    source.show(anEntry({ id: 1, url: 'https://blog.test/post' }));
    return source;
  }

  it('articleSite is null without a detail site', () => {
    const source = sourceWith(
      null,
      of(aReaderArticle({ siteName: 'X', siteIconUrl: 'https://i/x' })),
    );

    expect(source.articleSite()).toBeNull();
  });

  it("reader siteName and icon override the detail's once the article arrives", () => {
    const source = sourceWith(
      detailSite,
      of(aReaderArticle({ siteName: 'Reader Site', siteIconUrl: 'https://blog.test/reader.png' })),
    );

    expect(source.articleSite()).toEqual({
      name: 'Reader Site',
      url: 'https://blog.test/',
      iconUrl: 'https://blog.test/reader.png',
    });
  });

  it("keeps the detail's name and icon when the reader has none", () => {
    const source = sourceWith(detailSite, of(aReaderArticle({ siteName: '', siteIconUrl: null })));

    expect(source.articleSite()).toEqual(detailSite);
  });

  it('detail values stand while the reader is loading or failed', () => {
    expect(sourceWith(detailSite, NEVER).articleSite()).toEqual(detailSite);

    TestBed.resetTestingModule();
    const failed = sourceWith(
      detailSite,
      throwError(() => new Error('down')),
    );
    expect(failed.articleSite()).toEqual(detailSite);
  });
});

describe('ArticleSource awaiting the feed body', () => {
  const body = signal<EntryBodyState>({ status: 'loading' });
  const OK_BODY: EntryBodyState = {
    status: 'ok',
    html: '<p>Body</p>',
    chapters: [],
    transcript: null,
    summary: null,
    articleSite: null,
  };

  function sourceShowing(
    entry: ReturnType<typeof anEntry>,
    mode: 'reader' | 'original',
    reader: Observable<ReaderContent> = NEVER,
  ): ArticleSource {
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        ArticleSource,
        { provide: ReaderContentService, useValue: { load: () => reader } },
        {
          provide: ReaderModeService,
          useValue: {
            mode: () => mode,
            reset: jest.fn(),
            setOriginalOnly: jest.fn(),
            enableToggle: jest.fn(),
          },
        },
        { provide: EntryBodyService, useValue: { body: () => body } },
      ],
    });
    const source = TestBed.inject(ArticleSource);
    source.show(entry);
    return source;
  }

  beforeEach(() => body.set({ status: 'loading' }));

  it('waits while a post’s body loads, as the page shows it', () => {
    const source = sourceShowing(anEntry({ id: 1, url: null }), 'original');
    expect(source.awaitingFeedBody()).toBe(true);

    body.set(OK_BODY);

    expect(source.awaitingFeedBody()).toBe(false);
  });

  it('stops waiting when the body fails, leaving the summary', () => {
    const source = sourceShowing(anEntry({ id: 1, url: null }), 'original');

    body.set({ status: 'error' });

    expect(source.awaitingFeedBody()).toBe(false);
  });

  it('does not wait for a body the reader article stands in for', () => {
    const source = sourceShowing(
      anEntry({ id: 1, url: 'https://blog.test/post' }),
      'reader',
      of(aReaderArticle()),
    );

    expect(source.awaitingFeedBody()).toBe(false);
  });
});
