import { TestBed } from '@angular/core/testing';
import { WritableSignal, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';
import { anEntry, anEntryState } from '../../../testing/entry-testing';
import { TokenStore } from '../../core/auth/token.store';
import { EntryStateDto } from '../models';
import { ReaderApi } from '../reader-api';
import { SocialPostApi } from '../social-post-api';
import { EntryRowCache } from './entry-row-cache';
import { EntryStatesLoader } from './entry-states-loader';
import { ConnectivityService } from '../../offline/connectivity.service';

describe('EntryStatesLoader', () => {
  let answers: Subject<EntryStateDto[]>[];
  let readerApi: { entryStates: jest.Mock; updateState: jest.Mock };
  let rows: EntryRowCache;
  let loader: EntryStatesLoader;
  let tokens: TokenStore;
  let offline: WritableSignal<boolean>;

  const holdRows = (...ids: number[]) => {
    const held = rows.cached(ids.map((id) => anEntry({ id })));
    rows.hold(held, new Set(ids));
  };
  const range = (from: number, count: number) =>
    Array.from({ length: count }, (_unused, index) => from + index);

  beforeEach(() => {
    localStorage.clear();
    answers = [];
    offline = signal(false);
    readerApi = {
      entryStates: jest.fn(() => {
        const answer = new Subject<EntryStateDto[]>();
        answers.push(answer);
        return answer;
      }),
      updateState: jest.fn(() => of({ state: { isDeleted: false } })),
    };
    TestBed.configureTestingModule({
      providers: [
        { provide: ReaderApi, useValue: readerApi },
        { provide: SocialPostApi, useValue: {} },
        { provide: ConnectivityService, useValue: { offline } },
      ],
    });
    tokens = TestBed.inject(TokenStore);
    tokens.set('account-a.jwt');
    rows = TestBed.inject(EntryRowCache);
    loader = TestBed.inject(EntryStatesLoader);
    TestBed.tick();
  });

  it('sends nothing while offline, so no failed answer wipes what the rows show (#2830)', () => {
    holdRows(1, 2);
    offline.set(true);

    loader.load([1]);
    loader.refresh([2]);

    expect(readerApi.entryStates).not.toHaveBeenCalled();
    expect(rows.entry(1)?.stateLoaded).toBe(false);
  });

  it('requests each unloaded id once, in chunks of 300', () => {
    const ids = range(1, 650);
    holdRows(...ids);

    loader.load(ids);
    loader.load(ids);

    expect(readerApi.entryStates.mock.calls.map(([asked]) => asked.length)).toEqual([300, 300, 50]);
    expect(readerApi.entryStates.mock.calls.flatMap(([asked]) => asked)).toEqual(ids);
  });

  it('asks nothing for rows already loaded', () => {
    holdRows(1, 2);
    rows.adoptStates([], [1], rows.changesSince([1]));

    loader.load([1, 2]);

    expect(readerApi.entryStates).toHaveBeenCalledWith([2]);
  });

  it('retries once, then settles', () => {
    readerApi.entryStates.mockImplementation(() =>
      throwError(() => new HttpErrorResponse({ status: 500 })),
    );
    holdRows(1, 2);
    const adopt = jest.spyOn(rows, 'adoptStates');

    loader.load([1, 2]);

    expect(readerApi.entryStates).toHaveBeenCalledTimes(2);
    expect(adopt).toHaveBeenCalledWith([], [1, 2], expect.any(Function));
    expect(rows.entry(1)?.stateLoaded).toBe(true);
  });

  it('drops an answer that lands after an identity change', () => {
    holdRows(1);
    loader.load([1]);
    const adopt = jest.spyOn(rows, 'adoptStates');

    tokens.set('account-b.jwt');
    TestBed.tick();
    answers[0].next([anEntryState({ id: 1, isFavorite: true })]);
    answers[0].complete();

    expect(adopt).not.toHaveBeenCalled();
  });

  it('drops a failure that lands after an identity change', () => {
    holdRows(1);
    loader.load([1]);
    const adopt = jest.spyOn(rows, 'adoptStates');

    tokens.set('account-b.jwt');
    TestBed.tick();
    answers[0].error(new HttpErrorResponse({ status: 500 }));
    answers[1]?.error(new HttpErrorResponse({ status: 500 }));

    expect(adopt).not.toHaveBeenCalled();
  });

  it('an answer that left before a favourite settled does not undo it', () => {
    holdRows(1);
    loader.load([1]);

    rows.saveState(1, { isFavorite: true }, { onFailed: jest.fn() });
    answers[0].next([anEntryState({ id: 1, isFavorite: false })]);
    answers[0].complete();

    expect(rows.entry(1)).toEqual(expect.objectContaining({ isFavorite: true, stateLoaded: true }));
  });

  it('refresh asks again for rows already loaded, which stay loaded meanwhile', () => {
    holdRows(1, 2);
    rows.adoptStates([anEntryState({ id: 1, likeCount: 3 })], [1], rows.changesSince([1]));

    loader.refresh([1, 2]);
    loader.refresh([1, 2]);

    expect(readerApi.entryStates.mock.calls).toEqual([[[1, 2]]]);
    expect(rows.entry(1)).toEqual(expect.objectContaining({ likeCount: 3, stateLoaded: true }));
    answers[0].next([anEntryState({ id: 1, likeCount: 5 })]);
    answers[0].complete();
    expect(rows.entry(1)).toEqual(expect.objectContaining({ likeCount: 5, stateLoaded: true }));
  });

  it('a late page-1 answer does not touch page-2 rows', () => {
    holdRows(1, 2);

    loader.load([1]);
    loader.load([2]);
    answers[1].next([anEntryState({ id: 2, isKept: true })]);
    answers[1].complete();
    answers[0].next([anEntryState({ id: 1, isFavorite: true })]);
    answers[0].complete();

    expect(rows.entry(1)).toEqual(
      expect.objectContaining({ isFavorite: true, isKept: false, stateLoaded: true }),
    );
    expect(rows.entry(2)).toEqual(
      expect.objectContaining({ isFavorite: false, isKept: true, stateLoaded: true }),
    );
  });
});
