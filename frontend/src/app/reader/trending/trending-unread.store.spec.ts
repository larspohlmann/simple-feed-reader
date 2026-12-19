import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject, of } from 'rxjs';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { TrendingApi } from './trending-api';
import { TrendingUnreadResponseDto } from './trending.models';
import { TrendingUnreadStore } from './trending-unread.store';

describe('TrendingUnreadStore (#3104)', () => {
  const reply = (unreadByStory: Record<number, number[]>): TrendingUnreadResponseDto => ({
    stories: Object.entries(unreadByStory).map(([id, unreadEntryIds]) => ({
      id: Number(id),
      unreadEntryIds,
    })),
  });

  let trendingEnabled: WritableSignal<boolean>;

  function setup(unread: TrendingApi['unread']): TrendingUnreadStore {
    TestBed.configureTestingModule({
      providers: [
        { provide: TrendingApi, useValue: { unread } },
        { provide: PreferencesService, useValue: { trendingEnabled } },
      ],
    });
    return TestBed.inject(TrendingUnreadStore);
  }

  beforeEach(() => {
    trendingEnabled = signal(true);
  });

  it("counts each story's unread members for the window it loaded", () => {
    const unread = jest.fn(() => of(reply({ 3: [31, 32, 33], 5: [] })));
    const store = setup(unread);

    store.load('week');

    expect(unread).toHaveBeenCalledWith('week');
    expect(store.countUnread(3)).toBe(3);
    expect(store.countUnread(5)).toBe(0);
    expect(store.countUnread(9)).toBe(0);
  });

  it('drops an entry the moment it is read here, and counts it again when the read is undone', () => {
    const store = setup(jest.fn(() => of(reply({ 3: [31, 32] }))));
    store.load('day');

    store.markEntryRead(31);
    expect(store.countUnread(3)).toBe(1);

    store.markEntryUnread(31);
    expect(store.countUnread(3)).toBe(2);
  });

  it("keeps an entry read while a load was out, then takes the server's later word", () => {
    const answer = new Subject<TrendingUnreadResponseDto>();
    const unread = jest.fn(() => answer);
    const store = setup(unread);
    store.load('day');

    store.markEntryRead(31);
    answer.next(reply({ 3: [31, 32] }));
    expect(store.countUnread(3)).toBe(1);

    unread.mockReturnValue(of(reply({ 3: [32] })) as unknown as Subject<TrendingUnreadResponseDto>);
    store.recountUnread();
    expect(store.countUnread(3)).toBe(1);
  });

  it('recounts the window it last loaded, after a bulk mark-read for instance', () => {
    const unread = jest.fn(() => of(reply({ 3: [31, 32] })));
    const store = setup(unread);
    store.load('week');

    unread.mockReturnValue(of(reply({ 3: [] })));
    store.recountUnread();

    expect(unread).toHaveBeenLastCalledWith('week');
    expect(store.countUnread(3)).toBe(0);
  });

  it('collects no reads and asks no recount once the reader leaves the Trending list', () => {
    const unread = jest.fn(() => of(reply({ 3: [31, 32] })));
    const store = setup(unread);
    store.load('day');

    store.leave();
    store.markEntryRead(31);
    store.recountUnread();

    expect(unread).toHaveBeenCalledTimes(1);
    store.load('day');
    expect(store.countUnread(3)).toBe(2);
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
