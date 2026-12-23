import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject } from 'rxjs';
import { A_READER_TOKEN, aLinkCard } from '../../../../testing/entry-testing';
import { aReaderArticle, aReaderFailure } from '../../../../testing/reader-content-testing';
import { LinkCardDto } from '../../link-card/link-card';
import { ReaderContent } from '../../models';
import { SignedUrl } from '../../query/link-param';
import { ReaderContentService } from '../content/reader-content.service';
import { LinkArticleSource } from './link-article-source.service';
import { plainTextOf } from '../summary/body-text';
import { SavedSummary } from '../summary/summary.models';

const LINK: SignedUrl = { url: 'https://news.test/story', token: A_READER_TOKEN };
const story = aReaderArticle({ title: 'The extracted story' });

describe('LinkArticleSource', () => {
  let replies: Subject<ReaderContent>;
  const load = jest.fn(() => replies);
  let source: LinkArticleSource;
  const kept = signal<ReadonlyMap<string, SavedSummary>>(new Map());

  beforeEach(() => {
    replies = new Subject<ReaderContent>();
    kept.set(new Map());
    load.mockClear();
    TestBed.configureTestingModule({
      providers: [
        LinkArticleSource,
        {
          provide: ReaderContentService,
          useValue: {
            load,
            findKeptSummary: (url: string) => kept().get(url) ?? null,
          },
        },
      ],
    });
    source = TestBed.inject(LinkArticleSource);
  });

  function openTheLink(card: LinkCardDto | null = null): void {
    source.show(LINK, card);
    replies.next(story);
  }

  it('is named after the card while the card is in view', () => {
    openTheLink(aLinkCard({ title: 'A shared story' }));

    expect(source.title()).toBe('A shared story');
  });

  it('is named after the extracted page when the card is not in view', () => {
    openTheLink();

    expect(source.title()).toBe('The extracted story');
  });

  describe('its site (#3196)', () => {
    it('goes by the name the page gives itself', () => {
      source.show(LINK, null);
      replies.next({ ...story, siteName: 'The News' });

      expect(source.nameplate()).toBe('The News');
    });

    it('goes by the host the link led to when neither card nor page names one', () => {
      source.show(LINK, aLinkCard({ url: 'https://www.landed.test/story', siteName: '' }));
      replies.next({ ...story, siteName: null, url: 'https://www.landed.test/story' });
      expect(source.nameplate()).toBe('landed.test');

      source.show({ ...LINK }, null);
      expect(source.nameplate()).toBe('landed.test');
    });

    it('goes by the host of the link while its page loads', () => {
      source.show(LINK, null);

      expect(source.nameplate()).toBe('news.test');
    });

    it('goes by the host the link led to when its page could not load', () => {
      source.show(LINK, null);
      replies.next(aReaderFailure({ url: 'https://www.landed.test/story' }));

      expect(source.nameplate()).toBe('landed.test');
    });
  });

  it('writes a summary for the signed link and keeps the one the page brought', () => {
    const saved = {
      text: 'Saved.',
      source: 'reader' as const,
      model: 'Mistral Small',
      createdAt: '2026-12-12T10:00:00Z',
    };
    source.show(LINK, null);
    replies.next({ ...story, aiSummary: saved });

    expect(source.summaryTarget()).toEqual({ kind: 'link', url: LINK.url, token: LINK.token });
    expect(source.savedSummary()).toEqual(saved);
  });

  it('shows a summary kept for the link at once, over the one the page brought', () => {
    const brought = { text: 'Old.', source: null, model: 'm', createdAt: '2026-12-12T10:00:00Z' };
    const written = { ...brought, text: 'New.' };
    source.show(LINK, null);
    replies.next({ ...story, aiSummary: brought });

    kept.set(new Map([[LINK.url, written]]));

    expect(source.savedSummary()).toEqual(written);
  });

  it('summarises the page as plain text', () => {
    openTheLink();

    expect(source.summaryText()).toBe(plainTextOf(story.contentHtml));
  });

  it('lets go of the page when another link is shown', () => {
    openTheLink();

    source.show({ url: 'https://news.test/second', token: A_READER_TOKEN }, null);

    expect(source.body()).toBeNull();
    expect(source.title()).toBe('');
    expect(source.summaryTarget()).toMatchObject({ url: 'https://news.test/second' });
  });

  it('takes a new card for the same link without loading it again', () => {
    openTheLink();

    source.show({ ...LINK }, aLinkCard({ title: 'A shared story' }));

    expect(source.title()).toBe('A shared story');
    expect(source.body()).not.toBeNull();
    expect(load).toHaveBeenCalledTimes(1);
  });

  it('says when the link could not load for a lost connection (#2830)', () => {
    source.show(LINK, null);
    replies.error(new HttpErrorResponse({ status: 0, url: LINK.url }));

    expect(source.failure()?.lostConnection).toBe(true);
  });

  it('expects a wide lead while it cannot know the page’s', () => {
    source.show(LINK, aLinkCard({ imageUrl: 'https://news.test/l.jpg' }));

    expect(source.expectedLeadRatio()).toBe(16 / 9);
  });

  it('drops its pending load when it is destroyed', () => {
    source.show(LINK, null);
    expect(replies.observed).toBe(true);

    TestBed.resetTestingModule();

    expect(replies.observed).toBe(false);
  });
});
