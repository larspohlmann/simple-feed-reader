import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject, of } from 'rxjs';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { TrendingApi } from './trending-api';
import { TrendingUnreadResponseDto } from './trending.models';
import { TrendingUnreadStore } from './trending-unread.store';
import { StoryUnreadStore } from '../state/story-unread.store';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { aFollowedStoryWire } from '../../../testing/entry-testing';

describe('TrendingUnreadStore (#3104)', () => {
  const reply = (unreadByStory: Record<number, number[]>): TrendingUnreadResponseDto => ({
    stories: Object.entries(unreadByStory).map(([id, unreadEntryIds]) => ({
      id: Number(id),
      unreadEntryIds,
    })),
  });

  let trendingEnabled: WritableSignal<boolean>;

  function setup(
    unread: TrendingApi['unread'],
    followed: TrendingApi['followed'] = jest.fn(() => of({ stories: [] })),
  ): TrendingUnreadStore {
    TestBed.configureTestingModule({
      providers: [
        { provide: TrendingApi, useValue: { unread, followed } },
        { provide: PreferencesService, useValue: { trendingEnabled } },
      ],
    });
    return TestBed.inject(TrendingUnreadStore);
  }

  const storyUnread = () => TestBed.inject(StoryUnreadStore);

  beforeEach(() => {
    trendingEnabled = signal(true);
  });

  it("counts each story's unread members for the window it loaded", () => {
    const unread = jest.fn(() => of(reply({ 3: [31, 32, 33], 5: [] })));
    const store = setup(unread);

    store.load('week');

    expect(unread).toHaveBeenCalledWith('week');
    expect(TestBed.inject(StoryUnreadStore).countUnread(3)).toBe(3);
    expect(TestBed.inject(StoryUnreadStore).countUnread(5)).toBe(0);
    expect(TestBed.inject(StoryUnreadStore).countUnread(9)).toBe(0);
  });

  it('drops an entry the moment it is read here, and counts it again when the read is undone', () => {
    const store = setup(jest.fn(() => of(reply({ 3: [31, 32] }))));
    store.load('day');

    storyUnread().markEntriesRead([31]);
    expect(TestBed.inject(StoryUnreadStore).countUnread(3)).toBe(1);

    storyUnread().markEntryUnread(31);
    expect(TestBed.inject(StoryUnreadStore).countUnread(3)).toBe(2);
  });

  it("keeps an entry read while a load was out, then takes the server's later word", () => {
    const answer = new Subject<TrendingUnreadResponseDto>();
    const unread = jest.fn(() => answer);
    const store = setup(unread);
    store.load('day');

    storyUnread().markEntriesRead([31]);
    answer.next(reply({ 3: [31, 32] }));
    expect(TestBed.inject(StoryUnreadStore).countUnread(3)).toBe(1);

    unread.mockReturnValue(of(reply({ 3: [32] })) as unknown as Subject<TrendingUnreadResponseDto>);
    store.recountUnread();
    expect(TestBed.inject(StoryUnreadStore).countUnread(3)).toBe(1);
  });

  it('recounts the window it last loaded, after a bulk mark-read for instance', () => {
    const unread = jest.fn(() => of(reply({ 3: [31, 32] })));
    const store = setup(unread);
    store.load('week');

    unread.mockReturnValue(of(reply({ 3: [] })));
    store.recountUnread();

    expect(unread).toHaveBeenLastCalledWith('week');
    expect(TestBed.inject(StoryUnreadStore).countUnread(3)).toBe(0);
  });

  it('asks no recount once the reader leaves the Trending list, and loads afresh on the next visit', () => {
    const unread = jest.fn(() => of(reply({ 3: [31, 32] })));
    const store = setup(unread);
    store.load('day');

    store.leave();
    store.recountUnread();

    expect(unread).toHaveBeenCalledTimes(1);
    store.load('day');
    expect(unread).toHaveBeenCalledTimes(2);
  });

  it("a followed reload moves the Trending card's count of the same story", () => {
    const followed = jest.fn(() =>
      of({ stories: [aFollowedStoryWire({ id: 7, unreadEntryIds: [1, 2, 3] })] }),
    );
    const store = setup(
      jest.fn(() => of(reply({ 7: [1, 2] }))),
      followed,
    );
    store.load('day');
    expect(TestBed.inject(StoryUnreadStore).countUnread(7)).toBe(2);

    TestBed.inject(FollowedStoriesStore).load();

    expect(TestBed.inject(StoryUnreadStore).countUnread(7)).toBe(3);
  });

  it('asks nothing on a recount before any window has loaded', () => {
    const unread = jest.fn(() => of(reply({})));
    setup(unread).recountUnread();

    expect(unread).not.toHaveBeenCalled();
  });

  it('asks nothing while the reader has Trending switched off', () => {
    trendingEnabled.set(false);
    const unread = jest.fn(() => of(reply({})));

    setup(unread).load('day');

    expect(unread).not.toHaveBeenCalled();
  });
});
