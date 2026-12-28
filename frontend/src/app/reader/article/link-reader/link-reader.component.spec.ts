import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, Subscription, of } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { NO_EMBED_DETAILS } from '../../../../testing/embed-details-testing';
import {
  MockResizeObserver,
  installMockResizeObserver,
} from '../../../../testing/resize-observer-testing';
import { scrollerOf, trackScrollTop } from '../../../../testing/scroll-testing';
import { A_READER_TOKEN, aLinkCard } from '../../../../testing/entry-testing';
import { ReaderContent } from '../../models';
import { aReaderArticle, aReaderFailure } from '../../../../testing/reader-content-testing';
import { LinkCardDto } from '../../link-card/link-card';
import { ReaderContentService } from '../content/reader-content.service';
import { SignedUrl } from '../../query/link-param';
import { LinkReaderComponent } from './link-reader.component';
import { ArticlePageComponent } from '../article-page/article-page.component';
import { PageLayerDirective } from '../../shell/page-layer.directive';
import { PageScrollOwner } from '../../shell/page-scroll-owner';
import { OpenLinkTitle } from '../../shell/open-link-title';
import {
  longArticleHtml,
  provideArticlePageStubs,
  settleContent,
} from '../../../../testing/article-page-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { ShareButtonComponent } from '../share/share-button.component';
import { RefreshActions } from '../../shell/refresh-actions.service';
import { articleScrollKey } from '../../scroll/list-scroll-memory';
import { linkPageKey } from '../reading/article-page-key';
import {
  ArticleSelection,
  SELECTION_SETTLE_MS,
} from '../selection-share/article-selection.service';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { SummaryAvailabilityService } from '../../../core/summary-availability.service';
import { PageMark } from '../../opened-page-api';
import { ReaderApi } from '../../reader-api';
import { PageArticleSwap } from '../../shell/page-article-swap.service';
import { RelatedArticlesApi } from '../related-articles/related-articles-api';
import { provideNoRelatedTrail } from '../../../../testing/related-articles-testing';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { RelatedArticlesPage } from '../related-articles/related-articles.models';
import {
  quoteOf,
  selectContents,
  selectRange,
} from '../../../../testing/article-selection-testing';

const FIRST_LINK: SignedUrl = { url: 'https://news.test/story', token: A_READER_TOKEN };
const SECOND_LINK: SignedUrl = { url: 'https://news.test/second', token: A_READER_TOKEN };

const linkedPage = aReaderArticle({
  url: 'https://news.test/story',
  title: 'The extracted story',
  siteName: 'News',
  contentHtml: '<p>LINKED PAGE</p>',
});

const linkedPageFailure = aReaderFailure({
  url: 'https://news.test/story',
  detail: 'HTTP 503',
});

function daysAgo(days: number): string {
  return new Date(Date.now() - days * 86_400_000).toISOString();
}

function metaOf(fixture: ComponentFixture<unknown>): string {
  const meta = (fixture.nativeElement as HTMLElement).querySelector('.meta');
  return meta?.textContent?.replace(/\s+/g, ' ').trim() ?? '';
}

/** Link readers in page layers, as the shell stacks them. */
@Component({
  imports: [LinkReaderComponent, PageLayerDirective],
  providers: [PageScrollOwner],
  template: `
    @for (target of targets(); track target.url) {
      <div appPageLayer animate.leave="article-leave">
        <app-link-reader [target]="target" [card]="null" returnsTo="article" />
      </div>
    }
  `,
})
class StackedLinksComponent {
  readonly targets = signal<readonly SignedUrl[]>([]);
}

describe('LinkReaderComponent', () => {
  const saving = signal<{ url: string; mark: PageMark } | null>(null);
  const save = jest.fn();
  const showArticleOf = jest.fn(() => Subscription.EMPTY);
  const discoverFeeds = jest.fn();
  const offline = signal(false);
  let replies: Subject<ReaderContent>;
  let loadTarget: jest.Mock;
  let reloadTarget: jest.Mock;
  let relatedArticles: jest.Mock;

  beforeEach(() => {
    sessionStorage.clear();
    saving.set(null);
    offline.set(false);
    save.mockReset();
    showArticleOf.mockClear();
    discoverFeeds.mockReset();
    installMockResizeObserver();
    replies = new Subject<ReaderContent>();
    loadTarget = jest.fn(() => replies);
    reloadTarget = jest.fn(() => replies);
    relatedArticles = jest.fn(() =>
      of<RelatedArticlesPage>({ entries: [], nextCursor: null, memberCount: 0, story: null }),
    );
    TestBed.configureTestingModule({
      imports: [LinkReaderComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(offline),
        { provide: PageArticleSwap, useValue: { saving, save, showArticleOf } },
        { provide: RefreshActions, useValue: { discoverFeeds } },
        provideAccountIdentity(),
        OpenLinkTitle,
        {
          provide: ReaderContentService,
          useValue: { load: loadTarget, reload: reloadTarget, findKeptSummary: () => null },
        },
        NO_EMBED_DETAILS,
        { provide: RelatedArticlesApi, useValue: { page: relatedArticles } },
        provideNoRelatedTrail(),
        { provide: ReaderApi, useValue: {} },
        ...provideArticlePageStubs(),
      ],
    });
  });

  function mount(
    card: LinkCardDto | null = aLinkCard({ title: 'A shared story', siteName: 'news.test' }),
    returnsTo: 'article' | 'list' = 'article',
  ): ComponentFixture<LinkReaderComponent> {
    const fixture = TestBed.createComponent(LinkReaderComponent);
    fixture.componentRef.setInput('target', FIRST_LINK);
    fixture.componentRef.setInput('card', card);
    fixture.componentRef.setInput('returnsTo', returnsTo);
    fixture.detectChanges();
    return fixture;
  }

  function reply(fixture: ComponentFixture<LinkReaderComponent>, content: ReaderContent): void {
    replies.next(content);
    fixture.detectChanges();
  }

  const elementOf = (fixture: ComponentFixture<LinkReaderComponent>): HTMLElement =>
    fixture.nativeElement as HTMLElement;

  const openOriginalLinks = (fixture: ComponentFixture<LinkReaderComponent>) =>
    Array.from(elementOf(fixture).querySelectorAll<HTMLAnchorElement>('a')).filter((link) =>
      link.textContent?.includes('Open original'),
    );

  it('shows the card while the page loads', () => {
    const element = elementOf(mount());

    expect(element.querySelector('h1')!.textContent).toContain('A shared story');
    expect(element.querySelector('.meta')!.textContent).toContain('news.test');
    expect(element.querySelector('.article-placeholder')).not.toBeNull();
    expect(element.querySelector('app-loading-overlay.shown')).toBeNull();
    expect(element.querySelector('article')!.getAttribute('aria-busy')).toBe('true');
  });

  describe('the summary link (#2894)', () => {
    beforeEach(() =>
      TestBed.overrideProvider(SummaryAvailabilityService, {
        useValue: {
          summaries: signal({ available: true, model: 'Mistral Small' }).asReadonly(),
          apply: jest.fn(),
        },
      }),
    );

    it('puts the summary link on its own row under the byline', () => {
      const fixture = mount(null);
      reply(fixture, { ...linkedPage, contentHtml: longArticleHtml(250) });

      const row = elementOf(fixture).querySelector('.summary-row')!;
      const byline = elementOf(fixture).querySelector('.meta')!;
      expect(row.querySelector('app-summary-link .summary-link')).not.toBeNull();
      expect(byline.compareDocumentPosition(row) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('leaves no empty row while no summary can be asked for', () => {
      const fixture = mount(null);
      reply(fixture, { ...linkedPage, contentHtml: longArticleHtml(150) });

      expect(elementOf(fixture).querySelector('.summary-row')).toBeNull();
    });
  });

  it('shares the opened link', () => {
    const fixture = mount(aLinkCard({ url: 'https://news.test/story' }));

    const share = fixture.debugElement.query(By.directive(ShareButtonComponent))
      .componentInstance as ShareButtonComponent;
    expect(share.url()).toBe('https://news.test/story');
  });

  const findFeeds = (fixture: ComponentFixture<LinkReaderComponent>): void =>
    elementOf(fixture)
      .querySelector<HTMLButtonElement>('.nav button[aria-label="Find feeds"]')!
      .click();

  it('finds feeds for the linked page', () => {
    const fixture = mount();

    findFeeds(fixture);

    expect(discoverFeeds).toHaveBeenCalledWith(FIRST_LINK.url);
  });

  it('still finds feeds when the page could not be loaded', () => {
    const fixture = mount();
    reply(fixture, linkedPageFailure);

    findFeeds(fixture);

    expect(discoverFeeds).toHaveBeenCalledWith(FIRST_LINK.url);
  });

  it('renders the extracted page', async () => {
    const fixture = mount(null);

    reply(fixture, linkedPage);
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();

    const element = elementOf(fixture);
    expect(element.querySelector('.content')!.textContent).toContain('LINKED PAGE');
    expect(element.querySelector('h1')!.textContent).toContain('The extracted story');
    expect(element.querySelector('article')!.getAttribute('aria-busy')).toBeNull();
    expect(element.querySelector('app-loading-overlay.shown')).toBeNull();
  });

  it('offers the original with the card image when the page cannot be read', () => {
    const fixture = mount(aLinkCard({ imageUrl: 'https://news.test/hero.jpg' }));

    reply(fixture, linkedPageFailure);

    const element = elementOf(fixture);
    expect(element.querySelector('app-warning-box.reader-fallback')!.textContent).toContain(
      'This page could not be read here.',
    );
    const links = openOriginalLinks(fixture);
    expect(links.length).toBeGreaterThan(0);
    for (const link of links) {
      expect(link.getAttribute('href')).toBe('https://news.test/story');
      expect(link.getAttribute('target')).toBe('_blank');
    }
    expect(element.querySelector('a.open-original')).not.toBeNull();
    expect(element.querySelector<HTMLImageElement>('.lead-image')!.getAttribute('src')).toBe(
      'https://news.test/hero.jpg',
    );
    expect(element.querySelector('.reader-error pre')!.textContent).toContain('HTTP 503');
  });

  it('shows the failure without an image when the request itself fails', () => {
    const fixture = mount(aLinkCard({ imageUrl: null }));

    replies.error(new HttpErrorResponse({ status: 404, statusText: 'Not Found' }));
    fixture.detectChanges();

    const element = elementOf(fixture);
    expect(element.querySelector('app-warning-box.reader-fallback')).not.toBeNull();
    expect(element.querySelector('.lead-image')).toBeNull();
    expect(element.querySelector('.reader-error pre')!.textContent).toContain('404');
    expect(element.querySelector('a.open-original')!.getAttribute('href')).toBe(
      'https://news.test/story',
    );
  });

  it('has no original to offer for an unlisted card whose request fails', () => {
    const fixture = mount(null);

    replies.error(new HttpErrorResponse({ status: 404, statusText: 'Not Found' }));
    fixture.detectChanges();

    expect(elementOf(fixture).querySelector('app-warning-box.reader-fallback')).not.toBeNull();
    expect(openOriginalLinks(fixture)).toEqual([]);
  });

  it('closes from the back button, labelled for the article it returns to', () => {
    const fixture = mount(aLinkCard(), 'article');
    const closes = jest.fn();
    fixture.componentInstance.back.subscribe(closes);
    const back = elementOf(fixture).querySelector<HTMLButtonElement>('button.close')!;

    back.click();

    expect(closes).toHaveBeenCalledTimes(1);
    expect(back.getAttribute('aria-label')).toBe('Back to article');
  });

  it('labels the back button for the list when it returns there', () => {
    const fixture = mount(aLinkCard(), 'list');

    expect(elementOf(fixture).querySelector('button.close')!.getAttribute('aria-label')).toBe(
      'Back to list',
    );
  });

  it('loads its link, and the next one when that changes', () => {
    const fixture = mount();
    expect(loadTarget).toHaveBeenCalledWith(FIRST_LINK);

    fixture.componentRef.setInput('target', SECOND_LINK);
    fixture.detectChanges();

    expect(loadTarget).toHaveBeenLastCalledWith(SECOND_LINK);
  });

  describe('several at once (#2969)', () => {
    const THIRD_LINK: SignedUrl = { url: 'https://news.test/third', token: A_READER_TOKEN };
    const secondPage = aReaderArticle({
      url: SECOND_LINK.url,
      title: 'The second story',
      contentHtml: '<p>SECOND PAGE</p>',
    });
    const pages = new Map<string, ReaderContent>([
      [FIRST_LINK.url, linkedPage],
      [SECOND_LINK.url, secondPage],
      [THIRD_LINK.url, { ...linkedPage, url: THIRD_LINK.url }],
    ]);

    function stack(...targets: SignedUrl[]): ComponentFixture<StackedLinksComponent> {
      loadTarget.mockImplementation((target: SignedUrl) => of(pages.get(target.url)!));
      const fixture = TestBed.createComponent(StackedLinksComponent);
      restack(fixture, ...targets);
      return fixture;
    }

    function restack(
      fixture: ComponentFixture<StackedLinksComponent>,
      ...targets: SignedUrl[]
    ): void {
      fixture.componentInstance.targets.set(targets);
      fixture.detectChanges();
    }

    const tabTitle = () => TestBed.inject(OpenLinkTitle).title();

    it('two link readers each keep their own page', () => {
      const fixture = stack(FIRST_LINK, SECOND_LINK);

      const [first, second] = (fixture.nativeElement as HTMLElement).querySelectorAll(
        'app-link-reader',
      );
      expect(first.querySelector('h1')!.textContent).toContain('The extracted story');
      expect(first.querySelector('.content')!.textContent).toContain('LINKED PAGE');
      expect(second.querySelector('h1')!.textContent).toContain('The second story');
      expect(second.querySelector('.content')!.textContent).toContain('SECOND PAGE');
    });

    it('leaves the tab to the link above once covered, and takes it back as that one leaves', () => {
      const fixture = stack(FIRST_LINK);
      expect(tabTitle()).toBe('The extracted story');

      restack(fixture, FIRST_LINK, SECOND_LINK);
      expect(tabTitle()).toBe('The second story');

      restack(fixture, FIRST_LINK);
      expect(tabTitle()).toBe('The extracted story');
    });

    it('leaves the tab unnamed as the only link leaves', () => {
      const fixture = stack(FIRST_LINK);

      restack(fixture);

      expect(tabTitle()).toBe('');
    });

    it('keeps the title of the link above when covered or closed, even one that reads the same', () => {
      const fixture = stack(FIRST_LINK);

      restack(fixture, FIRST_LINK, THIRD_LINK);
      expect(tabTitle()).toBe('The extracted story');

      restack(fixture, THIRD_LINK);
      expect(tabTitle()).toBe('The extracted story');
    });
  });

  it('names the channel and the age of an opened video', () => {
    const fixture = mount(null);

    reply(fixture, { ...linkedPage, siteName: 'Spice Eats', publishedAt: daysAgo(400) });

    expect(metaOf(fixture)).toMatch(/^Spice Eats · 400 days ago/);
  });

  it('leads the byline with the host of a page that names no site (#3196)', () => {
    const fixture = mount(null);

    reply(fixture, { ...linkedPage, siteName: null, publishedAt: daysAgo(21) });

    expect(metaOf(fixture)).toMatch(/^news\.test · 21 days ago/);
  });

  it('shows no age for a page without a date', () => {
    const fixture = mount(null);

    reply(fixture, linkedPage);

    expect(metaOf(fixture)).toMatch(/^News · Open original/);
  });

  it('reloads the open link from the toolbar', () => {
    const fixture = mount();
    reply(fixture, linkedPage);

    elementOf(fixture)
      .querySelector<HTMLButtonElement>('.nav button[aria-label="Reload article"]')!
      .click();

    expect(reloadTarget).toHaveBeenCalledWith(FIRST_LINK);
  });

  it('offers the reload after a failed load, and reloads the link from it', () => {
    const fixture = mount();
    expect(elementOf(fixture).querySelector('.nav button[aria-label="Reload article"]')).toBeNull();
    reply(fixture, linkedPageFailure);

    elementOf(fixture)
      .querySelector<HTMLButtonElement>('.nav button[aria-label="Reload article"]')!
      .click();

    expect(reloadTarget).toHaveBeenCalledWith(FIRST_LINK);
  });

  it('retries a failed page from its failure note', () => {
    const fixture = mount();
    reply(fixture, linkedPageFailure);
    reloadTarget.mockClear();

    elementOf(fixture)
      .querySelector<HTMLButtonElement>('app-warning-box.reader-fallback button.note-link')!
      .click();

    expect(reloadTarget).toHaveBeenCalledWith(FIRST_LINK);
  });

  describe('saving the page (#3000)', () => {
    const button = (fixture: ComponentFixture<LinkReaderComponent>, label: string) =>
      elementOf(fixture).querySelector<HTMLButtonElement>(`.nav button[aria-label="${label}"]`)!;

    it.each([
      ['Keep', 'kept'],
      ['Favorite', 'favorite'],
    ])('%s saves it with that mark', (label, mark) => {
      const fixture = mount();
      expect(button(fixture, label).disabled).toBe(true);
      reply(fixture, linkedPage);

      button(fixture, label).click();

      expect(save).toHaveBeenCalledWith(FIRST_LINK, mark);
    });

    it('orders each pair as the article view does', () => {
      const fixture = mount();
      reply(fixture, linkedPage);
      const marks = (region: string) =>
        [...elementOf(fixture).querySelectorAll(`${region} button.flag-toggle`)].map((each) =>
          each.getAttribute('aria-label'),
        );

      expect(marks('.nav')).toEqual(['Keep', 'Favorite']);
      expect(marks('.corner-actions')).toEqual(['Favorite', 'Keep']);
    });

    it('puts Find feeds before Keep and Favorite in the toolbar', () => {
      const fixture = mount();
      reply(fixture, linkedPage);
      const labels = [...elementOf(fixture).querySelectorAll('.nav button')].map((each) =>
        each.getAttribute('aria-label'),
      );

      expect(labels.slice(-3)).toEqual(['Find feeds', 'Keep', 'Favorite']);
    });

    it('gives every toolbar button a tooltip with its spoken name (#3310)', () => {
      const fixture = mount();
      reply(fixture, linkedPage);
      const buttons = [...elementOf(fixture).querySelectorAll('.nav button')];

      expect(buttons.map((button) => button.getAttribute('title'))).toEqual(
        buttons.map((button) => button.getAttribute('aria-label')),
      );
    });

    it('saves it from the corner too', () => {
      const fixture = mount();
      reply(fixture, linkedPage);

      for (const label of ['Keep', 'Favorite']) {
        elementOf(fixture)
          .querySelector<HTMLButtonElement>(`.corner-actions button[aria-label="${label}"]`)!
          .click();
      }

      expect(save.mock.calls).toEqual([
        [FIRST_LINK, 'kept'],
        [FIRST_LINK, 'favorite'],
      ]);
    });

    it('offers neither while one is being saved, offline, or without a readable page', () => {
      const fixture = mount();
      reply(fixture, linkedPage);
      const disabled = () =>
        [button(fixture, 'Keep'), button(fixture, 'Favorite')].map((each) => each.disabled);
      expect(disabled()).toEqual([false, false]);

      saving.set({ url: FIRST_LINK.url, mark: 'kept' });
      fixture.detectChanges();
      expect(disabled()).toEqual([true, true]);

      saving.set(null);
      offline.set(true);
      fixture.detectChanges();
      expect(disabled()).toEqual([true, true]);

      const failed = mount();
      offline.set(false);
      reply(failed, linkedPageFailure);
      expect(button(failed, 'Keep').disabled).toBe(true);
    });

    it('lays the loading overlay over the page while it is saved, its text still there (#3007)', () => {
      const fixture = mount();
      reply(fixture, linkedPage);
      const isOverlaid = () => {
        fixture.detectChanges();
        return elementOf(fixture).querySelector('app-loading-overlay')!.matches('.shown');
      };
      expect(isOverlaid()).toBe(false);

      saving.set({ url: FIRST_LINK.url, mark: 'kept' });
      expect(isOverlaid()).toBe(true);
      expect(elementOf(fixture).querySelector('.content')).not.toBeNull();

      saving.set({ url: SECOND_LINK.url, mark: 'kept' });
      expect(isOverlaid()).toBe(false);

      saving.set(null);
      expect(isOverlaid()).toBe(false);
    });

    it('asks for the article of each link it shows, not offline', () => {
      const fixture = mount();
      expect(showArticleOf).toHaveBeenLastCalledWith(FIRST_LINK);

      fixture.componentRef.setInput('target', { ...FIRST_LINK });
      fixture.detectChanges();
      expect(showArticleOf).toHaveBeenCalledTimes(1);

      fixture.componentRef.setInput('target', SECOND_LINK);
      fixture.detectChanges();
      expect(showArticleOf).toHaveBeenLastCalledWith(SECOND_LINK);

      showArticleOf.mockClear();
      offline.set(true);
      mount();
      expect(showArticleOf).not.toHaveBeenCalled();
    });
  });

  it('carries none of the entry reader chrome', () => {
    const fixture = mount();
    reply(fixture, linkedPage);

    const element = elementOf(fixture);
    expect(element.querySelector('app-link-cards')).toBeNull();
    expect(element.querySelector('app-entry-comments')).toBeNull();
    expect(element.querySelector('app-entry-actions')).toBeNull();
  });

  describe('reading aids', () => {
    const longPage = aReaderArticle({
      url: 'https://news.test/story',
      title: 'The extracted story',
      siteName: 'News',
      contentHtml: longArticleHtml(),
    });

    it('shares the link from the corner disc too', () => {
      const fixture = mount(aLinkCard({ url: 'https://news.test/story' }));

      const corner = fixture.debugElement
        .queryAll(By.directive(ShareButtonComponent))
        .find((share) => share.nativeElement.closest('.corner-actions'));
      expect(corner).toBeDefined();
      expect((corner!.componentInstance as ShareButtonComponent).url()).toBe(
        'https://news.test/story',
      );
    });

    it('lists the page headings in a table of contents', async () => {
      const fixture = mount(null);
      reply(
        fixture,
        aReaderArticle({
          url: 'https://news.test/story',
          contentHtml: '<h2>Alpha</h2><p>a</p><h2>Beta</h2><p>b</p><h3>Gamma</h3>',
        }),
      );
      await settleContent(fixture);

      const element = elementOf(fixture);
      const toggle = element.querySelector('.reader-panel__toggle') as HTMLButtonElement;
      expect(toggle).not.toBeNull();
      toggle.click();
      fixture.detectChanges();
      const items = [...element.querySelectorAll('.toc-list button')].map((button) =>
        button.textContent?.trim(),
      );
      expect(items).toEqual(['Alpha', 'Beta', 'Gamma']);
    });

    it('estimates the reading time after the site name', () => {
      const fixture = mount(aLinkCard({ siteName: 'news.test' }));
      reply(fixture, longPage);

      const meta = elementOf(fixture).querySelector('.meta')!.textContent!;
      expect(meta).toContain('≈ 3 min');
      expect(meta.indexOf('news.test')).toBeLessThan(meta.indexOf('≈ 3 min'));
    });

    it('reopens the page where it was left', async () => {
      sessionStorage.setItem(articleScrollKey(linkPageKey(FIRST_LINK.url)), '900');
      const fixture = mount();
      const scroller = scrollerOf(fixture);
      const scroll = trackScrollTop(scroller);

      reply(fixture, longPage);
      await settleContent(fixture);

      expect(scroll.top).toBe(900);
    });
  });

  describe('selecting text to quote', () => {
    beforeEach(() => jest.useFakeTimers());

    afterEach(() => {
      document.getSelection()?.removeAllRanges();
      jest.useRealTimers();
    });

    function select(node: Node, text: string): void {
      const range = document.createRange();
      range.setStart(node, 0);
      range.setEnd(node, text.length);
      selectRange(range);
    }

    function collapse(): void {
      document.getSelection()!.removeAllRanges();
      document.dispatchEvent(new Event('selectionchange'));
      jest.advanceTimersByTime(SELECTION_SETTLE_MS);
    }

    it('quotes words selected in the page body', () => {
      const fixture = mount(null);
      reply(fixture, { ...linkedPage, contentHtml: '<p>Linked page words here</p>' });
      document.body.append(elementOf(fixture));
      const words = elementOf(fixture).querySelector('.content p')!.firstChild!;

      select(words, 'Linked page words');

      expect(quoteOf(fixture)?.text).toBe('Linked page words');
      elementOf(fixture).remove();
    });

    it('quotes words selected in the page title (#3076)', () => {
      const fixture = mount(null);
      reply(fixture, { ...linkedPage, contentHtml: '<p>Linked page words here</p>' });
      document.body.append(elementOf(fixture));
      const title = elementOf(fixture).querySelector('h1')!;

      select(title.firstChild!, title.textContent!);

      expect(quoteOf(fixture)?.text).toBe(title.textContent!.trim());
      elementOf(fixture).remove();
    });

    it('does not quote the byline', () => {
      const fixture = mount(null);
      reply(fixture, { ...linkedPage, contentHtml: '<p>Linked page words here</p>' });
      document.body.append(elementOf(fixture));
      selectContents(elementOf(fixture).querySelector('.meta')!);

      expect(quoteOf(fixture)).toBeNull();
      elementOf(fixture).remove();
    });

    it('remembers the quote while the same link is opened again', () => {
      const fixture = mount(null);
      reply(fixture, { ...linkedPage, contentHtml: '<p>Linked page words here</p>' });
      document.body.append(elementOf(fixture));
      select(elementOf(fixture).querySelector('.content p')!.firstChild!, 'Linked page words');
      collapse();

      fixture.componentRef.setInput('target', { ...FIRST_LINK });
      fixture.detectChanges();

      const selection = fixture.debugElement
        .query(By.directive(ArticlePageComponent))
        .injector.get(ArticleSelection);
      expect(selection.remembered()?.text).toBe('Linked page words');
      elementOf(fixture).remove();
    });

    it('does not quote words selected outside the page body', () => {
      const fixture = mount(aLinkCard({ siteName: 'News is the name' }));
      reply(fixture, { ...linkedPage, siteName: '' });
      document.body.append(elementOf(fixture));

      const barTitle = elementOf(fixture).querySelector('.bar-title')!;

      select(barTitle.firstChild!, barTitle.textContent!);

      expect(quoteOf(fixture)).toBeNull();
      elementOf(fixture).remove();
    });
  });

  describe('related story articles (#2919)', () => {
    beforeEach(() =>
      relatedArticles.mockReturnValue(
        of<RelatedArticlesPage>({ entries: [], nextCursor: null, memberCount: 2, story: null }),
      ),
    );

    it('asks for the open link’s related articles', () => {
      mount(aLinkCard({ url: 'https://news.test/story' }));

      expect(relatedArticles).toHaveBeenCalledWith(
        { kind: 'link', url: 'https://news.test/story' },
        null,
        1,
      );
    });

    it('asks for nothing while Trending is off', () => {
      TestBed.overrideProvider(PreferencesService, {
        useValue: { trendingEnabled: signal(false), articleLinkMenu: signal(false) },
      });

      mount(aLinkCard({ url: 'https://news.test/story' }));

      expect(relatedArticles).not.toHaveBeenCalled();
    });

    it('renders the section in the footer and links it from the meta line', () => {
      const fixture = mount();
      reply(fixture, linkedPage);

      const element = elementOf(fixture);
      const toggle = element.querySelector('article app-related-articles .related-toggle')!;
      expect(toggle.textContent).toContain('Related articles · 2');
      expect(element.querySelector('.meta a.related-link')!.textContent).toContain(
        'Related articles (2)',
      );
    });

    it('re-measures where the reading scope ends as the section grows (#2965)', () => {
      const fixture = mount();
      reply(fixture, linkedPage);

      const section = elementOf(fixture).querySelector('article app-related-articles')!;
      expect(MockResizeObserver.instances.some((observer) => observer.targets.has(section))).toBe(
        true,
      );
    });
  });
});
