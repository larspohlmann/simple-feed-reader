import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  TestRequest,
  provideHttpClientTesting,
} from '@angular/common/http/testing';
import {
  Component,
  DestroyRef,
  EnvironmentInjector,
  createEnvironmentInjector,
  inject,
} from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { aRule } from '../../../testing/rule-testing';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { EntriesStore } from '../../reader/state/entries.store';
import { ReadingCounts } from '../../reader/state/reading-counts.service';
import { RuleChange, RuleDto } from './rules-api';
import { MATCHING_POLL_MS, RulesStore } from './rules.store';

const URL = '/api/me/rules';
const BAD_GATEWAY = { status: 502, statusText: 'Bad Gateway' };

@Component({ template: '' })
class WatchingPageComponent {
  constructor() {
    inject(RulesStore).watch(inject(DestroyRef));
  }
}

describe('RulesStore', () => {
  let http: HttpTestingController;
  let store: RulesStore;
  const entries = { reload: jest.fn() };
  const readingCounts = { reloadWithLabels: jest.fn() };
  const badge = stubTrendingCount();

  /** A page that watches the rules until it is destroyed. */
  function openPage(): EnvironmentInjector {
    const page = createEnvironmentInjector([], TestBed.inject(EnvironmentInjector));
    store.watch(page.get(DestroyRef));
    return page;
  }

  function openPageWith(rules: RuleDto[]): EnvironmentInjector {
    const page = openPage();
    answerList(rules);
    return page;
  }

  const answerList = (rules: RuleDto[]): void => http.expectOne(URL).flush({ rules });
  const failList = (): void => http.expectOne(URL).flush(null, BAD_GATEWAY);
  const terms = (): string[] => store.rules().map((rule) => rule.term);
  const reloads = (): jest.Mock[] => [
    entries.reload,
    readingCounts.reloadWithLabels,
    badge.load as jest.Mock,
  ];

  beforeEach(() => {
    jest.clearAllMocks();
    jest.useFakeTimers();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([
          { path: 'first', component: WatchingPageComponent },
          { path: 'second', component: WatchingPageComponent },
        ]),
        { provide: API_BASE_URL, useValue: '' },
        { provide: EntriesStore, useValue: entries },
        { provide: ReadingCounts, useValue: readingCounts },
        provideTrendingCountStub(badge),
      ],
    });
    http = TestBed.inject(HttpTestingController);
    store = TestBed.inject(RulesStore);
  });

  afterEach(() => {
    http.verify();
    jest.useRealTimers();
    localStorage.clear();
  });

  it('lists the rules once a page watches them', () => {
    http.expectNone(URL);
    openPage();
    expect([store.rules(), store.hasLoaded()]).toEqual([[], false]);

    answerList([aRule()]);

    expect([terms(), store.hasLoaded(), store.loadError()]).toEqual([['crypto'], true, null]);
  });

  it('tells the rules that add a label from the others', () => {
    const labelRule = aRule({ id: 2, action: { type: 'label', labelId: 4 } });
    openPageWith([aRule(), labelRule]);

    expect(store.labelRules()).toEqual([labelRule]);
  });

  it('does not count a failed list as loaded, and says what went wrong', () => {
    openPage();
    failList();

    expect([store.hasLoaded(), store.loadError()?.status]).toEqual([false, 502]);
  });

  it('has loaded the rules once a load succeeded, whatever comes after it', () => {
    const page = openPage();
    failList();
    expect(store.hasLoaded()).toBe(false);

    openPageWith([aRule({ matching: true })]);
    expect(store.hasLoaded()).toBe(true);
    jest.advanceTimersByTime(MATCHING_POLL_MS);
    failList();

    expect(store.hasLoaded()).toBe(true);
    page.destroy();
    expect(store.hasLoaded()).toBe(true);
  });

  it('shows the rules of the last visit to a page that comes back, then the fresh ones', () => {
    openPageWith([aRule()]).destroy();

    openPage();
    expect([terms(), store.hasLoaded()]).toEqual([['crypto'], true]);
    answerList([aRule({ id: 5, term: 'new' })]);

    expect(terms()).toEqual(['new']);
  });

  it('keeps the rules of the last visit when the load on return fails', () => {
    openPageWith([aRule()]).destroy();

    openPage();
    failList();

    expect([terms(), store.hasLoaded(), store.loadError()?.status]).toEqual([
      ['crypto'],
      true,
      502,
    ]);
  });

  it('keeps nothing of the last visit for another account', () => {
    openPageWith([aRule()]).destroy();
    TestBed.inject(TokenStore).set('another.account.token');
    TestBed.tick();

    openPage();

    expect([store.rules(), store.hasLoaded()]).toEqual([[], false]);
    answerList([]);
  });

  it('keeps the load of a page the router puts in place of another', async () => {
    const harness = await RouterTestingHarness.create('/first');
    answerList([aRule()]);

    await harness.navigateByUrl('/second');

    const secondLoad = http.expectOne(URL);
    expect(secondLoad.cancelled).toBe(false);
  });

  it('has loaded nothing after a change that followed a failed first load', () => {
    openPage();
    failList();
    store.adoptChange({ type: 'saved', rule: aRule() });

    expect([terms(), store.hasLoaded()]).toEqual([['crypto'], false]);
    answerList([aRule()]);
  });

  it('clears the rules when another account signs in', () => {
    openPageWith([aRule({ matching: true })]);

    TestBed.inject(TokenStore).set('another.account.token');
    TestBed.tick();

    expect([store.rules(), store.hasLoaded()]).toEqual([[], false]);
    expect(jest.getTimerCount()).toBe(0);
  });

  it('cancels the list on the wire when another account signs in', () => {
    openPage();
    const onTheWire = http.expectOne(URL);

    TestBed.inject(TokenStore).set('another.account.token');
    TestBed.tick();

    expect(onTheWire.cancelled).toBe(true);
    expect(store.rules()).toEqual([]);
  });

  describe('the poll while a rule matches', () => {
    it('re-lists every 5 s while a rule matches and stops when none does', () => {
      openPageWith([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      answerList([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      answerList([aRule({ matchCount: 9 })]);

      expect(store.rules()).toEqual([aRule({ matchCount: 9 })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS * 3);
      http.expectNone(URL);
    });

    it('reloads the lists, counts and labels once matching has ended', () => {
      openPageWith([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      answerList([aRule({ matching: true })]);
      reloads().forEach((reload) => expect(reload).not.toHaveBeenCalled());
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      answerList([aRule()]);

      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('goes on after a failed poll', () => {
      openPageWith([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      failList();
      expect(store.loadError()).not.toBeNull();
      expect(terms()).toEqual(['crypto']);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      answerList([aRule()]);

      expect(store.loadError()).toBeNull();
    });

    it('starts for a rule the dialog saved', () => {
      openPageWith([]);
      store.adoptChange({ type: 'saved', rule: aRule({ matching: true }) });
      jest.advanceTimersByTime(MATCHING_POLL_MS);

      answerList([aRule()]);
    });

    it.each<[string, RuleChange, string[]]>([
      ['saved', { type: 'saved', rule: aRule({ id: 5, term: 'new' }) }, ['a', 'b', 'new']],
      ['removed', { type: 'removed', ruleId: 7 }, ['a']],
    ])('lets a %s rule win over a poll still in flight', (_change, result, listed) => {
      openPageWith([aRule({ term: 'a', matching: true }), aRule({ id: 7, term: 'b' })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      const poll = http.expectOne(URL);
      store.adoptChange(result);

      expect(poll.cancelled).toBe(true);
      expect(terms()).toEqual(listed);
      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(1));
    });

    it('never starts for a page left before the first list arrived', () => {
      const page = openPage();
      const firstLoad = http.expectOne(URL);
      page.destroy();

      expect(firstLoad.cancelled).toBe(true);
      jest.advanceTimersByTime(MATCHING_POLL_MS * 3);
      http.expectNone(URL);
    });

    it('stops once the page is left', () => {
      const page = openPageWith([aRule({ matching: true })]);
      page.destroy();
      jest.advanceTimersByTime(MATCHING_POLL_MS * 3);

      http.expectNone(URL);
      expect(jest.getTimerCount()).toBe(0);
    });

    it.each([
      ['once when a rule finished', false, 1],
      ['not at all when none did', true, 0],
    ])('reloads the lists on return %s while the page was gone', (_case, matching, times) => {
      openPageWith([aRule({ matching: true })]).destroy();

      openPage();
      reloads().forEach((reload) => expect(reload).not.toHaveBeenCalled());
      answerList([aRule({ matching })]);
      openPageWith([aRule({ matching })]);

      reloads().forEach((reload) => expect(reload).toHaveBeenCalledTimes(times));
    });

    it('starts anew, without the old error, for a page that comes back', () => {
      const page = openPageWith([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      failList();
      page.destroy();

      openPage();
      expect([terms(), store.hasLoaded(), store.loadError()]).toEqual([['crypto'], true, null]);
      answerList([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      answerList([aRule()]);

      expect(terms()).toEqual(['crypto']);
    });
  });

  describe('a change the held list cannot be trusted with', () => {
    const saved: RuleChange = { type: 'saved', rule: aRule({ id: 5, term: 'new' }) };
    const everyRule = [aRule({ id: 1, term: 'old' }), aRule({ id: 5, term: 'new' })];

    it('drops the first load under way and lists again', () => {
      openPage();
      const firstLoad = http.expectOne(URL);
      store.adoptChange(saved);

      expect(firstLoad.cancelled).toBe(true);
      expect(terms()).toEqual(['new']);
      answerList(everyRule);

      expect(terms()).toEqual(['old', 'new']);
    });

    it('drops the load of a page that comes back and lists again', () => {
      openPageWith([aRule({ id: 9, term: 'gone' })]).destroy();
      openPage();
      const loadOnReturn = http.expectOne(URL);
      store.adoptChange(saved);

      expect(loadOnReturn.cancelled).toBe(true);
      expect(terms()).toEqual(['gone', 'new']);
      answerList(everyRule);

      expect(terms()).toEqual(['old', 'new']);
    });

    it('still ends as loaded when the list that replaces the first load is empty', () => {
      openPage();
      http.expectOne(URL);
      store.adoptChange({ type: 'removed', ruleId: 5 });
      expect(store.hasLoaded()).toBe(false);
      answerList([]);

      expect([store.rules(), store.hasLoaded()]).toEqual([[], true]);
    });

    it('lists again after the first load failed, and takes the error away', () => {
      openPage();
      failList();
      store.adoptChange(saved);
      answerList(everyRule);

      expect(store.loadError()).toBeNull();
      expect(terms()).toEqual(['old', 'new']);
    });

    it('lists again after a poll failed, and takes the error away', () => {
      openPageWith([aRule({ matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS);
      failList();
      store.adoptChange({ type: 'removed', ruleId: 1 });
      answerList([]);

      expect(store.loadError()).toBeNull();
      jest.advanceTimersByTime(MATCHING_POLL_MS * 3);
      http.expectNone(URL);
    });
  });

  describe('setIncludeInDigest()', () => {
    const rules = [aRule({ id: 3 }), aRule({ id: 5 })];
    const included = (): boolean[] => store.rules().map((rule) => rule.includeInDigest);
    const expectPatch = (): TestRequest => http.expectOne({ method: 'PATCH', url: `${URL}/3` });
    const succeed = (patch: TestRequest): void =>
      patch.flush(null, { status: 204, statusText: 'No Content' });

    it('shows the change before the PATCH answers', () => {
      openPageWith(rules);
      store.setIncludeInDigest(3, true);

      expect(expectPatch().request.body).toEqual({ includeInDigest: true });
      expect(included()).toEqual([true, false]);
    });

    it('keeps the value the server confirmed, and asks for no list', () => {
      openPageWith(rules);
      store.setIncludeInDigest(3, true);
      succeed(expectPatch());

      expect(included()).toEqual([true, false]);
      http.expectNone(URL);
    });

    it('puts the old value back when the PATCH fails, and asks the server', () => {
      openPageWith(rules);
      store.setIncludeInDigest(3, true);
      expectPatch().flush(null, BAD_GATEWAY);
      expect(included()).toEqual([false, false]);

      answerList([{ ...rules[0], includeInDigest: true }, rules[1]]);

      expect(included()).toEqual([true, false]);
    });

    it('asks anew when the PATCH fails while a load is out', () => {
      openPageWith(rules);
      store.setIncludeInDigest(3, true);
      openPage();
      const sentMeanwhile = http.expectOne(URL);
      expectPatch().flush(null, BAD_GATEWAY);

      expect(sentMeanwhile.cancelled).toBe(true);
      expect(included()).toEqual([false, false]);
      answerList([{ ...rules[0], includeInDigest: true }, rules[1]]);
      expect(included()).toEqual([true, false]);
    });

    it('is not undone by a load already out when the switch was flipped', () => {
      openPageWith(rules);
      openPage();
      store.setIncludeInDigest(3, true);
      answerList(rules);
      expect(included()).toEqual([true, false]);

      succeed(expectPatch());

      expect(included()).toEqual([true, false]);
    });

    it('is not undone by a load sent before the PATCH answered', () => {
      openPageWith(rules);
      store.setIncludeInDigest(3, true);
      openPage();
      const sentMeanwhile = http.expectOne(URL);
      succeed(expectPatch());

      expect(sentMeanwhile.cancelled).toBe(true);
      expect(included()).toEqual([true, false]);
      answerList([{ ...rules[0], includeInDigest: true }, rules[1]]);
      expect(included()).toEqual([true, false]);
    });

    it('leaves the wait for a matching rule running', () => {
      openPageWith([aRule({ id: 3, matching: true })]);
      jest.advanceTimersByTime(MATCHING_POLL_MS - 1);
      store.setIncludeInDigest(3, true);
      succeed(expectPatch());
      http.expectNone(URL);
      jest.advanceTimersByTime(1);

      answerList([aRule({ id: 3, includeInDigest: true })]);
    });

    it('sends the second flip only after the first was answered, and ends on it', () => {
      openPageWith(rules);
      store.setIncludeInDigest(3, true);
      store.setIncludeInDigest(3, false);
      const first = expectPatch();
      expect(first.request.body).toEqual({ includeInDigest: true });
      expect(included()).toEqual([false, false]);

      succeed(first);
      const second = expectPatch();
      expect(second.request.body).toEqual({ includeInDigest: false });
      expect(included()).toEqual([false, false]);

      succeed(second);
      expect(included()).toEqual([false, false]);
    });

    it('ignores a rule that is not listed', () => {
      openPageWith(rules);
      store.setIncludeInDigest(99, true);

      http.expectNone(`${URL}/99`);
    });

    it.each<[string, (patch: TestRequest) => void]>([
      ['succeeds', succeed],
      ['fails', (patch) => patch.flush(null, BAD_GATEWAY)],
    ])('does nothing for the next account when a PATCH of this one %s', (_outcome, settle) => {
      openPageWith(rules);
      store.setIncludeInDigest(3, true);
      TestBed.inject(TokenStore).set('another.account.token');
      TestBed.tick();
      openPageWith(rules);
      expect(included()).toEqual([false, false]);

      settle(expectPatch());

      expect(included()).toEqual([false, false]);
      http.expectNone(URL);
    });

    it('shows a switch the server confirmed after the page was gone, on return', () => {
      const page = openPageWith(rules);
      store.setIncludeInDigest(3, true);
      page.destroy();
      expect(included()).toEqual([true, false]);
      succeed(expectPatch());

      openPage();

      expect(included()).toEqual([true, false]);
      answerList([{ ...rules[0], includeInDigest: true }, rules[1]]);
    });

    it('asks for no list when the PATCH fails after the page is gone', () => {
      const page = openPageWith(rules);
      store.setIncludeInDigest(3, true);
      page.destroy();
      expectPatch().flush(null, BAD_GATEWAY);

      http.expectNone(URL);
    });
  });
});
