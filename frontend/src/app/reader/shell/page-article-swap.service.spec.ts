import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { Subject, of } from 'rxjs';
import { TokenStore } from '../../core/auth/token.store';
import { ToastService } from '../../shared/toast/toast.service';
import { A_READER_TOKEN, anEntry } from '../../../testing/entry-testing';
import { ReaderContentService } from '../article/content/reader-content.service';
import { entryPageKey, linkPageKey } from '../article/reading/article-page-key';
import { RelatedTrail, TrailStop } from '../article/related-articles/related-trail';
import { LabelsStore } from '../labels/labels.store';
import { SignedUrl, linkParam } from '../query/link-param';
import { OpenedUrl, OpenedPageApi } from '../opened-page-api';
import { ListScrollMemory } from '../scroll/list-scroll-memory';
import { EntryRowCache } from '../state/entry-row-cache';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { PageArticleSwap } from './page-article-swap.service';
import { ReaderRouteState } from './reader-route-state.service';

const LINK: SignedUrl = { url: 'https://news.test/story', token: A_READER_TOKEN };
const LINK_ALONE: TrailStop = { entry: null, link: linkParam(LINK) };
const ARTICLE: TrailStop = { entry: '12', link: null };
const OWN_ARTICLE: OpenedUrl = { entryId: 12, link: null };
const NO_ARTICLE: OpenedUrl = {
  entryId: null,
  link: { url: LINK.url, readerToken: LINK.token },
};
const REFUSED = new HttpErrorResponse({
  status: 422,
  error: { type: 'page_not_readable', title: 'This page cannot be saved', status: 422 },
});

describe('PageArticleSwap', () => {
  const chain = signal<readonly TrailStop[]>([]);
  const openEntryId = signal<number | null>(null);
  const replaceTop = jest.fn();
  const closeLinkAt = jest.fn();
  const showProblem = jest.fn();
  const reloadQuietly = jest.fn();
  const reloadLabels = jest.fn();
  const announceKept = jest.fn();
  const signedIn = signal(true);
  let opened: Subject<OpenedUrl>;
  let saved: Subject<{ entryId: number }>;
  let held: Subject<number>;
  let savePage: jest.Mock;
  let handToEntry: jest.Mock;
  let swap: PageArticleSwap;

  beforeEach(() => {
    sessionStorage.clear();
    jest.clearAllMocks();
    chain.set([LINK_ALONE]);
    openEntryId.set(null);
    signedIn.set(true);
    opened = new Subject();
    saved = new Subject();
    held = new Subject();
    savePage = jest.fn(() => saved);
    handToEntry = jest.fn(() => of(undefined));
    TestBed.configureTestingModule({
      providers: [
        PageArticleSwap,
        { provide: OpenedPageApi, useValue: { openUrl: () => opened, savePage } },
        {
          provide: RelatedTrail,
          useValue: { chain, depth: () => chain().length - 1, replaceTop, closeLinkAt },
        },
        { provide: ReaderContentService, useValue: { handToEntry } },
        { provide: ReaderRouteState, useValue: { openEntryId, holdEntry: () => held } },
        { provide: SubscriptionsStore, useValue: { reloadQuietly } },
        { provide: LabelsStore, useValue: { reload: reloadLabels } },
        { provide: EntryRowCache, useValue: { announceKept } },
        { provide: TokenStore, useValue: { isAuthenticated: signedIn } },
        { provide: ToastService, useValue: { showProblem } },
      ],
    });
    swap = TestBed.inject(PageArticleSwap);
  });

  describe('an address the user has an article of', () => {
    it('shows that article once it has loaded', () => {
      swap.showArticleOf(LINK);
      opened.next(OWN_ARTICLE);
      expect(replaceTop).not.toHaveBeenCalled();

      held.next(12);

      expect(replaceTop).toHaveBeenCalledWith(ARTICLE);
    });

    it('keeps the page of a link inside that very article', () => {
      chain.set([{ entry: '12-story', link: linkParam(LINK) }]);

      swap.showArticleOf(LINK);
      opened.next(OWN_ARTICLE);
      held.next(12);

      expect(replaceTop).not.toHaveBeenCalled();
      expect(closeLinkAt).not.toHaveBeenCalled();
    });

    it('changes nothing once the user has left the page', () => {
      swap.showArticleOf(LINK);
      opened.next(OWN_ARTICLE);
      chain.set([{ entry: '3', link: null }]);

      held.next(12);

      expect(replaceTop).not.toHaveBeenCalled();
    });
  });

  it.each([
    ['no article', () => opened.next(NO_ARTICLE)],
    ['a failed ask', () => opened.error(REFUSED)],
  ])('keeps the page after %s', (_, answer) => {
    swap.showArticleOf(LINK);

    answer();

    expect(replaceTop).not.toHaveBeenCalled();
    expect(showProblem).not.toHaveBeenCalled();
  });

  describe('saving', () => {
    it('shows the saved article at the same reading position', () => {
      const memory = TestBed.inject(ListScrollMemory);
      memory.saveArticle(linkPageKey(LINK.url), 640);

      swap.save(LINK, 'kept');
      expect(savePage).toHaveBeenCalledWith(LINK, 'kept');
      expect(swap.saving()).toEqual({ url: LINK.url, mark: 'kept' });
      saved.next({ entryId: 12 });
      saved.complete();
      held.next(12);
      held.complete();

      expect(replaceTop).toHaveBeenCalledWith(ARTICLE);
      expect(memory.readArticle(entryPageKey(12))).toBe(640);
      expect(reloadQuietly).toHaveBeenCalledTimes(1);
      expect(reloadLabels).toHaveBeenCalledTimes(1);
      expect(announceKept).toHaveBeenCalledWith(12);
      expect(swap.saving()).toBeNull();
    });

    it('waits for the page’s text before showing the saved article', () => {
      const handed = new Subject<void>();
      handToEntry.mockReturnValue(handed);

      swap.save(LINK, 'kept');
      saved.next({ entryId: 12 });
      held.next(12);

      expect(handToEntry).toHaveBeenCalledWith(LINK, 12);
      expect(replaceTop).not.toHaveBeenCalled();
      expect(swap.saving()).not.toBeNull();

      handed.next();
      handed.complete();

      expect(replaceTop).toHaveBeenCalledWith(ARTICLE);
    });

    it('has no offline copy fetched of a mere favourite', () => {
      swap.save(LINK, 'favorite');
      saved.next({ entryId: 12 });

      expect(announceKept).not.toHaveBeenCalled();
    });

    it('finishes the save but opens nothing once the user has left the reader', () => {
      swap.save(LINK, 'kept');
      TestBed.resetTestingModule();

      saved.next({ entryId: 12 });
      held.next(12);

      expect(announceKept).toHaveBeenCalledWith(12);
      expect(reloadQuietly).toHaveBeenCalledTimes(1);
      expect(replaceTop).not.toHaveBeenCalled();
    });

    it('does and says nothing once signed out', () => {
      swap.save(LINK, 'kept');
      swap.showArticleOf(LINK);
      signedIn.set(false);

      saved.next({ entryId: 12 });
      opened.next(OWN_ARTICLE);
      held.next(12);
      saved.error(REFUSED);

      expect(reloadQuietly).not.toHaveBeenCalled();
      expect(replaceTop).not.toHaveBeenCalled();
      expect(showProblem).not.toHaveBeenCalled();
    });

    it('sends one mark at a time', () => {
      swap.save(LINK, 'kept');
      swap.save(LINK, 'favorite');

      expect(savePage).toHaveBeenCalledTimes(1);
    });

    it('closes the link over the very article it marked', () => {
      chain.set([{ entry: '12-story', link: linkParam(LINK) }]);

      swap.save(LINK, 'kept');
      saved.next({ entryId: 12 });
      held.next(12);

      expect(closeLinkAt).toHaveBeenCalledWith(0);
      expect(replaceTop).not.toHaveBeenCalled();
    });

    it('says why a saved article could not be opened', () => {
      const handed = new Subject<void>();
      handToEntry.mockReturnValue(handed);

      swap.save(LINK, 'kept');
      saved.next({ entryId: 12 });
      held.error(REFUSED);

      expect(showProblem).toHaveBeenCalledTimes(1);
      expect(swap.saving()).toBeNull();
      expect(replaceTop).not.toHaveBeenCalled();
    });

    it('says why a page could not be saved and lets the user try again', () => {
      swap.save(LINK, 'kept');
      saved.error(REFUSED);

      expect(showProblem).toHaveBeenCalledWith(
        expect.objectContaining({ type: 'page_not_readable' }),
      );
      expect(swap.saving()).toBeNull();
      expect(replaceTop).not.toHaveBeenCalled();
    });
  });

  describe('an article deleted with its last mark', () => {
    const otherwise = jest.fn();
    const article = anEntry({ id: 12, url: LINK.url, canonicalItemId: null });

    beforeEach(() => {
      chain.set([ARTICLE]);
      openEntryId.set(12);
    });

    it('shows its page again', () => {
      swap.showPageOf(article, otherwise);
      opened.next(NO_ARTICLE);

      expect(replaceTop).toHaveBeenCalledWith(LINK_ALONE);
      expect(otherwise).not.toHaveBeenCalled();
    });

    it('closes when it is a post', () => {
      swap.showPageOf({ ...article, canonicalItemId: 4 }, otherwise);

      expect(otherwise).toHaveBeenCalledTimes(1);
    });

    it('closes when a link is open over it', () => {
      chain.set([{ entry: '12', link: linkParam(LINK) }]);

      swap.showPageOf(article, otherwise);

      expect(otherwise).toHaveBeenCalledTimes(1);
    });

    it('closes when its page cannot be opened', () => {
      swap.showPageOf(article, otherwise);
      opened.error(REFUSED);

      expect(otherwise).toHaveBeenCalledTimes(1);
    });

    it('changes nothing once another article is open', () => {
      swap.showPageOf(article, otherwise);
      openEntryId.set(3);
      opened.next(NO_ARTICLE);

      expect(replaceTop).not.toHaveBeenCalled();
      expect(otherwise).not.toHaveBeenCalled();
    });
  });
});
