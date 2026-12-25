import { WritableSignal, computed, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject, of, throwError } from 'rxjs';
import { FollowedStoriesResponseDto, FollowedStoryWire } from '../trending/trending.models';
import { TrendingApi } from '../trending/trending-api';
import { TokenStore } from '../../core/auth/token.store';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { aFollowedStoryWire, aStory } from '../../../testing/entry-testing';
import { FollowedStoriesStore } from './followed-stories.store';
import { SIDEBAR_RELOAD_INTERVAL_MS } from './sidebar-freshness';
import { StoryUnreadStore } from './story-unread.store';

describe('FollowedStoriesStore (#2128)', () => {
  const story = (id: number, newCount = 0): FollowedStoryWire => {
    const newEntryIds = Array.from({ length: newCount }, (_, index) => id * 100 + index);
    return aFollowedStoryWire({
      id,
      headline: `Story ${id}`,
      unreadEntryIds: newEntryIds,
      newEntryIds,
    });
  };
  const rows = [story(3, 2), story(5, 0)];
  const reply = (stories: FollowedStoryWire[]): FollowedStoriesResponseDto => ({
    stories,
  });

  let trendingEnabled: WritableSignal<boolean>;

  function setup(api: Partial<TrendingApi>): FollowedStoriesStore {
    TestBed.configureTestingModule({
      providers: [
        FollowedStoriesStore,
        { provide: TrendingApi, useValue: api },
        { provide: PreferencesService, useValue: { trendingEnabled } },
      ],
    });
    return TestBed.inject(FollowedStoriesStore);
  }

  const readEntries = (entryIds: number[]) =>
    TestBed.inject(StoryUnreadStore).markEntriesRead(entryIds);

  const ids = (store: FollowedStoriesStore) => store.stories().map(({ id }) => id);

  const answering = (stories: FollowedStoryWire[] = rows) => jest.fn(() => of(reply(stories)));

  function loadStillOut(afterwards: FollowedStoryWire[], api: Partial<TrendingApi>) {
    const stale = new Subject<FollowedStoriesResponseDto>();
    const followed = jest
      .fn()
      .mockReturnValueOnce(of(reply(rows)))
      .mockReturnValueOnce(stale)
      .mockReturnValue(of(reply(afterwards)));
    const store = setup({ followed, ...api });
    store.load();
    jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
    store.load();
    return { store, stale, followed };
  }

  beforeEach(() => {
    jest.useFakeTimers({ now: new Date('2026-11-16T12:00:00Z') });
    trendingEnabled = signal(true);
  });
  afterEach(() => {
    jest.useRealTimers();
    localStorage.clear();
  });

  it('load() adopts the response in server order', () => {
    const store = setup({ followed: answering() });

    store.load();

    expect(ids(store)).toEqual([3, 5]);
  });

  describe('the unread count (#2982)', () => {
    const unread = (unreadEntryIds: number[]): FollowedStoryWire => ({
      ...story(3),
      unreadEntryIds,
    });

    it('falls in the new count too when a new entry is read (#3026)', () => {
      const store = setup({
        followed: answering([{ ...unread([10, 11, 12]), newEntryIds: [11, 12] }]),
      });
      store.load();

      readEntries([10]);
      expect([store.byId(3)?.unreadCount, store.byId(3)?.newCount]).toEqual([2, 2]);

      readEntries([11]);
      expect([store.byId(3)?.unreadCount, store.byId(3)?.newCount]).toEqual([1, 1]);
    });

    it('falls in every story holding the entry as soon as it is read, and returns when the save fails', () => {
      const store = setup({
        followed: answering([unread([10, 11]), { ...story(5), unreadEntryIds: [11] }]),
      });
      const counts = () => store.stories().map(({ unreadCount }) => unreadCount);
      store.load();
      expect(counts()).toEqual([2, 1]);

      readEntries([11]);
      expect(counts()).toEqual([1, 0]);

      TestBed.inject(StoryUnreadStore).markEntryUnread(11);
      expect(counts()).toEqual([2, 1]);
    });

    it('keeps an entry read while a load was out read once its answer lands', () => {
      const pending = new Subject<FollowedStoriesResponseDto>();
      const store = setup({ followed: () => pending });
      store.load();

      readEntries([10]);
      pending.next(reply([unread([10, 11])]));

      expect(store.byId(3)?.unreadCount).toBe(1);
    });

    it("takes the server's word on an entry read before the load was sent", () => {
      const store = setup({ followed: answering([unread([10])]) });
      store.load();
      TestBed.inject(StoryUnreadStore).markEntriesReadConfirmed([10]);

      store.load();

      expect(store.byId(3)?.unreadCount).toBe(1);
    });
  });

  describe('with Trending switched off (#2913)', () => {
    it('asks nothing, by load or by a poll tick', () => {
      const followed = answering();
      trendingEnabled.set(false);
      const store = setup({ followed });

      store.load();
      store.reloadIfStale();

      expect(followed).not.toHaveBeenCalled();
      expect(store.stories()).toEqual([]);
    });

    it('loads once the reader switches Trending on', () => {
      const followed = answering();
      trendingEnabled.set(false);
      const store = setup({ followed });
      TestBed.tick();

      trendingEnabled.set(true);
      TestBed.tick();

      expect(followed).toHaveBeenCalledTimes(1);
      expect(ids(store)).toEqual([3, 5]);
    });

    it('drops the stories and the load on the wire once the reader switches Trending off', () => {
      const answer = new Subject<FollowedStoriesResponseDto>();
      const followed = jest
        .fn()
        .mockReturnValueOnce(of(reply(rows)))
        .mockReturnValue(answer);
      const store = setup({ followed });
      store.load();
      TestBed.tick();
      store.load();

      trendingEnabled.set(false);
      TestBed.tick();
      answer.next(reply([story(9)]));

      expect(store.stories()).toEqual([]);
    });
  });

  it('byId() finds a story, and answers null for one that is not followed', () => {
    const store = setup({ followed: answering() });
    store.load();

    expect(store.byId(5)?.headline).toBe('Story 5');
    expect(store.byId(99)).toBeNull();
  });

  describe('reloadIfStale()', () => {
    it('loads when it never has', () => {
      const followed = answering();
      setup({ followed });
      TestBed.inject(FollowedStoriesStore).reloadIfStale();

      expect(followed).toHaveBeenCalledTimes(1);
    });

    it('does nothing inside the freshness window', () => {
      const followed = answering();
      const store = setup({ followed });
      store.load();

      jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS - 1);
      store.reloadIfStale();

      expect(followed).toHaveBeenCalledTimes(1);
    });

    it('loads again once the window has passed', () => {
      const followed = answering();
      const store = setup({ followed });
      store.load();

      jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
      store.reloadIfStale();

      expect(followed).toHaveBeenCalledTimes(2);
    });

    it('does not stack a request on one that is still out', () => {
      const response = new Subject<FollowedStoriesResponseDto>();
      const followed = jest.fn(() => response);
      const store = setup({ followed });
      store.load();

      jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS * 2);
      store.reloadIfStale();

      expect(followed).toHaveBeenCalledTimes(1);
    });

    it('asks again after a request failed', () => {
      const followed = jest
        .fn()
        .mockReturnValueOnce(throwError(() => new Error('down')))
        .mockReturnValue(of(reply(rows)));
      const store = setup({ followed });
      store.load();

      jest.advanceTimersByTime(SIDEBAR_RELOAD_INTERVAL_MS);
      store.reloadIfStale();

      expect(followed).toHaveBeenCalledTimes(2);
      expect(ids(store)).toEqual([3, 5]);
    });
  });

  describe('recountUnread()', () => {
    it('asks nothing once the server has said the reader follows no story', () => {
      const followed = answering([]);
      const store = setup({ followed });

      store.recountUnread();
      expect(followed).toHaveBeenCalledTimes(1);

      store.recountUnread();
      expect(followed).toHaveBeenCalledTimes(1);
    });

    it('asks again for a reader who follows one', () => {
      const followed = answering();
      const store = setup({ followed });
      store.load();

      store.recountUnread();

      expect(followed).toHaveBeenCalledTimes(2);
    });
  });

  it('keeps the last stories when a load fails', () => {
    const followed = jest
      .fn()
      .mockReturnValueOnce(of(reply(rows)))
      .mockReturnValue(throwError(() => new Error('down')));
    const store = setup({ followed });
    store.load();

    store.load();

    expect(ids(store)).toEqual([3, 5]);
  });

  describe('markOpened()', () => {
    it('zeroes the count before the POST answers', () => {
      const response = new Subject<void>();
      const opened = jest.fn(() => response);
      const store = setup({ followed: answering([story(3, 2), story(5, 4)]), opened });
      store.load();

      store.markOpened(3);

      expect(opened).toHaveBeenCalledWith(3);
      expect(store.byId(3)?.newCount).toBe(0);
      expect(store.byId(5)?.newCount).toBe(4);
    });

    it('leaves the other stories untouched', () => {
      const store = setup({
        followed: answering([story(3, 2), story(5, 4)]),
        opened: () => of(undefined),
      });
      store.load();

      store.markOpened(3);

      expect(store.byId(5)?.newCount).toBe(4);
    });

    it('keeps the zero when the POST fails', () => {
      const store = setup({
        followed: answering(),
        opened: () => throwError(() => new Error('down')),
      });
      store.load();

      store.markOpened(3);

      expect(store.byId(3)?.newCount).toBe(0);
    });

    it('posts for a story opened before the stories have loaded, and asks again once that load answers', () => {
      const pending = new Subject<FollowedStoriesResponseDto>();
      const followed = jest
        .fn()
        .mockReturnValueOnce(pending)
        .mockReturnValue(of(reply([story(3, 0), rows[1]])));
      const opened = jest.fn(() => of(undefined));
      const store = setup({ followed, opened });
      store.load();

      store.markOpened(3);
      pending.next(reply(rows));

      expect(opened).toHaveBeenCalledWith(3);
      expect(followed).toHaveBeenCalledTimes(2);
      expect(store.byId(3)?.newCount).toBe(0);
    });
  });

  describe('a load already out when the reader acts', () => {
    it('does not bring back a count markOpened() zeroed', () => {
      const { store, stale } = loadStillOut([story(3, 0), rows[1]], {
        opened: () => of(undefined),
      });

      store.markOpened(3);
      stale.next(reply(rows));

      expect(store.byId(3)?.newCount).toBe(0);
    });

    it('drops an answer sent after the open but before its POST answered', () => {
      const sentMeanwhile = new Subject<FollowedStoriesResponseDto>();
      const followed = jest
        .fn()
        .mockReturnValueOnce(of(reply(rows)))
        .mockReturnValueOnce(sentMeanwhile)
        .mockReturnValue(of(reply([story(3, 0), rows[1]])));
      const posted = new Subject<void>();
      const store = setup({ followed, opened: () => posted });
      store.load();
      store.markOpened(3);
      store.load();

      posted.next();
      sentMeanwhile.next(reply(rows));

      expect(followed).toHaveBeenCalledTimes(3);
      expect(store.byId(3)?.newCount).toBe(0);
    });

    it('does not bring back a row unfollow() removed', () => {
      const { store, stale } = loadStillOut([rows[1]], { unfollow: () => of(undefined) });

      store.unfollow(3);
      stale.next(reply(rows));

      expect(store.stories().map((story) => story.id)).toEqual([5]);
    });

    it('takes the server count again once a later load has answered', () => {
      const answers = [rows, rows, [story(3, 6), rows[1]]];
      const followed = jest.fn(() => of(reply(answers.shift() ?? [])));
      const store = setup({ followed, opened: () => of(undefined) });
      store.load();
      store.markOpened(3);
      store.load();
      store.load();

      expect(store.byId(3)?.newCount).toBe(6);
    });

    it('shows a story followed again after this session unfollowed it', () => {
      const store = setup({ followed: answering(), unfollow: () => of(undefined) });
      store.load();
      store.unfollow(3);

      store.load();

      expect(store.stories().map((story) => story.id)).toEqual([3, 5]);
    });
  });

  describe('setIncludeInDigest()', () => {
    const included = (store: FollowedStoriesStore, id = 3) => store.byId(id)?.includeInDigest;

    it('shows the change before the PATCH answers', () => {
      const setStoryInDigest = jest.fn(() => new Subject<void>());
      const store = setup({ followed: answering(), setStoryInDigest });
      store.load();

      store.setIncludeInDigest(3, true);

      expect(setStoryInDigest).toHaveBeenCalledWith(3, true);
      expect([included(store, 3), included(store, 5)]).toEqual([true, false]);
    });

    it('puts the old value back when the PATCH fails', () => {
      const answer = new Subject<void>();
      const store = setup({ followed: answering(), setStoryInDigest: () => answer });
      store.load();
      store.setIncludeInDigest(3, true);
      expect(included(store)).toBe(true);

      answer.error(new Error('down'));

      expect(included(store)).toBe(false);
    });

    it('keeps the value the server confirmed, and asks for nothing', () => {
      const followed = answering();
      const patched = new Subject<void>();
      const store = setup({ followed, setStoryInDigest: () => patched });
      store.load();
      store.setIncludeInDigest(3, true);

      patched.next();

      expect(included(store)).toBe(true);
      expect(followed).toHaveBeenCalledTimes(1);
    });

    it('asks anew when the PATCH fails while a load is out', () => {
      const patched = new Subject<void>();
      const { store, stale, followed } = loadStillOut(
        [{ ...story(3, 2), includeInDigest: true }, rows[1]],
        { setStoryInDigest: () => patched },
      );
      store.setIncludeInDigest(3, true);

      patched.error(new Error('down'));
      stale.next(reply(rows));

      expect(followed).toHaveBeenCalledTimes(3);
      expect(included(store)).toBe(true);
    });

    it.each<[string, (patch: Subject<void>) => void]>([
      ['succeeds', (patch) => patch.next()],
      ['fails', (patch) => patch.error(new Error('down'))],
    ])('does nothing for the next account when a PATCH of this one %s', (_outcome, settle) => {
      const patched = new Subject<void>();
      const followed = answering();
      const store = setup({ followed, setStoryInDigest: () => patched });
      store.load();
      store.setIncludeInDigest(3, true);
      TestBed.inject(TokenStore).set('another.account.token');
      TestBed.tick();
      store.load();
      expect(included(store)).toBe(false);
      const loadsBefore = followed.mock.calls.length;

      settle(patched);

      expect(included(store)).toBe(false);
      expect(followed).toHaveBeenCalledTimes(loadsBefore);
    });

    it('ignores a story that is not followed', () => {
      const setStoryInDigest = jest.fn(() => of(undefined));
      const store = setup({ followed: answering(), setStoryInDigest });
      store.load();

      store.setIncludeInDigest(99, true);

      expect(setStoryInDigest).not.toHaveBeenCalled();
    });

    it('is not undone by a load already out when the switch was flipped', () => {
      const marked = { ...story(3, 2), includeInDigest: true };
      const { store, stale } = loadStillOut([marked, rows[1]], {
        setStoryInDigest: () => new Subject<void>(),
      });

      store.setIncludeInDigest(3, true);
      stale.next(reply(rows));

      expect(included(store)).toBe(true);
    });

    it('is not undone by a load sent before the PATCH answered', () => {
      const sentMeanwhile = new Subject<FollowedStoriesResponseDto>();
      const marked = { ...story(3, 2), includeInDigest: true };
      const followed = jest
        .fn()
        .mockReturnValueOnce(of(reply(rows)))
        .mockReturnValueOnce(sentMeanwhile)
        .mockReturnValue(of(reply([marked, rows[1]])));
      const patched = new Subject<void>();
      const store = setup({ followed, setStoryInDigest: () => patched });
      store.load();
      store.setIncludeInDigest(3, true);
      store.load();

      patched.next();
      sentMeanwhile.next(reply(rows));

      expect(followed).toHaveBeenCalledTimes(3);
      expect(included(store)).toBe(true);
    });

    it('is not undone by a load that answers before the PATCH', () => {
      const patched = new Subject<void>();
      const sentMeanwhile = new Subject<FollowedStoriesResponseDto>();
      const followed = jest
        .fn()
        .mockReturnValueOnce(of(reply(rows)))
        .mockReturnValue(sentMeanwhile);
      const store = setup({ followed, setStoryInDigest: () => patched });
      store.load();
      store.setIncludeInDigest(3, true);
      store.load();

      sentMeanwhile.next(reply(rows));
      expect(included(store)).toBe(true);

      patched.next();
      expect(included(store)).toBe(true);
    });

    /** A store whose loads answer what `server` holds, with every PATCH left for the test to settle. */
    function flipping() {
      const server = { includeInDigest: false };
      const followed = jest.fn(() =>
        of(reply([{ ...story(3, 2), includeInDigest: server.includeInDigest }, rows[1]])),
      );
      const patches: Subject<void>[] = [];
      const setStoryInDigest = jest.fn((_id: number, _includeInDigest: boolean) => {
        const patch = new Subject<void>();
        patches.push(patch);
        return patch;
      });
      const store = setup({ followed, setStoryInDigest });
      store.load();
      const sent = () => setStoryInDigest.mock.calls.map(([, includeInDigest]) => includeInDigest);
      const succeed = (index: number) => {
        server.includeInDigest = sent()[index];
        patches[index].next();
      };
      const fail = (index: number) => patches[index].error(new Error('down'));
      return { store, server, followed, sent, succeed, fail };
    }

    it('sends the second flip only after the first was answered, and ends on it', () => {
      const { store, sent, succeed } = flipping();
      store.setIncludeInDigest(3, true);
      store.setIncludeInDigest(3, false);
      expect(sent()).toEqual([true]);
      expect(included(store)).toBe(false);

      succeed(0);
      expect(sent()).toEqual([true, false]);
      expect(included(store)).toBe(false);

      succeed(1);
      store.load();
      expect(sent()).toEqual([true, false]);
      expect(included(store)).toBe(false);
    });

    it('asks the server after a failure, which may have stored the choice all the same', () => {
      const { store, server, followed, fail } = flipping();
      store.setIncludeInDigest(3, true);
      server.includeInDigest = true;

      fail(0);

      expect(followed).toHaveBeenCalledTimes(2);
      expect(included(store)).toBe(true);
    });
  });

  it('hasLoaded is false until the stories answered, and true with Trending off', () => {
    const pending = new Subject<FollowedStoriesResponseDto>();
    const store = setup({ followed: () => pending });
    store.load();
    expect(store.hasLoaded()).toBe(false);

    pending.next(reply(rows));
    expect(store.hasLoaded()).toBe(true);

    trendingEnabled.set(false);
    TestBed.tick();
    expect(store.hasLoaded()).toBe(true);
  });

  it('keeps the same list when a load answers what it already holds', () => {
    const store = setup({
      followed: jest.fn(() => of(reply(rows.map((row) => ({ ...row }))))),
    });
    store.load();
    const held = store.stories();

    store.load();

    expect(store.stories()).toBe(held);
  });

  describe('isFollowed() and setFollowing() (#2272)', () => {
    const card = (id: number, followed = false) => aStory({ id, followed });

    it('leaves a follow flag unrecomputed when a load drops no intent', () => {
      const store = setup({
        followed: jest.fn(() => of(reply(rows.map((row) => ({ ...row }))))),
      });
      store.load();
      let computations = 0;
      const flag = computed(() => {
        computations++;
        return store.isFollowed(card(3));
      });
      flag();

      store.load();
      flag();

      expect(computations).toBe(1);
    });

    it("shows the card's own flag until the followed list has answered", () => {
      const pending = new Subject<FollowedStoriesResponseDto>();
      const store = setup({ followed: () => pending });
      store.load();

      expect([store.isFollowed(card(3, false)), store.isFollowed(card(7, true))]).toEqual([
        false,
        true,
      ]);
      pending.next(reply(rows));
      expect([store.isFollowed(card(3, false)), store.isFollowed(card(7, true))]).toEqual([
        true,
        false,
      ]);
    });

    it('shows a follow at once and keeps it until the reload lists the story', () => {
      const put = new Subject<void>();
      const reload = new Subject<FollowedStoriesResponseDto>();
      const followed = jest
        .fn()
        .mockReturnValueOnce(of(reply(rows)))
        .mockReturnValueOnce(reload)
        .mockReturnValue(of(reply(rows)));
      const store = setup({ followed, follow: jest.fn(() => put) });
      store.load();

      store.setFollowing(7, true).subscribe();
      expect(store.isFollowed(card(7))).toBe(true);
      put.next();
      put.complete();
      expect(followed).toHaveBeenCalledTimes(2);
      expect(store.isFollowed(card(7))).toBe(true);

      reload.next(reply([...rows, story(7)]));
      expect(store.isFollowed(card(7))).toBe(true);
      store.load();
      expect(store.isFollowed(card(7))).toBe(false);
    });

    it('drops an answer sent while the follow was on the wire', () => {
      const put = new Subject<void>();
      const sentMeanwhile = new Subject<FollowedStoriesResponseDto>();
      const followed = jest
        .fn()
        .mockReturnValueOnce(of(reply(rows)))
        .mockReturnValueOnce(sentMeanwhile)
        .mockReturnValue(of(reply([...rows, story(7)])));
      const store = setup({ followed, follow: () => put });
      store.load();
      store.setFollowing(7, true).subscribe();
      store.load();

      put.next();
      sentMeanwhile.next(reply(rows));

      expect(store.isFollowed(card(7))).toBe(true);
      expect(store.byId(7)).not.toBeNull();
    });

    it('puts a failed follow back', () => {
      const store = setup({
        followed: answering(),
        follow: () => throwError(() => new Error('down')),
      });
      store.load();
      const failed = jest.fn();

      store.setFollowing(7, true).subscribe({ error: failed });

      expect(failed).toHaveBeenCalledTimes(1);
      expect(store.isFollowed(card(7))).toBe(false);
    });

    it('unfollows at once and drops the row once the server took it', () => {
      const removed = new Subject<void>();
      const store = setup({ followed: answering(), unfollow: jest.fn(() => removed) });
      store.load();

      store.setFollowing(3, false).subscribe();
      expect(store.isFollowed(card(3, true))).toBe(false);
      expect(store.byId(3)).not.toBeNull();
      removed.next();

      expect(store.byId(3)).toBeNull();
      expect(store.isFollowed(card(3, true))).toBe(false);
    });

    it('ignores a second click while the first follow is on the wire', () => {
      const follow = jest.fn(() => new Subject<void>());
      const unfollow = jest.fn(() => of(undefined));
      const store = setup({ followed: answering(), follow, unfollow });
      store.load();

      store.setFollowing(7, true).subscribe();
      store.setFollowing(7, false).subscribe();
      store.unfollow(7);

      expect(follow).toHaveBeenCalledTimes(1);
      expect(unfollow).not.toHaveBeenCalled();
      expect(store.isFollowed(card(7))).toBe(true);
    });

    it('sends nothing until it is subscribed to', () => {
      const follow = jest.fn(() => of(undefined));
      const store = setup({ followed: answering(), follow });

      void store.setFollowing(7, true);

      expect(follow).not.toHaveBeenCalled();
    });
  });

  describe('unfollow()', () => {
    it('drops the row on success', () => {
      const unfollow = jest.fn(() => of(undefined));
      const store = setup({ followed: answering(), unfollow });
      store.load();

      store.unfollow(3);

      expect(unfollow).toHaveBeenCalledWith(3);
      expect(ids(store)).toEqual([5]);
    });

    it('keeps the row on failure', () => {
      const store = setup({
        followed: answering(),
        unfollow: () => throwError(() => new Error('down')),
      });
      store.load();

      store.unfollow(3);

      expect(ids(store)).toEqual([3, 5]);
    });
  });
});
