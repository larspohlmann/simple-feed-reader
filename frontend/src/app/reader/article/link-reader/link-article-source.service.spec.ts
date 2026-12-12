import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject } from 'rxjs';
import { A_READER_TOKEN, aLinkCard } from '../../../../testing/entry-testing';
import { aReaderArticle } from '../../../../testing/reader-content-testing';
import { LinkCardDto } from '../../link-card/link-card';
import { ReaderContent } from '../../models';
import { SignedUrl } from '../../query/link-param';
import { ReaderRouteState } from '../../shell/reader-route-state.service';
import { ReaderContentService } from '../content/reader-content.service';
import { LinkArticleSource } from './link-article-source.service';
import { plainTextOf } from '../summary/body-text';
import { SavedSummary } from '../summary/summary.models';

const LINK: SignedUrl = { url: 'https://news.test/story', token: A_READER_TOKEN };
const story = aReaderArticle({ title: 'The extracted story' });

describe('LinkArticleSource', () => {
  let replies: Subject<ReaderContent>;
  const linkTarget = signal<SignedUrl | null>(null);
  const openLinkCard = signal<LinkCardDto | null>(null);
  let source: LinkArticleSource;
  let keepSummary: jest.Mock;
  const kept = signal<ReadonlyMap<string, SavedSummary>>(new Map());

  beforeEach(() => {
    replies = new Subject<ReaderContent>();
    keepSummary = jest.fn().mockResolvedValue(undefined);
    kept.set(new Map());
    linkTarget.set(null);
    openLinkCard.set(null);
    TestBed.configureTestingModule({
      providers: [
        LinkArticleSource,
        { provide: ReaderRouteState, useValue: { linkTarget, openLinkCard } },
        {
          provide: ReaderContentService,
          useValue: {
            load: () => replies,
            keepSummary,
            findKeptSummary: (url: string) => kept().get(url) ?? null,
          },
        },
      ],
    });
    source = TestBed.inject(LinkArticleSource);
  });

  function openTheLink(): void {
    linkTarget.set(LINK);
    TestBed.tick();
    replies.next(story);
  }

  it('is named after the card while the card is in view', () => {
    openLinkCard.set(aLinkCard({ title: 'A shared story' }));
    openTheLink();

    expect(source.title()).toBe('A shared story');
  });

  it('is named after the extracted page when the card is not in view', () => {
    openTheLink();

    expect(source.title()).toBe('The extracted story');
  });

  it('writes a summary for the signed link and keeps the one the page brought', () => {
    const saved = {
      text: 'Saved.',
      source: 'reader' as const,
      model: 'Mistral Small',
      createdAt: '2026-12-12T10:00:00Z',
    };
    linkTarget.set(LINK);
    TestBed.tick();
    replies.next({ ...story, aiSummary: saved });

    expect(source.summaryTarget()).toEqual({ kind: 'link', url: LINK.url, token: LINK.token });
    expect(source.savedSummary()).toEqual(saved);
  });

  it('shows a summary kept for the link at once, over the one the page brought', () => {
    const brought = { text: 'Old.', source: null, model: 'm', createdAt: '2026-12-12T10:00:00Z' };
    const written = { ...brought, text: 'New.' };
    linkTarget.set(LINK);
    TestBed.tick();
    replies.next({ ...story, aiSummary: brought });

    kept.set(new Map([[LINK.url, written]]));

    expect(source.savedSummary()).toEqual(written);
  });

  it('summarises the page as plain text and keeps a written summary with the link it is of', () => {
    openTheLink();
    const saved = {
      text: 'Saved.',
      source: 'reader' as const,
      model: 'Mistral Small',
      createdAt: '2026-12-12T10:00:00Z',
    };

    source.keepSummary({ kind: 'link', url: 'https://news.test/left', token: 'left' }, saved);
    source.keepSummary({ kind: 'entry', entryId: 7, source: 'reader' }, saved);

    expect(source.summaryText()).toBe(plainTextOf(story.contentHtml));
    expect(keepSummary).toHaveBeenCalledTimes(1);
    expect(keepSummary).toHaveBeenCalledWith(
      { url: 'https://news.test/left', token: 'left' },
      saved,
    );
  });

  it('lets go of the page when the link closes', () => {
    openTheLink();

    linkTarget.set(null);
    TestBed.tick();

    expect(source.body()).toBeNull();
    expect(source.title()).toBe('');
  });

  it('says when the link could not load for a lost connection (#2830)', () => {
    linkTarget.set(LINK);
    TestBed.tick();
    replies.error(new HttpErrorResponse({ status: 0, url: LINK.url }));

    expect(source.failure()?.lostConnection).toBe(true);
  });
});
