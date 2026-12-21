import { Component, Injectable, signal } from '@angular/core';
import { ConnectivityService } from '../../../offline/connectivity.service';
import { OfflineMode } from '../../../offline/offline-settings.service';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { NEVER } from 'rxjs';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { UrlOpener } from '../../shell/url-opener.service';
import { ArticleLinkMenu } from '../link-menu/article-link-menu.service';
import { LinkRegionDirective } from '../link-menu/link-region.directive';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { installMockResizeObserver } from '../../../../testing/resize-observer-testing';
import { NO_EMBED_DETAILS } from '../../../../testing/embed-details-testing';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { provideArticlePageStubs } from '../../../../testing/article-page-testing';
import { ReaderContentService } from '../content/reader-content.service';
import {
  aMastodonAccount,
  provideSocialAccounts,
} from '../../../../testing/social-accounts-testing';
import { StubArticlePageSource } from '../../../../testing/article-page-source-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { ReadingWidthService } from '../../../core/preferences/reading-width.service';
import { SharingService } from '../../../core/preferences/sharing.service';
import { ArticlePageSlotDirective } from './article-page-slot.directive';
import { ArticlePageComponent } from './article-page.component';
import { spyOnSpringJump, stubCssEscape } from '../../../../testing/scroll-testing';
import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { noAutoplayRegion, provideArticlePage } from './provide-article-page';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { ListAutoplayService } from '../../../core/preferences/list-autoplay.service';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import { AutoplayPlayer } from '../../media/autoplay/autoplay-player';
import {
  MockIntersectionObserver,
  installMockIntersectionObserver,
  restoreIntersectionObserver,
} from '../../../../testing/intersection-observer-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

@Injectable()
class StubPageSource extends StubArticlePageSource {
  constructor() {
    super({
      url: 'https://news.test/a',
      title: 'The page title',
      shareTitle: 'The share title',
      nameplate: 'news.test',
      body: {
        html: '<h2 id="one">One</h2><p>Body words</p>',
        pageUrl: 'https://news.test/a',
        network: null,
      },
      canRefresh: true,
    });
  }
}

const STUB_PAGE_PROVIDERS = [
  StubPageSource,
  provideArticlePage({ source: StubPageSource, autoplayRegion: noAutoplayRegion }),
];

@Component({
  imports: [ArticlePageComponent, ArticlePageSlotDirective],
  providers: STUB_PAGE_PROVIDERS,
  template: `
    <app-article-page
      backLabel="Back"
      [partsPending]="partsPending()"
      (openOriginal)="opened = opened + 1"
    >
      <button pageBarLead class="lead-probe" type="button">Lead</button>
      <button pageBarFlags class="flags-probe" type="button">Flags</button>
      <span pageByline class="byline-probe">The byline</span>
      <span pageMetaTail class="tail-probe">The tail</span>
      <div pageHead class="head-probe">Head</div>
      <ng-template appArticlePageSlot="notices"><p class="notices-probe">Notices</p></ng-template>
      <ng-template appArticlePageSlot="afterBody"><p class="after-probe">After</p></ng-template>
      <ng-template appArticlePageSlot="footer"><p class="footer-probe">Footer</p></ng-template>
      <span pageCorner class="corner-probe">Corner</span>
    </app-article-page>
  `,
})
class HostComponent {
  opened = 0;
  readonly partsPending = signal(false);
}

@Component({
  imports: [ArticlePageComponent],
  providers: [
    StubPageSource,
    provideArticlePage({
      source: StubPageSource,
      autoplayRegion: () => () => document.body,
    }),
    { provide: PageLayer, useFactory: () => new PageLayer(document.createElement('div')) },
  ],
  template: `<app-article-page backLabel="Back" [fullscreen]="true" />`,
})
class LayeredHostComponent {}

@Component({
  imports: [ArticlePageComponent],
  providers: STUB_PAGE_PROVIDERS,
  template: `<app-article-page backLabel="Back" [busy]="true" />`,
})
class BusyHostComponent {}

@Component({
  imports: [ArticlePageComponent, ArticlePageSlotDirective, LinkRegionDirective],
  providers: STUB_PAGE_PROVIDERS,
  template: `
    <app-article-page backLabel="Back">
      <ng-template appArticlePageSlot="afterBody"
        ><p class="projected-region" appLinkRegion></p
      ></ng-template>
    </app-article-page>
  `,
})
class LinkRegionHostComponent {}

describe('ArticlePageComponent', () => {
  let fixture: ComponentFixture<HostComponent>;
  let source: StubPageSource;

  const offline = signal(false);
  const mode = signal<OfflineMode>('automatic');

  afterEach(() => jest.restoreAllMocks());

  beforeEach(() => {
    offline.set(false);
    mode.set('automatic');
    localStorage.clear();
    installMockResizeObserver();
    TestBed.configureTestingModule({
      imports: [HostComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(offline, mode),
        provideAccountIdentity(),
        NO_EMBED_DETAILS,
        { provide: ReaderContentService, useValue: {} },
        ...provideArticlePageStubs(),
      ],
    });
  });

  function mount(configure: (stub: StubPageSource) => void = () => undefined): HTMLElement {
    fixture = TestBed.createComponent(HostComponent);
    source = fixture.debugElement.injector.get(StubPageSource);
    configure(source);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  const rerender = (): void => fixture.detectChanges();

  it('sets the article and its sheet to the standard width, then to the one the reader picks', () => {
    const element = mount();
    const layer = element.querySelector<HTMLElement>('app-article-layer')!;

    expect(layer.dataset['readingWidth']).toBe('standard');

    TestBed.inject(ReadingWidthService).set('full');
    rerender();

    expect(layer.dataset['readingWidth']).toBe('full');
  });

  it('offers no sharing at all while sharing is switched off', () => {
    TestBed.inject(SharingService).setEnabled(false);

    const element = mount();

    expect(element.querySelector('app-share-button')).toBeNull();
    expect(element.querySelector('app-selection-share')).toBeNull();
  });

  it('places the summary right after the view’s own head', () => {
    const element = mount();

    expect(element.querySelector('.head-probe + app-article-summary')).not.toBeNull();
  });

  it('heads the page with the source’s title, nameplate and meta line', () => {
    const element = mount();

    expect(element.querySelector('h1.title')!.textContent!.trim()).toBe('The page title');
    expect(element.querySelector('.bar-title')!.textContent!.trim()).toBe('news.test');
    expect(element.querySelector('.meta .byline-probe')).not.toBeNull();
    expect(element.querySelector('.meta .tail-probe')).not.toBeNull();
    const original = element.querySelector<HTMLAnchorElement>(
      '.meta a[href="https://news.test/a"]',
    )!;
    expect(original.textContent).toContain('Open original');
  });

  it('keeps a hidden title for screen readers only', () => {
    const element = mount((stub) => stub.titleHidden.set(true));

    expect(element.querySelector('h1.title')!.classList).toContain('sr-only');
  });

  it("opens a Mastodon post's original on the reader's instance, whatever the source", () => {
    TestBed.overrideProvider(SubscriptionsStore, {
      useValue: provideSocialAccounts([aMastodonAccount('https://home.test')]).useValue,
    });
    const element = mount((stub) => stub.openUrl.set('https://mastodon.social/@alice/1234'));

    const original = element.querySelector<HTMLAnchorElement>(
      '.meta a[href^="https://home.test/"]',
    );
    expect(original?.getAttribute('href')).toBe(
      `https://home.test/authorize_interaction?uri=${encodeURIComponent('https://mastodon.social/@alice/1234')}`,
    );
  });

  it('reports the open-original click', () => {
    const element = mount();

    element.querySelector<HTMLAnchorElement>('.meta a[href="https://news.test/a"]')!.click();

    expect(fixture.componentInstance.opened).toBe(1);
  });

  it('opens the original at the source’s open address but shares its own', () => {
    const element = mount((stub) =>
      stub.openUrl.set('https://home.test/authorize_interaction?uri=a'),
    );

    const original = element.querySelector<HTMLAnchorElement>(
      '.meta a[href^="https://home.test/"]',
    );
    expect(original?.textContent).toContain('Open original');
    expect(element.querySelector('.meta a[href="https://news.test/a"]')).toBeNull();
  });

  it('puts the lead, refresh, share and flags in the bar in that order', () => {
    const element = mount();

    const nav = element.querySelector('.nav')!;
    const order = [...nav.children].map((child) => {
      if (child.matches('[aria-label="Reload article"]')) return 'refresh';
      if (child.matches('app-share-button')) return 'share';
      return child.className;
    });
    expect(order).toEqual(['lead-probe', 'refresh', 'share', 'flags-probe']);
  });

  it('refreshes through the source, and hides refresh when the source cannot', () => {
    const element = mount();
    element.querySelector<HTMLButtonElement>('.nav [aria-label="Reload article"]')!.click();
    expect(source.reload).toHaveBeenCalledTimes(1);

    source.canRefresh.set(false);
    rerender();
    expect(element.querySelector('.nav [aria-label="Reload article"]')).toBeNull();
  });

  it('renders the body, then the after-body slot, and the footer below', () => {
    const element = mount();

    const article = element.querySelector('article')!;
    const content = article.querySelector('.content')!;
    expect(content.textContent).toContain('Body words');
    const after = article.querySelector('.after-probe')!;
    const footer = article.querySelector('.footer-probe')!;
    expect(content.compareDocumentPosition(after) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(after.compareDocumentPosition(footer) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('holds the gated parts back while loading, but renders the footer in the hidden region', () => {
    const element = mount((stub) => stub.loading.set(true));

    expect(element.querySelector('.content')).toBeNull();
    expect(element.querySelector('.notices-probe')).toBeNull();
    expect(element.querySelector('.after-probe')).toBeNull();
    expect(element.querySelector('.article-region .footer-probe')).not.toBeNull();
    expect(element.querySelector('article')!.getAttribute('aria-busy')).toBe('true');
  });

  it('keeps the title and byline out of the faded region, and the rest in it', () => {
    const element = mount((stub) => stub.loading.set(true));

    const region = element.querySelector('.article-region')!;
    expect(element.querySelector('h1.title')!.textContent).toContain('The page title');
    expect(element.querySelector('.byline-probe')).not.toBeNull();
    expect(region.contains(element.querySelector('h1.title'))).toBe(false);
    expect(region.contains(element.querySelector('.byline-probe'))).toBe(false);
    expect(region.querySelector('.head-probe')).not.toBeNull();
    expect(region.querySelector('app-article-summary')).not.toBeNull();
    expect(region.querySelector('app-reader-toc')).not.toBeNull();
    expect(region.querySelector('.footer-probe')).not.toBeNull();
  });

  it('hides the meta tail until the page settles', async () => {
    const element = mount();

    const tail = element.querySelector('.meta-tail')!;
    expect(tail.querySelector('.tail-probe')).not.toBeNull();
    expect(tail.hasAttribute('inert')).toBe(true);

    await new Promise((resolve) => setTimeout(resolve));
    rerender();

    expect(tail.hasAttribute('inert')).toBe(false);
  });

  it('shows placeholders and hides the region while loading', () => {
    const element = mount((stub) => stub.loading.set(true));

    const placeholder = element.querySelector('.article-placeholder')!;
    expect(placeholder).not.toBeNull();
    expect(placeholder.getAttribute('aria-hidden')).toBe('true');
    expect(element.querySelector('article')!.classList).not.toContain('settled');
    expect(element.querySelector('.article-region')!.hasAttribute('inert')).toBe(true);
    expect(element.querySelector('app-loading-overlay')!.classList).not.toContain('shown');
  });

  it('fades the content in once the body is decorated', async () => {
    const element = mount();

    // A macrotask flushes the decoration's microtasks long before the settle cap fires.
    await new Promise((resolve) => setTimeout(resolve));
    rerender();

    expect(element.querySelector('article')!.classList).toContain('settled');
    expect(element.querySelector('.article-placeholder')).toBeNull();
    expect(element.querySelector('.article-region')!.hasAttribute('inert')).toBe(false);
    expect(element.querySelector('article')!.hasAttribute('aria-busy')).toBe(false);
  });

  it('holds the placeholders while the view’s other parts are pending', async () => {
    fixture = TestBed.createComponent(HostComponent);
    fixture.componentInstance.partsPending.set(true);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    await new Promise((resolve) => setTimeout(resolve));
    rerender();
    expect(element.querySelector('article')!.classList).not.toContain('settled');

    fixture.componentInstance.partsPending.set(false);
    rerender();
    expect(element.querySelector('article')!.classList).toContain('settled');
  });

  it('draws a lead block at the ratio the source expects', () => {
    const element = mount((stub) => {
      stub.loading.set(true);
      stub.expectedLeadRatio.set(2);
    });

    const lead = element.querySelector<HTMLElement>('.article-placeholder-lead')!;
    expect(lead).not.toBeNull();
    expect(lead.style.getPropertyValue('--placeholder-ratio')).toBe('2');
  });

  it('draws no lead block for an article known to have no lead', () => {
    const element = mount((stub) => {
      stub.loading.set(true);
      stub.expectedLeadRatio.set(null);
    });

    expect(element.querySelector('.article-placeholder-lead')).toBeNull();
  });

  it('shapes the placeholder like an article: lead, paragraphs, a subheading', () => {
    const element = mount((stub) => {
      stub.loading.set(true);
      stub.expectedLeadRatio.set(16 / 9);
    });

    const blocks = Array.from(element.querySelector('.article-placeholder')!.children);
    const shape = blocks.map((block) => {
      const lines = Array.from(block.querySelectorAll<HTMLElement>('.article-placeholder-line'));
      return {
        kind: block.className,
        lines: lines.length,
        lastLine: lines.at(-1)?.style.width ?? null,
      };
    });
    expect(shape).toEqual([
      { kind: 'article-placeholder-lead', lines: 0, lastLine: null },
      { kind: 'article-placeholder-paragraph', lines: 4, lastLine: '70%' },
      { kind: 'article-placeholder-paragraph', lines: 5, lastLine: '45%' },
      { kind: 'article-placeholder-heading', lines: 1, lastLine: '55%' },
      { kind: 'article-placeholder-paragraph', lines: 4, lastLine: '80%' },
    ]);
  });

  it('keeps the overlay for a busy page', () => {
    const busyFixture = TestBed.createComponent(BusyHostComponent);
    busyFixture.detectChanges();
    const element = busyFixture.nativeElement as HTMLElement;

    expect(element.querySelector('app-loading-overlay')!.classList).toContain('shown');
    expect(element.querySelector('article')!.getAttribute('aria-busy')).toBe('true');
  });

  it('lays the overlay over the page while a link of the article opens', () => {
    const element = mount();
    const menu = fixture.debugElement
      .query(By.directive(ArticlePageComponent))
      .injector.get(ArticleLinkMenu);
    expect(element.querySelector('app-loading-overlay')!.classList).not.toContain('shown');

    jest.spyOn(TestBed.inject(UrlOpener), 'openFromArticle').mockReturnValue(NEVER);
    menu.openInReader('https://news.test/b');
    rerender();

    expect(element.querySelector('app-loading-overlay')!.classList).toContain('shown');
    expect(element.querySelector('article')!.getAttribute('aria-busy')).toBe('true');
  });

  it('serves the links of its body and of what a view projects, only by preference', () => {
    const regionFixture = TestBed.createComponent(LinkRegionHostComponent);
    regionFixture.detectChanges();
    const element = regionFixture.nativeElement as HTMLElement;
    expect(element.querySelectorAll('.link-region')).toHaveLength(0);

    TestBed.inject(PreferencesService).setArticleLinkMenu(true);
    regionFixture.detectChanges();

    expect(element.querySelector('app-article-content')!.classList).toContain('link-region');
    expect(element.querySelector('.projected-region')!.classList).toContain('link-region');
  });

  it('mounts one link bubble, with sharing switched off too', () => {
    TestBed.inject(SharingService).setEnabled(false);

    expect(mount().querySelectorAll('.dock app-link-bubble')).toHaveLength(1);
  });

  it('renders no body element when the source has none', () => {
    const element = mount((stub) => stub.body.set(null));

    expect(element.querySelector('.content')).toBeNull();
  });

  it('shows a failure with its detail and a retry that reloads', () => {
    const element = mount((stub) =>
      stub.failure.set({
        messageKey: 'reader.linkFailed',
        quiet: false,
        detail: 'HTTP 503',
        lostConnection: false,
      }),
    );

    const box = element.querySelector('app-warning-box.reader-fallback')!;
    expect(box.querySelector('.reader-error pre')!.textContent).toBe('HTTP 503');
    box.querySelector<HTMLButtonElement>('button.note-link')!.click();
    expect(source.reload).toHaveBeenCalledTimes(1);
    expect(element.querySelector('a.open-original')).toBeNull();
  });

  describe('switching to offline mode by hand (#2830)', () => {
    const lostFailure = {
      messageKey: 'reader.fallback.transport',
      quiet: false,
      detail: null,
      lostConnection: true,
    };
    const switchButton = (element: HTMLElement): HTMLButtonElement | null =>
      element.querySelector<HTMLButtonElement>('button.switch-offline');

    it('offers the switch beside Retry when the article could not load for a lost connection', () => {
      const connectivity = TestBed.inject(ConnectivityService);
      const element = mount((stub) => stub.failure.set(lostFailure));

      expect(switchButton(element)?.textContent?.trim()).toBe('Switch to offline mode');
      switchButton(element)!.click();
      expect(connectivity.goOffline).toHaveBeenCalledTimes(1);
    });

    it('offers no switch for any other failure', () => {
      const element = mount((stub) => stub.failure.set({ ...lostFailure, lostConnection: false }));

      expect(switchButton(element)).toBeNull();
    });

    it('greys out Retry once offline', () => {
      const element = mount((stub) => stub.failure.set(lostFailure));
      offline.set(true);
      rerender();

      expect(element.querySelector<HTMLButtonElement>('button.note-link')!.disabled).toBe(true);
    });

    it('hides the switch in off mode', () => {
      mode.set('off');
      const element = mount((stub) => stub.failure.set(lostFailure));

      expect(switchButton(element)).toBeNull();
    });

    it('drops the switch once offline', () => {
      const element = mount((stub) => stub.failure.set(lostFailure));
      offline.set(true);
      rerender();

      expect(switchButton(element)).toBeNull();
    });
  });

  it('shows a quiet failure as a plain note', () => {
    const element = mount((stub) =>
      stub.failure.set({
        messageKey: 'reader.fallback.empty',
        quiet: true,
        detail: 'x',
        lostConnection: false,
      }),
    );

    expect(element.querySelector('app-warning-box')).toBeNull();
    expect(element.querySelector('p.reader-fallback-quiet button.note-link')).not.toBeNull();
    expect(element.querySelector('.reader-error')).toBeNull();
  });

  it('offers the original after the lead image when the failure asks for it', () => {
    const element = mount((stub) => {
      stub.failure.set({
        messageKey: 'reader.linkFailed',
        quiet: false,
        detail: null,
        lostConnection: false,
      });
      stub.body.set(null);
      stub.lead.set({ url: 'https://news.test/lead.jpg', width: null, height: null });
    });

    const lead = element.querySelector('img.lead-image')!;
    const original = element.querySelector('a.open-original')!;
    expect(original.getAttribute('href')).toBe('https://news.test/a');
    expect(lead.compareDocumentPosition(original) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('drops a lead image that fails to load', () => {
    const element = mount((stub) =>
      stub.lead.set({ url: 'https://news.test/lead.jpg', width: 4, height: 3 }),
    );

    const lead = element.querySelector<HTMLImageElement>('img.lead-image')!;
    expect(lead.getAttribute('width')).toBe('4');
    lead.dispatchEvent(new Event('error'));
    expect(source.dropLead).toHaveBeenCalled();
  });

  describe('the lead image as the gallery’s first picture', () => {
    const LEAD = { url: 'https://news.test/lead.jpg', width: 4, height: 3 };

    function stubOpening(openArticleAt: () => boolean): void {
      const lightbox = fixture.debugElement.injector.get(ArticleLightbox);
      jest.spyOn(lightbox, 'openArticleAt').mockImplementation(openArticleAt);
    }

    it('registers the lead image with its versions', () => {
      const versions = [{ url: 'https://news.test/lead-800.jpg', width: 800 }];
      const element = mount((stub) => {
        stub.lead.set(LEAD);
        stub.leadVersions.set(versions);
      });
      const lightbox = fixture.debugElement.injector.get(ArticleLightbox);
      const spy = jest.spyOn(lightbox, 'showLead');
      source.leadVersions.set([...versions]);
      rerender();

      expect(spy).toHaveBeenLastCalledWith(element.querySelector('img.lead-image'), versions);
    });

    it('opens the lightbox from the lead image and keeps the click from doing anything else', () => {
      const element = mount((stub) => stub.lead.set(LEAD));
      const open = jest.fn(() => true);
      stubOpening(open);
      const lead = element.querySelector<HTMLImageElement>('img.lead-image')!;

      const click = new MouseEvent('click', { bubbles: true, cancelable: true });
      lead.dispatchEvent(click);

      expect(open).toHaveBeenCalledWith(lead);
      expect(click.defaultPrevented).toBe(true);
    });

    it('lets a click through when the lightbox opened nothing', () => {
      const element = mount((stub) => stub.lead.set(LEAD));
      stubOpening(() => false);

      const click = new MouseEvent('click', { bubbles: true, cancelable: true });
      element.querySelector('img.lead-image')!.dispatchEvent(click);

      expect(click.defaultPrevented).toBe(false);
    });

    it('offers the same affordances as a body picture', () => {
      const element = mount((stub) => stub.lead.set(LEAD));
      const lead = element.querySelector('img.lead-image')!;

      expect(lead.classList).toContain('lightbox-picture');
      expect(lead.getAttribute('tabindex')).toBe('0');
      expect(lead.getAttribute('role')).toBe('button');
      expect(lead.getAttribute('aria-label')).toBeTruthy();
    });

    it('is not clickable when its source is not a web address', () => {
      const element = mount((stub) =>
        stub.lead.set({ url: 'data:image/png;base64,AAAA', width: null, height: null }),
      );
      const lead = element.querySelector('img.lead-image')!;

      expect(lead.classList).not.toContain('lightbox-picture');
      expect(lead.hasAttribute('tabindex')).toBe(false);
      expect(lead.hasAttribute('role')).toBe(false);
      expect(lead.hasAttribute('aria-label')).toBe(false);
    });
  });

  it('closes any open lightbox when the page moves to another article', () => {
    mount();
    const lightbox = fixture.debugElement.injector.get(ArticleLightbox);
    const forget = jest.spyOn(lightbox, 'forgetArticle');

    source.key.set('link:https://news.test/b');
    rerender();

    expect(forget).toHaveBeenCalledTimes(1);
  });

  it('notes a paywall', () => {
    const element = mount((stub) => stub.paywall.set({ url: 'https://news.test/a' }));

    expect(element.querySelector('app-paywall-notice.paywall-note')).not.toBeNull();
  });

  it('puts the share disc before the view’s corner parts', () => {
    const element = mount();

    const corner = element.querySelector('.corner-actions')!;
    const share = corner.querySelector('app-share-button')!;
    const probe = corner.querySelector('.corner-probe')!;
    expect(share.compareDocumentPosition(probe) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('jumps to a heading through the page', async () => {
    const element = mount((stub) =>
      stub.body.set({
        html: '<h2 id="one">One</h2><p>a</p><h2 id="two">Two</h2><p>b</p><h2 id="three">Three</h2>',
        pageUrl: 'https://news.test/a',
        network: null,
      }),
    );
    await Promise.resolve();
    rerender();
    const springJump = spyOnSpringJump();
    const heading = element.querySelector('.content h2') as HTMLElement;
    heading.getBoundingClientRect = () => ({ top: 700 }) as DOMRect;
    const restoreCss = stubCssEscape();

    try {
      element.querySelector<HTMLButtonElement>('.reader-panel__toggle')!.click();
      rerender();
      element.querySelector<HTMLButtonElement>('.toc-list button')!.click();
    } finally {
      restoreCss();
    }

    expect(springJump).toHaveBeenCalledWith(expect.anything(), expect.anything(), 700);
  });

  describe('as a layer another article covers (#2969)', () => {
    const MEDIA_BODY =
      '<audio controls src="https://x.test/a.mp3"></audio>' +
      '<a href="https://player.vimeo.com/video/76979871">Film</a>';

    let layered: ComponentFixture<LayeredHostComponent>;
    let element: HTMLElement;
    let layer: PageLayer;

    beforeEach(async () => {
      installMockIntersectionObserver();
      TestBed.overrideProvider(ListAutoplayService, { useValue: { enabled: signal(true) } });
      layered = TestBed.createComponent(LayeredHostComponent);
      const { injector } = layered.debugElement;
      injector.get(StubPageSource).body.set({ html: MEDIA_BODY, pageUrl: null, network: null });
      layer = injector.get(PageLayer);
      element = layered.nativeElement as HTMLElement;
      document.body.append(element);
      layered.detectChanges();
      await Promise.resolve();
      layered.detectChanges();
    });

    afterEach(() => {
      restoreIntersectionObserver();
      element.remove();
    });

    function cover(): void {
      layer.pinAt(0);
      layered.detectChanges();
    }

    function uncover(): void {
      layer.unpin();
      layered.detectChanges();
    }

    function registerVisiblePlayer(): { start: jest.Mock; stop: jest.Mock } {
      const player = { element: document.createElement('div'), start: jest.fn(), stop: jest.fn() };
      element.append(player.element);
      const coordinator = layered.debugElement.injector.get(ListAutoplayCoordinator);
      coordinator.register(player satisfies AutoplayPlayer);
      MockIntersectionObserver.report(player.element, 1);
      return player;
    }

    it('a covered article stops its media and embeds, and autoplays nothing', () => {
      const audio = element.querySelector('audio')!;
      const pause = jest.spyOn(audio, 'pause').mockImplementation(() => undefined);
      Object.defineProperty(audio, 'paused', { configurable: true, value: false });
      audio.dispatchEvent(new Event('play'));
      const frame = element.querySelector<HTMLIFrameElement>('.reader-embed iframe')!;
      const playing = frame.contentWindow;

      cover();

      expect(pause).toHaveBeenCalledTimes(1);
      expect(frame.isConnected).toBe(true);
      expect(frame.contentWindow === playing).toBe(false);
      expect(registerVisiblePlayer().start).not.toHaveBeenCalled();
    });

    it('an uncovered one may autoplay again', () => {
      const player = registerVisiblePlayer();
      expect(player.start).toHaveBeenCalledTimes(1);

      cover();
      expect(player.stop).toHaveBeenCalledTimes(1);

      uncover();
      expect(player.start).toHaveBeenCalledTimes(2);
    });

    it('reloads its embeds once, not again when uncovered', () => {
      const frame = element.querySelector<HTMLIFrameElement>('.reader-embed iframe')!;
      const rendered = frame.contentWindow;
      cover();
      const reloaded = frame.contentWindow;
      expect(reloaded === rendered).toBe(false);

      uncover();

      expect(frame.contentWindow === reloaded).toBe(true);
    });

    it('has the lightbox forget a covered article', () => {
      const lightbox = layered.debugElement.injector.get(ArticleLightbox);
      const forget = jest.spyOn(lightbox, 'forgetArticle');

      cover();

      expect(forget).toHaveBeenCalledTimes(1);
    });
  });
});
