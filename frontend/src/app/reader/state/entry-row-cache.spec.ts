import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';
import { anEntry, anEntryState } from '../../../testing/entry-testing';
import { ReaderApi } from '../reader-api';
import { SocialPostApi } from '../social-post-api';
import { EntryDto } from '../models';
import { EntryRowCache } from './entry-row-cache';
import { EntrySocialActs } from './entry-social-acts';
import { pickEntryState } from './entry-state';

describe('EntryRowCache', () => {
  let readerApi: { updateState: jest.Mock };
  let socialPosts: { like: jest.Mock; unlike: jest.Mock; vote: jest.Mock };
  let cache: EntryRowCache;
  let socialActs: EntrySocialActs;

  const social = { network: 'lemmy' as const, isLiked: false, canLike: true, isOwn: false };
  const buildCopy = (
    id: number,
    canonicalItemId: number | null,
    overrides: Partial<EntryDto> = {},
  ) => anEntry({ id, canonicalItemId, social, myVote: 0, score: 10, ...overrides });
  const holdEntries = (...entries: EntryDto[]) => {
    const held = cache.cached(entries);
    const ids = entries.map((entry) => entry.id);
    cache.hold(held, new Set(ids));
    cache.adoptStates(entries.map(pickEntryState), ids, cache.changesSince(ids));
  };
  const readShownEntry = (id: number) => cache.entry(id) as EntryDto;

  beforeEach(() => {
    readerApi = { updateState: jest.fn(() => of({ state: { isDeleted: false } })) };
    socialPosts = {
      like: jest.fn(() => of({ isLiked: true, likeCount: null })),
      unlike: jest.fn(() => of({ isLiked: false, likeCount: null })),
      vote: jest.fn(() => of({ myVote: 1, score: 11 })),
    };
    TestBed.configureTestingModule({
      providers: [
        { provide: ReaderApi, useValue: readerApi },
        { provide: SocialPostApi, useValue: socialPosts },
      ],
    });
    cache = TestBed.inject(EntryRowCache);
    socialActs = TestBed.inject(EntrySocialActs);
  });

  it('saveState read on a copy patches the other copy and sends one request', () => {
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));

    cache.saveState(1, { isViewed: true }, { onFailed: jest.fn() });

    expect(readShownEntry(2)).toEqual(expect.objectContaining({ isViewed: true, isHidden: true }));
    expect(readerApi.updateState).toHaveBeenCalledTimes(1);
  });

  it('saveState rolls the row back and reports the parsed problem when the save fails', () => {
    readerApi.updateState.mockReturnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    holdEntries(buildCopy(1, null));
    const onFailed = jest.fn();

    cache.saveState(1, { isFavorite: true }, { onFailed });

    expect(readShownEntry(1).isFavorite).toBe(false);
    expect(onFailed).toHaveBeenCalledWith(
      expect.objectContaining({ status: 500, type: 'about:blank' }),
    );
  });

  it('saveState leaves the other copy’s favourite alone', () => {
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));

    cache.saveState(1, { isFavorite: true }, { onFailed: jest.fn() });

    expect(readShownEntry(1).isFavorite).toBe(true);
    expect(readShownEntry(2).isFavorite).toBe(false);
  });

  it('saveState reports a saved post the server deleted with its last flag (#2756)', () => {
    readerApi.updateState.mockReturnValue(of({ state: { isDeleted: true } }));
    holdEntries(buildCopy(1, null, { isKept: true }));
    const onSaved = jest.fn();
    const onDeleted = jest.fn();

    cache.saveState(1, { isKept: false }, { onFailed: jest.fn(), onSaved, onDeleted });

    expect(onSaved).toHaveBeenCalled();
    expect(onDeleted).toHaveBeenCalled();
  });

  it('saveState reports no deletion when the entry stays', () => {
    holdEntries(buildCopy(1, null, { isKept: true }));
    const onDeleted = jest.fn();

    cache.saveState(1, { isKept: false }, { onFailed: jest.fn(), onDeleted });

    expect(onDeleted).not.toHaveBeenCalled();
  });

  it('saveState tells of a saved keep or unkeep with the kept flag the server answered', () => {
    readerApi.updateState.mockReturnValue(of({ state: { isKept: false, isDeleted: false } }));
    holdEntries(buildCopy(1, null, { isKept: true }));
    const changes: unknown[] = [];
    cache.keptChanges.subscribe((change) => changes.push(change));

    cache.saveState(1, { isKept: false }, { onFailed: jest.fn() });

    expect(changes).toEqual([{ entryId: 1, isKept: false }]);
  });

  it('saveState tells of no kept change for another flag or a failed save', () => {
    holdEntries(buildCopy(1, null));
    const changes: unknown[] = [];
    cache.keptChanges.subscribe((change) => changes.push(change));

    cache.saveState(1, { isFavorite: true }, { onFailed: jest.fn() });
    readerApi.updateState.mockReturnValue(throwError(() => new HttpErrorResponse({ status: 500 })));
    cache.saveState(1, { isKept: true }, { onFailed: jest.fn() });

    expect(changes).toEqual([]);
  });

  it('markHiddenLocally restyles every copy', () => {
    holdEntries(buildCopy(1, 7), buildCopy(2, 7), buildCopy(3, 8));

    cache.markHiddenLocally([1]);

    expect([
      readShownEntry(1).isHidden,
      readShownEntry(2).isHidden,
      readShownEntry(3).isHidden,
    ]).toEqual([true, true, false]);
  });

  it('an article’s patch touches only itself', () => {
    holdEntries(buildCopy(1, null), buildCopy(2, null));

    cache.saveState(1, { isViewed: true }, { onFailed: jest.fn() });
    socialActs.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });

    expect(readShownEntry(2)).toEqual(
      expect.objectContaining({ isViewed: false, isHidden: false, myVote: 0, score: 10 }),
    );
  });

  describe('label changes (#2581)', () => {
    const work = { id: 3, name: 'Work', color: null, icon: null };
    const home = { id: 4, name: 'Home', color: null, icon: null };
    const failWith500 = (request: Subject<never>) =>
      request.error(new HttpErrorResponse({ status: 500 }));

    it('shows an attached label at once, on the entry alone and not on its copies', () => {
      holdEntries(buildCopy(1, 7), buildCopy(2, 7));

      cache.attachLabel(1, work, new Subject()).subscribe();

      expect(readShownEntry(1).labels).toEqual([work]);
      expect(readShownEntry(2).labels).toEqual([]);
    });

    it('takes a failed attach back off the row', () => {
      holdEntries(buildCopy(1, null, { labels: [work] }));
      const failing = new Subject<never>();

      cache.attachLabel(1, home, failing).subscribe({ error: jest.fn() });
      failWith500(failing);

      expect(readShownEntry(1).labels).toEqual([work]);
    });

    it('undoes only the failed change when two changes on one row are out', () => {
      holdEntries(buildCopy(1, null, { labels: [work] }));
      const attaching = new Subject<never>();

      cache.attachLabel(1, home, attaching).subscribe({ error: jest.fn() });
      cache.detachLabel(1, work, new Subject()).subscribe();
      failWith500(attaching);

      expect(readShownEntry(1).labels).toEqual([]);
    });

    it('puts a failed detach back beside a change made since', () => {
      holdEntries(buildCopy(1, null, { labels: [work] }));
      const detaching = new Subject<never>();

      cache.detachLabel(1, work, detaching).subscribe({ error: jest.fn() });
      cache.attachLabel(1, home, new Subject()).subscribe();
      failWith500(detaching);

      expect(readShownEntry(1).labels).toEqual([home, work]);
    });

    it('keeps every change on the wire over a reload that lands meanwhile', () => {
      holdEntries(buildCopy(1, null, { labels: [work] }));

      cache.attachLabel(1, home, new Subject()).subscribe();
      cache.detachLabel(1, work, new Subject()).subscribe();
      holdEntries(buildCopy(1, null, { labels: [work] }));

      expect(readShownEntry(1).labels).toEqual([home]);
    });

    it('lets a reload show the server once a change has settled', () => {
      holdEntries(buildCopy(1, null));

      cache.attachLabel(1, work, of(undefined)).subscribe();
      holdEntries(buildCopy(1, null));

      expect(readShownEntry(1).labels).toEqual([]);
    });
  });

  describe('a label edited (name, colour or icon) or deleted elsewhere (#2581)', () => {
    const work = { id: 3, name: 'Work', color: null, icon: null };
    const home = { id: 4, name: 'Home', color: null, icon: null };

    it('shows the new name, colour and icon on every held row, each row keeping its label order', () => {
      holdEntries(buildCopy(1, null, { labels: [home, work] }), buildCopy(2, null));
      const errands = { id: 3, name: 'Errands', color: '#ff8800', icon: 'restaurant' };

      cache.restyleLabelLocally(errands);

      expect(readShownEntry(1).labels).toEqual([home, errands]);
      expect(readShownEntry(2).labels).toEqual([]);
    });

    it('drops the pill from every held row', () => {
      holdEntries(
        buildCopy(1, null, { labels: [home, work] }),
        buildCopy(2, null, { labels: [work] }),
      );

      cache.dropLabelLocally(3);

      expect(readShownEntry(1).labels).toEqual([home]);
      expect(readShownEntry(2).labels).toEqual([]);
    });

    it('drops the pill from the rows it came off alone', () => {
      holdEntries(
        buildCopy(1, null, { labels: [home, work] }),
        buildCopy(2, null, { labels: [work] }),
      );

      cache.takeLabelOffLocally([1], work);

      expect(readShownEntry(1).labels).toEqual([home]);
      expect(readShownEntry(2).labels).toEqual([work]);
    });

    it('keeps the pill the reader is putting on a row it came off', () => {
      holdEntries(buildCopy(1, null));
      cache.attachLabel(1, work, new Subject()).subscribe();

      cache.takeLabelOffLocally([1], work);

      expect(readShownEntry(1).labels).toEqual([work]);
    });
  });

  describe('per-user state (#2779)', () => {
    const work = { id: 3, name: 'Work', color: null, icon: null };
    const cacheRows = (...entries: EntryDto[]) => {
      const held = cache.cached(entries);
      cache.hold(held, new Set(entries.map((entry) => entry.id)));
    };

    it('strips state keys from a list row and starts it unloaded', () => {
      cacheRows(anEntry({ id: 1, isFavorite: true, labels: [work], likeCount: 4 }));

      expect(readShownEntry(1)).toEqual(
        expect.objectContaining({
          isFavorite: false,
          labels: [],
          likeCount: null,
          stateLoaded: false,
        }),
      );
    });

    it('keeps last-known state on a reload', () => {
      cacheRows(anEntry({ id: 1 }));
      cache.adoptStates([anEntryState({ id: 1, isFavorite: true })], [1], cache.changesSince([1]));

      cacheRows(anEntry({ id: 1, isFavorite: false }));

      expect(readShownEntry(1)).toEqual(
        expect.objectContaining({ isFavorite: true, stateLoaded: true }),
      );
    });

    it('adoptStates never overwrites a field on the wire', () => {
      readerApi.updateState.mockReturnValue(new Subject());
      cacheRows(anEntry({ id: 1 }));

      cache.saveState(1, { isFavorite: true }, { onFailed: jest.fn() });
      cache.adoptStates(
        [anEntryState({ id: 1, isFavorite: false, isKept: true })],
        [1],
        () => false,
      );

      expect(readShownEntry(1)).toEqual(
        expect.objectContaining({ isFavorite: true, isKept: true, stateLoaded: true }),
      );
    });

    it('adoptStates skips labels while a label change is pending', () => {
      cacheRows(anEntry({ id: 1 }));

      cache.attachLabel(1, work, new Subject()).subscribe();
      cache.adoptStates([anEntryState({ id: 1, labels: [], isKept: true })], [1], () => false);

      expect(readShownEntry(1)).toEqual(
        expect.objectContaining({ labels: [work], isKept: true, stateLoaded: true }),
      );
    });

    it('adoptStates marks requested ids missing from the answer as loaded', () => {
      cacheRows(anEntry({ id: 1 }), anEntry({ id: 2 }), anEntry({ id: 3 }));

      cache.adoptStates(
        [anEntryState({ id: 1, isKept: true })],
        [1, 2],
        cache.changesSince([1, 2]),
      );

      expect(readShownEntry(2)).toEqual(
        expect.objectContaining({ isKept: false, stateLoaded: true }),
      );
      expect(readShownEntry(3).stateLoaded).toBe(false);
    });

    it('a state answer that left before a settled favourite does not undo it', () => {
      cacheRows(anEntry({ id: 1 }), anEntry({ id: 2 }));
      const changedSince = cache.changesSince([1, 2]);

      cache.saveState(1, { isFavorite: true }, { onFailed: jest.fn() });
      cache.adoptStates(
        [anEntryState({ id: 1, isFavorite: false }), anEntryState({ id: 2, isKept: true })],
        [1, 2],
        changedSince,
      );

      expect(readShownEntry(1)).toEqual(
        expect.objectContaining({ isFavorite: true, stateLoaded: true }),
      );
      expect(readShownEntry(2).isKept).toBe(true);
    });

    it('a state answer that left before a local share does not undo it', () => {
      cacheRows(anEntry({ id: 1 }));
      const changedSince = cache.changesSince([1]);

      cache.markSharedLocally(1);
      cache.adoptStates([anEntryState({ id: 1, isShared: false })], [1], changedSince);

      expect(readShownEntry(1).isShared).toBe(true);
    });

    it('a state answer that left before a like mirrored onto a copy does not undo it', () => {
      cacheRows(buildCopy(1, 7), buildCopy(2, 7));
      cache.adoptStates(
        [pickEntryState(buildCopy(1, 7)), pickEntryState(buildCopy(2, 7))],
        [1, 2],
        cache.changesSince([1, 2]),
      );
      const changedSince = cache.changesSince([2]);

      socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });
      cache.adoptStates([pickEntryState(buildCopy(2, 7))], [2], changedSince);

      expect(readShownEntry(2).social?.isLiked).toBe(true);
    });

    it('an empty answer marks rows loaded with what they have', () => {
      cacheRows(anEntry({ id: 1 }), anEntry({ id: 2 }));

      cache.adoptStates([], [1], cache.changesSince([1]));

      expect(readShownEntry(1)).toEqual(
        expect.objectContaining({ isFavorite: false, stateLoaded: true }),
      );
      expect(readShownEntry(2).stateLoaded).toBe(false);
    });

    it('re-adopting an identical answer keeps the same record', () => {
      cacheRows(anEntry({ id: 1 }));
      const answer = anEntryState({ id: 1, isKept: true, labels: [work], social });
      cache.adoptStates([answer], [1], cache.changesSince([1]));
      const adopted = readShownEntry(1);

      cache.adoptStates(
        [{ ...answer, labels: [{ ...work }], social: { ...social } }],
        [1],
        cache.changesSince([1]),
      );
      cache.adoptStates([], [1], cache.changesSince([1]));

      expect(readShownEntry(1)).toBe(adopted);
    });

    it('a detail answer writes its own state, loaded', () => {
      const held = cache.cachedDetail(
        anEntry({ id: 1, isFavorite: true }),
        cache.detailStateAdopter(1),
      );
      cache.hold(held, new Set(held.ids));

      expect(readShownEntry(1)).toEqual(
        expect.objectContaining({ isFavorite: true, stateLoaded: true }),
      );
    });

    it('a detail answer leaves its copies to the state call', () => {
      const held = cache.cachedDetail(
        anEntry({ id: 1, duplicates: [anEntry({ id: 2, isFavorite: true })] }),
        cache.detailStateAdopter(1),
      );
      cache.hold(held, new Set(held.ids));

      expect(held.ids).toEqual([1, 2]);
      expect(readShownEntry(2)).toEqual(
        expect.objectContaining({ isFavorite: false, stateLoaded: false }),
      );
    });
  });
});
