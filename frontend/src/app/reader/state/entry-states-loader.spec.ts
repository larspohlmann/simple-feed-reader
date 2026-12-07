import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, throwError } from 'rxjs';
import { anEntry, anEntryState } from '../../../testing/entry-testing';
import { TokenStore } from '../../core/auth/token.store';
import { EntryStateDto } from '../models';
import { ReaderApi } from '../reader-api';
import { SocialPostApi } from '../social-post-api';
import { EntryRowCache } from './entry-row-cache';
import { EntryStatesLoader } from './entry-states-loader';

describe('EntryStatesLoader', () => {
  let answers: Subject<EntryStateDto[]>[];
  let readerApi: { entryStates: jest.Mock };
  let rows: EntryRowCache;
  let loader: EntryStatesLoader;
  let tokens: TokenStore;

  const holdRows = (...ids: number[]) => {
    const held = rows.cached(ids.map((id) => anEntry({ id })));
    rows.hold(held, new Set(ids));
  };
  const range = (from: number, count: number) =>
    Array.from({ length: count }, (_unused, index) => from + index);

  beforeEach(() => {
    localStorage.clear();
    answers = [];
    readerApi = {
      entryStates: jest.fn(() => {
        const answer = new Subject<EntryStateDto[]>();
        answers.push(answer);
        return answer;
      }),
    };
    TestBed.configureTestingModule({
      providers: [
        { provide: ReaderApi, useValue: readerApi },
        { provide: SocialPostApi, useValue: {} },
      ],
    });
    tokens = TestBed.inject(TokenStore);
    tokens.set('account-a.jwt');
    rows = TestBed.inject(EntryRowCache);
    loader = TestBed.inject(EntryStatesLoader);
    TestBed.tick();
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
    rows.settleStates([1]);

    loader.load([1, 2]);

    expect(readerApi.entryStates).toHaveBeenCalledWith([2]);
  });

  it('retries once, then settles', () => {
    readerApi.entryStates.mockImplementation(() =>
      throwError(() => new HttpErrorResponse({ status: 500 })),
    );
    holdRows(1, 2);
    const settle = jest.spyOn(rows, 'settleStates');

    loader.load([1, 2]);

    expect(readerApi.entryStates).toHaveBeenCalledTimes(2);
    expect(settle).toHaveBeenCalledWith([1, 2]);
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
