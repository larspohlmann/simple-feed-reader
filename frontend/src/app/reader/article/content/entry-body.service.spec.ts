import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { API_BASE_URL } from '../../../core/api';
import { TokenStore } from '../../../core/auth/token.store';
import { EntryRowCache } from '../../state/entry-row-cache';
import { EntryBodyService } from './entry-body.service';
import { anEntry } from '../../../../testing/entry-testing';
import { OfflineReading } from '../../../offline/reading/offline-reading.service';
import { ConnectivityService } from '../../../offline/connectivity.service';
import { WritableSignal, signal } from '@angular/core';

const SAVED = {
  text: 'The saved summary.',
  source: 'reader' as const,
  model: 'Mistral Small',
  createdAt: '2026-12-12T10:00:00Z',
};

describe('EntryBodyService', () => {
  let store: EntryBodyService;
  let ctrl: HttpTestingController;
  let tokens: TokenStore;
  let mergeCompleted: jest.Mock;
  let adoptState: jest.Mock;
  let detailStateAdopter: jest.Mock;
  let findBody: jest.Mock;
  let keepSummary: jest.Mock;
  let offline: WritableSignal<boolean>;

  beforeEach(() => {
    localStorage.clear();
    mergeCompleted = jest.fn();
    adoptState = jest.fn();
    detailStateAdopter = jest.fn(() => adoptState);
    findBody = jest.fn().mockResolvedValue(null);
    keepSummary = jest.fn().mockResolvedValue(undefined);
    offline = signal(false);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: EntryRowCache, useValue: { mergeCompleted, detailStateAdopter } },
        { provide: OfflineReading, useValue: { findBody, keepSummary } },
        { provide: ConnectivityService, useValue: { offline } },
      ],
    });
    tokens = TestBed.inject(TokenStore);
    tokens.set('user-a.jwt');
    store = TestBed.inject(EntryBodyService);
    ctrl = TestBed.inject(HttpTestingController);
  });

  afterEach(() => ctrl.verify());

  /** The store defers its fetch past the current microtask (so a mocked, synchronously-emitting observable can
   *  never write mid-`computed()`), and an offline library lookup past several — flush both. */
  const settle = () => new Promise((resolve) => setTimeout(resolve));

  describe('the offline library (#2830)', () => {
    const DETAIL = { contentHtml: '<p>stored</p>', chapters: [], transcript: null };
    const STORED_BODY = {
      status: 'ok',
      html: '<p>stored</p>',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    };

    beforeEach(() =>
      findBody.mockImplementation(async (id: number) =>
        id === 1 ? { detail: DETAIL, aiSummary: null } : null,
      ),
    );

    it('fetches a stored body from the network while online', async () => {
      const state = store.body(1);
      await settle();
      ctrl
        .expectOne('https://api.test/api/entries/1')
        .flush({ entry: { transcript: null, contentHtml: '<p>fresh</p>' }, aiSummary: null });

      expect(state()).toEqual({
        status: 'ok',
        html: '<p>fresh</p>',
        chapters: [],
        transcript: null,
        summary: null,
        articleSite: null,
      });
      expect(findBody).not.toHaveBeenCalled();
    });

    it('serves a stored body without a request while offline', async () => {
      offline.set(true);
      const state = store.body(1);
      await settle();

      expect(state()).toEqual(STORED_BODY);
      ctrl.expectNone('https://api.test/api/entries/1');
    });

    it('serves the summary stored with the body while offline', async () => {
      findBody.mockResolvedValue({ detail: DETAIL, aiSummary: SAVED });
      offline.set(true);
      const state = store.body(1);
      await settle();

      expect(state()).toEqual({ ...STORED_BODY, summary: SAVED });
    });

    it('serves a stored body when the fetch finds no connection', async () => {
      const state = store.body(1);
      await settle();
      ctrl.expectOne('https://api.test/api/entries/1').error(new ProgressEvent('error'));
      await settle();

      expect(state()).toEqual(STORED_BODY);
    });

    it('cancels the library lookup a failed fetch started when the body is forgotten', async () => {
      const state = store.body(1);
      await settle();
      ctrl.expectOne('https://api.test/api/entries/1').error(new ProgressEvent('error'));
      store.forget(1);
      await settle();

      expect(state()).toEqual({ status: 'loading' });
    });

    it('shows the error for a body it does not hold', async () => {
      const state = store.body(2);
      await settle();
      ctrl.expectOne('https://api.test/api/entries/2').error(new ProgressEvent('error'));
      await settle();

      expect(state()).toEqual({ status: 'error' });
    });
  });

  it('fetches the body on first request', async () => {
    const state = store.body(1);
    expect(state()).toEqual({ status: 'loading' });

    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { transcript: null, contentHtml: '<p>a</p>' }, aiSummary: null });

    expect(state()).toEqual({
      status: 'ok',
      html: '<p>a</p>',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    });
  });

  it('keeps the chapters the detail sends beside the body', async () => {
    const chapters = [
      { startSeconds: 0, title: 'A' },
      { startSeconds: 60, title: 'B' },
    ];
    const state = store.body(1);

    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { transcript: null, contentHtml: '<p>x</p>', chapters }, aiSummary: null });

    expect(state()).toEqual({
      status: 'ok',
      html: '<p>x</p>',
      chapters,
      transcript: null,
      summary: null,
      articleSite: null,
    });
  });

  it('reads no chapters as an empty list', async () => {
    const state = store.body(1);

    await settle();
    ctrl.expectOne('https://api.test/api/entries/1').flush({
      entry: { transcript: null, contentHtml: '<p>x</p>', chapters: null },
      aiSummary: null,
    });

    expect(state()).toEqual({
      status: 'ok',
      html: '<p>x</p>',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    });
  });

  it('answers a cache hit without a second request', async () => {
    store.body(1);
    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { transcript: null, contentHtml: '<p>a</p>' }, aiSummary: null });

    const second = store.body(1);
    await settle();

    expect(second()).toEqual({
      status: 'ok',
      html: '<p>a</p>',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    });
    ctrl.expectNone('https://api.test/api/entries/1');
  });

  it('de-dupes a request still in flight', async () => {
    const first = store.body(1);
    const second = store.body(1);
    await settle();

    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { transcript: null, contentHtml: '<p>a</p>' }, aiSummary: null });

    expect(first()).toEqual(second());
  });

  it('surfaces a failed fetch as an error state', async () => {
    const state = store.body(1);
    await settle();

    ctrl.expectOne('https://api.test/api/entries/1').flush('nope', {
      status: 500,
      statusText: 'Server Error',
    });

    expect(state()).toEqual({ status: 'error' });
  });

  it('keeps the transcript the detail sends beside the body', async () => {
    const transcript = {
      language: 'de',
      paragraphs: [
        { startSeconds: 0, speaker: 'Ada', text: 'Hallo' },
        { startSeconds: null, speaker: null, text: 'Welt' },
      ],
    };
    const state = store.body(1);

    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { contentHtml: '<p>x</p>', chapters: null, transcript }, aiSummary: null });

    expect(state()).toEqual({
      status: 'ok',
      html: '<p>x</p>',
      chapters: [],
      transcript,
      summary: null,
      articleSite: null,
    });
  });

  it('keeps the saved summary the detail sends beside the body', async () => {
    const state = store.body(1);
    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { transcript: null, contentHtml: '<p>x</p>' }, aiSummary: SAVED });

    expect(state()).toEqual(expect.objectContaining({ status: 'ok', summary: SAVED }));
  });

  it('keeps a written summary with the shown body and the stored one', async () => {
    const state = store.body(1);
    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { transcript: null, contentHtml: '<p>x</p>' }, aiSummary: null });

    store.keepSummary(1, SAVED);

    expect(state()).toEqual(expect.objectContaining({ status: 'ok', summary: SAVED }));
    expect(keepSummary).toHaveBeenCalledWith(1, SAVED);
  });

  it('seeds a body directly, skipping a request', async () => {
    store.seed(1, { contentHtml: '<p>seeded</p>', chapters: null, transcript: null }, SAVED);
    const state = store.body(1);
    await settle();

    expect(state()).toEqual({
      status: 'ok',
      html: '<p>seeded</p>',
      chapters: [],
      transcript: null,
      summary: SAVED,
      articleSite: null,
    });
    ctrl.expectNone('https://api.test/api/entries/1');
  });

  it('retry refetches a failed body', async () => {
    const state = store.body(1);
    await settle();
    ctrl.expectOne('https://api.test/api/entries/1').flush('nope', {
      status: 500,
      statusText: 'Server Error',
    });
    expect(state()).toEqual({ status: 'error' });

    store.retry(1);
    expect(state()).toEqual({ status: 'loading' });
    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { transcript: null, contentHtml: '<p>b</p>' }, aiSummary: null });

    expect(state()).toEqual({
      status: 'ok',
      html: '<p>b</p>',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    });
  });

  describe('refresh (#1502)', () => {
    async function shown(html: string) {
      const state = store.body(1);
      await settle();
      ctrl
        .expectOne('https://api.test/api/entries/1')
        .flush({ entry: { transcript: null, contentHtml: html }, aiSummary: null });
      return state;
    }

    it('refetches a shown body in place, without a loading state between', async () => {
      const state = await shown('<p>a</p>');

      store.refresh(1);
      await settle();
      expect(state()).toEqual({
        status: 'ok',
        html: '<p>a</p>',
        chapters: [],
        transcript: null,
        summary: null,
        articleSite: null,
      });
      ctrl
        .expectOne('https://api.test/api/entries/1')
        .flush({ entry: { transcript: null, contentHtml: '<p>b</p>' }, aiSummary: null });

      expect(state()).toEqual({
        status: 'ok',
        html: '<p>b</p>',
        chapters: [],
        transcript: null,
        summary: null,
        articleSite: null,
      });
    });

    it('keeps the shown body when the refetch fails', async () => {
      const state = await shown('<p>a</p>');

      store.refresh(1);
      await settle();
      ctrl.expectOne('https://api.test/api/entries/1').flush('nope', {
        status: 500,
        statusText: 'Server Error',
      });

      expect(state()).toEqual({
        status: 'ok',
        html: '<p>a</p>',
        chapters: [],
        transcript: null,
        summary: null,
        articleSite: null,
      });
    });

    it('cancels the fetch still on the wire and ends on the new body', async () => {
      const state = store.body(1);
      await settle();
      const first = ctrl.expectOne('https://api.test/api/entries/1');

      store.refresh(1);
      await settle();
      expect(first.cancelled).toBe(true);
      ctrl
        .expectOne('https://api.test/api/entries/1')
        .flush({ entry: { transcript: null, contentHtml: '<p>new</p>' }, aiSummary: null });

      expect(state()).toEqual({
        status: 'ok',
        html: '<p>new</p>',
        chapters: [],
        transcript: null,
        summary: null,
        articleSite: null,
      });
    });

    it('forgets a body so the next request fetches it afresh', async () => {
      await shown('<p>a</p>');

      store.forget(1);
      const state = store.body(1);
      await settle();
      ctrl
        .expectOne('https://api.test/api/entries/1')
        .flush({ entry: { transcript: null, contentHtml: '<p>b</p>' }, aiSummary: null });

      expect(state()).toEqual({
        status: 'ok',
        html: '<p>b</p>',
        chapters: [],
        transcript: null,
        summary: null,
        articleSite: null,
      });
    });

    it('merges what completing a fetched entry filled in, and cancels a body forgotten meanwhile', async () => {
      store.body(1);
      store.body(2);
      await settle();

      store.forget(2);
      expect(ctrl.expectOne('https://api.test/api/entries/2').cancelled).toBe(true);
      ctrl.expectOne('https://api.test/api/entries/1').flush({
        entry: { transcript: null, id: 1, contentHtml: '' },
        completed: { id: 1 },
        summary: null,
        articleSite: null,
      });

      expect(mergeCompleted.mock.calls).toEqual([[[{ id: 1 }]]]);
    });

    it('lays the state the detail carries over its row, unless changed since it was asked (#2779)', async () => {
      store.body(1);
      await settle();
      const request = ctrl.expectOne('https://api.test/api/entries/1');
      expect(detailStateAdopter).toHaveBeenCalledWith(1);
      expect(adoptState).not.toHaveBeenCalled();
      const entry = anEntry({ id: 1, isKept: true, savedSearches: [] });

      request.flush({ entry, completed: { id: 1 }, aiSummary: null });

      expect(adoptState).toHaveBeenCalledWith(entry);
    });

    it('fetches nothing for a body nobody has loaded', async () => {
      store.refresh(5);
      await settle();

      ctrl.expectNone('https://api.test/api/entries/5');
    });
  });

  it('evicts the least recently used body once the cache grows past its cap', async () => {
    for (let id = 1; id <= 50; id++) {
      store.body(id);
      await settle();
      ctrl.expectOne(`https://api.test/api/entries/${id}`).flush({
        entry: { contentHtml: `<p>${id}</p>` },
        summary: null,
        articleSite: null,
      });
    }
    // Touch id 1 so it is no longer the least recently used entry.
    store.body(1);
    await settle();
    ctrl.expectNone('https://api.test/api/entries/1');

    // Entry 51 pushes the cache past its cap of 50 — id 2, now the oldest, is evicted.
    store.body(51);
    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/51')
      .flush({ entry: { transcript: null, contentHtml: '<p>51</p>' }, aiSummary: null });

    store.body(2);
    await settle();
    ctrl
      .expectOne('https://api.test/api/entries/2')
      .flush({ entry: { transcript: null, contentHtml: '<p>2</p>' }, aiSummary: null });
  });

  it('lets an evicted body still on the wire land in the signal a view holds', async () => {
    const evicted = store.body(1);
    for (let id = 2; id <= 51; id++) store.body(id);
    store.body(1);
    await settle();

    const [first, again] = ctrl.match('https://api.test/api/entries/1');
    expect(first.cancelled).toBe(false);
    first.flush({ entry: { transcript: null, contentHtml: '<p>1</p>' }, aiSummary: null });
    again.flush({ entry: { transcript: null, contentHtml: '<p>1</p>' }, aiSummary: null });
    ctrl
      .match((request) => request.url.startsWith('https://api.test/api/entries/'))
      .forEach((request) =>
        request.flush({ entry: { transcript: null, contentHtml: '' }, aiSummary: null }),
      );

    expect(evicted()).toEqual({
      status: 'ok',
      html: '<p>1</p>',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    });
  });

  it("never shows one entry's body under another, whichever lands first", async () => {
    const first = store.body(1);
    const second = store.body(2);
    await settle();

    ctrl
      .expectOne('https://api.test/api/entries/2')
      .flush({ entry: { transcript: null, contentHtml: '<p>B</p>' }, aiSummary: null });
    ctrl
      .expectOne('https://api.test/api/entries/1')
      .flush({ entry: { transcript: null, contentHtml: '<p>A</p>' }, aiSummary: null });

    expect(second()).toEqual({
      status: 'ok',
      html: '<p>B</p>',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    });
    expect(first()).toEqual({
      status: 'ok',
      html: '<p>A</p>',
      chapters: [],
      transcript: null,
      summary: null,
      articleSite: null,
    });
  });

  describe('when the signed-in identity changes', () => {
    it('cancels a request still on the wire for the previous account', async () => {
      store.body(1);
      await settle();
      const testRequest = ctrl.expectOne('https://api.test/api/entries/1');

      tokens.clear();
      TestBed.tick();

      expect(testRequest.cancelled).toBe(true);
    });

    it('never sends a request asked for just before the account changed', async () => {
      store.body(1);
      tokens.clear();
      TestBed.tick();
      await settle();

      ctrl.expectNone('https://api.test/api/entries/1');
    });

    it('refetches for the next signed-in account', async () => {
      store.body(1);
      await settle();
      ctrl
        .expectOne('https://api.test/api/entries/1')
        .flush({ entry: { transcript: null, contentHtml: '<p>a</p>' }, aiSummary: null });

      tokens.clear();
      tokens.set('user-b.jwt');
      TestBed.tick();

      const state = store.body(1);
      expect(state()).toEqual({ status: 'loading' });
      await settle();
      ctrl
        .expectOne('https://api.test/api/entries/1')
        .flush({ entry: { transcript: null, contentHtml: '<p>b</p>' }, aiSummary: null });
      expect(state()).toEqual({
        status: 'ok',
        html: '<p>b</p>',
        chapters: [],
        transcript: null,
        summary: null,
        articleSite: null,
      });
    });
  });
});
