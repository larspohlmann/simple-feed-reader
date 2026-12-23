import { Component, signal } from '@angular/core';
import { Location } from '@angular/common';
import { TestBed } from '@angular/core/testing';
import {
  ActivatedRoute,
  Event,
  NavigationEnd,
  Router,
  convertToParamMap,
  provideRouter,
} from '@angular/router';
import { Subject, of } from 'rxjs';
import { ListPreferences } from '../list/list-preferences.service';
import { Selection } from '../query/query';
import { readerMatcher } from '../query/reader-matcher';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { storyRootState } from '../trending/story';
import { ReaderRouteState } from './reader-route-state.service';
import { StoryOverlay } from './story-overlay.service';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';

@Component({ template: '' })
class ReaderStubComponent {}

describe('StoryOverlay (#2329)', () => {
  let storyId: ReturnType<typeof signal<number | null>>;
  let order: ReturnType<typeof signal<'newest' | 'oldest'>>;
  let navigate: jest.Mock;
  let reloadFollowed: jest.Mock;
  let badge: ReturnType<typeof stubTrendingCount>;
  let routerEvents: Subject<Event>;
  let historyState: unknown;

  function setup(open: number | null, state: unknown = null): StoryOverlay {
    storyId = signal(open);
    order = signal<'newest' | 'oldest'>('newest');
    navigate = jest.fn(() => Promise.resolve(true));
    reloadFollowed = jest.fn();
    badge = stubTrendingCount();
    routerEvents = new Subject<Event>();
    historyState = state;
    TestBed.configureTestingModule({
      providers: [
        StoryOverlay,
        { provide: Router, useValue: { navigate, events: routerEvents } },
        { provide: ActivatedRoute, useValue: { queryParamMap: of(convertToParamMap({})) } },
        { provide: Location, useValue: { getState: () => historyState } },
        { provide: ReaderRouteState, useValue: { storyId } },
        { provide: FollowedStoriesStore, useValue: { load: reloadFollowed } },
        provideTrendingCountStub(badge),
        {
          provide: ListPreferences,
          useValue: {
            appliedTo: (selection: Selection) =>
              order() === 'oldest' ? { ...selection, order: 'oldest' } : selection,
          },
        },
      ],
    });
    return TestBed.inject(StoryOverlay);
  }

  it('names the open story, in the order the reader keeps for it', () => {
    const overlay = setup(42);

    expect(overlay.open()).toBe(true);
    expect(overlay.selection()).toEqual({ kind: 'trending-story', id: 42, unread: false });
    order.set('oldest');
    expect(overlay.selection()).toEqual({
      kind: 'trending-story',
      id: 42,
      unread: false,
      order: 'oldest',
    });
  });

  it('names no story once none is open', () => {
    const overlay = setup(42);

    storyId.set(null);

    expect(overlay.open()).toBe(false);
    expect(overlay.selection()).toBeNull();
  });

  it('closes onto the list underneath, whose URL it keeps', () => {
    setup(42).close();

    expect(navigate).toHaveBeenCalledWith(['/'], {
      queryParams: { savedSearch: null },
      queryParamsHandling: 'merge',
    });
  });

  it('gives way to the list underneath for a story that is gone, and refreshes the sidebar', () => {
    setup(42).leaveStoryThatIsGone();

    expect(reloadFollowed).toHaveBeenCalled();
    expect(badge.load).toHaveBeenCalled();
    expect(navigate).toHaveBeenCalledWith(['/'], {
      queryParams: { savedSearch: null },
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
  });

  describe('the list it gives way to (#3205)', () => {
    const LISTS_BENEATH = [
      ['/trending/stories/42?tag=56', '/?tag=56'],
      ['/trending/stories/42?savedSearch=5-climate', '/searches/saved/5-climate'],
      ['/trending/stories/42?savedSearch=all', '/searches/saved/all'],
      ['/trending/stories/42?savedSearch=5-climate&entry=9', '/searches/saved/5-climate?entry=9'],
    ];

    async function openAt(url: string): Promise<{ overlay: StoryOverlay; router: Router }> {
      TestBed.configureTestingModule({
        providers: [
          StoryOverlay,
          provideRouter([{ matcher: readerMatcher, component: ReaderStubComponent }]),
          { provide: ReaderRouteState, useValue: { storyId: signal(42) } },
          { provide: FollowedStoriesStore, useValue: { load: jest.fn() } },
          provideTrendingCountStub(stubTrendingCount()),
          { provide: ListPreferences, useValue: {} },
        ],
      });
      const router = TestBed.inject(Router);
      const overlay = TestBed.inject(StoryOverlay);
      await router.navigateByUrl(url);
      return { overlay, router };
    }

    async function settle(navigation: jest.SpyInstance): Promise<void> {
      await navigation.mock.results[0].value;
    }

    it.each(LISTS_BENEATH)('closes %s onto %s', async (story, beneath) => {
      const { overlay, router } = await openAt(story);
      const navigation = jest.spyOn(router, 'navigate');

      overlay.close();
      await settle(navigation);

      expect(router.url).toBe(beneath);
    });

    it('replaces a gone story by the saved search beneath', async () => {
      const { overlay, router } = await openAt('/trending/stories/42?savedSearch=5-climate');
      const navigation = jest.spyOn(router, 'navigate');

      overlay.leaveStoryThatIsGone();
      await settle(navigation);

      expect(router.url).toBe('/searches/saved/5-climate');
      expect(navigation.mock.calls[0][1]?.replaceUrl).toBe(true);
    });
  });

  describe('a story opened from the sidebar (#2518)', () => {
    function navigateTo(open: number | null, state: unknown = null): void {
      storyId.set(open);
      historyState = state;
      routerEvents.next(new NavigationEnd(1, '/', '/'));
    }

    it('is the root, with no way back to the list beneath', () => {
      const overlay = setup(42, storyRootState(42));

      expect(overlay.open()).toBe(true);
      expect(overlay.returnsToList()).toBe(false);
    });

    it('becomes the root once the sidebar opens it over a list', () => {
      const overlay = setup(null);

      navigateTo(42, storyRootState(42));

      expect(overlay.returnsToList()).toBe(false);
    });

    it('stays the root while one of its articles opens and closes', () => {
      const overlay = setup(42, storyRootState(42));

      navigateTo(42);
      navigateTo(42);

      expect(overlay.returnsToList()).toBe(false);
    });

    it('is forgotten once the story closes, so the same story opened from a list returns to it', () => {
      const overlay = setup(42, storyRootState(42));

      navigateTo(null);
      navigateTo(42);

      expect(overlay.returnsToList()).toBe(true);
    });

    it('is forgotten once another story opens from a list', () => {
      const overlay = setup(42, storyRootState(42));

      navigateTo(7);

      expect(overlay.returnsToList()).toBe(true);
    });
  });

  it('returns to the list it lies over when opened from a story title', () => {
    expect(setup(42).returnsToList()).toBe(true);
  });

  it('returns to no list while no story is open', () => {
    expect(setup(null, storyRootState(42)).returnsToList()).toBe(false);
  });
});
