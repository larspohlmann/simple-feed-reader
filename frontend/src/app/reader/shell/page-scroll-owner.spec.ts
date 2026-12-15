import { TestBed } from '@angular/core/testing';
import { PAGE_LEAD_REM, PAGE_OVERLAID_CLASS, PageScrollOwner } from './page-scroll-owner';
import { PAGE_COVERED_CLASS, PAGE_LEAD, PageLayer } from '../../shared/scroll-host/page-layer';
import { LayoutService } from '../layout.service';
import { HOLD_MS } from './page-offset-hold';
import {
  restorePageScroll,
  stubPageHeight,
  trackPageScrollTop,
} from '../../../testing/scroll-testing';

describe('PageScrollOwner', () => {
  const root = document.documentElement;
  const lead = PAGE_LEAD_REM * 16;
  let page: { top: number };
  let owner: PageScrollOwner;
  let coarse: boolean;

  beforeEach(() => {
    page = trackPageScrollTop();
    coarse = true;
    TestBed.configureTestingModule({
      providers: [
        PageScrollOwner,
        { provide: LayoutService, useValue: { isCoarse: () => coarse } },
      ],
    });
    owner = TestBed.inject(PageScrollOwner);
  });

  afterEach(() => {
    TestBed.resetTestingModule();
    restorePageScroll();
  });

  /** A layer whose box starts `documentTop` down the document, measured against the live page. */
  function layerAt(documentTop: number): PageLayer {
    const element = document.createElement('div');
    jest
      .spyOn(element, 'getBoundingClientRect')
      .mockImplementation(() => ({ top: documentTop - page.top }) as DOMRect);
    return new PageLayer(element);
  }

  /** The list scrolled to 1200, with an article entered over it. */
  function listUnderArticle(): { list: PageLayer; article: PageLayer } {
    const list = layerAt(0);
    owner.enter(list);
    page.top = 1200;
    const article = layerAt(0);
    owner.enter(article);
    return { list, article };
  }

  const state = (layer: PageLayer): string => (layer.pinned ? 'pinned' : 'in flow');
  const takeThePage = (type = 'touchstart'): boolean => window.dispatchEvent(new Event(type));

  it('leaves the first layer in the flow and the page where it is', () => {
    page.top = 1200;
    const list = layerAt(0);

    owner.enter(list);

    expect(list.pinned).toBe(false);
    expect(page.top).toBe(1200);
    expect(root.classList).not.toContain(PAGE_OVERLAID_CLASS);
  });

  it('pins the layer beneath where it stands and opens the entering one at its lead', () => {
    const { list, article } = listUnderArticle();

    expect(list.pinned).toBe(true);
    expect(list.pinnedTop).toBe(1200);
    expect(article.pinned).toBe(false);
    expect(page.top).toBe(lead);
    expect(root.classList).toContain(PAGE_OVERLAID_CLASS);
  });

  it('leads every layer over another, never the first (#2088)', () => {
    const { list, article } = listUnderArticle();

    expect(list.lead).toBe(0);
    expect(article.lead).toBe(lead);
    expect(article.element.style.getPropertyValue(PAGE_LEAD)).toBe(`${lead}px`);
  });

  it('opens a layer at the very top on a desktop, which has no bar to keep collapsed', () => {
    coarse = false;
    const { article } = listUnderArticle();

    expect(article.lead).toBe(0);
    expect(page.top).toBe(0);
  });

  it('moves the page beneath a list still pinned, as iOS blanks one that joins the flow with it', () => {
    const { list, article } = listUnderArticle();
    page.top = 640;
    const writes: string[] = [];
    Object.defineProperty(root, 'scrollTop', {
      configurable: true,
      get: () => page.top,
      set: (top: number) => {
        writes.push(`article ${state(article)}, list ${state(list)}, page ${top}`);
        page.top = top;
      },
    });

    owner.leave(article);

    expect(writes).toEqual(['article pinned, list pinned, page 1200']);
    expect(article.pinnedTop).toBe(640);
    expect(root.classList).not.toContain(PAGE_OVERLAID_CLASS);
  });

  it('hands a link reader’s page back to the article, then the article’s to the list', () => {
    const { list, article } = listUnderArticle();
    page.top = 640;
    const link = layerAt(0);
    owner.enter(link);
    expect(article.pinnedTop).toBe(640);
    page.top = 300;

    owner.leave(link);
    expect(page.top).toBe(640);
    takeThePage();
    expect([state(article), state(list)]).toEqual(['in flow', 'pinned']);

    owner.leave(article);
    expect(page.top).toBe(1200);
    takeThePage();
    expect(state(list)).toBe('in flow');
  });

  it('pins only the layer that was in the flow', () => {
    const pinnedTwice: string[] = [];
    const watch = (name: string, layer: PageLayer): PageLayer => {
      const pinAt = layer.pinAt.bind(layer);
      jest.spyOn(layer, 'pinAt').mockImplementation((top) => {
        if (layer.pinned) pinnedTwice.push(name);
        pinAt(top);
      });
      return layer;
    };
    const list = watch('list', layerAt(0));
    const article = watch('article', layerAt(0));
    const link = watch('link', layerAt(0));
    const next = watch('next', layerAt(0));

    owner.enter(list);
    owner.enter(article);
    owner.enter(link);
    owner.leave(article);
    owner.leave(link);
    owner.enter(next);
    owner.leave(next);

    expect(pinnedTwice).toEqual([]);
  });

  it('changes nothing on the page when a layer leaves from beneath the top', () => {
    const { list, article } = listUnderArticle();
    page.top = 640;

    owner.leave(list);
    expect(page.top).toBe(640);
    expect(article.pinned).toBe(false);

    owner.leave(article);
    expect(page.top).toBe(640);
    expect(article.pinned).toBe(true);
  });

  describe('while the uncovered layer waits for the page to settle (#2969)', () => {
    const HEIGHT = 9000;
    const outlastTheHold = (): unknown => jest.advanceTimersByTime(HOLD_MS + 2 * 16);
    let container: HTMLElement;

    beforeEach(() => {
      jest.useFakeTimers();
      stubPageHeight(30000);
      container = document.createElement('main');
    });

    afterEach(() => {
      jest.useRealTimers();
    });

    /** The list at 1200 with an article over it read to 640, just closed. */
    function backToList(): { list: PageLayer; article: PageLayer } {
      const layers = listUnderArticle();
      Object.defineProperty(layers.list.element, 'offsetHeight', { value: HEIGHT });
      container.append(layers.list.element);
      page.top = 640;
      owner.leave(layers.article);
      return layers;
    }

    it('shows it pinned with its height reserved, then puts it into the flow', () => {
      const { list } = backToList();

      expect(list.covered()).toBe(false);
      expect(list.element.classList).not.toContain(PAGE_COVERED_CLASS);
      expect([state(list), container.style.minHeight]).toEqual(['pinned', `${HEIGHT}px`]);

      outlastTheHold();

      expect([state(list), container.style.minHeight]).toEqual(['in flow', '']);
      expect(page.top).toBe(1200);
    });

    it.each(['touchstart', 'wheel', 'pointerdown', 'keydown'])(
      'puts it into the flow at once on %s, and leaves the page to the reader',
      (type) => {
        const { list } = backToList();

        takeThePage(type);
        expect([state(list), container.style.minHeight]).toEqual(['in flow', '']);

        page.top = 1300;
        outlastTheHold();
        expect(page.top).toBe(1300);
      },
    );

    it('takes the offset the layer was moved to meanwhile', () => {
      const { list } = backToList();

      list.moveTo(1500);
      takeThePage();

      expect(page.top).toBe(1500);
    });

    it('keeps a scroll that sent no input, such as a tap on the iOS status bar', () => {
      backToList();

      page.top = 0;
      outlastTheHold();

      expect(page.top).toBe(0);
    });

    it('keeps waiting while a layer beneath it leaves', () => {
      const bottom = layerAt(0);
      owner.enter(bottom);
      const { list } = backToList();

      owner.leave(bottom);

      expect(state(list)).toBe('pinned');
    });

    it('opens the next layer over it from where it waits', () => {
      const { list } = backToList();

      owner.enter(layerAt(0));

      expect([list.pinnedTop, list.covered()]).toEqual([1200, true]);
      expect([page.top, container.style.minHeight]).toEqual([lead, '']);
      outlastTheHold();
      expect([state(list), page.top]).toEqual(['pinned', lead]);
    });
  });

  it('drops its class from the page with the reader', () => {
    listUnderArticle();
    TestBed.resetTestingModule();
    expect(root.classList).not.toContain(PAGE_OVERLAID_CLASS);
  });

  describe('when iOS puts back the offset a switch replaced (#2074)', () => {
    beforeEach(() => {
      jest.useFakeTimers();
      stubPageHeight(30000);
    });

    afterEach(() => {
      jest.useRealTimers();
    });

    it('holds the entering layer at its lead, though pinning cut the offset short first', () => {
      const list = layerAt(0);
      owner.enter(list);
      page.top = 4970;
      const pinAt = list.pinAt.bind(list);
      jest.spyOn(list, 'pinAt').mockImplementation((top) => {
        pinAt(top);
        page.top = 480;
      });

      owner.enter(layerAt(0));
      jest.advanceTimersByTime(110);
      page.top = 4970;
      jest.advanceTimersByTime(32);

      expect(page.top).toBe(lead);
    });

    it('holds the list at its offset when three layers over it leave in one task (#2969)', () => {
      const { article } = listUnderArticle();
      const over = [article, layerAt(0), layerAt(0)];
      over.slice(1).forEach((layer, index) => {
        page.top = 300 * (index + 1);
        owner.enter(layer);
      });
      jest.advanceTimersByTime(16);
      page.top = 900;

      over.reverse().forEach((layer) => owner.leave(layer));
      jest.advanceTimersByTime(112);
      page.top = 900;
      jest.advanceTimersByTime(32);

      expect(page.top).toBe(1200);
    });
  });
});
