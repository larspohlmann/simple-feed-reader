import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { ActivatedRoute, Router, convertToParamMap, provideRouter } from '@angular/router';
import { BehaviorSubject, of } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { SocialNetworkName } from '../../core/social-network';
import { SubscriptionDto } from '../../reader/models';
import { SubscriptionRows } from '../../reader/state/subscription-rows';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { makeSubscription } from '../../reader/testing/subscription.factory';
import { ProxiedImageDirective } from '../../shared/proxied-image/proxied-image.directive';
import { MutedPostDto } from './muted-terms-api';
import { MutedPostsComponent } from './muted-posts.component';

const ENTRIES_URL = 'https://api.test/api/entries';

function aPost(over: Partial<MutedPostDto> = {}): MutedPostDto {
  return {
    id: 1,
    title: 'Bitcoin rallies',
    source: 'Coin Desk',
    publishedAt: new Date().toISOString(),
    createdAt: new Date().toISOString(),
    author: null,
    poster: null,
    faviconUrl: 'https://coindesk.example/favicon.ico',
    imageUrl: null,
    community: null,
    discussionHomeUrl: null,
    subscriptionId: 1,
    mutedBy: { kind: 'words', term: 'crypto' },
    ...over,
  };
}

/** A muted post carries no network of its own (#2779): its feed names it. */
function networkFeed(id: number, title: string, network: SocialNetworkName): SubscriptionDto {
  return makeSubscription({ id, title, social: { network, accountId: null, kind: 'profile' } });
}

describe('MutedPostsComponent (#2649)', () => {
  let http: HttpTestingController;
  let fixture: ComponentFixture<MutedPostsComponent>;
  let params: BehaviorSubject<ReturnType<typeof convertToParamMap>>;
  let subscriptionRows: SubscriptionRows;
  let navigate: jest.SpyInstance;
  const loadSubscriptions = jest.fn();

  function mount(termId: string | null = null, kind: string | null = null): void {
    params = new BehaviorSubject(convertToParamMap(termId === null ? {} : { termId }));
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        {
          provide: ActivatedRoute,
          useValue: {
            paramMap: params,
            queryParamMap: of(convertToParamMap(kind === null ? {} : { kind })),
          },
        },
        { provide: SubscriptionsStore, useValue: { loadIfStale: loadSubscriptions } },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    subscriptionRows = TestBed.inject(SubscriptionRows);
    navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    loadSubscriptions.mockReset();
    fixture = TestBed.createComponent(MutedPostsComponent);
    fixture.detectChanges();
  }

  const root = (): HTMLElement => fixture.nativeElement;
  const rows = (): HTMLElement[] =>
    Array.from(root().querySelectorAll<HTMLElement>('[data-testid="muted-post"]'));
  const pending = () => http.expectOne((request) => request.url === ENTRIES_URL);

  function flush(entries: MutedPostDto[], extra: object = {}): void {
    pending().flush({ entries, nextCursor: null, ...extra });
    fixture.detectChanges();
  }

  afterEach(() => http.verify());

  it('asks for every muted post across All items, read or not', () => {
    mount();
    const request = pending();

    expect(request.request.params.get('view')).toBe('all');
    expect(request.request.params.get('muted')).toBe('1');
    expect(request.request.params.has('unread')).toBe(false);
    expect(request.request.params.has('mutedTerm')).toBe(false);
    request.flush({ entries: [], nextCursor: null });
  });

  it('lists every term under "Muted posts", each row naming the term that hides it', () => {
    mount();
    flush([
      aPost(),
      aPost({ id: 2, title: 'Toot', mutedBy: { kind: 'account', term: 'alice@example.social' } }),
      aPost({ id: 3, title: 'Weekly roundup', mutedBy: { kind: 'title', term: 'Weekly roundup' } }),
      aPost({ id: 4, title: 'Ad', mutedBy: { kind: 'category', term: 'sponsored' } }),
    ]);

    expect(root().textContent).toContain('Muted posts');
    expect(rows()).toHaveLength(4);
    expect(rows()[0].textContent).toContain('Bitcoin rallies');
    expect(rows()[0].textContent).toContain('Coin Desk');
    const reasons = [...root().querySelectorAll('[data-testid="muted-post-reason"]')].map(
      (reason) => reason.textContent?.trim(),
    );
    expect(reasons).toEqual([
      'Muted for “crypto”',
      'Muted account alice@example.social',
      'Muted title “Weekly roundup”',
      'Muted category “sponsored”',
    ]);
  });

  it("names a feed's article by the feed, behind its favicon", () => {
    mount();
    flush([aPost({ author: 'Jane Writer' })]);

    const source = rows()[0].querySelector('[data-testid="muted-post-source"]')!;
    expect(source.querySelector('app-favicon img')?.getAttribute('src')).toBe(
      'https://coindesk.example/favicon.ico',
    );
    expect(source.querySelector('app-network-logo')).toBeNull();
    expect(source.textContent).toContain('Coin Desk');
    expect(source.textContent).not.toContain('Jane Writer');
  });

  it("names a network post by its author and feed, behind the network's logo", () => {
    mount();
    subscriptionRows.stored.set([
      networkFeed(9, 'politics - Lemmy.World', 'lemmy'),
      networkFeed(10, 'Home', 'mastodon'),
      networkFeed(11, 'Bluesky search', 'bluesky'),
    ]);
    flush([
      aPost({
        id: 1,
        subscriptionId: 10,
        source: 'Home',
        poster: { name: 'Alice', url: null, imageUrl: null },
      }),
      aPost({ id: 2, subscriptionId: 11, source: 'Bluesky search', author: 'bob.bsky.social' }),
      aPost({
        id: 3,
        source: 'Lemmy feed',
        author: 'carol',
        community: { name: 'technology', url: 'https://lemmy.example/c/technology' },
      }),
      aPost({ id: 4, subscriptionId: 9, source: 'stale title', author: 'dave' }),
    ]);

    const sources = rows().map((row) => row.querySelector('[data-testid="muted-post-source"]')!);
    expect(
      sources.map((source) => source.querySelector('app-network-logo svg')?.classList[0]),
    ).toEqual(['mastodon', 'bluesky', 'lemmy', 'lemmy']);
    expect(sources.map((source) => source.querySelector('app-favicon'))).toEqual([
      null,
      null,
      null,
      null,
    ]);
    expect(sources.map((source) => source.textContent?.split(' · ').slice(0, 2))).toEqual([
      ['Alice', 'Home'],
      ['bob.bsky.social', 'Bluesky search'],
      ['carol', 'Lemmy feed'],
      ['dave', 'politics - Lemmy.World'],
    ]);
  });

  it("tells a post's copies in two feeds apart by the feed", () => {
    mount();
    subscriptionRows.stored.set([
      networkFeed(10, 'Home', 'mastodon'),
      networkFeed(12, 'Local', 'mastodon'),
    ]);
    flush([
      aPost({ id: 1, subscriptionId: 10, source: 'Home', author: 'Alice' }),
      aPost({ id: 2, subscriptionId: 12, source: 'Local', author: 'Alice' }),
    ]);

    const bylines = rows().map((row) => row.querySelector('.byline-text')?.textContent ?? '');
    expect(bylines[0]).toContain('Alice · Home ·');
    expect(bylines[1]).toContain('Alice · Local ·');
  });

  it("names a profile feed's post once when the author is the feed", () => {
    mount();
    subscriptionRows.stored.set([networkFeed(11, 'Alice', 'bluesky')]);
    flush([aPost({ subscriptionId: 11, source: 'Alice', author: 'Alice' })]);

    expect(rows()[0].querySelector('.byline-text')?.textContent).toMatch(/^Alice · \S/);
    expect(rows()[0].querySelector('.byline-text')?.textContent).not.toContain('Alice · Alice');
  });

  it('loads the subscriptions, so a deep link knows each feed and its network', () => {
    mount();
    flush([]);

    expect(loadSubscriptions).toHaveBeenCalled();
  });

  it('heads a term\'s page "Muted posts" once its request failed', () => {
    mount('7');
    pending().flush(null, { status: 502, statusText: 'Bad Gateway' });
    fixture.detectChanges();

    expect(root().textContent).toContain('Muted posts');
    expect(root().textContent).not.toContain('Loading…');
    expect(navigate).not.toHaveBeenCalled();
  });

  it('returns to the section when the term is gone', () => {
    mount('7');
    pending().flush(null, { status: 404, statusText: 'Not Found' });
    fixture.detectChanges();

    expect(navigate).toHaveBeenCalledWith(['/settings/muted-terms'], { replaceUrl: true });
    expect(root().querySelector('app-error-banner')).toBeNull();
  });

  it('returns to the section from a term id that names no term, without asking', () => {
    mount('abc');

    expect(navigate).toHaveBeenCalledWith(['/settings/muted-terms'], { replaceUrl: true });
    http.expectNone((request) => request.url === ENTRIES_URL);
  });

  it('shows the picture of a post that has one, and drops it when it fails to load', () => {
    mount();
    flush([aPost({ id: 1, imageUrl: 'https://coindesk.example/chart.jpg' }), aPost({ id: 2 })]);

    const image = rows()[0].querySelector<HTMLImageElement>('[data-testid="muted-post-image"]');
    expect(image?.getAttribute('src')).toBe('https://coindesk.example/chart.jpg');
    expect(rows()[1].querySelector('[data-testid="muted-post-image"]')).toBeNull();

    fixture.debugElement
      .query(By.directive(ProxiedImageDirective))
      .injector.get(ProxiedImageDirective)
      .imageFailed.emit();
    fixture.detectChanges();

    expect(root().querySelector('[data-testid="muted-post-image"]')).toBeNull();
  });

  it("narrows to one term, headed by that term's reason line instead of every row repeating it", () => {
    mount('7');
    const request = pending();
    expect(request.request.params.get('mutedTerm')).toBe('7');
    request.flush({
      entries: [aPost()],
      nextCursor: null,
      mutedTerm: { kind: 'words', term: 'crypto' },
    });
    fixture.detectChanges();

    expect(root().textContent).toContain('Muted for “crypto”');
    expect(root().textContent).not.toContain('Muted posts');
    expect(root().querySelector('[data-testid="muted-post-reason"]')).toBeNull();
  });

  it('never heads a term\'s page "Muted posts" while it loads', () => {
    mount('7');

    expect(root().textContent).toContain('Loading…');
    expect(root().textContent).not.toContain('Muted posts');
    flush([]);
  });

  it('opens a post in the reader by its entry link', () => {
    mount();
    flush([aPost({ id: 42, title: 'Bitcoin rallies' })]);

    expect(rows()[0].querySelector('[data-testid="muted-post-open"]')?.getAttribute('href')).toBe(
      '/?entry=42-bitcoin-rallies',
    );
  });

  describe('the back link', () => {
    const backHref = () =>
      root().querySelector('[data-testid="muted-posts-back"]')?.getAttribute('href');

    it('steps back to the Muted terms section', () => {
      mount();
      flush([]);

      expect(backHref()).toBe('/settings/muted-terms');
    });

    it("steps back to the term's own tab", () => {
      mount('7');
      flush([], { mutedTerm: { kind: 'account', term: 'alice' } });

      expect(backHref()).toBe('/settings/muted-terms?kind=account');
    });

    it('steps back to the tab that opened every muted post', () => {
      mount(null, 'category');
      flush([]);

      expect(backHref()).toBe('/settings/muted-terms?kind=category');
    });

    it('steps back to Words for a words term', () => {
      mount('7');
      flush([], { mutedTerm: { kind: 'words', term: 'crypto' } });

      expect(backHref()).toBe('/settings/muted-terms');
    });

    it("prefers the term's own kind over a tab on the address", () => {
      mount('7', 'title');
      flush([], { mutedTerm: { kind: 'account', term: 'alice' } });

      expect(backHref()).toBe('/settings/muted-terms?kind=account');
    });

    it('steps back to the section while the term loads', () => {
      mount('7');

      expect(backHref()).toBe('/settings/muted-terms');
      flush([]);
    });
  });

  it('loads the next page from the cursor and appends it', () => {
    mount();
    pending().flush({ entries: [aPost()], nextCursor: 'NEXT' });
    fixture.detectChanges();

    root().querySelector<HTMLButtonElement>('[data-testid="muted-posts-more"] button')!.click();
    const next = pending();
    expect(next.request.params.get('cursor')).toBe('NEXT');
    next.flush({ entries: [aPost({ id: 2, title: 'Second' })], nextCursor: null });
    fixture.detectChanges();

    expect(rows()).toHaveLength(2);
    expect(root().querySelector('[data-testid="muted-posts-more"]')).toBeNull();
  });

  it('says so when nothing is muted any more', () => {
    mount();
    flush([]);

    expect(root().querySelector('[data-testid="muted-posts-empty"]')?.textContent?.trim()).toBe(
      'Nothing is muted any more.',
    );
  });

  it('shows the error and retries the failed page', () => {
    mount();
    pending().flush(null, { status: 502, statusText: 'Bad Gateway' });
    fixture.detectChanges();

    expect(root().querySelector('app-error-banner')).not.toBeNull();
    expect(root().querySelector('[data-testid="muted-posts-empty"]')).toBeNull();
    root().querySelector<HTMLButtonElement>('app-error-banner button')!.click();
    flush([aPost()]);

    expect(root().querySelector('app-error-banner')).toBeNull();
    expect(rows()).toHaveLength(1);
  });

  it('reloads when the route moves to another term', () => {
    mount('7');
    flush([aPost()], { mutedTerm: { kind: 'words', term: 'crypto' } });

    params.next(convertToParamMap({ termId: '8' }));
    fixture.detectChanges();
    const request = pending();
    expect(request.request.params.get('mutedTerm')).toBe('8');
    request.flush({ entries: [], nextCursor: null, mutedTerm: { kind: 'words', term: 'ai' } });
    fixture.detectChanges();

    expect(rows()).toHaveLength(0);
    expect(root().textContent).toContain('Muted for “ai”');
  });
});
