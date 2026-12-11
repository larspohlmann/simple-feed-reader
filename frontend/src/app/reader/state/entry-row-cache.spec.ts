import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, of, throwError } from 'rxjs';
import { anEntry, anEntryState } from '../../../testing/entry-testing';
import { ReaderApi } from '../reader-api';
import { SocialPostApi } from '../social-post-api';
import { EntryDto } from '../models';
import { EntryRowCache } from './entry-row-cache';
import { pickEntryState } from './entry-state';

describe('EntryRowCache', () => {
  let readerApi: { updateState: jest.Mock };
  let socialPosts: { like: jest.Mock; unlike: jest.Mock; vote: jest.Mock };
  let cache: EntryRowCache;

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
  });

  it('setVote on a copy patches the other copy’s myVote and score', () => {
    holdEntries(buildCopy(1, 7), buildCopy(2, 7), buildCopy(3, 8));

    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });

    expect(readShownEntry(2)).toEqual(expect.objectContaining({ myVote: 1, score: 11 }));
    expect(readShownEntry(3)).toEqual(expect.objectContaining({ myVote: 0, score: 10 }));
  });

  it('puts the vote back on every copy when it fails', () => {
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));
    const failing = new Subject<never>();
    socialPosts.vote.mockReturnValue(failing);

    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });
    failing.error(new Error('no'));

    expect(readShownEntry(2)).toEqual(expect.objectContaining({ myVote: 0, score: 10 }));
  });

  it('setLiked on a copy patches the other copy and keeps its own network facts', () => {
    holdEntries(buildCopy(1, 7), buildCopy(2, 7, { social: { ...social, isOwn: true } }));

    cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(2).social).toEqual({ ...social, isLiked: true, isOwn: true });
  });

  it('takes the local like with a network unlike, and puts it back when that fails (#2587)', () => {
    const failing = new Subject<never>();
    socialPosts.unlike.mockReturnValue(failing);
    holdEntries(buildCopy(1, null, { isLiked: true, social: { ...social, isLiked: true } }));

    cache.setLiked(readShownEntry(1), false, { onFailed: jest.fn() });
    expect(readShownEntry(1)).toEqual(expect.objectContaining({ isLiked: false }));

    failing.error(new Error('no'));
    expect(readShownEntry(1)).toEqual(
      expect.objectContaining({ isLiked: true, social: { ...social, isLiked: true } }),
    );
  });

  it('keeps the local like through a network like (#2587)', () => {
    holdEntries(buildCopy(1, null, { isLiked: true }));

    cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).isLiked).toBe(true);
  });

  it('leaves the like count alone until the network answers', () => {
    socialPosts.like.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7, { likeCount: 4 }), buildCopy(2, 7, { likeCount: 4 }));

    cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).likeCount).toBe(4);
    expect(readShownEntry(2).likeCount).toBe(4);
  });
  it('takes the like count the network answers on every copy', () => {
    socialPosts.like.mockReturnValue(of({ isLiked: true, likeCount: 12 }));
    holdEntries(buildCopy(1, 7, { likeCount: 4 }), buildCopy(2, 7, { likeCount: 4 }));

    cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).likeCount).toBe(12);
    expect(readShownEntry(2).likeCount).toBe(12);
  });

  it('keeps the stored like count when the network answers none', () => {
    holdEntries(buildCopy(1, 7, { likeCount: 4 }));

    cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).likeCount).toBe(4);
  });
  it('takes the score the network answers on every copy', () => {
    socialPosts.vote.mockReturnValue(of({ myVote: 1, score: 40 }));
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));

    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });

    expect(readShownEntry(1).score).toBe(40);
    expect(readShownEntry(2).score).toBe(40);
  });

  it('settles a like once its answer lands', () => {
    const answer = new Subject<{ isLiked: boolean; likeCount: number | null }>();
    socialPosts.like.mockReturnValue(answer);
    holdEntries(buildCopy(1, 7));
    const settled = jest.fn();

    cache
      .setLiked(readShownEntry(1), true, { onFailed: jest.fn() })
      .subscribe({ complete: settled });

    expect(settled).not.toHaveBeenCalled();
    answer.next({ isLiked: true, likeCount: 5 });
    answer.complete();
    expect(settled).toHaveBeenCalled();
  });

  it('settles a like that fails', () => {
    const failing = new Subject<never>();
    socialPosts.like.mockReturnValue(failing);
    holdEntries(buildCopy(1, 7));
    const settled = jest.fn();

    cache
      .setLiked(readShownEntry(1), true, { onFailed: jest.fn() })
      .subscribe({ complete: settled });
    failing.error(new Error('no'));

    expect(settled).toHaveBeenCalled();
  });

  describe('a local like', () => {
    const buildArticle = (id: number, overrides: Partial<EntryDto> = {}) =>
      anEntry({ id, social: null, myVote: null, ...overrides });

    it('flips isLiked at once and leaves the network like and the count alone', () => {
      socialPosts.like.mockReturnValue(new Subject());
      holdEntries(buildCopy(1, null, { social: { ...social, canLike: false }, likeCount: 7 }));

      cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

      expect(readShownEntry(1)).toEqual(
        expect.objectContaining({
          isLiked: true,
          likeCount: 7,
          social: { ...social, canLike: false },
        }),
      );
    });

    it('keeps the count when the server answers a local like', () => {
      socialPosts.like.mockReturnValue(of({ isLiked: true, likeCount: null }));
      holdEntries(buildCopy(1, null, { social: { ...social, canLike: false }, likeCount: 7 }));

      cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

      expect(readShownEntry(1).likeCount).toBe(7);
    });

    it('puts the like back and reports the problem when the request fails', () => {
      const failing = new Subject<never>();
      socialPosts.like.mockReturnValue(failing);
      holdEntries(buildArticle(1));
      const onError = jest.fn();

      cache.setLiked(readShownEntry(1), true, { onFailed: onError });
      expect(readShownEntry(1).isLiked).toBe(true);
      failing.error(new HttpErrorResponse({ status: 500 }));

      expect(readShownEntry(1).isLiked).toBe(false);
      expect(onError).toHaveBeenCalledTimes(1);
    });

    it('unlikes through the unlike request', () => {
      holdEntries(buildArticle(1, { isLiked: true }));

      cache.setLiked(readShownEntry(1), false, { onFailed: jest.fn() });

      expect(socialPosts.unlike).toHaveBeenCalledWith(1);
      expect(readShownEntry(1).isLiked).toBe(false);
    });

    it('drops a second tap while the first is on the wire', () => {
      socialPosts.like.mockReturnValue(new Subject());
      holdEntries(buildArticle(1));

      cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });
      cache.setLiked(readShownEntry(1), false, { onFailed: jest.fn() });

      expect(socialPosts.like).toHaveBeenCalledTimes(1);
      expect(socialPosts.unlike).not.toHaveBeenCalled();
      expect(readShownEntry(1).isLiked).toBe(true);
    });

    it('drops a network like while a local one is on the wire, though the post turned likeable', () => {
      socialPosts.like.mockReturnValue(new Subject());
      holdEntries(buildCopy(1, null, { social: { ...social, canLike: false } }));

      cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });
      const likeable = { ...readShownEntry(1), social: { ...social, canLike: true } };
      cache.setLiked(likeable, true, { onFailed: jest.fn() });

      expect(socialPosts.like).toHaveBeenCalledTimes(1);
      expect(readShownEntry(1).social?.isLiked).toBe(false);
    });

    it('says it started only for the like that goes on the wire', () => {
      socialPosts.like.mockReturnValue(new Subject());
      holdEntries(buildArticle(1));
      const started = jest.fn();

      cache.setLiked(readShownEntry(1), true, { onStarted: started, onFailed: jest.fn() });
      cache.setLiked(readShownEntry(1), false, { onStarted: started, onFailed: jest.fn() });

      expect(started).toHaveBeenCalledTimes(1);
    });

    it('likes the entry alone, not its copies', () => {
      holdEntries(buildArticle(1, { canonicalItemId: 7 }), buildArticle(2, { canonicalItemId: 7 }));

      cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

      expect(readShownEntry(1).isLiked).toBe(true);
      expect(readShownEntry(2).isLiked).toBe(false);
    });
  });

  it('a like leaves an unknown like count unknown', () => {
    holdEntries(buildCopy(1, 7));

    cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).likeCount).toBeNull();
  });

  it('says a vote started only when it goes on the wire', () => {
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7));
    const started = jest.fn();

    cache.setVote(readShownEntry(1), 1, { onStarted: started, onFailed: jest.fn() });
    cache.setVote(readShownEntry(1), -1, { onStarted: started, onFailed: jest.fn() });

    expect(started).toHaveBeenCalledTimes(1);
  });

  it('settles a vote once its answer lands, and a dropped vote at once', () => {
    const answer = new Subject<{ myVote: 1; score: number }>();
    socialPosts.vote.mockReturnValue(answer);
    holdEntries(buildCopy(1, 7));
    const settled = jest.fn();
    const dropped = jest.fn();

    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() }).subscribe({ complete: settled });
    cache.setVote(readShownEntry(1), -1, { onFailed: jest.fn() }).subscribe({ complete: dropped });

    expect(settled).not.toHaveBeenCalled();
    expect(dropped).toHaveBeenCalled();
    answer.next({ myVote: 1, score: 11 });
    answer.complete();
    expect(settled).toHaveBeenCalled();
  });

  it('leaves the score alone until the vote answers', () => {
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));

    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });

    expect(readShownEntry(1)).toEqual(expect.objectContaining({ myVote: 1, score: 10 }));
    expect(readShownEntry(2)).toEqual(expect.objectContaining({ myVote: 1, score: 10 }));
  });

  it('drops the local like of the voted entry alone, and puts it back when the vote fails', () => {
    const failing = new Subject<never>();
    socialPosts.vote.mockReturnValue(failing);
    holdEntries(buildCopy(1, 7, { isLiked: true }), buildCopy(2, 7, { isLiked: true }));

    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });
    expect(readShownEntry(1).isLiked).toBe(false);
    expect(readShownEntry(2).isLiked).toBe(true);

    failing.error(new Error('no'));
    expect(readShownEntry(1).isLiked).toBe(true);
  });

  it('restores the vote when the vote fails', () => {
    const failing = new Subject<never>();
    socialPosts.vote.mockReturnValue(failing);
    holdEntries(buildCopy(1, 7));

    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });
    failing.error(new Error('no'));

    expect(readShownEntry(1)).toEqual(expect.objectContaining({ myVote: 0, score: 10 }));
  });

  it('a vote on the wire for one copy holds back a vote on the other', () => {
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));

    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });
    cache.setVote(readShownEntry(2), -1, { onFailed: jest.fn() });

    expect(socialPosts.vote).toHaveBeenCalledTimes(1);
  });

  it('holds back a vote while a like of the entry is on the wire, and a like while a vote is (#2587)', () => {
    socialPosts.like.mockReturnValue(new Subject());
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, null), buildCopy(2, null));
    const started = jest.fn();

    cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });
    cache.setVote(readShownEntry(1), 1, { onStarted: started, onFailed: jest.fn() });
    cache.setVote(readShownEntry(2), 1, { onFailed: jest.fn() });
    cache.setLiked(readShownEntry(2), true, { onStarted: started, onFailed: jest.fn() });

    expect(socialPosts.vote).toHaveBeenCalledTimes(1);
    expect(socialPosts.like).toHaveBeenCalledTimes(1);
    expect(started).not.toHaveBeenCalled();
  });

  it('says a like and a vote saved once their answers land', () => {
    holdEntries(buildCopy(1, null), buildCopy(2, null));
    const saved = jest.fn();

    cache.setLiked(readShownEntry(1), true, { onSaved: saved, onFailed: jest.fn() });
    cache.setVote(readShownEntry(2), 1, { onSaved: saved, onFailed: jest.fn() });

    expect(saved).toHaveBeenCalledTimes(2);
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
    cache.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });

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

      cache.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });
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
