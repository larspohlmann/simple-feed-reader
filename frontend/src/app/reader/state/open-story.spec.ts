import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';
import { EntryQuery } from '../models';
import { EntriesStore } from './entries.store';
import { aStoryCard, anEntry } from '../../../testing/entry-testing';
import { TestListContext } from '../../../testing/list-context-testing';
import { ListContext } from './list-context';
import { LandedList } from './landed-list';
import { ListPage } from './list-page';
import { OpenStory } from './open-story';
import { StoryUnreadStore } from './story-unread.store';
import { StoryCard } from '../trending/trending.models';

describe('OpenStory (#2329)', () => {
  const storyList = (storyId: number): EntryQuery => ({ view: 'all', storyId });
  const aCard: StoryCard = aStoryCard({
    id: 7,
    title: 'Harbour strike',
    synopsis: 'Dockers walked out at dawn.',
    outletCount: 9,
    shareCount: 4,
  });
  const storyPage = (lastOpenedAt: string | null): ListPage => ({
    items: [],
    nextCursor: null,
    memberCount: 31,
    unreadEntryIds: [1, 2],
    story: aCard,
    lastOpenedAt,
    newEntryIds: [],
  });

  let listLanded: Subject<LandedList>;
  let open: OpenStory;

  beforeEach(() => {
    localStorage.clear();
    listLanded = new Subject<LandedList>();
    TestBed.configureTestingModule({
      providers: [
        OpenStory,
        {
          provide: ListContext,
          useValue: new TestListContext({ listLanded } as unknown as EntriesStore),
        },
      ],
    });
    open = TestBed.inject(OpenStory);
  });

  it("returns the landed page's story card", () => {
    listLanded.next({ query: storyList(7), page: storyPage(null) });

    expect(open.cardOf(7)).toEqual(aCard);
    expect(open.cardOf(8)).toBeNull();

    listLanded.next({ query: storyList(7), page: { ...storyPage(null), story: null } });
    expect(open.cardOf(7)).toBeNull();
  });

  it("keeps the member count the story's page carries", () => {
    listLanded.next({ query: storyList(42), page: storyPage(null) });

    expect(open.memberCountOf(42)).toBe(31);
    expect(TestBed.inject(StoryUnreadStore).countUnread(42)).toBe(2);
    expect(open.memberCountOf(7)).toBeNull();
  });

  it('counts a story followed when its page carries a last visit', () => {
    listLanded.next({ query: storyList(42), page: storyPage(null) });
    expect(open.followedOnServer(42)).toBe(false);

    listLanded.next({
      query: storyList(42),
      page: storyPage('2026-11-16T08:00:00+00:00'),
    });
    expect(open.followedOnServer(42)).toBe(true);
  });

  it('forgets the story once another list lands or the story fails to load', () => {
    listLanded.next({ query: storyList(42), page: storyPage(null) });
    listLanded.next({ query: { view: 'all' }, page: { items: [], nextCursor: null } });
    expect(open.cardOf(42)).toBeNull();

    listLanded.next({ query: storyList(42), page: storyPage(null) });
    listLanded.next({ query: storyList(42), page: null });
    expect(open.cardOf(42)).toBeNull();
  });

  describe('the posts of the rise (#3306)', () => {
    const risingCard = aStoryCard({
      id: 7,
      rising: true,
      newSourcesSince: '2026-11-21T08:00:00+00:00',
    });
    const land = (story: StoryCard) =>
      listLanded.next({ query: storyList(7), page: { ...storyPage(null), story } });
    const effectiveAt = (time: string) => anEntry({ effectiveAt: time });

    it.each([
      ['2026-11-21T07:59:00+00:00', false],
      ['2026-11-21T08:00:00+00:00', true],
      ['2026-11-21T09:00:00+00:00', true],
      ['2026-11-21T09:30:00+02:00', false],
    ])('judges a post whose effective date is %s as %s', (time, expected) => {
      land(risingCard);

      expect(open.isOfTheRise(effectiveAt(time))).toBe(expected);
    });

    it('counts a post published before the rise and fetched during it', () => {
      land(risingCard);

      const fetchedLate = anEntry({
        publishedAt: '2026-11-21T07:50:00+00:00',
        effectiveAt: '2026-11-21T08:10:00+00:00',
      });
      expect(open.isOfTheRise(fetchedLate)).toBe(true);
    });

    it('leaves out a row that carries no effective date', () => {
      land(risingCard);

      expect(open.isOfTheRise(anEntry({ publishedAt: '2026-11-21T09:00:00+00:00' }))).toBe(false);
    });

    it('has none in a story that is not rising', () => {
      land({ ...risingCard, rising: false });

      expect(open.isOfTheRise(effectiveAt('2026-11-21T09:00:00+00:00'))).toBe(false);
    });

    it('has none before a story landed and once another list did', () => {
      const post = effectiveAt('2026-11-21T09:00:00+00:00');
      expect(open.isOfTheRise(post)).toBe(false);

      land(risingCard);
      listLanded.next({ query: { view: 'all' }, page: { items: [], nextCursor: null } });

      expect(open.isOfTheRise(post)).toBe(false);
    });
  });
});
