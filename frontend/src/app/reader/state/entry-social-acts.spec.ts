import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject, of } from 'rxjs';
import { anEntry } from '../../../testing/entry-testing';
import { ReaderApi } from '../reader-api';
import { SocialPostApi } from '../social-post-api';
import { EntryDto } from '../models';
import { EntryRowCache } from './entry-row-cache';
import { EntrySocialActs } from './entry-social-acts';
import { pickEntryState } from './entry-state';

describe('EntrySocialActs', () => {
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

  it('setVote on a copy patches the other copy’s myVote and score', () => {
    holdEntries(buildCopy(1, 7), buildCopy(2, 7), buildCopy(3, 8));

    socialActs.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });

    expect(readShownEntry(2)).toEqual(expect.objectContaining({ myVote: 1, score: 11 }));
    expect(readShownEntry(3)).toEqual(expect.objectContaining({ myVote: 0, score: 10 }));
  });

  it('puts the vote back on every copy when it fails', () => {
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));
    const failing = new Subject<never>();
    socialPosts.vote.mockReturnValue(failing);

    socialActs.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });
    failing.error(new Error('no'));

    expect(readShownEntry(2)).toEqual(expect.objectContaining({ myVote: 0, score: 10 }));
  });

  it('setLiked on a copy patches the other copy and keeps its own network facts', () => {
    holdEntries(buildCopy(1, 7), buildCopy(2, 7, { social: { ...social, isOwn: true } }));

    socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(2).social).toEqual({ ...social, isLiked: true, isOwn: true });
  });

  it('takes the local like with a network unlike, and puts it back when that fails (#2587)', () => {
    const failing = new Subject<never>();
    socialPosts.unlike.mockReturnValue(failing);
    holdEntries(buildCopy(1, null, { isLiked: true, social: { ...social, isLiked: true } }));

    socialActs.setLiked(readShownEntry(1), false, { onFailed: jest.fn() });
    expect(readShownEntry(1)).toEqual(expect.objectContaining({ isLiked: false }));

    failing.error(new Error('no'));
    expect(readShownEntry(1)).toEqual(
      expect.objectContaining({ isLiked: true, social: { ...social, isLiked: true } }),
    );
  });

  it('keeps the local like through a network like (#2587)', () => {
    holdEntries(buildCopy(1, null, { isLiked: true }));

    socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).isLiked).toBe(true);
  });

  it('leaves the like count alone until the network answers', () => {
    socialPosts.like.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7, { likeCount: 4 }), buildCopy(2, 7, { likeCount: 4 }));

    socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).likeCount).toBe(4);
    expect(readShownEntry(2).likeCount).toBe(4);
  });
  it('takes the like count the network answers on every copy', () => {
    socialPosts.like.mockReturnValue(of({ isLiked: true, likeCount: 12 }));
    holdEntries(buildCopy(1, 7, { likeCount: 4 }), buildCopy(2, 7, { likeCount: 4 }));

    socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).likeCount).toBe(12);
    expect(readShownEntry(2).likeCount).toBe(12);
  });

  it('keeps the stored like count when the network answers none', () => {
    holdEntries(buildCopy(1, 7, { likeCount: 4 }));

    socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).likeCount).toBe(4);
  });
  it('takes the score the network answers on every copy', () => {
    socialPosts.vote.mockReturnValue(of({ myVote: 1, score: 40 }));
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));

    socialActs.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });

    expect(readShownEntry(1).score).toBe(40);
    expect(readShownEntry(2).score).toBe(40);
  });

  it('settles a like once its answer lands', () => {
    const answer = new Subject<{ isLiked: boolean; likeCount: number | null }>();
    socialPosts.like.mockReturnValue(answer);
    holdEntries(buildCopy(1, 7));
    const settled = jest.fn();

    socialActs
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

    socialActs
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

      socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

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

      socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

      expect(readShownEntry(1).likeCount).toBe(7);
    });

    it('puts the like back and reports the problem when the request fails', () => {
      const failing = new Subject<never>();
      socialPosts.like.mockReturnValue(failing);
      holdEntries(buildArticle(1));
      const onError = jest.fn();

      socialActs.setLiked(readShownEntry(1), true, { onFailed: onError });
      expect(readShownEntry(1).isLiked).toBe(true);
      failing.error(new HttpErrorResponse({ status: 500 }));

      expect(readShownEntry(1).isLiked).toBe(false);
      expect(onError).toHaveBeenCalledTimes(1);
    });

    it('unlikes through the unlike request', () => {
      holdEntries(buildArticle(1, { isLiked: true }));

      socialActs.setLiked(readShownEntry(1), false, { onFailed: jest.fn() });

      expect(socialPosts.unlike).toHaveBeenCalledWith(1);
      expect(readShownEntry(1).isLiked).toBe(false);
    });

    it('drops a second tap while the first is on the wire', () => {
      socialPosts.like.mockReturnValue(new Subject());
      holdEntries(buildArticle(1));

      socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });
      socialActs.setLiked(readShownEntry(1), false, { onFailed: jest.fn() });

      expect(socialPosts.like).toHaveBeenCalledTimes(1);
      expect(socialPosts.unlike).not.toHaveBeenCalled();
      expect(readShownEntry(1).isLiked).toBe(true);
    });

    it('drops a network like while a local one is on the wire, though the post turned likeable', () => {
      socialPosts.like.mockReturnValue(new Subject());
      holdEntries(buildCopy(1, null, { social: { ...social, canLike: false } }));

      socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });
      const likeable = { ...readShownEntry(1), social: { ...social, canLike: true } };
      socialActs.setLiked(likeable, true, { onFailed: jest.fn() });

      expect(socialPosts.like).toHaveBeenCalledTimes(1);
      expect(readShownEntry(1).social?.isLiked).toBe(false);
    });

    it('says it started only for the like that goes on the wire', () => {
      socialPosts.like.mockReturnValue(new Subject());
      holdEntries(buildArticle(1));
      const started = jest.fn();

      socialActs.setLiked(readShownEntry(1), true, { onStarted: started, onFailed: jest.fn() });
      socialActs.setLiked(readShownEntry(1), false, { onStarted: started, onFailed: jest.fn() });

      expect(started).toHaveBeenCalledTimes(1);
    });

    it('likes the entry alone, not its copies', () => {
      holdEntries(buildArticle(1, { canonicalItemId: 7 }), buildArticle(2, { canonicalItemId: 7 }));

      socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

      expect(readShownEntry(1).isLiked).toBe(true);
      expect(readShownEntry(2).isLiked).toBe(false);
    });
  });

  it('a like leaves an unknown like count unknown', () => {
    holdEntries(buildCopy(1, 7));

    socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });

    expect(readShownEntry(1).likeCount).toBeNull();
  });

  it('says a vote started only when it goes on the wire', () => {
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7));
    const started = jest.fn();

    socialActs.setVote(readShownEntry(1), 1, { onStarted: started, onFailed: jest.fn() });
    socialActs.setVote(readShownEntry(1), -1, { onStarted: started, onFailed: jest.fn() });

    expect(started).toHaveBeenCalledTimes(1);
  });

  it('settles a vote once its answer lands, and a dropped vote at once', () => {
    const answer = new Subject<{ myVote: 1; score: number }>();
    socialPosts.vote.mockReturnValue(answer);
    holdEntries(buildCopy(1, 7));
    const settled = jest.fn();
    const dropped = jest.fn();

    socialActs
      .setVote(readShownEntry(1), 1, { onFailed: jest.fn() })
      .subscribe({ complete: settled });
    socialActs
      .setVote(readShownEntry(1), -1, { onFailed: jest.fn() })
      .subscribe({ complete: dropped });

    expect(settled).not.toHaveBeenCalled();
    expect(dropped).toHaveBeenCalled();
    answer.next({ myVote: 1, score: 11 });
    answer.complete();
    expect(settled).toHaveBeenCalled();
  });

  it('leaves the score alone until the vote answers', () => {
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));

    socialActs.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });

    expect(readShownEntry(1)).toEqual(expect.objectContaining({ myVote: 1, score: 10 }));
    expect(readShownEntry(2)).toEqual(expect.objectContaining({ myVote: 1, score: 10 }));
  });

  it('drops the local like of the voted entry alone, and puts it back when the vote fails', () => {
    const failing = new Subject<never>();
    socialPosts.vote.mockReturnValue(failing);
    holdEntries(buildCopy(1, 7, { isLiked: true }), buildCopy(2, 7, { isLiked: true }));

    socialActs.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });
    expect(readShownEntry(1).isLiked).toBe(false);
    expect(readShownEntry(2).isLiked).toBe(true);

    failing.error(new Error('no'));
    expect(readShownEntry(1).isLiked).toBe(true);
  });

  it('restores the vote when the vote fails', () => {
    const failing = new Subject<never>();
    socialPosts.vote.mockReturnValue(failing);
    holdEntries(buildCopy(1, 7));

    socialActs.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });
    failing.error(new Error('no'));

    expect(readShownEntry(1)).toEqual(expect.objectContaining({ myVote: 0, score: 10 }));
  });

  it('a vote on the wire for one copy holds back a vote on the other', () => {
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, 7), buildCopy(2, 7));

    socialActs.setVote(readShownEntry(1), 1, { onFailed: jest.fn() });
    socialActs.setVote(readShownEntry(2), -1, { onFailed: jest.fn() });

    expect(socialPosts.vote).toHaveBeenCalledTimes(1);
  });

  it('holds back a vote while a like of the entry is on the wire, and a like while a vote is (#2587)', () => {
    socialPosts.like.mockReturnValue(new Subject());
    socialPosts.vote.mockReturnValue(new Subject());
    holdEntries(buildCopy(1, null), buildCopy(2, null));
    const started = jest.fn();

    socialActs.setLiked(readShownEntry(1), true, { onFailed: jest.fn() });
    socialActs.setVote(readShownEntry(1), 1, { onStarted: started, onFailed: jest.fn() });
    socialActs.setVote(readShownEntry(2), 1, { onFailed: jest.fn() });
    socialActs.setLiked(readShownEntry(2), true, { onStarted: started, onFailed: jest.fn() });

    expect(socialPosts.vote).toHaveBeenCalledTimes(1);
    expect(socialPosts.like).toHaveBeenCalledTimes(1);
    expect(started).not.toHaveBeenCalled();
  });

  it('says a like and a vote saved once their answers land', () => {
    holdEntries(buildCopy(1, null), buildCopy(2, null));
    const saved = jest.fn();

    socialActs.setLiked(readShownEntry(1), true, { onSaved: saved, onFailed: jest.fn() });
    socialActs.setVote(readShownEntry(2), 1, { onSaved: saved, onFailed: jest.fn() });

    expect(saved).toHaveBeenCalledTimes(2);
  });
});
