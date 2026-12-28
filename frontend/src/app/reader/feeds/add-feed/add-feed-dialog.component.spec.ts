import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { Router, provideRouter } from '@angular/router';
import { API_BASE_URL } from '../../../core/api';
import { AddFeedDialogComponent, AddFeedDialogData } from './add-feed-dialog.component';
import { SubscriptionRows } from '../../state/subscription-rows';
import { FeedCandidate, SubscriptionDto } from '../../models';
import { makeTag } from '../../testing/tag.factory';
import { makeSubscription } from '../../testing/subscription.factory';

describe('AddFeedDialogComponent', () => {
  const RSS_PREVIEW = {
    title: 'RSS Feed',
    itemCount: 1,
    content: 'full',
    hasImages: false,
    items: [
      {
        title: 'Inline headline',
        url: 'https://f/rss/1',
        publishedAt: null,
        author: null,
        summary: 'snip',
        imageUrl: null,
        imageWidth: null,
        imageHeight: null,
      },
    ],
  };

  function subscribeButton(fixture: { nativeElement: unknown }): HTMLButtonElement {
    return (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>(
      '.candidates .card .subscribe button',
    )!;
  }

  function cardAlert(fixture: { nativeElement: unknown }): string | undefined {
    return (fixture.nativeElement as HTMLElement)
      .querySelector('.candidates .card [role="alert"]')
      ?.textContent?.trim();
  }

  let ctrl: HttpTestingController;
  const close = jest.fn();
  let dialogData: AddFeedDialogData | undefined;
  beforeEach(() => {
    close.mockReset();
    dialogData = undefined;
    TestBed.configureTestingModule({
      imports: [AddFeedDialogComponent, provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: DialogRef, useValue: { close } },
        { provide: DIALOG_DATA, useFactory: () => dialogData },
      ],
    });
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  function create() {
    const fixture = TestBed.createComponent(AddFeedDialogComponent);
    fixture.detectChanges();
    // ngOnInit loads the full tag list to populate the picker.
    ctrl.expectOne('https://api.test/api/tags').flush({
      tags: [
        { id: 1, name: 'Tech', color: null, icon: null, position: 0 },
        { id: 2, name: 'News', color: null, icon: null, position: 1 },
      ],
    });
    fixture.detectChanges();
    return fixture;
  }

  function storeSubscription(partial: Partial<SubscriptionDto>): void {
    TestBed.inject(SubscriptionRows).stored.set([makeSubscription(partial)]);
  }

  function discoverOne(candidate: Partial<FeedCandidate>) {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://example.com' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        { title: 'RSS', format: 'rss', label: 'RSS', preview: RSS_PREVIEW, ...candidate },
      ],
    });
    fixture.detectChanges();
    return fixture;
  }

  function searchWithoutFeed(scrapeFailureReason?: string) {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://no-feed.example' });
    fixture.componentInstance.submit();
    ctrl
      .expectOne('https://api.test/api/feeds/discover')
      .flush({ candidates: [], scrapeFailureReason });
    fixture.detectChanges();
    return fixture;
  }

  it('subscribes the picked card and closes with the created subscription', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://example.com/feed' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        { url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS', preview: RSS_PREVIEW },
      ],
    });
    fixture.detectChanges();
    expect(close).not.toHaveBeenCalled();

    subscribeButton(fixture).click();
    const subscribeRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subscribeRequest.request.body).toEqual({ url: 'https://f/rss' });
    subscribeRequest.flush({ subscription: { id: 9 } }, { status: 201, statusText: 'Created' });
    expect(close).toHaveBeenCalledWith({ id: 9 });
  });

  it("shows a discovered feed's inline preview without asking for one", () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://f/rss' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        { url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS', preview: RSS_PREVIEW },
      ],
    });
    fixture.detectChanges();

    ctrl.expectNone((request) => request.url.endsWith('/api/feeds/preview'));
    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    expect(card.textContent).toContain('Inline headline');
    expect(card.querySelector('.count')?.textContent).toContain('1 items');
  });

  it('keeps the cards and shows the refusal on the card that cannot be subscribed', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://f/rss' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        { url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS', preview: RSS_PREVIEW },
      ],
    });
    fixture.detectChanges();

    subscribeButton(fixture).click();
    fixture.detectChanges();
    expect(subscribeButton(fixture).disabled).toBe(true);
    ctrl.expectOne('https://api.test/api/subscriptions').flush(
      {
        type: 'not_a_feed',
        title: 'Not a feed',
        status: 422,
        detail: 'No feed could be read at that address.',
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    fixture.detectChanges();

    expect(cardAlert(fixture)).toBe('No feed could be read at that address.');
    expect(fixture.componentInstance.error()).toBeNull();
    expect(
      (fixture.nativeElement as HTMLElement).querySelectorAll('.candidates .card').length,
    ).toBe(1);
    expect(subscribeButton(fixture).disabled).toBe(false);
    expect(close).not.toHaveBeenCalled();
  });

  it.each([
    ['already_subscribed', 'You already subscribe to this feed.'],
    ['feed_unreadable', 'The site did not deliver the feed — try again later.'],
  ])('explains a %s refusal on the card', (type, message) => {
    const fixture = discoverOne({ url: 'https://f/rss' });

    subscribeButton(fixture).click();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush({ type, title: 'raw', status: 409 }, { status: 409, statusText: 'Conflict' });
    fixture.detectChanges();

    expect(cardAlert(fixture)).toBe(message);
  });

  it('drops the refusal once the card is tried again', () => {
    const fixture = discoverOne({ url: 'https://f/rss' });
    subscribeButton(fixture).click();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush({ type: 'feed_unreadable' }, { status: 502, statusText: 'Bad Gateway' });
    fixture.detectChanges();

    subscribeButton(fixture).click();
    fixture.detectChanges();

    expect(cardAlert(fixture)).toBeUndefined();
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush({ subscription: { id: 9 } }, { status: 201, statusText: 'Created' });
  });

  it('offers to open a found feed the reader already has, instead of subscribing', () => {
    const navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    storeSubscription({ id: 7, feedUrl: 'https://f/rss' });
    const fixture = discoverOne({ url: 'https://f/rss' });

    expect(subscribeButton(fixture)).toBeNull();
    const open = (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>(
      '.candidates .card .open-subscription button',
    )!;
    expect(open.textContent).toContain('Already subscribed');

    open.click();
    expect(close).toHaveBeenCalledWith();
    expect(navigate).toHaveBeenCalledWith(
      ['/'],
      expect.objectContaining({ queryParams: expect.objectContaining({ subscription: 7 }) }),
    );
  });

  it('still subscribes a real feed the reader only has as a scraped page, which repairs it', () => {
    storeSubscription({ id: 7, feedUrl: 'https://f/rss', sourceFormat: 'scraped' });

    expect(subscribeButton(discoverOne({ url: 'https://f/rss' }))).not.toBeNull();
  });

  it('knows a scraped page the reader already has', () => {
    storeSubscription({ id: 7, feedUrl: 'https://f/page', sourceFormat: 'scraped' });

    expect(
      subscribeButton(
        discoverOne({ url: 'https://f/page', format: 'scraped', storedFormat: 'scraped' }),
      ),
    ).toBeNull();
  });

  it('shows the throttled text when the site is rationing requests on subscribe', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://f/rss' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        { url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS', preview: RSS_PREVIEW },
      ],
    });
    fixture.detectChanges();

    subscribeButton(fixture).click();
    ctrl.expectOne('https://api.test/api/subscriptions').flush(
      {
        type: 'feed_throttled',
        title: 'Site is rationing requests',
        status: 503,
        detail: 'The site asked us to slow down. Try again in a minute.',
      },
      { status: 503, statusText: 'Service Unavailable' },
    );

    fixture.detectChanges();
    expect(cardAlert(fixture)).toBe(
      'This site is limiting requests right now — wait a moment and try again.',
    );
  });

  it('sends no second discover request while a subscribe is in flight', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://f/rss' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        { url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS', preview: RSS_PREVIEW },
      ],
    });
    fixture.detectChanges();
    subscribeButton(fixture).click();
    const pending = ctrl.expectOne('https://api.test/api/subscriptions');

    fixture.componentInstance.submit();

    ctrl.expectNone('https://api.test/api/feeds/discover');
    pending.flush({ subscription: { id: 1 } }, { status: 201, statusText: 'Created' });
  });

  it('sends no second discover request while one is in flight', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://f/rss' });
    fixture.componentInstance.submit();
    const pending = ctrl.expectOne('https://api.test/api/feeds/discover');

    fixture.componentInstance.submit();

    ctrl.expectNone('https://api.test/api/feeds/discover');
    pending.flush({ candidates: [] });
  });

  it('links to the feed directory and closes on the way there', () => {
    TestBed.inject(Router).resetConfig([{ path: 'settings/feed-directory', children: [] }]);
    const fixture = create();
    const links = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLAnchorElement>('a.browse'),
    );
    const directory = links.find(
      (link) => link.getAttribute('href') === '/settings/feed-directory',
    );

    expect(directory?.textContent?.trim()).toBe('Browse feed directory');
    directory!.click();
    expect(close).toHaveBeenCalledWith();
  });

  it('reports that a search is running while discover is in flight', () => {
    // Discovery can spend seconds probing a site that hides its feed, so the
    // dialog has to say something is happening — a disabled button does not.
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://slow.example' });
    fixture.componentInstance.submit();
    fixture.detectChanges();

    const element = fixture.nativeElement as HTMLElement;
    const veil = element.querySelector('app-loading-overlay')!;
    expect(element.querySelector('[role="status"]')?.textContent).toContain('Looking for a feed');
    expect(veil.classList).toContain('shown');
    expect(veil.textContent).toContain('Looking for a feed');

    ctrl
      .expectOne('https://api.test/api/feeds/discover')
      .flush({ candidates: [], scrapeFailureReason: 'blocked' });
    fixture.detectChanges();
    expect(element.querySelector('[role="status"]')).toBeNull();
    expect(veil.classList).not.toContain('shown');
  });

  it('blocks the fields only, so Cancel stays in reach', () => {
    const element = create().nativeElement as HTMLElement;

    expect(element.querySelector('.fields > app-loading-overlay.blocking')).toBeTruthy();
    expect(element.querySelector('.footer app-loading-overlay')).toBeNull();
  });

  it('names Apple Podcasts share links beside the URL field', () => {
    const fixture = create();

    expect(
      (fixture.nativeElement as HTMLElement).querySelector('app-field .hint')!.textContent,
    ).toContain('Apple Podcasts');
  });

  it('leaves a long title out of a candidate that stores no format, which the backend would reject', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://example.com/feed' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://f/rss',
          title: 'x'.repeat(600),
          format: 'rss',
          label: 'RSS',
          preview: RSS_PREVIEW,
        },
      ],
    });
    fixture.detectChanges();

    subscribeButton(fixture).click();
    const subscribeRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subscribeRequest.request.body).toEqual({ url: 'https://f/rss' });
    subscribeRequest.flush({ subscription: { id: 9 } }, { status: 201, statusText: 'Created' });
  });

  it('discovers with the address alone and subscribes the card with the checked tags', () => {
    const fixture = create();
    expect((fixture.nativeElement as HTMLElement).querySelector('app-tag-picker')).not.toBeNull();

    fixture.componentInstance.toggleTag(2);
    fixture.componentInstance.form.setValue({ url: 'https://example.com/feed' });
    fixture.componentInstance.submit();

    const discover = ctrl.expectOne('https://api.test/api/feeds/discover');
    expect(discover.request.body).toEqual({ url: 'https://example.com/feed' });
    discover.flush({
      candidates: [
        {
          url: 'https://example.com/feed',
          title: 'Feed',
          format: 'rss',
          label: 'RSS',
          preview: RSS_PREVIEW,
        },
      ],
    });
    fixture.detectChanges();

    subscribeButton(fixture).click();
    const subscribe = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subscribe.request.body).toEqual({
      url: 'https://example.com/feed',
      tagIds: [2],
    });
    subscribe.flush({ subscription: { id: 9 } }, { status: 201, statusText: 'Created' });
    expect(close).toHaveBeenCalledWith({ id: 9 });
  });

  it('carries the selected tags through to a picked candidate', () => {
    const fixture = create();
    fixture.componentInstance.toggleTag(1);
    fixture.componentInstance.form.setValue({ url: 'https://example.com' });
    fixture.componentInstance.submit();
    ctrl
      .expectOne('https://api.test/api/feeds/discover')
      .flush({ candidates: [{ url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS' }] });
    ctrl
      .expectOne((request) => request.url.endsWith('/api/feeds/preview'))
      .flush({
        feed: { title: 'RSS', itemCount: 1, content: 'full', hasImages: false, items: [] },
      });
    fixture.detectChanges();

    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    (card.querySelector('.subscribe button') as HTMLButtonElement).click();
    const subTestRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subTestRequest.request.body).toEqual({
      url: 'https://f/rss',
      tagIds: [1],
    });
    subTestRequest.flush({ subscription: { id: 4 } }, { status: 201, statusText: 'Created' });
    expect(close).toHaveBeenCalledWith({ id: 4 });
  });

  it('auto-expands and previews a single candidate', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://example.com' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [{ url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS' }],
    });
    fixture.detectChanges();
    expect(fixture.componentInstance.candidates().length).toBe(1);

    const rssTestRequest = ctrl.expectOne(
      (request) =>
        request.url.endsWith('/api/feeds/preview') && request.body.url === 'https://f/rss',
    );
    // XML candidates preview with the bare URL — only scraped ones carry a format.
    expect(rssTestRequest.request.body).toEqual({ url: 'https://f/rss' });

    rssTestRequest.flush({
      feed: {
        title: 'RSS Feed',
        itemCount: 2,
        content: 'full',
        hasImages: true,
        items: [
          {
            title: 'First headline',
            url: 'https://f/rss/1',
            publishedAt: null,
            author: null,
            summary: 'snip',
            imageUrl: 'https://img.example/a.jpg',
            imageWidth: 800,
            imageHeight: 600,
          },
          {
            title: 'Second headline',
            url: 'https://f/rss/2',
            publishedAt: null,
            author: null,
            summary: 'snip2',
            imageUrl: null,
            imageWidth: null,
            imageHeight: null,
          },
        ],
      },
    });
    fixture.detectChanges();

    const cards = (fixture.nativeElement as HTMLElement).querySelectorAll('.candidates .card');
    expect(cards.length).toBe(1);
    // The footer "Preview" submit is hidden once cards (each with Subscribe) show.
    expect(
      (fixture.nativeElement as HTMLElement).querySelector('button[type="submit"]'),
    ).toBeNull();
    const rssCard = cards[0];
    expect(rssCard.textContent).toContain('Full text');
    expect(rssCard.textContent).toContain('With images');
    expect(rssCard.textContent).toContain('First headline');
    expect(rssCard.querySelector('.badge.format')?.textContent?.trim()).toBe('RSS');
    // Exactly one preview request was made — a second unmatched one here would
    // fail afterEach's ctrl.verify().
    const rows = (fixture.nativeElement as HTMLElement).querySelectorAll('app-preview-entry-row');
    expect(rows.length).toBeGreaterThan(0);

    (rssCard.querySelector('.subscribe') as HTMLButtonElement).click();
    const subTestRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subTestRequest.request.body).toEqual({ url: 'https://f/rss' });
    subTestRequest.flush({ subscription: { id: 3 } }, { status: 201, statusText: 'Created' });
    expect(close).toHaveBeenCalledWith({ id: 3 });
  });

  it.each([
    [1, 'We found 1 feed:'],
    [3, 'We found 3 feeds — pick one:'],
  ])('names the number of found feeds in the heading (%i)', (count, heading) => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://example.com' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: Array.from({ length: count }, (_, index) => ({
        url: `https://f/${index}`,
        title: `Feed ${index}`,
        format: 'rss',
        label: 'RSS',
        preview: RSS_PREVIEW,
      })),
    });
    fixture.detectChanges();

    const found = (fixture.nativeElement as HTMLElement).querySelector('h3.found');
    expect(found?.textContent?.trim()).toBe(heading);
  });

  it('auto-previews the first candidate and previews the rest lazily on click', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://example.com' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        { url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS' },
        { url: 'https://f/atom', title: 'ATOM', format: 'atom', label: 'Atom' },
      ],
    });
    fixture.detectChanges();
    expect(fixture.componentInstance.candidates().length).toBe(2);

    // The first candidate auto-expands, so its preview is fetched immediately;
    // the second is not previewed until the user opens it.
    const rssTestRequest = ctrl.expectOne(
      (request) =>
        request.url.endsWith('/api/feeds/preview') && request.body.url === 'https://f/rss',
    );
    ctrl.expectNone(
      (request) =>
        request.url.endsWith('/api/feeds/preview') && request.body.url === 'https://f/atom',
    );
    rssTestRequest.flush({
      feed: {
        title: 'RSS Feed',
        itemCount: 2,
        content: 'full',
        hasImages: true,
        items: [
          {
            title: 'First headline',
            url: 'https://f/rss/1',
            publishedAt: null,
            author: null,
            summary: 'snip',
            imageUrl: 'https://img.example/a.jpg',
            imageWidth: 800,
            imageHeight: 600,
          },
        ],
      },
    });
    fixture.detectChanges();

    const cards = (fixture.nativeElement as HTMLElement).querySelectorAll('.candidates .card');
    expect(cards.length).toBe(2);
    const [rssCard, atomCard] = Array.from(cards);
    expect(rssCard.textContent).toContain('First headline');
    expect(rssCard.querySelector('app-preview-entry-row')).not.toBeNull();
    // The second candidate has not been fetched or rendered yet.
    expect(atomCard.querySelector('app-preview-entry-row')).toBeNull();

    // Opening the second candidate via its Preview pill fetches its preview
    // now (and collapses the first, since only one expands at a time).
    (atomCard.querySelector('.preview-toggle') as HTMLButtonElement).click();
    fixture.detectChanges();
    const atomTestRequest = ctrl.expectOne(
      (request) =>
        request.url.endsWith('/api/feeds/preview') && request.body.url === 'https://f/atom',
    );
    atomTestRequest.flush({
      feed: {
        title: 'ATOM Feed',
        itemCount: 1,
        content: 'full',
        hasImages: false,
        items: [
          {
            title: 'Second headline',
            url: 'https://f/atom/1',
            publishedAt: null,
            author: null,
            summary: 'snip',
            imageUrl: null,
            imageWidth: null,
            imageHeight: null,
          },
        ],
      },
    });
    fixture.detectChanges();
    expect(atomCard.querySelector('app-preview-entry-row')).not.toBeNull();
  });

  it('labels a scraped candidate and subscribes/previews with the scraped format', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://page.example/' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://page.example/',
          title: 'Page',
          format: 'scraped',
          label: 'Scraped',
          storedFormat: 'scraped',
        },
      ],
    });
    fixture.detectChanges();

    const previewTestRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/feeds/preview'),
    );
    expect(previewTestRequest.request.body).toEqual({
      url: 'https://page.example/',
      format: 'scraped',
    });
    previewTestRequest.flush('x', { status: 500, statusText: 'err' });
    fixture.detectChanges();

    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    expect(card.querySelector('.badge.format')?.textContent?.trim()).toBe('Scraped');
    expect(card.querySelector('.scraped-hint')?.textContent).toContain('article list');

    (card.querySelector('.subscribe button') as HTMLButtonElement).click();
    const subTestRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subTestRequest.request.body).toEqual({
      url: 'https://page.example/',
      format: 'scraped',
      title: 'Page',
    });
    subTestRequest.flush({ subscription: { id: 7 } }, { status: 201, statusText: 'Created' });
    expect(close).toHaveBeenCalledWith({ id: 7 });
  });

  it('labels a Mixcloud candidate and subscribes and previews with its format and title', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://www.mixcloud.com/johndigweed/' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://api.mixcloud.com/johndigweed/cloudcasts/',
          title: 'John Digweed | Mixcloud',
          format: 'mixcloud-api',
          label: 'Mixcloud',
          storedFormat: 'mixcloud-api',
        },
      ],
    });
    fixture.detectChanges();

    const previewTestRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/feeds/preview'),
    );
    expect(previewTestRequest.request.body).toEqual({
      url: 'https://api.mixcloud.com/johndigweed/cloudcasts/',
      format: 'mixcloud-api',
    });
    previewTestRequest.flush({
      feed: {
        title: 'John Digweed',
        itemCount: 2,
        content: 'title-only',
        hasImages: true,
        items: [],
      },
    });
    fixture.detectChanges();

    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    expect(card.querySelector('.badge.format')?.textContent?.trim()).toBe('Mixcloud');

    (card.querySelector('.subscribe button') as HTMLButtonElement).click();
    const subTestRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subTestRequest.request.body).toEqual({
      url: 'https://api.mixcloud.com/johndigweed/cloudcasts/',
      format: 'mixcloud-api',
      title: 'John Digweed | Mixcloud',
    });
    subTestRequest.flush({ subscription: { id: 9 } }, { status: 201, statusText: 'Created' });
    expect(close).toHaveBeenCalledWith({ id: 9 });
  });

  it('detects the dialog dropping the selected WordPress title when it subscribes', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://wp.example/' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://wp.example/wp-json/wp/v2/posts',
          title: 'WP',
          format: 'wp-json',
          label: 'WordPress',
          storedFormat: 'wp-json',
        },
      ],
    });
    fixture.detectChanges();

    const previewTestRequest = ctrl.expectOne((request) =>
      request.url.endsWith('/api/feeds/preview'),
    );
    expect(previewTestRequest.request.body).toEqual({
      url: 'https://wp.example/wp-json/wp/v2/posts',
      format: 'wp-json',
    });
    previewTestRequest.flush({
      feed: { title: 'WP', itemCount: 5, content: 'full', hasImages: true, items: [] },
    });
    fixture.detectChanges();

    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    expect(card.querySelector('.badge.format')?.textContent?.trim()).toBe('WordPress');

    (card.querySelector('.subscribe button') as HTMLButtonElement).click();
    const subTestRequest = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subTestRequest.request.body).toEqual({
      url: 'https://wp.example/wp-json/wp/v2/posts',
      format: 'wp-json',
      title: 'WP',
    });
    subTestRequest.flush({ subscription: { id: 8 } }, { status: 201, statusText: 'Created' });
    expect(close).toHaveBeenCalledWith({ id: 8 });
  });

  it('marks a scraped candidate as experimental', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://page.example/' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://page.example/',
          title: 'Page',
          format: 'scraped',
          label: 'Scraped',
          storedFormat: 'scraped',
        },
      ],
    });
    fixture.detectChanges();
    ctrl
      .expectOne((request) => request.url.endsWith('/api/feeds/preview'))
      .flush('x', { status: 500, statusText: 'err' });
    fixture.detectChanges();

    const badges = (fixture.nativeElement as HTMLElement).querySelectorAll('.badge');
    const text = Array.from(badges, (badge) => (badge as HTMLElement).textContent?.trim());
    expect(text).toContain('Experimental');
  });

  it('shows a generic warning for a scrape-failure reason it does not recognise', () => {
    // The backend reason set is open, so a newer server may send a reason this
    // build has never heard of; it must still warn, not render an empty box.
    const element = searchWithoutFeed('quantum_flux').nativeElement as HTMLElement;
    expect(element.querySelector('app-no-feed-answer')?.textContent).toContain(
      "This page can't be added",
    );
    expect(element.querySelector('.subscribe button')).toBeNull();
    expect(element.querySelector('button[type="submit"]')).toBeNull();
  });

  it.each([undefined, 'not_scrapable', 'blocked'])(
    'makes room for the answer when a search ends without a feed (%s)',
    (reason) => {
      const element = searchWithoutFeed(reason).nativeElement as HTMLElement;

      expect(element.querySelector('app-no-feed-answer[role="alert"]')).toBeTruthy();
      expect(element.querySelector('app-tag-picker')).toBeNull();
      expect(element.querySelector('app-field .hint')).toBeNull();
      expect(element.querySelector('input[type="url"]')).toBeTruthy();
      expect(element.querySelector('button[type="submit"]')).toBeNull();
      expect(close).not.toHaveBeenCalled();
    },
  );

  it('brings the tags back, still picked, once the address is edited', () => {
    const fixture = searchWithoutFeed();
    fixture.componentInstance.toggleTag(1);

    fixture.componentInstance.form.setValue({ url: 'https://other.example' });
    fixture.detectChanges();

    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('app-no-feed-answer')).toBeNull();
    expect(element.querySelector('app-tag-picker')?.textContent).toContain('Tech');
    expect(element.querySelector('app-field .hint')).toBeTruthy();
    expect(element.querySelector('button[type="submit"]')?.textContent?.trim()).toBe('Preview');
  });

  it('offers a new search once the address of the found feeds is edited', () => {
    const fixture = discoverOne({ url: 'https://f/rss' });
    const element = fixture.nativeElement as HTMLElement;
    fixture.componentInstance.toggleTag(1);

    fixture.componentInstance.form.setValue({ url: 'https://other.example' });
    fixture.detectChanges();

    expect(element.querySelector('.candidates')).toBeNull();
    const search = element.querySelector<HTMLButtonElement>('button[type="submit"]')!;
    expect(search.textContent?.trim()).toBe('Preview');
    search.click();
    const repeated = ctrl.expectOne('https://api.test/api/feeds/discover');
    expect(repeated.request.body).toEqual({ url: 'https://other.example' });
    expect([...fixture.componentInstance.checked()]).toEqual([1]);
  });

  it('abandons a running search once the address is edited', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://typo.example' });
    fixture.componentInstance.submit();
    const abandoned = ctrl.expectOne('https://api.test/api/feeds/discover');

    fixture.componentInstance.form.setValue({ url: 'https://right.example' });
    fixture.detectChanges();

    expect(abandoned.cancelled).toBe(true);
    expect(
      (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>(
        'button[type="submit"]',
      )?.disabled,
    ).toBe(false);
  });

  it.each(['unreachable', 'throttled'])('searches the same address again after %s', (reason) => {
    const fixture = searchWithoutFeed(reason);
    const retry = (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>(
      'button[type="submit"]',
    )!;
    expect(retry.textContent?.trim()).toBe('Try again');

    retry.click();
    fixture.detectChanges();

    const repeated = ctrl.expectOne('https://api.test/api/feeds/discover');
    expect(repeated.request.body).toEqual({ url: 'https://no-feed.example' });
    expect((fixture.nativeElement as HTMLElement).querySelector('app-no-feed-answer')).toBeNull();
  });

  it('drops stale candidate cards when a re-search then fails to scrape', () => {
    const fixture = create();
    // First search finds feeds — candidate cards with Subscribe buttons render.
    fixture.componentInstance.form.setValue({ url: 'https://has-feeds.example' });
    fixture.componentInstance.submit();
    ctrl
      .expectOne('https://api.test/api/feeds/discover')
      .flush({ candidates: [{ url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS' }] });
    ctrl
      .expectOne((request) => request.url.endsWith('/api/feeds/preview'))
      .flush({
        feed: { title: 'RSS', itemCount: 3, content: 'summary', hasImages: false, items: [] },
      });
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).querySelector('.subscribe button')).toBeTruthy();

    // Re-search a different URL that cannot be scraped: the old cards (and their
    // Subscribe buttons) must be gone, leaving only the warning.
    fixture.componentInstance.form.setValue({ url: 'https://blocked.example' });
    fixture.componentInstance.submit();
    ctrl
      .expectOne('https://api.test/api/feeds/discover')
      .flush({ candidates: [], scrapeFailureReason: 'blocked' });
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.subscribe button')).toBeNull();
    expect(element.querySelector('.candidates .card')).toBeNull();
    expect(element.querySelector('app-no-feed-answer')?.textContent).toContain(
      'blocks automated access',
    );
  });

  it("shows the backend's problem detail when a preview fails", () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://page.example/' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://page.example/',
          title: 'Page',
          format: 'scraped',
          label: 'Scraped',
          storedFormat: 'scraped',
        },
      ],
    });
    fixture.detectChanges();

    ctrl
      .expectOne((request) => request.url.endsWith('/api/feeds/preview'))
      .flush(
        {
          type: 'feed_preview_failed',
          title: 'Feed preview failed',
          status: 422,
          detail: 'No article list was detected on the page.',
        },
        { status: 422, statusText: 'Unprocessable' },
      );
    fixture.detectChanges();

    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    expect(card.textContent).toContain('No article list was detected on the page.');
    expect(card.textContent).not.toContain('Preview unavailable');
  });

  it('falls back to a generic line when a failed preview carries no detail', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://f.example/' });
    fixture.componentInstance.submit();
    ctrl
      .expectOne('https://api.test/api/feeds/discover')
      .flush({ candidates: [{ url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS' }] });
    fixture.detectChanges();

    ctrl
      .expectOne((request) => request.url.endsWith('/api/feeds/preview'))
      .flush('x', {
        status: 500,
        statusText: 'err',
      });
    fixture.detectChanges();

    expect(
      (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!.textContent,
    ).toContain('Preview unavailable');
  });

  it('says nothing about scraping when scraping is off and nothing was found', () => {
    // With scraping off, the backend sends candidates: [] and no
    // scrapeFailureReason — this pins the plain "no feed found" wording so a
    // future refactor cannot quietly reintroduce a scraping mention here.
    const text = (searchWithoutFeed().nativeElement as HTMLElement).textContent!.toLowerCase();
    expect(text).toContain('no feed found');
    expect(text).not.toContain('scrap');
  });

  it('shows a field error on 422', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'not-a-url' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush(
      {
        type: 'validation_error',
        title: 'x',
        status: 422,
        errors: { url: ['This value is not a valid URL.'] },
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    expect(fixture.componentInstance.error()).toContain('valid URL');
    expect(close).not.toHaveBeenCalled();

    fixture.componentInstance.form.setValue({ url: 'https://valid.example' });
    expect(fixture.componentInstance.error()).toBeNull();
  });

  it('offers a Bluesky profile hidden from logged-out readers without a preview, and says why', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({
      url: 'https://bsky.app/profile/rusty-17.bsky.social',
    });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://bsky.app/profile/rusty-17.bsky.social',
          title: 'Rusty',
          format: 'bluesky-api',
          label: 'Bluesky',
          noPreviewReason: 'hidden_profile',
        },
      ],
    });
    fixture.detectChanges();

    ctrl.expectNone((request) => request.url.endsWith('/api/feeds/preview'));
    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    expect(card.querySelector('.badge.format')?.textContent?.trim()).toBe('Bluesky');
    expect(card.querySelector('.no-preview')?.textContent).toContain('logged-in Bluesky users');
    expect(card.querySelector('.preview-toggle')).toBeNull();

    (card.querySelector('.subscribe button') as HTMLButtonElement).click();
    const subscribe = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(subscribe.request.body).toEqual({
      url: 'https://bsky.app/profile/rusty-17.bsky.social',
    });
    subscribe.flush(
      {
        type: 'bluesky_profile_hidden',
        title: 'Profile hidden from logged-out readers',
        status: 422,
        detail:
          'This profile is only visible to logged-in Bluesky users. Connect a Bluesky account in Settings → Social Media to subscribe.',
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    fixture.detectChanges();

    expect(cardAlert(fixture)).toContain('Connect a Bluesky account in Settings → Social Media');
    expect(close).not.toHaveBeenCalled();
  });

  it('tells the user up front to connect a Bluesky account for a hidden profile', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({
      url: 'https://bsky.app/profile/rusty-17.bsky.social',
    });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://bsky.app/profile/rusty-17.bsky.social',
          title: 'Rusty',
          format: 'bluesky-api',
          label: 'Bluesky',
          noPreviewReason: 'connect_bluesky_account',
        },
      ],
    });
    fixture.detectChanges();

    ctrl.expectNone((request) => request.url.endsWith('/api/feeds/preview'));
    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    expect(card.querySelector('.no-preview')?.textContent).toContain(
      'Connect a Bluesky account in Settings → Social Media',
    );
    expect(card.querySelector('.preview-toggle')).toBeNull();
  });

  it('words a no-preview reason it does not know generically', () => {
    expect(create().componentInstance.noPreviewText('quantum_flux')).toBe(
      'No preview is available for this feed.',
    );
  });

  it('suggests the tags of the newest subscription', () => {
    TestBed.inject(SubscriptionRows).stored.set([
      makeSubscription({ id: 3, createdAt: '2026-01-01T00:00:00Z', tags: [makeTag(1, 'Tech')] }),
      makeSubscription({ id: 4, createdAt: '2026-05-01T00:00:00Z', tags: [makeTag(2, 'News')] }),
    ]);
    const fixture = create();
    const suggestions = (): string[] =>
      [...(fixture.nativeElement as HTMLElement).querySelectorAll('.suggestion .label')].map(
        (suggestion) => suggestion.textContent!.trim(),
      );

    expect(suggestions()).toEqual(['News', 'Tech']);
    fixture.componentInstance.toggleTag(2);
    fixture.detectChanges();
    expect(suggestions()).toEqual(['Tech']);
  });

  it('starts discovery at once when asked to', () => {
    dialogData = { url: 'https://blog.example', startDiscovery: true };
    const fixture = create();

    const discover = ctrl.expectOne('https://api.test/api/feeds/discover');
    expect(discover.request.body).toEqual({ url: 'https://blog.example' });
    discover.flush({ candidates: [] });
    expect(fixture.componentInstance.form.getRawValue().url).toBe('https://blog.example');
  });

  it('fills in a URL it was opened with and waits for Preview, so tags can be picked first', () => {
    dialogData = { url: 'https://dropped.example/' };
    const fixture = create();

    expect(fixture.componentInstance.form.getRawValue().url).toBe('https://dropped.example/');
    ctrl.expectNone('https://api.test/api/feeds/discover');

    fixture.componentInstance.toggleTag(2);
    fixture.componentInstance.submit();
    const discover = ctrl.expectOne('https://api.test/api/feeds/discover');
    expect(discover.request.body).toEqual({ url: 'https://dropped.example/' });
    discover.flush({
      candidates: [
        {
          url: 'https://dropped.example/feed',
          title: 'Dropped',
          format: 'rss',
          label: 'RSS',
          preview: RSS_PREVIEW,
        },
      ],
    });
    fixture.detectChanges();

    subscribeButton(fixture).click();
    const request = ctrl.expectOne('https://api.test/api/subscriptions');
    expect(request.request.body).toEqual({
      url: 'https://dropped.example/feed',
      tagIds: [2],
    });
    request.flush({ subscription: { id: 4 } }, { status: 201, statusText: 'Created' });
    expect(close).toHaveBeenCalledWith({ id: 4 });
  });

  it('shows the label the server sent rather than one of its own', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://f/rss' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        {
          url: 'https://f/rss',
          title: 'RSS',
          format: 'rss',
          label: 'Really Simple',
          preview: RSS_PREVIEW,
        },
      ],
    });
    fixture.detectChanges();

    const card = (fixture.nativeElement as HTMLElement).querySelector('.candidates .card')!;
    expect(card.querySelector('.badge.format')?.textContent?.trim()).toBe('Really Simple');
  });

  it('disables every card Subscribe while one subscribe runs', () => {
    const fixture = create();
    fixture.componentInstance.form.setValue({ url: 'https://f/rss' });
    fixture.componentInstance.submit();
    ctrl.expectOne('https://api.test/api/feeds/discover').flush({
      candidates: [
        { url: 'https://f/rss', title: 'RSS', format: 'rss', label: 'RSS', preview: RSS_PREVIEW },
        { url: 'https://f/atom', title: 'Atom', format: 'atom', label: 'Atom' },
      ],
    });
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    subscribeButton(fixture).click();
    fixture.detectChanges();
    const buttons = [
      ...element.querySelectorAll<HTMLButtonElement>('.candidates .card .subscribe button'),
    ];
    expect(buttons.map((button) => button.disabled)).toEqual([true, true]);
    ctrl
      .expectOne('https://api.test/api/subscriptions')
      .flush({ subscription: { id: 1 } }, { status: 201, statusText: 'Created' });
  });
});
