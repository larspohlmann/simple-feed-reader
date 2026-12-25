import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { DestroyRef, EnvironmentInjector, createEnvironmentInjector } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { EpubExportDto } from '../../reader/export/epub-exports-api';
import { WATCH_POLL_MS } from '../watched-list';
import { EpubExportsStore } from './epub-exports.store';

const URL = '/api/exports/epub';
const BAD_GATEWAY = { status: 502, statusText: 'Bad Gateway' };
const NOT_FOUND = { status: 404, statusText: 'Not Found' };
const CONFLICT = { status: 409, statusText: 'Conflict' };

function anExport(over: Partial<EpubExportDto> = {}): EpubExportDto {
  return {
    id: 1,
    name: 'Tech',
    status: 'ready',
    articleCount: 25,
    preparedCount: 25,
    sizeBytes: 4_404_019,
    createdAt: '2026-12-25T10:40:00+00:00',
    ...over,
  };
}

describe('EpubExportsStore', () => {
  let http: HttpTestingController;
  let store: EpubExportsStore;

  function openPage(): EnvironmentInjector {
    const page = createEnvironmentInjector([], TestBed.inject(EnvironmentInjector));
    store.watch(page.get(DestroyRef));
    return page;
  }

  const answerList = (exports: EpubExportDto[]): void =>
    http.expectOne({ method: 'GET', url: URL }).flush({ exports });

  function openPageWith(exports: EpubExportDto[]): EnvironmentInjector {
    const page = openPage();
    answerList(exports);
    return page;
  }

  const ids = (): number[] => store.exports().map((entry) => entry.id);
  const deletion = (id: number) => http.expectOne({ method: 'DELETE', url: `${URL}/${id}` });
  const retrial = (id: number) => http.expectOne({ method: 'POST', url: `${URL}/${id}/retry` });

  beforeEach(() => {
    jest.useFakeTimers();
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    store = TestBed.inject(EpubExportsStore);
  });

  afterEach(() => {
    http.verify();
    jest.useRealTimers();
    localStorage.clear();
  });

  it('lists the exports once a page watches them', () => {
    openPage();
    expect([ids(), store.hasLoaded()]).toEqual([[], false]);

    answerList([anExport({ id: 2 }), anExport()]);

    expect([ids(), store.hasLoaded()]).toEqual([[2, 1], true]);
  });

  it.each(['queued', 'preparing'] as const)(
    'asks again five seconds after the answer while one is %s, until none is',
    (status) => {
      openPageWith([anExport(), anExport({ id: 2, status })]);
      jest.advanceTimersByTime(WATCH_POLL_MS - 1);
      http.expectNone(URL);
      jest.advanceTimersByTime(1);

      answerList([anExport(), anExport({ id: 2 })]);
      jest.advanceTimersByTime(WATCH_POLL_MS);

      http.expectNone(URL);
    },
  );

  it('asks no more once the page is gone', () => {
    openPageWith([anExport({ status: 'queued' })]).destroy();

    jest.advanceTimersByTime(WATCH_POLL_MS);

    http.expectNone(URL);
  });

  it('keeps the list when a poll fails, says why and goes on', () => {
    openPageWith([anExport({ status: 'queued' })]);
    jest.advanceTimersByTime(WATCH_POLL_MS);
    http.expectOne(URL).flush(null, BAD_GATEWAY);

    expect([ids(), store.loadError()?.status]).toEqual([[1], 502]);

    jest.advanceTimersByTime(WATCH_POLL_MS);
    answerList([anExport()]);
    expect(store.loadError()).toBeNull();
  });

  it('takes a deleted export off at once and leaves it off', () => {
    openPageWith([anExport(), anExport({ id: 2 })]);

    store.remove(1);
    expect(ids()).toEqual([2]);
    deletion(1).flush(null);

    expect([ids(), store.actionError()]).toEqual([[2], null]);
  });

  it('brings a refused deletion back in its place, with the message', () => {
    openPageWith([anExport(), anExport({ id: 2 }), anExport({ id: 3 })]);

    store.remove(2);
    deletion(2).flush(null, BAD_GATEWAY);

    expect([ids(), store.actionError()?.status]).toEqual([[1, 2, 3], 502]);
  });

  it('takes an export that was gone already as deleted', () => {
    openPageWith([anExport()]);

    store.remove(1);
    deletion(1).flush(null, NOT_FOUND);

    expect([ids(), store.actionError()]).toEqual([[], null]);
  });

  it('does not let a poll that was on its way bring a deleted row back', () => {
    openPageWith([anExport({ status: 'queued' })]);
    jest.advanceTimersByTime(WATCH_POLL_MS);
    const poll = http.expectOne({ method: 'GET', url: URL });

    store.remove(1);
    deletion(1).flush(null);
    if (!poll.cancelled) poll.flush({ exports: [anExport({ status: 'queued' })] });

    expect(ids()).toEqual([]);
    answerList([]);
  });

  it('keeps a row off while its deletion is out, whatever a poll answers', () => {
    openPageWith([anExport({ status: 'queued' })]);
    store.remove(1);
    jest.advanceTimersByTime(WATCH_POLL_MS);
    answerList([anExport({ status: 'queued' })]);

    expect(ids()).toEqual([]);
    deletion(1).flush(null);
  });

  it('turns a retried row to queued with the answer and polls', () => {
    openPageWith([anExport({ status: 'failed' })]);

    store.retry(1);
    store.retry(1);
    expect([...store.busyIds()]).toEqual([1]);
    retrial(1).flush({ export: anExport({ status: 'queued' }) });

    expect([store.exports()[0].status, store.busyIds().size]).toEqual(['queued', 0]);
    jest.advanceTimersByTime(WATCH_POLL_MS);
    answerList([anExport()]);
  });

  it('loads the list again when a retry finds the state changed', async () => {
    openPageWith([anExport({ status: 'failed' })]);

    store.retry(1);
    retrial(1).flush(null, CONFLICT);
    await Promise.resolve();

    answerList([anExport()]);
    expect([store.exports()[0].status, store.actionError()]).toEqual(['ready', null]);
  });

  it('loads again on demand after a failed load', () => {
    openPage();
    http.expectOne(URL).flush(null, BAD_GATEWAY);

    store.reload();

    expect(store.loadError()).toBeNull();
    answerList([anExport()]);
    expect([ids(), store.hasLoaded()]).toEqual([[1], true]);
  });

  it('loads again after a change when the last load failed', () => {
    openPageWith([anExport({ status: 'queued' }), anExport({ id: 2 })]);
    jest.advanceTimersByTime(WATCH_POLL_MS);
    http.expectOne(URL).flush(null, BAD_GATEWAY);

    store.remove(2);
    deletion(2).flush(null);

    answerList([anExport()]);
    expect([ids(), store.loadError()]).toEqual([[1], null]);
  });

  it('shows nothing of one account to the next, not even an answer on its way', () => {
    openPageWith([anExport({ status: 'queued' })]);
    jest.advanceTimersByTime(WATCH_POLL_MS);
    const poll = http.expectOne(URL);
    store.remove(1);
    const removal = deletion(1);

    TestBed.inject(TokenStore).set('another.account.token');
    TestBed.tick();

    expect([ids(), store.hasLoaded()]).toEqual([[], false]);
    expect([poll.cancelled, removal.cancelled]).toEqual([true, true]);
  });
});
