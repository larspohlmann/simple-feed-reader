import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';
import { StubArticlePageSource } from '../../../../testing/article-page-source-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { dispatchPointer } from '../../../../testing/pointer-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import {
  ActionSheetAction,
  ActionSheetData,
} from '../../../shared/action-sheet/action-sheet.component';
import { ActionSheet } from '../../../shared/action-sheet/action-sheet.service';
import { CopyConfirmation } from '../../../shared/toast/copy-confirmation.service';
import { ToastService } from '../../../shared/toast/toast.service';
import { UrlOpener } from '../../shell/url-opener.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { rewriteLinks } from '../decorators/own-instance-body-links';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { SelectionOffer } from '../selection-share/selection-offer';
import { SHARE_GLYPH } from '../share/share-targets';
import { ArticleLinkMenu } from './article-link-menu.service';
import { BUBBLE_HIDE_MS, BUBBLE_SHOW_MS } from './bubble-lifetime';

describe('ArticleLinkMenu', () => {
  const HREF = 'https://www.news.test/story?id=1';
  const enabled = signal(true);
  const offline = signal(false);
  const offer = signal<SelectionOffer | null>(null);
  let layer: PageLayer;
  let chosen: Subject<string | undefined>;
  let opened: Subject<void>;
  const sheet = { open: jest.fn() };
  const opener = { openFromArticle: jest.fn() };
  const copies = { copy: jest.fn() };
  const toast = { show: jest.fn() };
  let menu: ArticleLinkMenu;
  let page: StubArticlePageSource;

  beforeEach(() => {
    jest.resetAllMocks();
    enabled.set(true);
    offline.set(false);
    offer.set(null);
    layer = new PageLayer(document.createElement('div'));
    page = new StubArticlePageSource();
    chosen = new Subject();
    opened = new Subject();
    sheet.open.mockReturnValue(chosen);
    opener.openFromArticle.mockReturnValue(opened);
    offerSystemShare(jest.fn().mockResolvedValue(undefined));
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        ArticleLinkMenu,
        { provide: ARTICLE_PAGE_SOURCE, useValue: page },
        { provide: ArticleSelection, useValue: { offer } },
        { provide: PageLayer, useValue: layer },
        ...provideConnectivityForTest(offline),
        { provide: PreferencesService, useValue: { articleLinkMenu: enabled } },
        { provide: ActionSheet, useValue: sheet },
        { provide: UrlOpener, useValue: opener },
        { provide: CopyConfirmation, useValue: copies },
        { provide: ToastService, useValue: toast },
      ],
    });
    menu = TestBed.inject(ArticleLinkMenu);
  });

  afterEach(() => {
    offerSystemShare(undefined);
    jest.restoreAllMocks();
  });

  function offerSystemShare(share: jest.Mock | undefined): void {
    Object.defineProperty(navigator, 'share', { value: share, configurable: true });
  }

  function aLink(text = 'text'): HTMLAnchorElement {
    const link = document.createElement('a');
    link.href = HREF;
    link.textContent = text;
    return link;
  }

  function openSheet(link = aLink()): ActionSheetData {
    menu.openSheet(link);
    return (sheet.open.mock.calls as [ActionSheetData][])[0][0];
  }

  function choose(id: string | undefined, link = aLink()): void {
    openSheet(link);
    chosen.next(id);
    chosen.complete();
  }

  const idsOf = (data: ActionSheetData): string[] =>
    (data.actions as ActionSheetAction[]).map(({ id }) => id);

  it("titles the sheet with the link's host and offers its four actions", () => {
    const data = openSheet();

    expect(data.title).toBe('news.test');
    expect(data.actions).toEqual([
      { id: 'reader', label: 'Open in reader', symbol: 'chrome_reader_mode' },
      { id: 'original', label: 'Open original', symbol: 'open_in_new' },
      { id: 'copy', label: 'Copy link', symbol: 'link' },
      { id: 'share', label: 'Share', symbol: SHARE_GLYPH },
    ]);
  });

  it('offers no share where the system has none', () => {
    offerSystemShare(undefined);

    expect(idsOf(openSheet())).toEqual(['reader', 'original', 'copy']);
  });

  it('offers no reader while offline', () => {
    offline.set(true);

    expect(idsOf(openSheet())).toEqual(['original', 'copy', 'share']);
  });

  it.each(['#rust', '@alice'])('offers no reader for %s', (text) => {
    expect(idsOf(openSheet(aLink(text)))).toEqual(['original', 'copy', 'share']);
  });

  describe("on a link rewritten to the user's instance", () => {
    const REWRITTEN = 'https://home.example/authorize_interaction?uri=story';

    function aRewrittenLink(): HTMLAnchorElement {
      const link = aLink();
      const host = document.createElement('div');
      host.append(link);
      rewriteLinks(host, () => REWRITTEN);
      return link;
    }

    it("names the article's own address in the title", () => {
      expect(openSheet(aRewrittenLink()).title).toBe('news.test');
    });

    it("opens the article's own address in the reader", () => {
      choose('reader', aRewrittenLink());

      expect(opener.openFromArticle).toHaveBeenCalledWith(HREF);
    });

    it("copies the article's own address", () => {
      choose('copy', aRewrittenLink());

      expect(copies.copy).toHaveBeenCalledWith(HREF, expect.anything());
    });

    it("shares the article's own address", () => {
      choose('share', aRewrittenLink());

      expect(navigator.share).toHaveBeenCalledWith({ url: HREF });
    });

    it('opens the original where a tap goes', () => {
      const open = jest.spyOn(window, 'open').mockReturnValue(null);
      choose('original', aRewrittenLink());

      expect(open).toHaveBeenCalledWith(REWRITTEN, '_blank', 'noopener,noreferrer');
    });
  });

  it('opens the link in the reader and says so until it is done', () => {
    choose('reader');

    expect(opener.openFromArticle).toHaveBeenCalledWith(HREF);
    expect(menu.opening()).toBe(true);

    opened.complete();
    expect(menu.opening()).toBe(false);
  });

  it('stops opening when its page is destroyed', () => {
    menu.openInReader(HREF);
    TestBed.resetTestingModule();

    expect(menu.opening()).toBe(false);
    expect(opened.observed).toBe(false);
  });

  it('stops opening when the page moves to another article', () => {
    TestBed.tick();
    menu.openInReader(HREF);
    page.key.set('entry:2');
    TestBed.tick();

    expect(menu.opening()).toBe(false);
    expect(opened.observed).toBe(false);
  });

  it("keeps a newer request's state when the earlier one answers", () => {
    TestBed.tick();
    menu.openInReader(HREF);
    page.key.set('entry:2');
    TestBed.tick();
    opener.openFromArticle.mockReturnValue(new Subject<void>());
    menu.openInReader('https://other.test/');
    opened.next();
    opened.complete();

    expect(opener.openFromArticle).toHaveBeenCalledTimes(2);
    expect(menu.opening()).toBe(true);
  });

  it('opens one address at a time', () => {
    menu.openInReader(HREF);
    menu.openInReader('https://other.test/');
    expect(opener.openFromArticle).toHaveBeenCalledTimes(1);

    opened.complete();
    menu.openInReader('https://other.test/');
    expect(opener.openFromArticle).toHaveBeenCalledTimes(2);
  });

  it('opens the original in a new tab', () => {
    const open = jest.spyOn(window, 'open').mockReturnValue(null);
    choose('original');

    expect(open).toHaveBeenCalledWith(HREF, '_blank', 'noopener,noreferrer');
  });

  it('copies the link', () => {
    choose('copy');

    expect(copies.copy).toHaveBeenCalledWith(HREF, {
      copied: 'reader.share.copied',
      failed: 'reader.share.copyFailed',
    });
  });

  it("shares the link inside the sheet's answer", () => {
    openSheet();
    chosen.next('share');

    expect(navigator.share).toHaveBeenCalledWith({ url: HREF });
  });

  it('says nothing when the user closes the system share', async () => {
    offerSystemShare(jest.fn().mockRejectedValue(new DOMException('', 'AbortError')));
    choose('share');
    await Promise.resolve();
    await Promise.resolve();

    expect(toast.show).not.toHaveBeenCalled();
  });

  it('says when the system share failed', async () => {
    offerSystemShare(jest.fn().mockRejectedValue(new DOMException('', 'NotAllowedError')));
    choose('share');
    await Promise.resolve();
    await Promise.resolve();

    expect(toast.show).toHaveBeenCalledWith({ message: "Couldn't share the link" });
  });

  it('does nothing when dismissed', () => {
    const open = jest.spyOn(window, 'open').mockReturnValue(null);
    choose(undefined);

    expect(opener.openFromArticle).not.toHaveBeenCalled();
    expect(open).not.toHaveBeenCalled();
    expect(copies.copy).not.toHaveBeenCalled();
    expect(navigator.share).not.toHaveBeenCalled();
  });

  describe('pointing at a link', () => {
    const LINE = lineAt(20);
    const SECOND_LINE = lineAt(40);
    const OTHER_LINE = lineAt(60);
    let link: HTMLAnchorElement;
    let other: HTMLAnchorElement;

    beforeEach(() => {
      jest.useFakeTimers();
      link = aLink();
      other = aLink('other');
      layOut(link, [LINE, SECOND_LINE]);
      layOut(other, [OTHER_LINE]);
      document.body.append(link, other);
      TestBed.tick();
    });

    afterEach(() => {
      link.remove();
      other.remove();
      jest.useRealTimers();
    });

    function lineAt(top: number): DOMRect {
      return { x: 10, y: top, top, bottom: top + 16, width: 80, height: 16 } as DOMRect;
    }

    function layOut(target: HTMLAnchorElement, lines: DOMRect[]): void {
      target.getClientRects = () => lines as unknown as DOMRectList;
    }

    function scroll(): void {
      document.body.dispatchEvent(new Event('scroll'));
    }

    function show(): void {
      menu.bubble.point(link, 0);
      jest.advanceTimersByTime(BUBBLE_SHOW_MS);
    }

    it('shows the link after a short rest on it', () => {
      menu.bubble.point(link, 0);
      jest.advanceTimersByTime(299);
      expect(menu.bubble.pointed()).toBeNull();

      jest.advanceTimersByTime(1);
      expect(menu.bubble.pointed()).toEqual({ link, line: LINE });
    });

    it('shows nothing when the pointer leaves before that', () => {
      menu.bubble.point(link, 0);
      jest.advanceTimersByTime(299);
      menu.bubble.leave();
      jest.advanceTimersByTime(BUBBLE_SHOW_MS + BUBBLE_HIDE_MS);

      expect(menu.bubble.pointed()).toBeNull();
    });

    it('hides a moment after the pointer left', () => {
      show();
      menu.bubble.leave();
      jest.advanceTimersByTime(399);
      expect(menu.bubble.pointed()).not.toBeNull();

      jest.advanceTimersByTime(1);
      expect(menu.bubble.pointed()).toBeNull();
    });

    it('stays when the pointer arrives in time', () => {
      show();
      menu.bubble.leave();
      jest.advanceTimersByTime(399);
      menu.bubble.stay();
      jest.advanceTimersByTime(BUBBLE_SHOW_MS + BUBBLE_HIDE_MS);

      expect(menu.bubble.pointed()?.link).toBe(link);
    });

    it('stays when the pointer comes back to its link', () => {
      show();
      menu.bubble.leave();
      menu.bubble.point(link, 0);
      jest.advanceTimersByTime(BUBBLE_HIDE_MS);

      expect(menu.bubble.pointed()?.link).toBe(link);
    });

    it('moves to another link after a rest on that one', () => {
      show();
      menu.bubble.leave();
      menu.bubble.point(other, 0);
      jest.advanceTimersByTime(299);
      expect(menu.bubble.pointed()?.link).toBe(link);

      jest.advanceTimersByTime(1);
      expect(menu.bubble.pointed()).toEqual({ link: other, line: OTHER_LINE });
    });

    it('keeps its link when the pointer only crosses another on the way to the bubble', () => {
      show();
      menu.bubble.leave();
      menu.bubble.point(other, 0);
      menu.bubble.leave();
      menu.bubble.stay();
      jest.advanceTimersByTime(BUBBLE_SHOW_MS);

      expect(menu.bubble.pointed()?.link).toBe(link);
    });

    it('goes at once when dismissed, and takes a pending link with it', () => {
      show();
      expect(menu.bubble.pointed()).not.toBeNull();
      menu.bubble.point(other, 0);
      menu.bubble.dismiss();
      expect(menu.bubble.pointed()).toBeNull();

      jest.advanceTimersByTime(BUBBLE_SHOW_MS);
      expect(menu.bubble.pointed()).toBeNull();
    });

    it.each([
      ['a selection offers its own bubble', () => offer.set({ quote: null, search: null })],
      ['the page is covered', () => layer.pinAt(0)],
      ['offline', () => offline.set(true)],
      ['the preference is off', () => enabled.set(false)],
    ])('hides a shown link while %s, and shows none', (_, block) => {
      show();
      expect(menu.bubble.pointed()).not.toBeNull();
      block();
      expect(menu.bubble.pointed()).toBeNull();

      TestBed.tick();
      show();
      expect(menu.bubble.pointed()).toBeNull();
    });

    it('does not bring a link back once the page is free again', () => {
      show();
      offer.set({ quote: null, search: null });
      TestBed.tick();
      menu.bubble.point(other, 0);
      offer.set(null);
      TestBed.tick();
      jest.advanceTimersByTime(BUBBLE_SHOW_MS);

      expect(menu.bubble.pointed()).toBeNull();
    });

    it('goes when anything on the page scrolls', () => {
      show();
      expect(menu.bubble.pointed()).not.toBeNull();
      scroll();

      expect(menu.bubble.pointed()).toBeNull();
    });

    it('waits again after a scroll, and comes at the place the line then has', () => {
      menu.bubble.point(link, 0);
      jest.advanceTimersByTime(299);
      scroll();
      jest.advanceTimersByTime(299);
      scroll();
      const scrolledLine = lineAt(5);
      layOut(link, [scrolledLine, LINE]);
      jest.advanceTimersByTime(299);
      expect(menu.bubble.pointed()).toBeNull();

      jest.advanceTimersByTime(1);
      expect(menu.bubble.pointed()).toEqual({ link, line: scrolledLine });
    });

    it('hides a shown link on a scroll while another one waits', () => {
      show();
      menu.bubble.point(other, 0);
      scroll();
      expect(menu.bubble.pointed()).toBeNull();

      jest.advanceTimersByTime(BUBBLE_SHOW_MS);
      expect(menu.bubble.pointed()?.link).toBe(other);
    });

    it('waits for nothing after a scroll once the pointer has left', () => {
      menu.bubble.point(link, 0);
      menu.bubble.leave();
      scroll();
      jest.advanceTimersByTime(BUBBLE_SHOW_MS);

      expect(menu.bubble.pointed()).toBeNull();
    });

    it.each([
      ['above', -16],
      ['below', window.innerHeight],
    ])('shows no line %s the viewport', (_, top) => {
      layOut(link, [lineAt(top)]);
      show();

      expect(menu.bubble.pointed()).toBeNull();
    });

    it('keeps the first line pointed at when the pointer comes to another line of the link', () => {
      show();
      menu.bubble.leave();
      menu.bubble.point(link, 1);
      jest.advanceTimersByTime(BUBBLE_SHOW_MS);

      expect(menu.bubble.pointed()).toEqual({ link, line: LINE });
    });

    it('goes on the next move of the pointer once its link has left the page', () => {
      show();
      dispatchPointer(document.body, 'pointerover', { pointerType: 'mouse' });
      expect(menu.bubble.pointed()).not.toBeNull();

      link.remove();
      dispatchPointer(document.body, 'pointerover', { pointerType: 'mouse' });
      expect(menu.bubble.pointed()).toBeNull();
    });

    it('goes when the page moves to another article', () => {
      show();
      expect(menu.bubble.pointed()).not.toBeNull();
      page.key.set('entry:2');
      TestBed.tick();

      expect(menu.bubble.pointed()).toBeNull();
    });

    it('shows no link that has left the page by then', () => {
      menu.bubble.point(link, 0);
      link.remove();
      jest.advanceTimersByTime(BUBBLE_SHOW_MS);

      expect(menu.bubble.pointed()).toBeNull();
    });

    it.each(['#rust', '@alice'])('shows nothing for %s', (text) => {
      link.textContent = text;
      show();

      expect(menu.bubble.pointed()).toBeNull();
    });

    it('listens for scrolling only while the preference is on', () => {
      const add = jest.spyOn(document, 'addEventListener');
      const scrollListeners = () => add.mock.calls.filter(([type]) => type === 'scroll');
      enabled.set(false);
      TestBed.tick();
      expect(scrollListeners()).toHaveLength(0);

      enabled.set(true);
      TestBed.tick();
      expect(scrollListeners()).toHaveLength(1);
    });

    it('leaves no timer and no listener behind when its page is destroyed', () => {
      const removed = jest.spyOn(AbortController.prototype, 'abort');
      menu.bubble.point(link, 0);
      TestBed.resetTestingModule();

      expect(jest.getTimerCount()).toBe(0);
      expect(removed).toHaveBeenCalledTimes(1);
    });
  });
});
