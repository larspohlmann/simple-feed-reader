import { signal } from '@angular/core';
import { Subject } from 'rxjs';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ActionSheet } from '../../../shared/action-sheet/action-sheet.service';
import { ToastService } from '../../../shared/toast/toast.service';
import { LayoutService } from '../../layout.service';
import { SocialAccountRefDto } from '../../social-feed';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { SentPost } from '../../social/composer/composed-post';
import { ArticlePostActions } from '../post-actions/article-post-actions.service';
import { SHARE_RECORDER } from '../share/share-recorder';
import { SearchNavigation } from '../../query/search-navigation.service';
import { ArticleSelection } from './article-selection.service';
import { SelectedQuote } from './selected-quote';
import { SelectionOffer } from './selection-offer';
import { SelectionSearch } from './selection-search';
import { SelectionShareComponent } from './selection-share.component';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

const QUOTE: SelectedQuote = { text: 'One two three', words: 3, anchorable: true };
const FOUR_WORDS: SelectedQuote = { text: 'a b c d', words: 4, anchorable: true };
const ONLY: SelectionSearch = { words: 'only', query: 'only ' };
const A_B_C_D: SelectionSearch = { words: 'a b c d', query: '"a b c d"' };
const ELEVEN_WORDS: SelectedQuote = {
  text: 'one two three four five six seven eight nine ten eleven',
  words: 11,
  anchorable: true,
};

describe('SelectionShareComponent', () => {
  const postActions = { postLink: jest.fn() };
  const recorder = { record: jest.fn() };
  const searchNavigation = { searchFromArticle: jest.fn() };
  let sent: Subject<SentPost>;
  const selection = {
    quote: signal<SelectedQuote | null>(null),
    remembered: signal<SelectedQuote | null>(null),
    offer: signal<SelectionOffer | null>(null),
    rememberedOffer: signal<SelectionOffer | null>(null),
    range: signal<Range | null>(null),
    releasePageSelection: jest.fn(),
  };
  const bluesky: SocialAccountRefDto = {
    id: 1,
    network: 'bluesky',
    handle: 'me.bsky.social',
    status: 'connected',
    serviceUrl: 'https://example.test',
  };
  const mastodon: SocialAccountRefDto = {
    id: 2,
    network: 'mastodon',
    handle: '@me@mastodon.social',
    status: 'connected',
    serviceUrl: 'https://example.test',
  };
  const accounts = signal<SocialAccountRefDto[]>([]);
  const coarse = signal(false);
  let lastLineTop: number;
  let fixture: ComponentFixture<SelectionShareComponent>;

  const element = () => fixture.nativeElement as HTMLElement;

  const lastLine = (): DOMRect =>
    ({
      left: 100,
      top: lastLineTop,
      bottom: lastLineTop + 20,
      right: 300,
      width: 200,
      height: 20,
    }) as DOMRect;
  const range = { getClientRects: () => ({ length: 1, item: lastLine }) } as unknown as Range;

  function mount(onCoarsePointer: boolean): void {
    coarse.set(onCoarsePointer);
    fixture = TestBed.createComponent(SelectionShareComponent);
    fixture.componentRef.setInput('url', 'https://example.com/a?utm_source=rss');
    fixture.componentRef.setInput('title', 'First');
    fixture.detectChanges();
  }

  function select(top = 180): void {
    selectWords(QUOTE, null, top);
  }

  function selectWords(
    quote: SelectedQuote | null,
    search: SelectionSearch | null,
    top = 180,
  ): void {
    const offer = quote || search ? { quote, search } : null;
    lastLineTop = top;
    selection.quote.set(quote);
    selection.remembered.set(quote);
    selection.offer.set(offer);
    selection.rememberedOffer.set(offer);
    selection.range.set(range);
    fixture.detectChanges();
  }

  const searchButton = (container: ParentNode) =>
    container.querySelector<HTMLButtonElement>('button.search');

  beforeEach(() => {
    sent = new Subject<SentPost>();
    postActions.postLink.mockReset();
    postActions.postLink.mockImplementation(() => sent.asObservable());
    recorder.record.mockReset();
    selection.releasePageSelection.mockReset();
    searchNavigation.searchFromArticle.mockReset();
    selection.quote.set(null);
    selection.remembered.set(null);
    selection.offer.set(null);
    selection.rememberedOffer.set(null);
    selection.range.set(null);
    accounts.set([bluesky, mastodon]);
    TestBed.configureTestingModule({
      imports: [SelectionShareComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(),
        { provide: ArticleSelection, useValue: selection },
        { provide: ArticlePostActions, useValue: postActions },
        { provide: SHARE_RECORDER, useValue: recorder },
        { provide: SearchNavigation, useValue: searchNavigation },
        { provide: SubscriptionsStore, useValue: { socialAccounts: accounts } },
        { provide: LayoutService, useValue: { isCoarse: coarse } },
        { provide: ActionSheet, useValue: { open: jest.fn() } },
        { provide: ToastService, useValue: { show: jest.fn() } },
      ],
    });
  });

  afterEach(() => fixture.destroy());

  describe('on a fine pointer', () => {
    beforeEach(() => mount(false));

    const bubble = () => document.querySelector<HTMLElement>('.selection-bubble');

    it('shows nothing without a quote or a search term', () => {
      selectWords(null, null);

      expect(bubble()).toBeNull();
    });

    it('opens for one word with the search button and its label, and searches on a click', () => {
      selectWords(null, ONLY);

      expect(bubble()!.querySelector('.search-label')?.textContent?.trim()).toBe(
        'Search for "only"',
      );
      searchButton(bubble()!)!.click();

      expect(searchNavigation.searchFromArticle).toHaveBeenCalledWith('only ');
      expect(selection.releasePageSelection).not.toHaveBeenCalled();
    });

    it('offers a quote per connected network and the share menu', () => {
      accounts.set([bluesky]);
      select();

      expect(bubble()!.querySelector('[aria-label="Quote on Bluesky"]')).not.toBeNull();
      expect(bubble()!.querySelector('[aria-label="Quote on Mastodon"]')).toBeNull();
      expect(bubble()!.querySelector('[aria-label="Share"]')).not.toBeNull();
    });

    it('opens the composer on the quote with the plain page link', () => {
      select();

      bubble()!.querySelector<HTMLButtonElement>('[aria-label="Quote on Bluesky"]')!.click();

      expect(postActions.postLink).toHaveBeenCalledWith('bluesky', {
        url: 'https://example.com/a',
        title: 'First',
        quote: 'One two three',
      });
    });

    it('records a share once the quote post is sent', () => {
      select();
      bubble()!.querySelector<HTMLButtonElement>('[aria-label="Quote on Bluesky"]')!.click();
      expect(recorder.record).not.toHaveBeenCalled();

      sent.next({} as SentPost);

      expect(recorder.record).toHaveBeenCalledTimes(1);
    });

    it('keeps the selection when pressed', () => {
      select();
      const press = new MouseEvent('mousedown', { bubbles: true, cancelable: true });

      bubble()!.querySelector('button')!.dispatchEvent(press);

      expect(press.defaultPrevented).toBe(true);
    });

    it('closes when the selection scrolls out of view', () => {
      select(-100);

      expect(bubble()).toBeNull();
    });

    it('closes when a scroll takes the selection out of view', async () => {
      select();
      lastLineTop = -100;

      document.dispatchEvent(new Event('scroll'));
      await new Promise(requestAnimationFrame);
      fixture.detectChanges();

      expect(bubble()).toBeNull();
    });

    it('stays away from an article without an address', () => {
      fixture.componentRef.setInput('url', null);

      select();

      expect(bubble()).toBeNull();
    });

    it('closes when the selection ends', () => {
      select();
      selection.quote.set(null);
      selection.offer.set(null);
      selection.range.set(null);
      fixture.detectChanges();

      expect(bubble()).toBeNull();
    });

    it('docks no bar, the bubble owns the selection', () => {
      select();

      expect(element().querySelector('.selection-bar')).toBeNull();
    });
  });

  describe('on a fine pointer, quoting from the bubble', () => {
    beforeEach(() => mount(false));

    it('wears no touch class and keeps the small share glyph', () => {
      select();

      const bubble = document.querySelector('.selection-bubble')!;
      const glyph = bubble.querySelector<HTMLElement>('[aria-label="Share"] app-icon')!;
      expect(bubble.classList).not.toContain('touch');
      expect(glyph.style.fontSize).toBe('var(--icon-sm)');
    });

    it('keeps the page selection highlighted', () => {
      select();

      document.querySelector<HTMLButtonElement>('[aria-label="Quote on Mastodon"]')!.click();

      expect(selection.releasePageSelection).not.toHaveBeenCalled();
    });
  });

  describe('on a coarse pointer', () => {
    beforeEach(() => mount(true));

    it('stays away without a selection', () => {
      expect(element().querySelector('.selection-bar')).toBeNull();
    });

    it('docks with the word count, a quote per network and the share button past ten words', () => {
      selectWords(ELEVEN_WORDS, null);

      const bar = element().querySelector('.selection-bar')!;
      expect(bar.querySelector('.count')?.textContent?.trim()).toBe('11 words selected');
      expect(searchButton(bar)).toBeNull();
      expect(bar.querySelectorAll('[aria-label^="Quote on"]')).toHaveLength(2);
      expect(bar.querySelector('[aria-label="Share"]')).not.toBeNull();
    });

    it('leads with the phrase search, then a divider, the quotes and share, for four words', () => {
      selectWords(FOUR_WORDS, A_B_C_D);

      const bar = element().querySelector('.selection-bar')!;
      const toolbar = bar.querySelector('[role="toolbar"]')!;
      const first = toolbar.firstElementChild!;
      expect(first.getAttribute('aria-label')).toBe('Search for "a b c d"');
      expect(first.getAttribute('title')).toBe('Search for "a b c d"');
      expect(first.nextElementSibling!.classList).toContain('divider');
      expect(toolbar.querySelectorAll('[aria-label^="Quote on"]')).toHaveLength(2);
      expect(toolbar.querySelector('[aria-label="Share"]')).not.toBeNull();
      expect(bar.querySelector('.count')).toBeNull();
      expect(bar.querySelector('.search-label')).toBeNull();
    });

    it('holds only the search and its label for one word', () => {
      selectWords(null, ONLY);

      const bar = element().querySelector('.selection-bar')!;
      expect(searchButton(bar)).not.toBeNull();
      expect(bar.querySelector('.search-label')?.textContent?.trim()).toBe('Search for "only"');
      expect(bar.querySelectorAll('[aria-label^="Quote on"]')).toHaveLength(0);
      expect(bar.querySelector('[aria-label="Share"]')).toBeNull();
      expect(bar.querySelector('.divider')).toBeNull();
      expect(bar.querySelector('.count')).toBeNull();
      expect(bar.querySelector('[role="toolbar"]')!.getAttribute('aria-label')).toBe(
        'Search for "only"',
      );
      expect(searchButton(bar)!.querySelector('.search-label')?.textContent?.trim()).toBe(
        'Search for "only"',
      );
      expect(searchButton(bar)!.hasAttribute('aria-label')).toBe(false);
    });

    it('searches the word and collapses the page selection on a tap', () => {
      selectWords(null, ONLY);

      searchButton(element())!.click();

      expect(searchNavigation.searchFromArticle).toHaveBeenCalledWith('only ');
      expect(selection.releasePageSelection).toHaveBeenCalledTimes(1);
    });

    it('stays for one word while a press on it lasts, and searches the remembered word', () => {
      selectWords(null, ONLY);
      const bar = element().querySelector('.selection-bar')!;
      bar.dispatchEvent(new Event('pointerdown', { bubbles: true }));
      selection.offer.set(null);
      fixture.detectChanges();

      expect(element().querySelector('.selection-bar')).not.toBeNull();
      searchButton(element())!.click();

      expect(searchNavigation.searchFromArticle).toHaveBeenCalledWith('only ');
    });

    it('wears the touch class and a share glyph a size up, for tap-sized buttons', () => {
      select();

      const bar = element().querySelector('.selection-bar')!;
      const glyph = bar.querySelector<HTMLElement>('[aria-label="Share"] app-icon')!;
      expect(bar.classList).toContain('touch');
      expect(glyph.style.fontSize).toBe('var(--icon-md)');
    });

    it('raises no bubble, the phone callout owns that spot', () => {
      select();

      expect(document.querySelector('.selection-bubble')).toBeNull();
    });

    it('stays away for an entry without a link', () => {
      fixture.componentRef.setInput('url', null);
      select();

      expect(element().querySelector('.selection-bar')).toBeNull();
    });

    it('stays while a press on it lasts, though the press has collapsed the selection', async () => {
      select();
      const bar = element().querySelector('.selection-bar')!;
      bar.dispatchEvent(new Event('pointerdown', { bubbles: true }));
      selection.quote.set(null);
      selection.offer.set(null);
      fixture.detectChanges();

      expect(element().querySelector('.selection-bar')).not.toBeNull();

      bar.dispatchEvent(new Event('pointerup', { bubbles: true }));
      fixture.detectChanges();
      expect(element().querySelector('.selection-bar')).not.toBeNull();

      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
      expect(element().querySelector('.selection-bar')).toBeNull();
    });

    it('leaves once a cancelled press ends', async () => {
      select();
      const bar = element().querySelector('.selection-bar')!;
      bar.dispatchEvent(new Event('pointerdown', { bubbles: true }));
      selection.quote.set(null);
      selection.offer.set(null);
      bar.dispatchEvent(new Event('pointercancel', { bubbles: true }));

      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
      expect(element().querySelector('.selection-bar')).toBeNull();
    });

    it('quotes the remembered selection when the tap has collapsed it', () => {
      select();
      const mastodon = element().querySelector<HTMLButtonElement>(
        '[aria-label="Quote on Mastodon"]',
      )!;
      selection.quote.set(null);
      selection.offer.set(null);

      mastodon.click();

      expect(postActions.postLink).toHaveBeenCalledWith('mastodon', {
        url: 'https://example.com/a',
        title: 'First',
        quote: 'One two three',
      });
    });

    it('collapses the page selection when a network tap opens the composer, which still gets the quote', () => {
      select();
      selection.releasePageSelection.mockImplementation(() => selection.remembered.set(null));

      element().querySelector<HTMLButtonElement>('[aria-label="Quote on Mastodon"]')!.click();

      expect(selection.releasePageSelection).toHaveBeenCalledTimes(1);
      expect(postActions.postLink).toHaveBeenCalledWith('mastodon', {
        url: 'https://example.com/a',
        title: 'First',
        quote: 'One two three',
      });
    });
  });
});
