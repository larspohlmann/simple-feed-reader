import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { TranslocoService } from '@jsverse/transloco';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { EntriesStore } from '../../reader/state/entries.store';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { MutedTermDto } from './muted-terms-api';
import { BACKFILL_POLL_MS, MutedTermsSectionComponent } from './muted-terms-section.component';
import {
  provideTrendingUnopenedStub,
  stubTrendingUnopened,
} from '../../../testing/trending-unopened-testing';

const URL = '/api/me/muted-terms';

function aTerm(over: Partial<MutedTermDto> = {}): MutedTermDto {
  return { id: 1, kind: 'words', term: 'crypto', mutedCount: 3, backfilling: false, ...over };
}

describe('MutedTermsSectionComponent', () => {
  let http: HttpTestingController;
  let fixture: ComponentFixture<MutedTermsSectionComponent>;
  const entries = { reload: jest.fn() };
  const subscriptions = { reloadCountsQuietly: jest.fn() };
  const badge = stubTrendingUnopened();

  function mount(terms: MutedTermDto[]): void {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: '' },
        { provide: EntriesStore, useValue: entries },
        { provide: SubscriptionsStore, useValue: subscriptions },
        provideTrendingUnopenedStub(badge),
      ],
    });
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(MutedTermsSectionComponent);
    fixture.detectChanges();
    http.expectOne(URL).flush({ terms });
    fixture.detectChanges();
  }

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

  beforeEach(() => jest.clearAllMocks());

  afterEach(() => {
    http.verify();
    jest.useRealTimers();
  });

  it('marks the section as experimental beside its title', () => {
    mount([]);
    const badge = root().querySelector('.g-title-line [data-testid="muted-terms-experimental"]');

    expect(badge?.textContent?.trim()).toBe('Experimental');
  });

  it('lists the terms, saying Matching for one still backfilling', () => {
    mount([aTerm(), aTerm({ id: 2, term: 'ai', backfilling: true })]);
    expect(rows()).toHaveLength(2);
    expect(rows()[0].textContent).toContain('crypto');
    expect(rows()[0].textContent).toContain('3 hidden');
    expect(rows()[1].textContent).toContain('Matching');
    expect(rows()[0].querySelector('[data-testid="muted-term-matching"]')).toBeNull();
    expect(rows()[1].querySelector('[data-testid="muted-term-matching"]')).not.toBeNull();
    expect(rows()[1].textContent).not.toContain('hidden');
  });

  it('says so when there are no terms, with no link to muted posts', () => {
    mount([]);
    expect(root().querySelector('[data-testid="muted-terms-empty"]')).not.toBeNull();
    expect(root().querySelector('[data-testid="muted-terms-show-all"]')).toBeNull();
  });

  it('links under the list to the page of every muted post', () => {
    mount([aTerm()]);
    const link = root().querySelector('[data-testid="muted-terms-show-all"]');

    expect(link?.textContent?.trim()).toBe('Show all muted posts');
    expect(link?.getAttribute('href')).toBe('/settings/muted-terms/hidden');
  });

  it("links each term's hidden count to the page of what that term hides", () => {
    mount([aTerm({ id: 4, mutedCount: 3 })]);
    const link = rows()[0].querySelector('[data-testid="muted-term-hidden"]');

    expect(link?.textContent?.trim()).toBe('3 hidden');
    expect(link?.getAttribute('href')).toBe('/settings/muted-terms/hidden/4');
  });

  it('links no count while the term still matches, nor one at zero', () => {
    mount([aTerm({ id: 1, backfilling: true }), aTerm({ id: 2, term: 'ai', mutedCount: 0 })]);

    expect(rows()[0].querySelector('a')).toBeNull();
    expect(rows()[1].querySelector('a')).toBeNull();
    expect(rows()[1].textContent).toContain('0 hidden');
  });

  it('follows the chosen kind in the placeholder', () => {
    mount([]);
    expect(input().placeholder).toBe('e.g. crypto');
    root().querySelectorAll<HTMLElement>('app-segmented-choice button')[1].click();
    fixture.detectChanges();
    expect(input().placeholder).toBe('e.g. name@mastodon.social');
  });

  it('adds a category term with the wildcard hint', () => {
    mount([]);
    root().querySelectorAll<HTMLElement>('app-segmented-choice button')[3].click();
    fixture.detectChanges();
    expect(input().placeholder).toBe('e.g. Sponsored');
    expect(root().querySelector('.add-hint')).not.toBeNull();
    type('Sponsored');
    submit();
    const request = http.expectOne(URL);
    expect(request.request.body).toEqual({ kind: 'category', term: 'Sponsored' });
    request.flush(
      { term: aTerm({ id: 7, kind: 'category', term: 'Sponsored' }) },
      { status: 201, statusText: 'Created' },
    );
    fixture.detectChanges();
    expect(rows()[0].querySelector('.kind-badge')?.textContent?.trim()).toBe('Category');
  });

  it('offers a title kind that posts kind "title" and badges its row', () => {
    mount([]);
    const choices = root().querySelectorAll<HTMLElement>('app-segmented-choice button');
    expect([...choices].map((choice) => choice.textContent?.trim())).toEqual([
      'Words',
      'Account',
      'Title',
      'Category',
    ]);
    choices[2].click();
    fixture.detectChanges();
    expect(input().placeholder).toBe('e.g. Weekly roundup');
    type('Weekly roundup');
    submit();
    const request = http.expectOne(URL);
    expect(request.request.body).toEqual({ kind: 'title', term: 'Weekly roundup' });
    request.flush(
      { term: aTerm({ id: 6, kind: 'title', term: 'Weekly roundup', mutedCount: 2 }) },
      { status: 201, statusText: 'Created' },
    );
    fixture.detectChanges();
    expect(rows()[0].querySelector('.kind-badge')?.textContent?.trim()).toBe('Title');
    expect(rows()[0].querySelector('[data-testid="muted-term-hidden"]')?.textContent).toBe(
      '2 hidden',
    );
  });

  it('adds a term, clears the input and reloads the lists', () => {
    mount([]);
    type('  (g+) ');
    submit();
    const request = http.expectOne(URL);
    expect(request.request.body).toEqual({ kind: 'words', term: '(g+)' });
    request.flush(
      { term: aTerm({ id: 5, term: '(g+)', mutedCount: 0 }) },
      { status: 201, statusText: 'Created' },
    );
    fixture.detectChanges();
    expect(rows()).toHaveLength(1);
    expect(input().value).toBe('');
    expect(entries.reload).toHaveBeenCalledTimes(1);
    expect(subscriptions.reloadCountsQuietly).toHaveBeenCalledTimes(1);
    expect(badge.load).toHaveBeenCalledTimes(1);
  });

  it('appends a new term, as the server lists them oldest first', () => {
    mount([aTerm()]);
    type('ai');
    submit();
    http
      .expectOne(URL)
      .flush({ term: aTerm({ id: 5, term: 'ai' }) }, { status: 201, statusText: 'Created' });
    fixture.detectChanges();
    expect(rows().map((row) => row.textContent)).toEqual([
      expect.stringContaining('crypto'),
      expect.stringContaining('ai'),
    ]);
  });

  it('shows the pinned copy for a 409 and keeps the typed text', () => {
    mount([]);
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
  ])('shows the pinned copy for %s', (type422, copy) => {
    mount([]);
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
    const pick = (label: string): void => {
      Array.from(root().querySelectorAll<HTMLElement>('app-segmented-choice button'))
        .find((button) => button.textContent?.trim() === label)!
        .click();
      fixture.detectChanges();
    };

    it.each(['Words', 'Title'])('is shown for the %s kind', (label) => {
      mount([]);
      pick(label);
      expect(hint()).toBe(HINT);
    });

    it('is hidden for the account kind and returns on switching back', () => {
      mount([]);
      pick('Account');
      expect(hint()).toBeUndefined();
      pick('Words');
      expect(hint()).toBe(HINT);
    });

    it('follows a language switch at runtime', () => {
      mount([]);
      TestBed.inject(TranslocoService).setActiveLang('de');
      fixture.detectChanges();
      expect(hint()).toBe(
        '* steht für beliebig viele Zeichen, ? für genau eines: Sport* blendet auch „Sportschau“ und „Sportwagen“ aus.',
      );
    });
  });

  it('shows the server message for a problem it has no copy for', () => {
    mount([]);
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

  it('clears a stale inline error when the kind changes', () => {
    mount([]);
    type('crypto');
    submit();
    http
      .expectOne(URL)
      .flush(
        { type: 'muted_term_taken', title: 't', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    fixture.detectChanges();
    root().querySelectorAll<HTMLElement>('app-segmented-choice button')[1].click();
    fixture.detectChanges();
    expect(root().querySelector('[role="alert"]')).toBeNull();
  });

  it('submits the form from the Mute button', () => {
    mount([]);
    type('crypto');
    root().querySelector<HTMLButtonElement>('[data-testid="muted-term-add"] button')!.click();
    expect(http.expectOne(URL).request.body).toEqual({ kind: 'words', term: 'crypto' });
  });

  it('sends one POST for a double submit', () => {
    mount([]);
    type('crypto');
    submit();
    submit();
    expect(http.match(URL)).toHaveLength(1);
  });

  it('removes a term and then reloads the entries and the counts', () => {
    mount([aTerm({ id: 7 })]);
    root().querySelector<HTMLElement>('[data-testid="muted-term-remove"]')!.click();
    const request = http.expectOne(`${URL}/7`);
    expect(request.request.method).toBe('DELETE');
    expect(entries.reload).not.toHaveBeenCalled();
    request.flush(null, { status: 204, statusText: 'No Content' });
    fixture.detectChanges();
    expect(rows()).toHaveLength(0);
    expect(entries.reload).toHaveBeenCalledTimes(1);
    expect(subscriptions.reloadCountsQuietly).toHaveBeenCalledTimes(1);
  });

  describe('backfill poll', () => {
    beforeEach(() => jest.useFakeTimers());

    it('re-lists every 5 s while a term backfills and stops when none does', () => {
      mount([aTerm({ backfilling: true })]);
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

    it('reloads the lists once when a poll shows matching has ended', () => {
      mount([aTerm({ backfilling: true })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ backfilling: true })] });
      fixture.detectChanges();
      expect(entries.reload).not.toHaveBeenCalled();
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ mutedCount: 9 })] });
      fixture.detectChanges();
      expect(entries.reload).toHaveBeenCalledTimes(1);
      expect(subscriptions.reloadCountsQuietly).toHaveBeenCalledTimes(1);
    });

    it('keeps polling after a failed poll while a term still backfills', () => {
      mount([aTerm({ backfilling: true })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
      fixture.detectChanges();
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ backfilling: true })] });
    });

    it('lets an add win over a poll still in flight', () => {
      mount([aTerm({ backfilling: true })]);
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

    it('lists a new term once when a poll already brought it', () => {
      mount([aTerm({ backfilling: true })]);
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
        expect.stringContaining('crypto'),
        expect.stringContaining('(g+)'),
      ]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm(), aTerm({ id: 5, term: '(g+)' })] });
    });

    it('lets a remove win over a poll still in flight', () => {
      mount([aTerm({ backfilling: true }), aTerm({ id: 7, term: 'ai' })]);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      const poll = http.expectOne(URL);
      rows()[1].querySelector<HTMLElement>('[data-testid="muted-term-remove"]')!.click();
      http.expectOne(`${URL}/7`).flush(null, { status: 204, statusText: 'No Content' });
      fixture.detectChanges();
      expect(poll.cancelled).toBe(true);
      expect(rows()).toHaveLength(1);
      jest.advanceTimersByTime(BACKFILL_POLL_MS);
      http.expectOne(URL).flush({ terms: [aTerm({ backfilling: true })] });
    });

    it('stops polling once the component is destroyed', () => {
      mount([aTerm({ backfilling: true })]);
      fixture.destroy();
      jest.advanceTimersByTime(BACKFILL_POLL_MS * 3);
      http.expectNone(URL);
      expect(jest.getTimerCount()).toBe(0);
    });
  });
});
