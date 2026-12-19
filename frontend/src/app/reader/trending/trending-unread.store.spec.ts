import { TestBed } from '@angular/core/testing';
import { TrendingUnreadStore } from './trending-unread.store';

describe('TrendingUnreadStore', () => {
  let store: TrendingUnreadStore;

  beforeEach(() => {
    store = TestBed.inject(TrendingUnreadStore);
  });

  it('counts every id the server sent while nothing was read here', () => {
    expect(store.countUnread([1, 2, 3])).toBe(3);
  });

  it('drops an entry read here, and counts it again once its read is undone', () => {
    store.markEntryRead(2);
    expect(store.countUnread([1, 2, 3])).toBe(2);

    store.markEntryUnread(2);
    expect(store.countUnread([1, 2, 3])).toBe(3);
  });
});
