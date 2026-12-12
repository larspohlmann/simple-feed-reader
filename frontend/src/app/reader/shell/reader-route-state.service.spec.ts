import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { BehaviorSubject, Subject } from 'rxjs';
import { anEntry } from '../../../testing/entry-testing';
import { EntryBodyService } from '../article/content/entry-body.service';
import { ListPreferences } from '../list/list-preferences.service';
import { EntryDto } from '../models';
import { EntryDetailResponse } from '../state/completed-entry';
import { AccountViewContext } from '../query/account-view-context';
import { ReaderApi } from '../reader-api';
import { EntriesStore } from '../state/entries.store';
import { EntryRowCache } from '../state/entry-row-cache';
import { TrendingWindowService } from '../trending/trending-window.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { OfflineReading } from '../../offline/reading/offline-reading.service';
import { LinkReaderNavigation } from './link-reader-navigation.service';
import { ListCover } from './list-cover';
import { ReaderRouteState } from './reader-route-state.service';

describe('ReaderRouteState', () => {
  const STORED = anEntry({ id: 514, isKept: true, title: 'Stored' });
  const DETAIL = { contentHtml: '<p>stored</p>', chapters: [], transcript: null };
  const SAVED_SUMMARY = {
    text: 'Saved.',
    source: 'reader' as const,
    model: 'Mistral Small',
    createdAt: '2026-12-12T10:00:00Z',
  };
  let detailAnswer: Subject<EntryDetailResponse>;
  let entries: {
    entries: ReturnType<typeof signal<EntryDto[]>>;
    entry: jest.Mock;
    holdUnlisted: jest.Mock;
    releaseUnlisted: jest.Mock;
  };
  let seed: jest.Mock;
  let findEntry: jest.Mock;
  let findBody: jest.Mock;
  const adoptState = jest.fn();

  const settle = () => new Promise((resolve) => setTimeout(resolve));

  beforeEach(() => {
    detailAnswer = new Subject();
    entries = {
      entries: signal<EntryDto[]>([]),
      entry: jest.fn(() => null),
      holdUnlisted: jest.fn(),
      releaseUnlisted: jest.fn(),
    };
    seed = jest.fn();
    findEntry = jest.fn(async (id: number) => (id === 514 ? STORED : null));
    findBody = jest.fn(async (id: number) =>
      id === 514 ? { detail: DETAIL, aiSummary: SAVED_SUMMARY } : null,
    );
    TestBed.configureTestingModule({
      providers: [
        ReaderRouteState,
        {
          provide: ActivatedRoute,
          useValue: {
            queryParamMap: new BehaviorSubject(convertToParamMap({ entry: '514-stored' })),
            paramMap: new BehaviorSubject(convertToParamMap({})),
          },
        },
        { provide: Router, useValue: { navigate: jest.fn() } },
        { provide: ReaderApi, useValue: { entry: jest.fn(() => detailAnswer) } },
        { provide: EntryBodyService, useValue: { seed } },
        { provide: EntryRowCache, useValue: { detailStateAdopter: jest.fn(() => adoptState) } },
        { provide: EntriesStore, useValue: entries },
        { provide: ListCover, useValue: { list: signal(null) } },
        {
          provide: ListPreferences,
          useValue: {
            appliedTo: (selection: unknown) => selection,
            endSearch: jest.fn(),
            ready: signal(true),
          },
        },
        { provide: LinkReaderNavigation, useValue: { opened: signal(null) } },
        {
          provide: AccountViewContext,
          useValue: { context: signal({ trending: false, trendingWindow: '24h' }) },
        },
        { provide: TrendingWindowService, useValue: { set: jest.fn() } },
        { provide: PreferencesService, useValue: { trendingConfirmed: signal(true) } },
        { provide: OfflineReading, useValue: { findEntry, findBody } },
      ],
    });
    TestBed.inject(ReaderRouteState);
    TestBed.tick();
  });

  it('opens a deep link to a stored entry with its body when its request fails (#2830)', async () => {
    detailAnswer.error(new Error('offline'));
    await settle();

    expect(entries.holdUnlisted).toHaveBeenCalledWith(STORED, adoptState);
    expect(seed).toHaveBeenCalledWith(514, DETAIL, SAVED_SUMMARY);
  });

  it('holds nothing when the library does not hold the entry either', async () => {
    findEntry.mockResolvedValue(null);
    detailAnswer.error(new Error('offline'));
    await settle();

    expect(entries.holdUnlisted).not.toHaveBeenCalled();
    expect(seed).not.toHaveBeenCalled();
  });
});
