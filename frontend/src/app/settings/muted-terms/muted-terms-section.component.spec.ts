import { Dialog } from '@angular/cdk/dialog';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { TranslocoService } from '@jsverse/transloco';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { LanguageService } from '../../core/i18n/language.service';
import { Problem } from '../../core/problem';
import { SubscriptionDto } from '../../reader/models';
import { EntriesStore } from '../../reader/state/entries.store';
import { ReadingCounts } from '../../reader/state/reading-counts.service';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { makeSubscription } from '../../reader/testing/subscription.factory';
import { MutedTermFeedsDialogComponent } from './feeds-dialog/muted-term-feeds-dialog.component';
import type { MutedTermFeedsDialogData } from './feeds-dialog/muted-term-feeds-dialog.component';
import { MutedTermFeeds } from './muted-term-feeds';
import { MutedTermDto } from './muted-terms-api';
import { BACKFILL_POLL_MS, MutedTermsSectionComponent } from './muted-terms-section.component';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';

const URL = '/api/me/muted-terms';

const FEEDS = ['Heise', 'Golem', 'Verge', 'Wired', 'Zeit'].map((title, index) =>
  makeSubscription({ id: index + 1, title }),
);
const [HEISE, GOLEM] = FEEDS;

const only = (...subscriptionIds: number[]): MutedTermFeeds => ({
  allFeeds: false,
  subscriptionIds,
});

function aTerm(over: Partial<MutedTermDto> = {}): MutedTermDto {
  return {
    id: 1,
    kind: 'words',
    term: 'crypto',
    mutedCount: 3,
    backfilling: false,
    allFeeds: true,
    subscriptionIds: [],
    ...over,
  };
}

describe('MutedTermsSectionComponent', () => {
  let http: HttpTestingController;
  let harness: RouterTestingHarness;
  let fixture: ComponentFixture<unknown>;
  const entries = { reload: jest.fn() };
  const readingCounts = { reload: jest.fn() };
  const badge = stubTrendingCount();
  const subscriptions = {
    subscriptions: signal<SubscriptionDto[]>([]),
    resolved: signal(true),
    error: signal<Problem | null>(null),
    loadIfStale: jest.fn(),
    load: jest.fn(),
  };
  const dialog = { open: jest.fn() };

  async function mount(terms: MutedTermDto[], url = '/'): Promise<void> {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([{ path: '', component: MutedTermsSectionComponent }]),
        { provide: API_BASE_URL, useValue: '' },
        { provide: EntriesStore, useValue: entries },
        { provide: ReadingCounts, useValue: readingCounts },
        { provide: SubscriptionsStore, useValue: subscriptions },
        { provide: Dialog, useValue: dialog },
        provideTrendingCountStub(badge),
      ],
    });
    http = TestBed.inject(HttpTestingController);
    harness = await RouterTestingHarness.create(url);
    fixture = harness.fixture;
    http.expectOne(URL).flush({ terms });
    fixture.detectChanges();
  }

  const urlFor = (kind: string): string => (kind === 'words' ? '/' : `/?kind=${kind}`);

  async function openTab(kind: string): Promise<void> {
    await harness.navigateByUrl(urlFor(kind));
    fixture.detectChanges();
  }

  const labelOf = (tab: Element | null): string | undefined =>
    tab?.textContent?.replace(/\s+/g, ' ').trim();
  const activeTab = (): string | undefined =>
    labelOf(root().querySelector('app-segmented-choice a[aria-current="true"]'));
  const tabLabels = (): (string | undefined)[] =>
    [...root().querySelectorAll('app-segmented-choice a')].map(labelOf);

  const root = (): HTMLElement => fixture.nativeElement;
  const input = (): HTMLInputElement =>
    root().querySelector<HTMLInputElement>('[data-testid="muted-term-input"]')!;
  const rows = (): HTMLElement[] =>
    Array.from(root().querySelectorAll<HTMLElement>('[data-testid="muted-term-row"]'));

  function type(value: string): void {
    input().value = value;
    input().dispatchEvent(new Event('input'));
    fixture.detectChanges();
  }

  function submit(): void {
    root()
      .querySelector('form')!
      .dispatchEvent(new Event('submit', { cancelable: true }));
    fixture.detectChanges();
  }

  beforeEach(() => {
    jest.clearAllMocks();
    subscriptions.subscriptions.set(FEEDS);
    subscriptions.resolved.set(true);
    subscriptions.error.set(null);
  });

  afterEach(() => {
    localStorage.clear();
    http.verify();
    jest.useRealTimers();
  });

  it('no longer marks the section experimental', async () => {
    await mount([]);

    expect(root().querySelector('.g-title-line')?.textContent).not.toContain('Experimental');
  });

  it('lists the terms, saying Matching for one still backfilling', async () => {
    await mount([aTerm(), aTerm({ id: 2, term: 'ai', backfilling: true })]);
    expect(rows()).toHaveLength(2);
    expect(rows()[1].textContent).toContain('crypto');
    expect(rows()[1].textContent).toContain('3 hidden');
    expect(rows()[0].textContent).toContain('Matching');
    expect(rows()[1].querySelector('[data-testid="muted-term-matching"]')).toBeNull();
    expect(rows()[0].querySelector('[data-testid="muted-term-matching"]')).not.toBeNull();
    expect(rows()[0].textContent).not.toContain('hidden');
  });

  it('says so when there are no terms, with no link to muted posts', async () => {
    await mount([]);
    expect(root().querySelector('[data-testid="muted-terms-empty"]')).not.toBeNull();
    expect(root().querySelector('[data-testid="muted-terms-show-all"]')).toBeNull();
  });

  it('shows one tab per kind with how many terms it holds', async () => {
    await mount([
      aTerm(),
      aTerm({ id: 2, term: 'ai' }),
      aTerm({ id: 3, kind: 'account', term: 'a@b.c' }),
    ]);
    const tabs = tabLabels();

    expect(tabs).toEqual(['Words 2', 'Account 1', 'Title 0', 'Category 0']);
  });

  it("lists only the active tab's terms, with no kind badge", async () => {
    await mount([aTerm(), aTerm({ id: 3, kind: 'account', term: 'a@b.c' })]);
    expect(rows().map((row) => row.textContent)).toEqual([expect.stringContaining('crypto')]);
    await openTab('account');
    expect(rows()).toHaveLength(1);
    expect(rows()[0].textContent).toContain('a@b.c');
    expect(root().querySelector('.kind-badge')).toBeNull();
  });

  it('reads Words for a kind it does not know, and posts words', async () => {
    await mount([aTerm()], '/?kind=foo');
    expect(activeTab()).toContain('Words');
    expect(input().placeholder).toBe('e.g. crypto');
    type('ai');
    submit();
    expect(http.expectOne(URL).request.body).toEqual({
      kind: 'words',
      term: 'ai',
      allFeeds: true,
      subscriptionIds: [],
    });
  });

  it("mutes a term of the active tab's kind and counts it there", async () => {
    await mount([], '/?kind=account');
    type('promo@mastodon.social');
    submit();
    const request = http.expectOne(URL);
    expect(request.request.body).toEqual({
      kind: 'account',
      term: 'promo@mastodon.social',
      allFeeds: true,
      subscriptionIds: [],
    });
    request.flush(
      { term: aTerm({ id: 9, kind: 'account', term: 'promo@mastodon.social' }) },
      { status: 201, statusText: 'Created' },
    );
    fixture.detectChanges();
    expect(rows()).toHaveLength(1);
    expect(activeTab()).toBe('Account 1');
  });

  it.each([
    ['words', 'No muted words yet.'],
    ['account', 'No muted accounts yet.'],
    ['title', 'No muted titles yet.'],
    ['category', 'No muted categories yet.'],
  ])('says so when the %s tab is empty', async (kind, line) => {
    await mount([aTerm({ kind: kind === 'words' ? 'account' : 'words' })], urlFor(kind));
    expect(root().querySelector('[data-testid="muted-terms-empty"]')?.textContent?.trim()).toBe(
      line,
    );
  });

  it("shows the empty line once a tab's last term is removed, leaving the other tabs alone", async () => {
    await mount([aTerm({ id: 7 }), aTerm({ id: 8, kind: 'account', term: 'a@b.c' })]);
    root().querySelector<HTMLElement>('[data-testid="muted-term-remove"]')!.click();
    http.expectOne(`${URL}/7`).flush(null, { status: 204, statusText: 'No Content' });
    fixture.detectChanges();
    const tabs = tabLabels();

    expect(root().querySelector('[data-testid="muted-terms-empty"]')?.textContent?.trim()).toBe(
      'No muted words yet.',
    );
    expect(tabs).toEqual(['Words 0', 'Account 1', 'Title 0', 'Category 0']);
  });

  it('carries the active tab into the link to every muted post', async () => {
    await mount([aTerm()], '/?kind=title');
    expect(root().querySelector('[data-testid="muted-terms-show-all"]')?.getAttribute('href')).toBe(
      '/settings/muted-terms/hidden?kind=title',
    );
  });

  it('links under the list to the page of every muted post', async () => {
    await mount([aTerm()]);
    const link = root().querySelector('[data-testid="muted-terms-show-all"]');

    expect(link?.textContent?.trim()).toBe('Show all muted posts');
    expect(link?.getAttribute('href')).toBe('/settings/muted-terms/hidden');
  });

  it("links each term's hidden count to the page of what that term hides", async () => {
    await mount([aTerm({ id: 4, mutedCount: 3 })]);
    const link = rows()[0].querySelector('[data-testid="muted-term-hidden"]');

    expect(link?.textContent?.trim()).toBe('3 hidden');
    expect(link?.getAttribute('href')).toBe('/settings/muted-terms/hidden/4');
  });

  it("carries the tab on a term's hidden-count link", async () => {
    await mount([aTerm({ id: 4, kind: 'account', mutedCount: 3 })], '/?kind=account');

    expect(rows()[0].querySelector('[data-testid="muted-term-hidden"]')?.getAttribute('href')).toBe(
      '/settings/muted-terms/hidden/4?kind=account',
    );
  });

  it('groups the sort chips under their label', async () => {
    await mount([aTerm({ id: 1 }), aTerm({ id: 2, term: 'ai' })]);
    const bar = root().querySelector('[data-testid="muted-terms-sort"]')!;

    expect(bar.getAttribute('role')).toBe('group');
    expect(root().querySelector(`#${bar.getAttribute('aria-labelledby')}`)?.textContent).toContain(
      'Sort',
    );
  });

  it('links no count while the term still matches, nor one at zero', async () => {
    await mount([aTerm({ id: 1, backfilling: true }), aTerm({ id: 2, term: 'ai', mutedCount: 0 })]);

    expect(rows()[0].querySelector('a')).toBeNull();
    expect(rows()[1].querySelector('a')).toBeNull();
    expect(rows()[0].textContent).toContain('0 hidden');
  });

  it('follows the chosen kind in the placeholder', async () => {
    await mount([]);
    expect(input().placeholder).toBe('e.g. crypto');
    await openTab('account');
    expect(input().placeholder).toBe('e.g. name@mastodon.social');
  });

  it('adds a category term with the wildcard hint', async () => {
    await mount([]);
    await openTab('category');
    expect(input().placeholder).toBe('e.g. Sponsored');
    expect(root().querySelector('.add-hint')).not.toBeNull();
    type('Sponsored');
    submit();
    const request = http.expectOne(URL);
    expect(request.request.body).toEqual({
      kind: 'category',
      term: 'Sponsored',
      allFeeds: true,
      subscriptionIds: [],
    });
    request.flush(
      { term: aTerm({ id: 7, kind: 'category', term: 'Sponsored' }) },
      { status: 201, statusText: 'Created' },
    );
    fixture.detectChanges();
    expect(rows()).toHaveLength(1);
  });

  it('offers a title kind that posts kind "title"', async () => {
    await mount([]);
    await openTab('title');
    expect(input().placeholder).toBe('e.g. Weekly roundup');
    type('Weekly roundup');
    submit();
    const request = http.expectOne(URL);
    expect(request.request.body).toEqual({
      kind: 'title',
      term: 'Weekly roundup',
      allFeeds: true,
      subscriptionIds: [],
    });
    request.flush(
      { term: aTerm({ id: 6, kind: 'title', term: 'Weekly roundup', mutedCount: 2 }) },
      { status: 201, statusText: 'Created' },
    );
    fixture.detectChanges();
    expect(rows()[0].querySelector('[data-testid="muted-term-hidden"]')?.textContent).toBe(
      '2 hidden',
    );
  });

  it('adds a term, clears the input and reloads the lists', async () => {
    await mount([]);
    type('  (g+) ');
    submit();
    const request = http.expectOne(URL);
    expect(request.request.body).toEqual({
      kind: 'words',
      term: '(g+)',
      allFeeds: true,
      subscriptionIds: [],
    });
    request.flush(
      { term: aTerm({ id: 5, term: '(g+)', mutedCount: 0 }) },
      { status: 201, statusText: 'Created' },
    );
    fixture.detectChanges();
    expect(rows()).toHaveLength(1);
    expect(input().value).toBe('');
    expect(entries.reload).toHaveBeenCalledTimes(1);
    expect(readingCounts.reload).toHaveBeenCalledTimes(1);
    expect(badge.load).toHaveBeenCalledTimes(1);
  });

  describe('sorting', () => {
    const sortBar = (): HTMLElement | null =>
      root().querySelector<HTMLElement>('[data-testid="muted-terms-sort"]');
    const chip = (key: 'name' | 'hidden'): HTMLButtonElement =>
      root().querySelector<HTMLButtonElement>(`[data-testid="muted-terms-sort-${key}"]`)!;
    const chipTextWithout = (key: 'name' | 'hidden', selector: string): string => {
      const clone = chip(key).cloneNode(true) as HTMLElement;
      clone.querySelectorAll(selector).forEach((part) => part.remove());
      return clone.textContent!.replace(/\s+/g, ' ').replace(/\s+,/g, ',').trim();
    };
    const chipText = (key: 'name' | 'hidden'): string =>
      chipTextWithout(key, '[aria-hidden="true"]');
    const chipVisibleText = (key: 'name' | 'hidden'): string => chipTextWithout(key, '.sr-only');
    const titles = (): string[] =>
      rows().map((row) => row.querySelector('.row-title')?.textContent?.trim() ?? '');
    const counts = (): string[] =>
      rows().map((row) => /\d+ hidden/.exec(row.textContent ?? '')?.[0] ?? '');

    function pick(key: 'name' | 'hidden'): void {
      chip(key).click();
      fixture.detectChanges();
    }

    it('opens sorted by name, A to Z', async () => {
      await mount([
        aTerm({ id: 1, term: 'crypto' }),
        aTerm({ id: 2, term: 'Ai' }),
        aTerm({ id: 3, term: 'bitcoin' }),
      ]);

      expect(titles()).toEqual(['Ai', 'bitcoin', 'crypto']);
      expect(chip('name').getAttribute('aria-pressed')).toBe('true');
      expect(chip('hidden').getAttribute('aria-pressed')).toBe('false');
      expect(chipVisibleText('name')).toBe('Name A–Z');
      expect(chipText('name')).toBe('Name, A to Z');
      expect(chipText('hidden')).toBe('Hidden');
    });

    it('sorts by hidden posts, most first, and flips on a second tap', async () => {
      await mount([
        aTerm({ id: 1, term: 'a', mutedCount: 3 }),
        aTerm({ id: 2, term: 'b', mutedCount: 9 }),
        aTerm({ id: 3, term: 'c', mutedCount: 5 }),
      ]);

      pick('hidden');
      expect(counts()).toEqual(['9 hidden', '5 hidden', '3 hidden']);
      expect(chipVisibleText('hidden')).toBe('Hidden ↓');
      expect(chipText('hidden')).toBe('Hidden, most first');
      expect(chip('hidden').getAttribute('aria-pressed')).toBe('true');
      expect(chipText('name')).toBe('Name');

      pick('hidden');
      expect(counts()).toEqual(['3 hidden', '5 hidden', '9 hidden']);
      expect(chipVisibleText('hidden')).toBe('Hidden ↑');
      expect(chipText('hidden')).toBe('Hidden, fewest first');
    });

    it('names the order it stands for in its label', async () => {
      await mount([aTerm({ id: 1, term: 'a' }), aTerm({ id: 2, term: 'b' })]);

      expect(chipText('name')).toBe('Name, A to Z');
      pick('name');
      expect(chipVisibleText('name')).toBe('Name Z–A');
      expect(chipText('name')).toBe('Name, Z to A');
      expect(titles()).toEqual(['b', 'a']);
    });

    it('places a new term where the sort puts it', async () => {
      await mount([
        aTerm({ id: 1, term: 'a', mutedCount: 9 }),
        aTerm({ id: 2, term: 'b', mutedCount: 3 }),
      ]);
      pick('hidden');
      type('ai');
      submit();
      http
        .expectOne(URL)
        .flush(
          { term: aTerm({ id: 5, term: 'ai', mutedCount: 5 }) },
          { status: 201, statusText: 'Created' },
        );
      fixture.detectChanges();

      expect(titles()).toEqual(['a', 'ai', 'b']);
    });

    it('sorts a new term that is still matching as 0 hidden', async () => {
      await mount([
        aTerm({ id: 1, term: 'a', mutedCount: 9 }),
        aTerm({ id: 2, term: 'b', mutedCount: 3 }),
      ]);
      pick('hidden');
      type('ai');
      submit();
      http
        .expectOne(URL)
        .flush(
          { term: aTerm({ id: 5, term: 'ai', mutedCount: 40, backfilling: true }) },
          { status: 201, statusText: 'Created' },
        );
      fixture.detectChanges();

      expect(titles()).toEqual(['a', 'b', 'ai']);
    });

    it('keeps the sort across tabs', async () => {
      await mount([
        aTerm({ id: 1, term: 'a' }),
        aTerm({ id: 2, term: 'b' }),
        aTerm({ id: 3, kind: 'account', term: 'x@y.z' }),
        aTerm({ id: 4, kind: 'account', term: 'w@y.z' }),
      ]);
      pick('name');
      await openTab('account');

      expect(titles()).toEqual(['x@y.z', 'w@y.z']);
      expect(chipVisibleText('name')).toBe('Name Z–A');
    });

    it('shows no sort bar for fewer than two terms', async () => {
      await mount([aTerm()]);
      expect(sortBar()).toBeNull();
    });

    it('shows the sort bar for two terms of the tab', async () => {
      await mount([aTerm({ id: 1 }), aTerm({ id: 2, term: 'ai' })]);
      expect(sortBar()).not.toBeNull();
      await openTab('account');
      expect(sortBar()).toBeNull();
    });

    it('orders names by the active language', async () => {
      await mount([aTerm({ id: 1, term: 'Ñu' }), aTerm({ id: 2, term: 'Nz' })]);
      expect(titles()).toEqual(['Ñu', 'Nz']);
      TestBed.inject(LanguageService).set('es');
      fixture.detectChanges();

      expect(titles()).toEqual(['Nz', 'Ñu']);
    });
  });

  it('shows the pinned copy for a 409 and keeps the typed text', async () => {
    await mount([]);
    type('crypto');
    submit();
    http
      .expectOne(URL)
      .flush(
        { type: 'muted_term_taken', title: 'Term already muted', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    fixture.detectChanges();
    expect(root().querySelector('[role="alert"]')?.textContent).toContain(
      'That term is already muted.',
    );
    expect(input().value).toBe('crypto');
    expect(entries.reload).not.toHaveBeenCalled();
  });

  it.each([
    ['muted_term_limit_reached', 'You can mute up to 100 terms.'],
    ['muted_term_not_a_handle', 'That is not an account handle, like name@mastodon.social.'],
    ['muted_term_too_vague', 'A term with * or ? needs at least two letters or digits.'],
  ])('shows the pinned copy for %s', async (type422, copy) => {
    await mount([]);
    type('x');
    submit();
    http
      .expectOne(URL)
      .flush(
        { type: type422, title: 't', status: 422 },
        { status: 422, statusText: 'Unprocessable' },
      );
    fixture.detectChanges();
    expect(root().querySelector('[role="alert"]')?.textContent).toContain(copy);
  });

  describe('wildcard hint', () => {
    const HINT =
      'Use * for any number of characters and ? for exactly one: sport* also hides “sports” and “sportswear”.';
    const hint = (): string | undefined => root().querySelector('.add-hint')?.textContent?.trim();
    const pick = (label: string): Promise<void> => openTab(label.toLowerCase());

    it.each(['Words', 'Title'])('is shown for the %s kind', async (label) => {
      await mount([]);
      await pick(label);
      expect(hint()).toBe(HINT);
    });

    it('is hidden for the account kind and returns on switching back', async () => {
      await mount([]);
      await pick('Account');
      expect(hint()).toBeUndefined();
      await pick('Words');
      expect(hint()).toBe(HINT);
    });

    it('follows a language switch at runtime', async () => {
      await mount([]);
      TestBed.inject(TranslocoService).setActiveLang('de');
      fixture.detectChanges();
      expect(hint()).toBe(
        '* steht für beliebig viele Zeichen, ? für genau eines: Sport* blendet auch „Sportschau“ und „Sportwagen“ aus.',
      );
    });
  });

  it('shows the server message for a problem it has no copy for', async () => {
    await mount([]);
    type('x');
    submit();
    http.expectOne(URL).flush(
      {
        type: 'invalid_muted_term',
        title: 'Invalid muted term',
        status: 422,
        detail: 'Too long.',
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    fixture.detectChanges();
    expect(root().querySelector('[role="alert"]')?.textContent).toContain('Too long.');
  });

  it('clears a stale inline error when the kind changes', async () => {
    await mount([]);
    type('crypto');
    submit();
    http
      .expectOne(URL)
      .flush(
        { type: 'muted_term_taken', title: 't', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    fixture.detectChanges();
    await openTab('account');
    expect(root().querySelector('[role="alert"]')).toBeNull();
  });

  it('submits the form from the Mute button', async () => {
    await mount([]);
    type('crypto');
    root().querySelector<HTMLButtonElement>('[data-testid="muted-term-add"] button')!.click();
    expect(http.expectOne(URL).request.body).toEqual({
      kind: 'words',
      term: 'crypto',
      allFeeds: true,
      subscriptionIds: [],
    });
  });

  it('sends one POST for a double submit', async () => {
    await mount([]);
    type('crypto');
    submit();
    submit();
    expect(http.match(URL)).toHaveLength(1);
  });

  it('removes a term and then reloads the entries and the counts', async () => {
    await mount([aTerm({ id: 7 })]);
    root().querySelector<HTMLElement>('[data-testid="muted-term-remove"]')!.click();
    const request = http.expectOne(`${URL}/7`);
    expect(request.request.method).toBe('DELETE');
    expect(entries.reload).not.toHaveBeenCalled();
    request.flush(null, { status: 204, statusText: 'No Content' });
    fixture.detectChanges();
    expect(rows()).toHaveLength(0);
    expect(entries.reload).toHaveBeenCalledTimes(1);
    expect(readingCounts.reload).toHaveBeenCalledTimes(1);
  });

  describe('backfill poll', () => {
    beforeEach(() => jest.useFakeTimers());

    it('re-lists every 5 s while a term backfills and stops when none does', async () => {
      await mount([aTerm({ backfilling: true })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ backfilling: true })] });
      fixture.detectChanges();
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ mutedCount: 9 })] });
      fixture.detectChanges();
      expect(rows()[0].textContent).toContain('9');
      jest.advanceTimersByTime(BACKFILL_POLL_MS * 3);
      http.expectNone(URL);
    });

    it('keeps the tab and the sort through a backfill poll', async () => {
      await mount(
        [
          aTerm({ id: 1, kind: 'account', term: 'a@b.c', backfilling: true }),
          aTerm({ id: 2, kind: 'account', term: 'd@e.f', mutedCount: 4 }),
        ],
        '/?kind=account',
      );
      const chip = (): HTMLButtonElement =>
        root().querySelector<HTMLButtonElement>('[data-testid="muted-terms-sort-hidden"]')!;
      chip().click();
      fixture.detectChanges();
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({
        terms: [
          aTerm({ id: 1, kind: 'account', term: 'a@b.c', mutedCount: 8 }),
          aTerm({ id: 2, kind: 'account', term: 'd@e.f', mutedCount: 4 }),
        ],
      });
      fixture.detectChanges();

      expect(activeTab()).toContain('Account');
      expect(rows().map((row) => row.textContent)).toEqual([
        expect.stringContaining('8 hidden'),
        expect.stringContaining('4 hidden'),
      ]);
      expect(chip().getAttribute('aria-pressed')).toBe('true');
    });

    it('reloads the lists once when a poll shows matching has ended', async () => {
      await mount([aTerm({ backfilling: true })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ backfilling: true })] });
      fixture.detectChanges();
      expect(entries.reload).not.toHaveBeenCalled();
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ mutedCount: 9 })] });
      fixture.detectChanges();
      expect(entries.reload).toHaveBeenCalledTimes(1);
      expect(readingCounts.reload).toHaveBeenCalledTimes(1);
    });

    it('keeps polling after a failed poll while a term still backfills', async () => {
      await mount([aTerm({ backfilling: true })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
      fixture.detectChanges();
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ backfilling: true })] });
    });

    it('lets an add win over a poll still in flight', async () => {
      await mount([aTerm({ backfilling: true })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      const poll = http.expectOne(URL);
      type('(g+)');
      submit();
      http
        .expectOne((request) => request.method === 'POST')
        .flush(
          { term: aTerm({ id: 5, term: '(g+)', backfilling: true }) },
          { status: 201, statusText: 'Created' },
        );
      fixture.detectChanges();
      expect(poll.cancelled).toBe(true);
      expect(rows()).toHaveLength(2);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http
        .expectOne(URL)
        .flush({ terms: [aTerm({ backfilling: true }), aTerm({ id: 5, term: '(g+)' })] });
    });

    it('lists a new term once when a poll already brought it', async () => {
      await mount([aTerm({ backfilling: true })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      const poll = http.expectOne(URL);
      type('(g+)');
      submit();
      const added = aTerm({ id: 5, term: '(g+)', backfilling: true });
      poll.flush({ terms: [aTerm({ backfilling: true }), added] });
      http
        .expectOne((request) => request.method === 'POST')
        .flush({ term: added }, { status: 201, statusText: 'Created' });
      fixture.detectChanges();
      expect(rows().map((row) => row.textContent)).toEqual([
        expect.stringContaining('(g+)'),
        expect.stringContaining('crypto'),
      ]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm(), aTerm({ id: 5, term: '(g+)' })] });
    });

    it('lets a remove win over a poll still in flight', async () => {
      await mount([aTerm({ backfilling: true }), aTerm({ id: 7, term: 'ai' })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      const poll = http.expectOne(URL);
      rows()[0].querySelector<HTMLElement>('[data-testid="muted-term-remove"]')!.click();
      http.expectOne(`${URL}/7`).flush(null, { status: 204, statusText: 'No Content' });
      fixture.detectChanges();
      expect(poll.cancelled).toBe(true);
      expect(rows()).toHaveLength(1);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ backfilling: true })] });
    });

    it('stops polling once the component is destroyed', async () => {
      await mount([aTerm({ backfilling: true })]);
      fixture.destroy();
      jest.advanceTimersByTime(BACKFILL_POLL_MS * 3);
      http.expectNone(URL);
      expect(jest.getTimerCount()).toBe(0);
    });
  });

  describe('feeds', () => {
    const squeezed = (element: Element | null): string =>
      (element?.textContent ?? '').replace(/\s+/g, ' ').trim();
    const lineOf = (row: HTMLElement): string => squeezed(row.querySelector('.row-desc'));
    const feedsButton = (row: HTMLElement): HTMLButtonElement | null =>
      row.querySelector<HTMLButtonElement>('[data-testid="muted-term-feeds"]');
    const formLine = (): string =>
      squeezed(root().querySelector('[data-testid="muted-terms-form-feeds"]'));
    const formButton = (): HTMLButtonElement =>
      root().querySelector<HTMLButtonElement>('[data-testid="muted-terms-form-feeds"] button')!;
    const openedDialog = (): MutedTermFeedsDialogData => dialog.open.mock.calls.at(-1)![1].data;

    function saveInDialog(feeds: MutedTermFeeds): void {
      openedDialog()
        .save(feeds)
        .subscribe({ error: () => undefined });
      fixture.detectChanges();
    }

    function chooseForForm(feeds: MutedTermFeeds): void {
      formButton().click();
      saveInDialog(feeds);
    }

    function answerAdd(id: number): unknown {
      const request = http.expectOne(URL);
      request.flush(
        { term: aTerm({ id, term: `t${id}` }) },
        { status: 201, statusText: 'Created' },
      );
      fixture.detectChanges();
      return request.request.body;
    }

    it('names the feeds of each row', async () => {
      await mount([
        aTerm({ id: 1, term: 'a', mutedCount: 31 }),
        aTerm({ id: 2, term: 'b', mutedCount: 12, ...only(1, 2) }),
        aTerm({ id: 3, term: 'c', mutedCount: 12, ...only(5, 4, 3, 2, 1) }),
        aTerm({ id: 4, term: 'd', backfilling: true, ...only(2) }),
        aTerm({ id: 5, term: 'e', ...only() }),
        aTerm({ id: 6, term: 'f', backfilling: true, ...only() }),
      ]);

      expect(rows().map(lineOf)).toEqual([
        'All feeds · 31 hidden',
        'Golem, Heise · 12 hidden',
        'Golem, Heise +3 · 12 hidden',
        'Golem · Matching',
        'None of its feeds are left',
        'None of its feeds are left',
      ]);
      expect(rows().map((row) => feedsButton(row)!.classList.contains('gone'))).toEqual([
        false,
        false,
        false,
        false,
        true,
        true,
      ]);
      expect(rows()[1].querySelector('.row-desc [aria-hidden="true"]')?.textContent?.trim()).toBe(
        '·',
      );
    });

    it('shortens a long feed name, and keeps the full one for the tooltip and the label', async () => {
      const title = 'DER SPIEGEL – Schlagzeilen und ausführliche Nachrichten';
      subscriptions.subscriptions.set([...FEEDS, makeSubscription({ id: 99, title })]);
      await mount([aTerm({ id: 1, mutedCount: 12, ...only(99, 2) }), aTerm({ id: 2, ...only(2) })]);
      chooseForForm(only(99));

      expect(lineOf(rows()[0])).toBe('DER SPIEGEL – Schlagzeilen…, Golem · 12 hidden');
      expect(feedsButton(rows()[0])!.title).toBe(`${title}, Golem`);
      expect(feedsButton(rows()[0])!.getAttribute('aria-label')).toBe(
        `Change the feeds of “crypto”: ${title}, Golem`,
      );
      expect(feedsButton(rows()[1])!.hasAttribute('title')).toBe(false);
      expect(formLine()).toBe('Applies to: DER SPIEGEL – Schlagzeilen…');
      expect(formButton().title).toBe(title);
      expect(formButton().getAttribute('aria-label')).toBe(title);
    });

    it("names the term and its feeds on the row's button", async () => {
      await mount([aTerm(only(1, 2))]);

      expect(feedsButton(rows()[0])!.getAttribute('aria-label')).toBe(
        'Change the feeds of “crypto”: Golem, Heise',
      );
      expect(feedsButton(rows()[0])!.type).toBe('button');
    });

    it('shows the count alone until the feeds have loaded', async () => {
      subscriptions.subscriptions.set([]);
      subscriptions.resolved.set(false);
      await mount([aTerm({ mutedCount: 31, ...only(1) })]);

      expect(lineOf(rows()[0])).toBe('31 hidden');
      expect(feedsButton(rows()[0])).toBeNull();
      expect(rows()[0].querySelector('[data-testid="muted-term-hidden"]')).not.toBeNull();
    });

    it('shows no feed text when the feeds could not be loaded', async () => {
      subscriptions.subscriptions.set([]);
      subscriptions.error.set({ type: 'about:blank', title: 'x', status: 0 });
      await mount([aTerm(only(1))]);

      expect(lineOf(rows()[0])).toBe('3 hidden');
    });

    it('keeps the feed text while the subscriptions reload', async () => {
      subscriptions.subscriptions.set([]);
      await mount([aTerm()]);
      expect(lineOf(rows()[0])).toBe('All feeds · 3 hidden');

      subscriptions.resolved.set(false);
      fixture.detectChanges();

      expect(lineOf(rows()[0])).toBe('All feeds · 3 hidden');
    });

    it('shows the held rows while they reload', async () => {
      subscriptions.resolved.set(false);
      await mount([aTerm(only(2))]);

      expect(lineOf(rows()[0])).toBe('Golem · 3 hidden');
    });

    it('asks for the subscriptions', async () => {
      await mount([aTerm(only(1))]);

      expect(subscriptions.loadIfStale).toHaveBeenCalledTimes(1);
      expect(subscriptions.load).not.toHaveBeenCalled();
    });

    it('loads once for a chosen feed the rows lack, and counts it as more', async () => {
      jest.useFakeTimers();
      await mount([aTerm({ backfilling: true, ...only(2, 99) })]);
      expect(subscriptions.load).toHaveBeenCalledTimes(1);

      subscriptions.resolved.set(false);
      fixture.detectChanges();
      subscriptions.resolved.set(true);
      subscriptions.subscriptions.set([...FEEDS]);
      fixture.detectChanges();
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm(only(2, 99))] });
      fixture.detectChanges();

      expect(subscriptions.load).toHaveBeenCalledTimes(1);
      expect(lineOf(rows()[0])).toBe('Golem +1 · 3 hidden');
    });

    it('waits for the subscriptions before it loads for a missing feed', async () => {
      subscriptions.resolved.set(false);
      await mount([aTerm(only(99))]);
      expect(subscriptions.load).not.toHaveBeenCalled();

      subscriptions.resolved.set(true);
      fixture.detectChanges();

      expect(subscriptions.load).toHaveBeenCalledTimes(1);
    });

    it('shows no feed text for feeds it does not know yet, then their names', async () => {
      await mount([
        aTerm(only(98, 99)),
        aTerm({ id: 2, term: 'x', backfilling: true, ...only(99) }),
      ]);

      expect(rows().map(lineOf)).toEqual(['3 hidden', 'Matching']);
      expect(rows().map(feedsButton)).toEqual([null, null]);

      subscriptions.subscriptions.set([...FEEDS, makeSubscription({ id: 99, title: 'Ars' })]);
      fixture.detectChanges();

      expect(rows().map(lineOf)).toEqual(['Ars +1 · 3 hidden', 'Ars · Matching']);
      fixture.destroy();
    });

    it('says none are left only for an empty list', async () => {
      await mount([aTerm(only())]);

      expect(lineOf(rows()[0])).toBe('None of its feeds are left');
    });

    it('says on the form line that none is left once its chosen feed is gone', async () => {
      await mount([]);
      chooseForForm(only(GOLEM.id));

      subscriptions.subscriptions.set([HEISE]);
      fixture.detectChanges();

      expect(formLine()).toBe('Applies to: None of its feeds are left');
    });

    it.each([
      [422, 'muted_term_unknown_feed', 1],
      [422, 'validation_error', 0],
      [409, 'muted_term_taken', 0],
    ])(
      'reloads the subscriptions after a %i %s on add: %i time(s)',
      async (status, kind, loads) => {
        await mount([]);
        chooseForForm(only(GOLEM.id));
        type('crypto');
        submit();
        http
          .expectOne(URL)
          .flush({ type: kind, title: 't', status }, { status, statusText: 'Refused' });
        fixture.detectChanges();

        expect(subscriptions.load).toHaveBeenCalledTimes(loads);
        expect(input().value).toBe('crypto');
        expect(formLine()).toBe('Applies to: Golem');
      },
    );

    it('names the form button with what it applies to', async () => {
      await mount([]);
      const labelledBy = formButton().getAttribute('aria-labelledby') ?? '';
      const name = labelledBy
        .split(' ')
        .map((id) => squeezed(root().querySelector(`[id="${id}"]`)))
        .join(' ');

      expect(name).toBe('Applies to: All feeds');
    });

    it('keeps a space between the form label and its button', async () => {
      await mount([]);

      expect(root().querySelector('#muted-terms-form-feeds-label')!.nextSibling?.textContent).toBe(
        ' ',
      );
    });

    it('mutes in all feeds unless told otherwise', async () => {
      await mount([]);
      expect(formLine()).toBe('Applies to: All feeds');
      expect(formButton().type).toBe('button');
      type('ai');
      submit();

      expect(http.expectOne(URL).request.body).toEqual({
        kind: 'words',
        term: 'ai',
        allFeeds: true,
        subscriptionIds: [],
      });
    });

    it('opens the picker for the new term without sending anything', async () => {
      await mount([], '/?kind=title');
      formButton().click();

      expect(dialog.open).toHaveBeenCalledWith(MutedTermFeedsDialogComponent, {
        panelClass: 'app-dialog',
        data: expect.objectContaining({
          term: null,
          kind: 'title',
          feeds: { allFeeds: true, subscriptionIds: [] },
        }),
      });
    });

    it('keeps the chosen feeds for the next term', async () => {
      await mount([]);
      chooseForForm(only(GOLEM.id));
      expect(formLine()).toBe('Applies to: Golem');

      const bodies = [1, 2].map((id) => {
        type(`t${id}`);
        submit();
        return answerAdd(id);
      });

      expect(bodies).toEqual([
        expect.objectContaining(only(GOLEM.id)),
        expect.objectContaining(only(GOLEM.id)),
      ]);
      expect(formLine()).toBe('Applies to: Golem');
    });

    it('forgets them when the kind changes', async () => {
      await mount([]);
      chooseForForm(only(HEISE.id));
      await openTab('title');

      expect(formLine()).toBe('Applies to: All feeds');
    });

    it('keeps text and feeds when a term is refused', async () => {
      await mount([]);
      chooseForForm(only(GOLEM.id));
      type('crypto');
      submit();
      http
        .expectOne(URL)
        .flush(
          { type: 'muted_term_taken', title: 't', status: 409 },
          { status: 409, statusText: 'Conflict' },
        );
      fixture.detectChanges();

      expect(input().value).toBe('crypto');
      expect(formLine()).toBe('Applies to: Golem');
    });

    it("changes a row's feeds from its own line", async () => {
      jest.useFakeTimers();
      await mount([aTerm(only(1))]);
      feedsButton(rows()[0])!.click();
      expect(openedDialog()).toMatchObject({ term: 'crypto', kind: 'words', feeds: only(1) });

      saveInDialog(only(2));
      const request = http.expectOne(`${URL}/1`);
      expect(request.request.method).toBe('PATCH');
      expect(request.request.body).toEqual(only(2));
      expect(entries.reload).not.toHaveBeenCalled();
      request.flush({ term: aTerm({ backfilling: true, ...only(2) }) });
      fixture.detectChanges();

      expect(rows()).toHaveLength(1);
      expect(lineOf(rows()[0])).toBe('Golem · Matching');
      expect(entries.reload).toHaveBeenCalledTimes(1);
      expect(readingCounts.reload).toHaveBeenCalledTimes(1);
      expect(badge.load).toHaveBeenCalledTimes(1);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm(only(2))] });
    });

    it('leaves the row alone when that fails', async () => {
      await mount([aTerm(only(1))]);
      feedsButton(rows()[0])!.click();
      saveInDialog(only(2));
      http
        .expectOne(`${URL}/1`)
        .flush(
          { type: 'validation_error', title: 't', status: 422 },
          { status: 422, statusText: 'Unprocessable' },
        );
      fixture.detectChanges();

      expect(lineOf(rows()[0])).toBe('Heise · 3 hidden');
      expect(entries.reload).not.toHaveBeenCalled();
    });
  });
});
