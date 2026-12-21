import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';
import { StubArticlePageSource } from '../../../../testing/article-page-source-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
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
import { SHARE_GLYPH } from '../share/share-targets';
import { ArticleLinkMenu } from './article-link-menu.service';

describe('ArticleLinkMenu', () => {
  const HREF = 'https://www.news.test/story?id=1';
  const enabled = signal(true);
  const offline = signal(false);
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
    offline.set(false);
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

  it('follows the preference', () => {
    expect(menu.enabled()).toBe(true);
    enabled.set(false);
    expect(menu.enabled()).toBe(false);
    enabled.set(true);
  });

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
});
