import { TestBed } from '@angular/core/testing';
import { PAGE_LEAD_REM, PAGE_OVERLAID_CLASS, PageScrollOwner } from './page-scroll-owner';
import { LANDING_MS } from './page-landing';
import { PAGE_LANDING_CLASS, PAGE_LEAD, PageLayer } from '../../shared/scroll-host/page-layer';
import { LayoutService } from '../layout.service';
import { restorePageScroll, trackPageScrollTop } from '../../../testing/scroll-testing';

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

  /** The reader's finger on the page, which ends a landing. */
  const takeThePage = (): boolean => window.dispatchEvent(new Event('touchstart'));
  const state = (layer: PageLayer): string => (layer.pinned ? 'pinned' : 'in flow');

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

  it('hands the page back in one call: the leaver pinned and the list in flow before it moves', () => {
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

    expect(writes).toEqual(['article pinned, list in flow, page 1200']);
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

  it('drops its class from the page with the reader', () => {
    listUnderArticle();
    TestBed.resetTestingModule();
    expect(root.classList).not.toContain(PAGE_OVERLAID_CLASS);
  });

  describe('when iOS puts back the offset a switch replaced (#2074)', () => {
    beforeEach(() => {
      jest.useFakeTimers();
      Object.defineProperty(root, 'scrollHeight', { value: 30000, configurable: true });
    });

    afterEach(() => {
      jest.useRealTimers();
      delete (root as unknown as { scrollHeight?: number }).scrollHeight;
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

  describe('back to an article beneath another (#2969)', () => {
    const HEIGHT = 9000;
    const container = document.createElement('main');
    const reserved = (): string => container.style.minHeight;
    const shown = (layer: PageLayer): boolean =>
      !layer.pinned || layer.element.classList.contains(PAGE_LANDING_CLASS);
    const settle = (): unknown => jest.advanceTimersByTime(LANDING_MS);

    beforeEach(() => {
      jest.useFakeTimers();
      Object.defineProperty(root, 'scrollHeight', { value: 30000, configurable: true });
    });

    afterEach(() => {
      jest.useRealTimers();
      delete (root as unknown as { scrollHeight?: number }).scrollHeight;
    });

    function articleLayer(): PageLayer {
      const layer = layerAt(0);
      Object.defineProperty(layer.element, 'offsetHeight', { value: HEIGHT });
      container.append(layer.element);
      return layer;
    }

    /** The list at 1200, an article over it read to 640, and a related one over that read to 300. */
    function relatedOverArticle(): Record<'list' | 'article' | 'related', PageLayer> {
      const layers = { list: layerAt(0), article: articleLayer(), related: articleLayer() };
      owner.enter(layers.list);
      page.top = 1200;
      owner.enter(layers.article);
      page.top = 640;
      owner.enter(layers.related);
      page.top = 300;
      return layers;
    }

    it('moves the page beneath the uncovered article first, and puts it into the flow later', () => {
      const { article, related } = relatedOverArticle();

      owner.leave(related);

      expect(page.top).toBe(640);
      expect([state(article), shown(article), article.covered()]).toEqual(['pinned', true, false]);
      expect(reserved()).toBe(`${HEIGHT}px`);

      settle();
      expect(state(article)).toBe('in flow');
      expect(page.top).toBe(640);
      expect(reserved()).toBe('');
    });

    it.each(['touchstart', 'touchmove', 'wheel', 'pointerdown', 'keydown'])(
      'gives the article the page at once on %s',
      (type) => {
        const { article, related } = relatedOverArticle();
        owner.leave(related);

        window.dispatchEvent(new Event(type));

        expect(state(article)).toBe('in flow');
        expect(page.top).toBe(640);
        expect(reserved()).toBe('');

        page.top = 700;
        settle();
        expect(page.top).toBe(700);
      },
    );

    it('keeps a scroll that sent no input, such as a tap on the iOS status bar', () => {
      const { article, related } = relatedOverArticle();
      owner.leave(related);

      page.top = 0;
      settle();

      expect(state(article)).toBe('in flow');
      expect(page.top).toBe(0);
    });

    it('undoes a return to the offset left that the landing ends on (#2074)', () => {
      const { related } = relatedOverArticle();
      owner.leave(related);

      page.top = 300;
      takeThePage();

      expect(page.top).toBe(640);
    });

    it('lands each article for its full time when back is pressed twice quickly', () => {
      const { article, related } = relatedOverArticle();
      const last = articleLayer();
      owner.enter(last);
      owner.leave(last);
      jest.advanceTimersByTime(LANDING_MS - 100);
      owner.leave(related);

      jest.advanceTimersByTime(LANDING_MS - 100);
      expect(state(article)).toBe('pinned');

      jest.advanceTimersByTime(100);
      expect(state(article)).toBe('in flow');
      expect(page.top).toBe(640);
    });

    it('goes back twice quickly, to the list as ever', () => {
      const { list, article, related } = relatedOverArticle();

      owner.leave(related);
      jest.advanceTimersByTime(48);
      owner.leave(article);

      expect([state(list), state(article)]).toEqual(['in flow', 'pinned']);
      expect(page.top).toBe(1200);
      expect(reserved()).toBe('');
      settle();
      expect([state(list), state(article)]).toEqual(['in flow', 'pinned']);
      expect(page.top).toBe(1200);
    });

    it('opens the next article over one still landing', () => {
      const { article, related } = relatedOverArticle();
      owner.leave(related);
      const next = articleLayer();

      owner.enter(next);

      expect([article.pinnedTop, shown(article), state(next)]).toEqual([640, false, 'in flow']);
      expect(page.top).toBe(lead);
      expect(reserved()).toBe('');
      settle();
      expect(page.top).toBe(lead);
    });

    it.each([
      ['from the top', (layers: PageLayer[]) => layers.reverse()],
      ['from beneath', (layers: PageLayer[]) => layers],
    ])('closes a whole chain to the list in one task, %s', (_, order) => {
      const { list, article, related } = relatedOverArticle();

      order([article, related]).forEach((layer) => owner.leave(layer));

      expect(state(list)).toBe('in flow');
      expect(page.top).toBe(1200);
      expect(reserved()).toBe('');
    });

    it('takes the place the article was moved to while it landed', () => {
      const { article, related } = relatedOverArticle();
      owner.leave(related);

      article.moveTo(2400);
      settle();

      expect(page.top).toBe(2400);
    });

    it('still undoes a return to the offset left, once the article is in the flow (#2074)', () => {
      const { article, related } = relatedOverArticle();
      owner.leave(related);
      settle();
      expect(state(article)).toBe('in flow');

      page.top = 300;
      jest.advanceTimersByTime(32);

      expect(page.top).toBe(640);
    });

    it('keeps no reservation once the reader is gone', () => {
      const { list, article, related } = relatedOverArticle();
      owner.leave(related);

      [list, article].forEach((layer) => owner.leave(layer));
      TestBed.resetTestingModule();

      expect(reserved()).toBe('');
    });
  });
});
