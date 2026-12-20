import { TestBed } from '@angular/core/testing';
import { StoryUnreadStore } from './story-unread.store';

describe('StoryUnreadStore (#3118)', () => {
  let store: StoryUnreadStore;

  beforeEach(() => {
    TestBed.configureTestingModule({});
    store = TestBed.inject(StoryUnreadStore);
  });

  const unread = (entries: Record<number, number[]>): ReadonlyMap<number, readonly number[]> =>
    new Map(Object.entries(entries).map(([id, ids]) => [Number(id), ids]));

  it("counts a story's ids less the ones read since", () => {
    store.adopt(store.beginLoad(), unread({ 1: [10, 11, 12] }));
    store.markEntriesRead([11]);

    expect(store.countUnread(1)).toBe(2);
  });

  it('a read lowers every story that lists the entry', () => {
    store.adopt(store.beginLoad(), unread({ 1: [10], 2: [10, 20] }));
    store.markEntriesRead([10]);

    expect([store.countUnread(1), store.countUnread(2)]).toEqual([0, 1]);
  });

  it('a read made while the load was out stays subtracted', () => {
    const load = store.beginLoad();
    store.markEntriesRead([10]);
    store.adopt(load, unread({ 1: [10, 11] }));

    expect(store.countUnread(1)).toBe(1);
  });

  it('a read made while the load was out survives an answer that does not list it', () => {
    const load = store.beginLoad();
    store.markEntriesRead([10]);
    store.adopt(load, unread({ 1: [11] }));

    expect(store.countUnreadAmong([10])).toBe(0);
  });

  it('an answer that covers other stories keeps a read their ids still list', () => {
    store.adopt(store.beginLoad(), unread({ 1: [10] }));
    store.markEntriesRead([10]);
    const second = store.beginLoad();
    store.adopt(second, unread({ 2: [20] }));

    expect(store.countUnread(1)).toBe(0);
  });

  it("an answer that still lists a read known when it was sent takes the server's word", () => {
    store.adopt(store.beginLoad(), unread({ 1: [10] }));
    store.markEntriesReadConfirmed([10]);
    store.adopt(store.beginLoad(), unread({ 1: [10] }));

    expect(store.countUnread(1)).toBe(1);
  });

  it('a read the server confirmed is forgotten', () => {
    store.adopt(store.beginLoad(), unread({ 1: [10] }));
    store.markEntriesReadConfirmed([10]);
    store.adopt(store.beginLoad(), unread({ 1: [] }));
    store.adopt(store.beginLoad(), unread({ 1: [10] }));

    expect(store.countUnread(1)).toBe(1);
  });

  it('a load sent while a read is still saving never hands the read back', () => {
    store.markEntriesRead([10]);
    store.adopt(store.beginLoad(), unread({ 1: [10] }));

    expect(store.countUnread(1)).toBe(0);
  });

  it("a confirmed read takes the server's word", () => {
    store.markEntriesReadConfirmed([10]);
    store.adopt(store.beginLoad(), unread({ 1: [10] }));

    expect(store.countUnread(1)).toBe(1);
  });

  it('a read confirmed after the load was sent stays subtracted', () => {
    store.markEntriesRead([10]);
    const load = store.beginLoad();
    store.confirmEntriesRead([10]);
    store.adopt(load, unread({ 1: [10] }));

    expect(store.countUnread(1)).toBe(0);
  });

  it('an older answer never overwrites a newer one', () => {
    const older = store.beginLoad();
    const newer = store.beginLoad();
    store.adopt(newer, unread({ 1: [10] }));
    store.adopt(older, unread({ 1: [10, 11] }));

    expect(store.countUnread(1)).toBe(1);
  });

  it("a landed page replaces its story's ids but keeps every read", () => {
    store.adopt(store.beginLoad(), unread({ 1: [10] }));
    store.markEntriesRead([10]);
    store.adoptListed(1, [10, 11]);

    expect(store.countUnread(1)).toBe(1);
  });

  it('a landed page outranks an earlier load', () => {
    const earlier = store.beginLoad();
    store.adoptListed(1, [10]);
    store.adopt(earlier, unread({ 1: [10, 11] }));

    expect(store.countUnread(1)).toBe(1);
  });

  it('a story never adopted counts zero', () => {
    expect(store.countUnread(99)).toBe(0);
  });

  it('markEntryUnread puts a read back', () => {
    store.adopt(store.beginLoad(), unread({ 1: [10] }));
    store.markEntriesRead([10]);
    store.markEntryUnread(10);

    expect(store.countUnread(1)).toBe(1);
  });

  it('countUnreadAmong subtracts reads from any ids', () => {
    store.markEntriesRead([2]);

    expect(store.countUnreadAmong([1, 2, 3])).toBe(2);
  });
});
