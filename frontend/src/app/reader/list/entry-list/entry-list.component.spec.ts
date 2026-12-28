import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Component, NgZone, Provider, TemplateRef, ViewChild, inject, signal } from '@angular/core';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { By } from '@angular/platform-browser';
import { of } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { TranslocoService } from '@jsverse/transloco';
import { provideRouter } from '@angular/router';
import { EntryListComponent } from './entry-list.component';
import { Selection } from '../../query/query';
import { NewPostsPillComponent } from '../new-posts-pill/new-posts-pill.component';
import { REFRESH_REVEAL } from './pull-to-refresh';
import { ListScrollMemory } from '../../scroll/list-scroll-memory';
import { CatalogAvailability } from '../../feeds/catalog/catalog-availability';
import { REVEAL_STEP, prefetchMargin } from '../paging';
import { EntryDto, EntryQuery, ListOrder, SubscriptionDto } from '../../models';
import { ReaderApi } from '../../reader-api';
import { TrendingApi } from '../../trending/trending-api';
import { StoryPageDto } from '../../trending/trending.models';
import { SocialPostApi } from '../../social-post-api';
import { EntriesStore } from '../../state/entries.store';
import { ListContext } from '../../state/list-context';
import { ListHeading } from '../../shell/list-heading.service';
import { provideRouteListForTest, TestListContext } from '../../../../testing/list-context-testing';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { FollowedStoryVisit } from '../../state/followed-story-visit';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { VisibilitySwitchesStore } from '../../state/visibility-switches.store';
import { bySurface } from '../../feed-exclusions';
import { SubscriptionRows } from '../../state/subscription-rows';
import { TagNode, buildTagTree, tagNodesById } from '../../state/subscription-derivations';
import { makeSubscription } from '../../testing/subscription.factory';
import { makeTag } from '../../testing/tag.factory';
import { MagazineBlock } from '../magazine/magazine-block';
import { SourceGroupComponent } from '../magazine/source-group.component';
import { ReadingFocusService } from '../../../core/preferences/reading-focus.service';
import { HandednessService } from '../../../core/preferences/handedness.service';
import { MagazineStyleService } from '../../../core/preferences/magazine-style.service';
import { PREFERENCES_WRITER } from '../../../core/preferences/preferences-writer';
import { LayoutService } from '../../layout.service';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { ScrollHosts } from '../../../shared/scroll-host/scroll-hosts.service';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { PAGE_SCROLLBAR_HIDDEN_CLASS } from '../../../shared/page-scrollbar/page-scrollbar';
import { ListScrollState } from './list-scroll-state';
import {
  ElementBackedScrollHosts,
  elementScrollHost,
  restorePageScroll,
  trackPageScrollTop,
  layOutElements,
  spyOnSpringJump,
} from '../../../../testing/scroll-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { provideEntryActionsContext } from '../../../../testing/entry-actions-testing';
import { anEntry, aStory, aStoryArticle } from '../../../../testing/entry-testing';
import { listPageOf } from '../../state/list-page';
import {
  MockIntersectionObserver,
  installMockIntersectionObserver,
  restoreIntersectionObserver,
} from '../../../../testing/intersection-observer-testing';
import {
  MockResizeObserver,
  installMockResizeObserver,
  resizeTo,
} from '../../../../testing/resize-observer-testing';

const memory = { save: jest.fn(), read: jest.fn().mockReturnValue(0) };
// A stub for the two signals `catalogEmpty` reads, so the real CatalogAvailability (and AuthService) stay out of this unit test.
const catalog = { knownEmpty: signal(false) };
const connectivity = { offline: signal(false) };
const subscriptionsStore = {
  resolved: signal(true),
  subscriptions: signal<SubscriptionDto[]>([]),
  tagNodeById: signal<ReadonlyMap<number, TagNode>>(new Map()),
};
const visibilitySwitches = {
  switches: signal({ tagsById: new Map(), excludedNetworks: bySurface(() => new Set()) }),
};

function subscribedTo(count: number): void {
  subscriptionsStore.subscriptions.set(
    Array.from({ length: count }, (_, index) => ({ id: index + 1 }) as SubscriptionDto),
  );
}

const entry = (id: number, over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    id,
    summary: 's',
    publishedAt: '2026-07-22T11:00:00Z',
    ...over,
  });

/** A run mixed enough to collapse: a same-source run folds into a group widget
 *  only once the view has at least 3 distinct active sources. */
const MIXED_SOURCE_RUN_AT = '2026-07-22T11:00:00Z';
const MIXED_SOURCE_RUN: EntryDto[] = [
  ...Array.from({ length: 8 }, (_, index) =>
    entry(index + 1, { subscriptionId: 1, source: 'a', publishedAt: MIXED_SOURCE_RUN_AT }),
  ),
  entry(9, { subscriptionId: 2, source: 'b', publishedAt: MIXED_SOURCE_RUN_AT }),
  entry(10, { subscriptionId: 2, source: 'b', publishedAt: MIXED_SOURCE_RUN_AT }),
  entry(11, { subscriptionId: 3, source: 'c', publishedAt: MIXED_SOURCE_RUN_AT }),
  entry(12, { subscriptionId: 3, source: 'c', publishedAt: MIXED_SOURCE_RUN_AT }),
];

function mount(
  over: Record<string, unknown> & { selection?: Selection } = {},
  providers: Provider[] = [],
) {
  memory.save.mockClear();
  memory.read.mockClear().mockReturnValue(0);
  connectivity.offline.set(false);
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({
    imports: [EntryListComponent, provideTranslocoTesting()],
    providers: [
      provideRouter([]),
      provideAccountIdentity(),
      ...provideEntryActionsContext(),
      { provide: ListScrollMemory, useValue: memory },
      { provide: CatalogAvailability, useValue: catalog },
      ...provideConnectivityForTest(connectivity.offline),
      { provide: SubscriptionsStore, useValue: subscriptionsStore },
      { provide: VisibilitySwitchesStore, useValue: visibilitySwitches },
      { provide: PREFERENCES_WRITER, useValue: { write: () => of(true) } },
      { provide: ScrollHosts, useClass: ElementBackedScrollHosts },
      { provide: ListHeading, useValue: { titleCount: signal({ value: 0, counts: 'items' }) } },
      ...provideRouteListForTest({ loading: signal(false) }),
      ...providers,
    ],
  });
  return mountAnother(over);
}

function mountAnother(over: Record<string, unknown> = {}): ComponentFixture<EntryListComponent> {
  const fixture = TestBed.createComponent(EntryListComponent);
  const inputs = {
    title: 'All items',
    items: [entry(1), entry(2)],
    loading: false,
    loadingMore: false,
    error: null,
    hasMore: false,
    canMarkAllRead: true,
    selection: { kind: 'all', unread: true },
    openEntryId: null,
    ...over,
  };
  for (const [key, value] of Object.entries(inputs)) fixture.componentRef.setInput(key, value);
  fixture.detectChanges();
  return fixture;
}

function select(fixture: ComponentFixture<EntryListComponent>, selection: Selection): void {
  fixture.componentRef.setInput('selection', selection);
}

const overlay = (fixture: ComponentFixture<EntryListComponent>) =>
  (fixture.nativeElement as HTMLElement).querySelector('app-loading-overlay.shown');

// A standalone host purely to mint a real TemplateRef — NgTemplateOutlet
// accepts one from any module, so it doesn't need to come from the same
// TestBed instance that renders EntryListComponent.
@Component({
  standalone: true,
  template: `<ng-template #tb><p class="top-marker">Top</p></ng-template>`,
})
class TemplateHost {
  @ViewChild('tb', { static: true }) tb!: TemplateRef<unknown>;
}

function topBlockTemplate(): TemplateRef<unknown> {
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({ imports: [TemplateHost] });
  const fixture = TestBed.createComponent(TemplateHost);
  fixture.detectChanges();
  return fixture.componentInstance.tb;
}

/** Drain the animation frames the component schedules, the way the browser does
 *  between two renders. Two deep because the focus pass can be scheduled from
 *  inside a frame. */
const frames = (): Promise<void> =>
  new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));

/** The inline opacity the reading-focus pass writes on each row. jsdom measures
 *  no layout, so every visible row scores 1 — an EMPTY string is the signal
 *  under test: it means the pass never touched that row (#462). */
function rowOpacities(fixture: ComponentFixture<EntryListComponent>): string[] {
  const rows = (fixture.nativeElement as HTMLElement).querySelector('.rows')!;
  return (Array.from(rows.children) as HTMLElement[])
    .filter((child) => !child.classList.contains('foot'))
    .map((child) => child.style.opacity);
}

/** jsdom has no layout, so its scrollTop is permanently 0. Give the scroller a
 *  real one, starting at `top`. */
function fakeScroller(fixture: ComponentFixture<EntryListComponent>, top: number): HTMLElement {
  const rows = (fixture.nativeElement as HTMLElement).querySelector('.rows') as HTMLElement;
  let offset = top;
  Object.defineProperty(rows, 'scrollTop', {
    configurable: true,
    get: () => offset,
    set: (value: number) => {
      offset = value;
    },
  });
  return rows;
}

/** Fires the reading-focus applier's own observer on the `.rows` scroller — the
 *  last mock instance watching it, since the applier is rebuilt whenever the
 *  scroller element swaps. */
function fireRowsResize(fixture: ComponentFixture<EntryListComponent>): void {
  const rows = (fixture.nativeElement as HTMLElement).querySelector('.rows')!;
  const obs = MockResizeObserver.instances.find((observer) => observer.targets.has(rows));
  obs?.fire();
}

// jsdom has no TouchEvent constructor; a plain Event with a touches list is
// what the handlers actually read.
function touch(type: string, y: number): Event {
  const event = new Event(type, { bubbles: true, cancelable: true });
  Object.defineProperty(event, 'touches', { value: [{ clientX: 0, clientY: y }] });
  return event;
}

/** Drag `distance` px down from the top of the list and let go. */
function pullBy(fixture: ReturnType<typeof mount>, distance: number, release = true) {
  const rows = (fixture.nativeElement as HTMLElement).querySelector('.rows') as HTMLElement;
  rows.dispatchEvent(touch('touchstart', 100));
  rows.dispatchEvent(touch('touchmove', 100 + distance));
  fixture.detectChanges();
  if (release) rows.dispatchEvent(touch('touchend', 100 + distance));
  return rows;
}

describe('EntryListComponent', () => {
  describe('near-viewport media', () => {
    beforeEach(installMockIntersectionObserver);
    afterEach(restoreIntersectionObserver);

    it('roots the watch on the list’s own scroller', () => {
      const element = mount({ layout: 'magazine' }).nativeElement as HTMLElement;
      const rows = element.querySelector('.rows.magazine');

      expect(rows).not.toBeNull();
      expect(
        MockIntersectionObserver.instances.some(
          (observer) =>
            observer.options?.root === rows && observer.options?.rootMargin === '100% 0px',
        ),
      ).toBe(true);
    });
  });

  beforeEach(() => {
    localStorage.clear();
    subscriptionsStore.resolved.set(true);
    subscribedTo(1);
    installMockResizeObserver();
  });

  // #321: the for-you block is now projected into the top of whichever
  // content branch is live, so it scrolls away with the list instead of
  // sitting in a permanently reserved bar above it.
  describe('topBlock', () => {
    it('renders above the list rows', () => {
      const tb = topBlockTemplate();
      const element = mount({ topBlock: tb, layout: 'list' }).nativeElement as HTMLElement;
      const rows = element.querySelector('.rows')!;
      expect(rows.querySelector('.top-marker')).not.toBeNull();
      // It scrolls with the rows: it lives inside the scroller, not before it.
      // The projected node sits in the wrapper this component puts around the
      // outlet, which is what carries the column's sizing to it.
      expect(rows.firstElementChild!.classList).toContain('top-block');
      expect(rows.firstElementChild!.firstElementChild!.classList).toContain('top-marker');
    });

    it('renders above the magazine rows', () => {
      const tb = topBlockTemplate();
      const element = mount({ topBlock: tb, layout: 'magazine' }).nativeElement as HTMLElement;
      const rows = element.querySelector('.rows.magazine')!;
      expect(rows.querySelector('.top-marker')).not.toBeNull();
      expect(rows.firstElementChild!.classList).toContain('top-block');
      expect(rows.firstElementChild!.firstElementChild!.classList).toContain('top-marker');
    });

    it('renders above the empty state, so the run button still shows there', () => {
      const tb = topBlockTemplate();
      const element = mount({ topBlock: tb, items: [] }).nativeElement as HTMLElement;
      expect(element.querySelector('.top-marker')).not.toBeNull();
      expect(element.querySelector('.empty')).not.toBeNull();
    });

    it('renders nothing extra when no topBlock is provided', () => {
      const element = mount().nativeElement as HTMLElement;
      expect(element.querySelector('.top-marker')).toBeNull();
    });
  });

  describe('list source line (#2797)', () => {
    const listDebug = {
      source: 'database-cached',
      builtAt: null,
      writtenAt: null,
      serverMs: 4,
      totalMs: 20,
    };

    it.each(['list', 'magazine'])(
      'renders the source line above the first row in the %s layout',
      (layout) => {
        const tb = topBlockTemplate();
        const element = mount({ topBlock: tb, layout, listDebug }).nativeElement as HTMLElement;
        const rows = element.querySelector('.rows')!;
        expect(rows.children[0].classList).toContain('source-line');
        expect(rows.children[0].textContent).toContain('database · cached now');
        expect(rows.children[1].classList).toContain('top-block');
      },
    );

    it('renders no source line without list debug', () => {
      const element = mount({ layout: 'list' }).nativeElement as HTMLElement;
      expect(element.querySelector('.source-line')).toBeNull();
    });
  });

  describe('recommendation strip', () => {
    const recommended = [
      entry(1, { recommendationReason: 'because you read src', recommendationScore: 910 }),
      entry(2, { recommendationReason: 'similar to your favorites' }),
    ];
    const forYou: Selection = { kind: 'for-you', unread: false };

    it('shows the reason on each for-you entry in the list layout', () => {
      const element = mount({ items: recommended, selection: forYou, layout: 'list' })
        .nativeElement as HTMLElement;
      const reasons = element.querySelectorAll('app-recommendation-strip .reason');
      expect(reasons.length).toBe(2);
      expect(reasons[0].textContent).toContain('because you read src');
      expect(
        element.querySelector('app-recommendation-strip .reason .score')!.textContent,
      ).toContain('91');
    });

    it('shows the reason on each for-you entry in the magazine layout', () => {
      const element = mount({ items: recommended, selection: forYou, layout: 'magazine' })
        .nativeElement as HTMLElement;
      const reasons = element.querySelectorAll('app-recommendation-strip .reason');
      expect(reasons.length).toBe(2);
      expect(reasons[0].textContent).toContain('because you read src');
    });

    it('stays inert on a non-for-you view', () => {
      const element = mount({
        items: [entry(1), entry(2)],
        selection: { kind: 'all', unread: true },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.reason')).toBeNull();
    });
  });

  describe('the last-visit dividers (#2128, #2505)', () => {
    const story: Selection = { kind: 'trending-story', id: 42, unread: false };
    const divider = (element: HTMLElement) => element.querySelectorAll('.before-last-visit');
    const heading = (element: HTMLElement) => element.querySelectorAll('.since-last-visit');

    /** How many rows precede the marker with `className`, or null when there is none. */
    function rowsAbove(element: HTMLElement, className: string): number | null {
      let rows = 0;
      for (const child of Array.from(element.querySelector('.rows')!.children)) {
        if (child.classList.contains(className)) return rows;
        if (child.classList.contains('row-slot')) rows++;
      }
      return null;
    }

    const mountStory = (ids: number[], newIds: number[], over: Record<string, unknown> = {}) =>
      mount({
        items: ids.map((id) => entry(id)),
        newSinceVisitIds: new Set(newIds),
        selection: story,
        layout: 'list',
        ...over,
      }).nativeElement as HTMLElement;

    it('heads the new rows with "Since your last visit"', () => {
      const element = mountStory([1, 2, 3], [1, 2]);

      expect(heading(element).length).toBe(1);
      expect(rowsAbove(element, 'since-last-visit')).toBe(0);
      expect(heading(element)[0].textContent).toContain('Since your last visit');
    });

    it('marks the first row that is not new with "Before your last visit"', () => {
      const element = mountStory([1, 2, 3], [1, 2]);

      expect(divider(element).length).toBe(1);
      expect(rowsAbove(element, 'before-last-visit')).toBe(2);
      expect(divider(element)[0].textContent).toContain('Before your last visit');
    });

    it('heads the new magazine blocks and marks the first earlier one', () => {
      const element = mountStory([1, 2, 3], [1, 2], { layout: 'magazine' });
      const markers = Array.from(element.querySelectorAll('app-list-divider'));

      expect(markers.map((marker) => marker.textContent?.trim())).toEqual([
        'Since your last visit',
        'Before your last visit',
      ]);
    });

    it('is not drawn when the first row is not new', () => {
      const element = mountStory([1, 2, 3], [2, 3]);
      expect(divider(element).length + heading(element).length).toBe(0);
    });

    it('is not drawn when every row is new', () => {
      const element = mountStory([1, 2], [1, 2]);
      expect(divider(element).length + heading(element).length).toBe(0);
    });

    it('is not drawn when nothing is new', () => {
      const element = mountStory([1, 2], []);
      expect(divider(element).length + heading(element).length).toBe(0);
    });

    it('is not drawn oldest first, where the new rows sit at the end', () => {
      const oldestFirst: Selection = {
        kind: 'trending-story',
        id: 42,
        unread: false,
        order: 'oldest',
      };

      expect(divider(mountStory([3, 1, 2], [3], { selection: oldestFirst })).length).toBe(0);
      expect(divider(mountStory([1, 2, 3], [1, 2], { selection: oldestFirst })).length).toBe(0);
    });

    it('keeps the remaining rows mounted when hiding empties the head of a followed story', () => {
      const fixture = mount({
        items: [entry(1), entry(2), entry(3)],
        newSinceVisitIds: new Set([1, 2]),
        selection: story,
        layout: 'list',
      });
      const element = fixture.nativeElement as HTMLElement;
      const earlierRow = element.querySelectorAll('.row-slot')[2];

      fixture.componentInstance.content.hiddenAboveIds.set(new Set([1, 2]));
      fixture.detectChanges();

      expect(divider(element).length + heading(element).length).toBe(0);
      expect(element.querySelector('.row-slot')).toBe(earlierRow);
    });

    describe('through the store and the visit (#2272)', () => {
      const openedAt = '2026-11-16T08:00:00+00:00';
      const joinedSince = '2026-11-16T09:00:00+00:00';
      const joinedBefore = '2026-11-16T07:00:00+00:00';
      const member = (id: number, joinedAt: string) => entry(id, { joinedAt });
      const pages: Record<string, StoryPageDto> = {
        first: {
          entries: [member(1, joinedSince), member(2, joinedSince), member(3, joinedBefore)],
          nextCursor: 'C2',
          story: null,
          memberCount: 4,
          unreadCount: 4,
          unreadEntryIds: [1, 2, 3, 4],
          outletCount: 3,
          shareCount: 0,
          lastOpenedAt: openedAt,
          newEntryIds: [1, 2],
        },
        C2: {
          entries: [member(4, joinedSince), member(5, joinedBefore)],
          nextCursor: null,
          story: null,
          memberCount: 4,
          unreadCount: 4,
          unreadEntryIds: [1, 2, 3, 4],
          outletCount: 3,
          shareCount: 0,
          lastOpenedAt: openedAt,
          newEntryIds: [4],
        },
      };
      const readerApi = {
        entries: (query: EntryQuery, cursor?: string | null) =>
          of(listPageOf(pages[cursor ?? 'first'])),
      };

      it('marks a later page, then drops the divider and keeps the earlier rows once the new head hides', async () => {
        const fixture = mount({ items: [], selection: story, layout: 'list' }, [
          { provide: ReaderApi, useValue: readerApi },
          { provide: TrendingApi, useValue: {} },
          { provide: SocialPostApi, useValue: {} },
          { provide: FollowedStoriesStore, useValue: { markOpened: jest.fn() } },
          ...provideConnectivityForTest(),
          { provide: ListContext, useFactory: () => new TestListContext(inject(EntriesStore)) },
          FollowedStoryVisit,
        ]);
        const element = fixture.nativeElement as HTMLElement;
        const store = TestBed.inject(EntriesStore);
        const visit = TestBed.inject(FollowedStoryVisit);
        const render = async () => {
          fixture.componentRef.setInput('items', store.items());
          fixture.componentRef.setInput('hasMore', store.nextCursor() !== null);
          fixture.componentRef.setInput('newSinceVisitIds', visit.newSinceVisitIds());
          for (let frame = 0; frame < 12; frame++) {
            await frames();
            fixture.detectChanges();
          }
        };
        const rows = () => Array.from(element.querySelectorAll('.row-slot'));

        store.load({ view: 'all', storyId: 42 });
        await render();
        expect([...visit.newSinceVisitIds()]).toEqual([1, 2]);
        expect(rowsAbove(element, 'before-last-visit')).toBe(2);

        store.loadMore();
        await render();
        expect([...visit.newSinceVisitIds()]).toEqual([1, 2, 4]);
        expect(divider(element).length).toBe(1);
        expect(rowsAbove(element, 'before-last-visit')).toBe(2);
        expect(rows()).toHaveLength(5);
        const earlierRows = rows().slice(2);

        fixture.componentInstance.content.hiddenAboveIds.set(new Set([1, 2]));
        fixture.detectChanges();

        expect(divider(element).length).toBe(0);
        expect(rows()).toHaveLength(earlierRows.length);
        rows().forEach((row, index) => expect(row).toBe(earlierRows[index]));
      });
    });

    it('sits between the new and the earlier rows in the magazine layout', () => {
      const element = mountStory([1, 2, 3], [1, 2], { layout: 'magazine' });

      expect(divider(element).length).toBe(1);
      expect(rowsAbove(element, 'before-last-visit')).toBe(2);
    });
  });

  describe('run-boundary dividers (#348)', () => {
    const forYou: Selection = { kind: 'for-you', unread: false };
    // Run 9 is the newest (its id is what the header names); run 7 is older.
    const NEWEST = '2026-08-09T10:00:00+00:00';
    const OLDER = '2026-08-07T09:05:00+00:00';
    const twoRuns = [
      entry(1, { runId: 9, runGeneratedAt: NEWEST }),
      entry(2, { runId: 9, runGeneratedAt: NEWEST }),
      entry(3, { runId: 7, runGeneratedAt: OLDER }),
    ];

    it('shows a divider at the older run and none above the newest', () => {
      const element = mount({
        items: twoRuns,
        selection: forYou,
        newestRunId: 9,
        layout: 'list',
      }).nativeElement as HTMLElement;

      // One divider only — for the older run.
      expect(element.querySelectorAll('app-run-header').length).toBe(1);
      // It is not the first child of the scroller (the newest run's rows are).
      const rows = element.querySelector('.rows')!;
      expect(rows.firstElementChild!.tagName.toLowerCase()).not.toBe('app-run-header');
    });

    it('shows a divider on the top block when it is not the newest run', () => {
      // Header names run 9, but run 9 left nothing visible: the first visible
      // entry is run 7, so it gets its own divider.
      const element = mount({
        items: [entry(3, { runId: 7, runGeneratedAt: OLDER })],
        selection: forYou,
        newestRunId: 9,
        layout: 'list',
      }).nativeElement as HTMLElement;

      expect(element.querySelectorAll('app-run-header').length).toBe(1);
    });

    it('shows no divider on a non-for-you view', () => {
      const element = mount({
        items: [entry(1), entry(2)],
        selection: { kind: 'all', unread: true },
        layout: 'list',
      }).nativeElement as HTMLElement;

      expect(element.querySelector('app-run-header')).toBeNull();
    });

    it('shows a divider at the older run in the magazine layout', () => {
      const element = mount({
        items: twoRuns,
        selection: forYou,
        newestRunId: 9,
        layout: 'magazine',
      }).nativeElement as HTMLElement;

      const rows = element.querySelector('.rows.magazine')!;
      expect(rows.querySelectorAll('app-run-header').length).toBe(1);
      // No magazine block is emitted before the newest run's first block.
      expect(rows.firstElementChild!.tagName.toLowerCase()).not.toBe('app-run-header');
    });
  });

  // #325: the shell projects the For You run/stop button here, right-aligned in
  // the header, without this generic list knowing what the action is.
  describe('headerActions', () => {
    it('renders the projected action inside the list header tools', () => {
      const actions = topBlockTemplate();
      const element = mount({ headerActions: actions }).nativeElement as HTMLElement;
      expect(element.querySelector('.list-header .tools .top-marker')).not.toBeNull();
    });

    it('renders nothing in the header when no headerActions is provided', () => {
      const element = mount().nativeElement as HTMLElement;
      expect(element.querySelector('.list-header .top-marker')).toBeNull();
    });
  });

  describe('headerLeading', () => {
    it('renders the projected content before the whole heading, not inside its title row', () => {
      const element = mount({ headerLeading: topBlockTemplate() }).nativeElement as HTMLElement;
      const marker = element.querySelector('app-list-header > .top-marker');
      expect(marker?.nextElementSibling?.classList.contains('heading')).toBe(true);
    });

    it('renders nothing before the title when no headerLeading is provided', () => {
      const element = mount().nativeElement as HTMLElement;
      expect(element.querySelector('app-list-header .top-marker')).toBeNull();
    });
  });

  it('hands its page layer to the page host (#2038)', () => {
    const layer = new PageLayer(document.createElement('section'));
    const forPage = jest.fn((content: HTMLElement) => elementScrollHost(content));

    mount({}, [
      { provide: PageLayer, useValue: layer },
      { provide: ScrollHosts, useValue: { forPage } },
    ]);

    expect(forPage).toHaveBeenCalledWith(expect.any(HTMLElement), layer);
  });

  it('renders a row per entry and the header title', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('.list-header')!.textContent).toContain('All items');
    expect(element.querySelectorAll('app-entry-row').length).toBe(2);
  });

  // #581: the shell assembles the search title's muted lead, quoted term and
  // count pill, so this list only renders the split; every other selection
  // keeps the plain title.
  describe('the split search title (#581 follow-up)', () => {
    it('renders the muted prefix, the prominent term, and the count pill for a search selection', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk' },
        searchTitlePrefix: 'Results for',
        searchTitleTerm: '"punk"',
        searchCountLabel: '2',
      }).nativeElement as HTMLElement;

      const heading = element.querySelector('.list-header h2')!;
      const prefix = heading.querySelector('.results-prefix');
      const term = heading.querySelector('.results-term');
      const count = heading.querySelector('.results-count');
      expect(prefix?.textContent).toBe('Results for');
      expect(term?.textContent).toBe('"punk"');
      expect(count?.textContent).toBe('2');

      // The prefix and term spans are adjacent in the template, and Angular
      // drops a purely-whitespace text node between two elements — so
      // asserting each span's own text separately (above) cannot catch a
      // missing space between them. Assert the heading's combined,
      // whitespace-collapsed text instead: it must read one sentence, not
      // "for" running straight into the opening quote.
      expect(heading.textContent?.replace(/\s+/g, ' ')).toContain('Results for "');
    });

    // #3070: on a phone the badge follows the term inline; the copy beside the h2 serves wider headers.
    it('repeats the mode badge inline after the search count, for the phone layout', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: '"punk rock"' },
        searchTitlePrefix: 'Results for',
        searchTitleTerm: '"punk rock"',
        searchCountLabel: '2',
      }).nativeElement as HTMLElement;

      const heading = element.querySelector('.list-header h2')!;
      expect(heading.querySelector('.title-text > .results-count ~ .phrase-badge')).not.toBeNull();
      expect(element.querySelector('.title-row > .row-mode-badge > .phrase-badge')).not.toBeNull();
    });

    it('renders a trailing + on the count pill when another page is still out there', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk' },
        searchTitlePrefix: 'Results for',
        searchTitleTerm: '"punk"',
        searchCountLabel: '50+',
      }).nativeElement as HTMLElement;

      expect(element.querySelector('.list-header h2 .results-count')?.textContent).toBe('50+');
    });

    it('renders no count pill while the search is still loading', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk' },
        searchTitlePrefix: 'Results for',
        searchTitleTerm: '"punk"',
        searchCountLabel: null,
      }).nativeElement as HTMLElement;

      expect(element.querySelector('.list-header h2 .results-count')).toBeNull();
    });

    it('renders the plain title, with no split spans, for a non-search selection', () => {
      const element = mount().nativeElement as HTMLElement;
      const heading = element.querySelector('.list-header h2')!;
      expect(heading.querySelector('.results-prefix')).toBeNull();
      expect(heading.querySelector('.results-term')).toBeNull();
      expect(heading.querySelector('.results-count')).toBeNull();
      expect(heading.textContent).toContain('All items');
    });
  });

  // The heading says how much the list holds, the same number the sidebar row
  // beside it shows (#709). The shell resolves it once and hands it down; this
  // list only renders it.
  describe('the list count (#709)', () => {
    it('shows how much the list holds beside its name', () => {
      const element = mount({ titleCount: { value: 12, counts: 'unread' } })
        .nativeElement as HTMLElement;

      expect(element.querySelector('.list-header .title-count')?.textContent?.trim()).toBe('12');
    });

    it('shows no count for a list with nothing in it', () => {
      const element = mount({ titleCount: { value: 0, counts: 'unread' } })
        .nativeElement as HTMLElement;

      expect(element.querySelector('.list-header .title-count')).toBeNull();
    });

    // Outside the h2, beside it: the h2 ellipsises, so a long feed name would
    // clip the count away — the same arrangement the whole-word badge uses.
    it('keeps the count out of the ellipsised title so a long name cannot clip it', () => {
      const element = mount({
        title: 'A feed name far longer than this header has ever been able to show',
        titleCount: { value: 12, counts: 'unread' },
      }).nativeElement as HTMLElement;

      expect(element.querySelector('.list-header h2 .title-count')).toBeNull();
      expect(element.querySelector('.list-header .title-row > .title-count')).not.toBeNull();
    });

    // The visible pill is a bare number; on its own it would announce as one.
    // The heading carries the phrase instead, so heading navigation hears what
    // the number counts.
    it('names an unread count in the heading for a screen reader', () => {
      const element = mount({ titleCount: { value: 12, counts: 'unread' } })
        .nativeElement as HTMLElement;

      expect(element.querySelector('.list-header h2 .sr-only')?.textContent).toContain('12 unread');
    });

    it('names an item count where the list counts items rather than unread', () => {
      const element = mount({
        selection: { kind: 'kept' },
        titleCount: { value: 3, counts: 'items' },
      }).nativeElement as HTMLElement;

      expect(element.querySelector('.list-header h2 .sr-only')?.textContent).toContain('3 items');
    });

    it('leaves a search the result count it already carries, and adds no second one', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk' },
        searchTitlePrefix: 'Results for',
        searchTitleTerm: '"punk"',
        searchCountLabel: '2',
        titleCount: { value: 12, counts: 'unread' },
      }).nativeElement as HTMLElement;

      expect(element.querySelector('.list-header .title-count')).toBeNull();
      expect(element.querySelector('.list-header .results-count')?.textContent).toBe('2');
    });
  });

  // A tag's heading carries the same glyph and colour its sidebar row does, so
  // the list a reader lands in is recognisably the tag they clicked.
  describe('the tag heading', () => {
    const tag = { id: 4, name: 'Wissenschaft', color: '#c2410c', icon: 'science', position: 0 };
    const TAG_TINT = 'var(--glyph-tint, #c2410c)';

    it('shows the tag glyph in the tag colour beside the name', () => {
      const element = mount({ title: tag.name, titleTag: tag }).nativeElement as HTMLElement;
      const heading = element.querySelector('.list-header h2')!;
      expect(heading.textContent).toContain('Wissenschaft');

      const icon = heading.querySelector<HTMLElement>('app-tag-glyph app-icon')!;
      expect(icon.textContent!.trim()).toBe('science');
      expect(icon.style.color).toBe(TAG_TINT);
    });

    it('falls back to the colour dot for a tag with no glyph of its own', () => {
      const element = mount({ title: tag.name, titleTag: { ...tag, icon: null } })
        .nativeElement as HTMLElement;
      const heading = element.querySelector('.list-header h2')!;
      expect(heading.querySelector('app-tag-glyph app-icon')).toBeNull();
      expect(heading.querySelector<HTMLElement>('app-tag-glyph .dot')!.style.background).toBe(
        TAG_TINT,
      );
    });

    it('shows no glyph for a heading that names no tag', () => {
      const element = mount().nativeElement as HTMLElement;
      expect(element.querySelector('.list-header h2 app-tag-glyph')).toBeNull();
    });
  });

  // Each fixed view's heading carries the very icon its sidebar row shows, so
  // the list a reader lands in reads as the row they clicked (#411).
  describe('the fixed-view heading icon (#411)', () => {
    const iconBySelection: readonly (readonly [Selection, string])[] = [
      [{ kind: 'all', unread: true }, 'inbox'],
      [{ kind: 'favorites' }, 'star'],
      [{ kind: 'kept' }, 'bookmark'],
      [{ kind: 'viewed' }, 'history'],
      [{ kind: 'for-you', unread: true }, 'auto_awesome'],
      [{ kind: 'search', unread: true, term: 'daft' }, 'search'],
    ];

    for (const [selection, iconName] of iconBySelection) {
      it(`shows the ${selection.kind} heading with the ${iconName} icon`, () => {
        const element = mount({ selection }).nativeElement as HTMLElement;
        // A direct child of the h2, so it is never confused with the icon a tag
        // glyph nests, nor with the header's tool buttons further down.
        const icon = element.querySelector<HTMLElement>('.list-header h2 > .lead > app-icon');
        expect(icon).not.toBeNull();
        expect(icon!.textContent!.trim()).toBe(iconName);
      });
    }

    it('shows no fixed-view icon for a tag heading — its glyph stands in', () => {
      const tag = { id: 4, name: 'Wissenschaft', color: '#c2410c', icon: 'science', position: 0 };
      const element = mount({ selection: { kind: 'tag', id: 4, unread: true }, titleTag: tag })
        .nativeElement as HTMLElement;
      expect(element.querySelector('.list-header h2 > .lead > app-icon')).toBeNull();
    });

    it('shows no fixed-view icon for a subscription heading — its favicon stands in', () => {
      const element = mount({ selection: { kind: 'subscription', id: 5, unread: true } })
        .nativeElement as HTMLElement;
      expect(element.querySelector('.list-header h2 > .lead > app-icon')).toBeNull();
    });
  });

  // #87: the collapsing list header floats over reserved padding; it must never
  // shrink the list's own box and resize the scroller mid-gesture.
  describe('collapsing list header', () => {
    it('publishes the expanded bar height and keeps it while collapsed', () => {
      const fixture = mount({ layout: 'list' });
      const host = fixture.nativeElement as HTMLElement;
      const frame = host.querySelector<HTMLElement>('app-list-frame')!;
      const header = host.querySelector<HTMLElement>('.list-header')!;
      resizeTo(header, 53);
      expect(frame.style.getPropertyValue('--list-bar-h')).toBe('53px');

      // The reservation must not follow the bar down: the scroller's padding is
      // computed from this value, and shrinking it would move every row.
      fixture.componentInstance.collapsed.set(true);
      fixture.detectChanges();
      resizeTo(header, 20);
      expect(frame.style.getPropertyValue('--list-bar-h')).toBe('53px');
      expect(header.classList).toContain('collapsed');
    });

    it('keeps the scroller reservation constant whether or not an error shows (#996)', () => {
      // The scroller always reserves header clearance itself, so an error
      // appearing never hands the reservation to the banner or reflows the pane.
      const withError = mount({
        layout: 'list',
        error: { type: 'about:blank', title: 'Request failed', status: 502 },
      }).nativeElement as HTMLElement;
      expect(withError.querySelector('.rows')!.classList).not.toContain('after-banner');

      const clean = mount({ layout: 'list' }).nativeElement as HTMLElement;
      expect(clean.querySelector('.rows')!.classList).not.toContain('after-banner');
    });
  });

  describe('error banner (#996)', () => {
    const failure = { type: 'about:blank', title: 'Request failed', status: 502 };

    it('routes the error through the shared banner with a friendly message and status', () => {
      const element = mount({ layout: 'list', error: failure }).nativeElement as HTMLElement;
      const banner = element.querySelector('app-error-banner');
      expect(banner).not.toBeNull();
      const text = banner!.querySelector('.text')!.textContent!;
      expect(text).toContain('502');
      expect(text).not.toContain('Request failed'); // the bare fallback never reaches the user
    });

    it('shows an offline message when the server was unreachable', () => {
      const element = mount({
        layout: 'list',
        error: { type: 'about:blank', title: 'Could not reach the server', status: 0 },
      }).nativeElement as HTMLElement;
      const text = element.querySelector('app-error-banner .text')!.textContent!;
      expect(text).toContain('Could not reach the server');
    });

    it('emits retry when the banner action is used', () => {
      const fixture = mount({ layout: 'list', error: failure });
      const retried = jest.fn();
      fixture.componentInstance.retry.subscribe(retried);

      (
        fixture.nativeElement.querySelector('app-error-banner .action') as HTMLButtonElement
      ).click();
      expect(retried).toHaveBeenCalledTimes(1);
    });

    it('emits dismiss when the banner dismiss control is used', () => {
      const fixture = mount({ layout: 'list', error: failure });
      const dismissed = jest.fn();
      fixture.componentInstance.dismiss.subscribe(dismissed);

      (
        fixture.nativeElement.querySelector('app-error-banner .dismiss') as HTMLButtonElement
      ).click();
      expect(dismissed).toHaveBeenCalledTimes(1);
    });

    it('shows no banner when there is no error', () => {
      const element = mount({ layout: 'list', error: null }).nativeElement as HTMLElement;
      expect(element.querySelector('app-error-banner')).toBeNull();
    });
  });

  it('keeps the current rows rendered and marks them reloading while a reload is on the wire', () => {
    const element = mount({ loading: true, items: [entry(1), entry(2)], layout: 'list' })
      .nativeElement as HTMLElement;
    expect(element.querySelector('.skeleton')).toBeNull();
    const rows = element.querySelector('.rows')!;
    expect(rows.classList).toContain('reloading');
    expect(rows.querySelectorAll('app-entry-row').length).toBe(2);
  });

  it('makes the retained rows inert while a reload is on the wire', () => {
    // Without this the stale rows stay clickable: a row click during a view
    // switch opens the PREVIOUS view's entry and marks it read (#254).
    const element = mount({ loading: true, items: [entry(1), entry(2)], layout: 'list' })
      .nativeElement as HTMLElement;
    const rows = element.querySelector('.rows')!;
    expect(rows.hasAttribute('inert')).toBe(true);
    expect(rows.getAttribute('aria-busy')).toBe('true');
  });

  it('dims the rows and makes them inert while a mutation is on the wire', () => {
    const element = mount({ mutating: true, items: [entry(1), entry(2)], layout: 'list' })
      .nativeElement as HTMLElement;
    const rows = element.querySelector('.rows')!;
    expect(rows.classList).toContain('reloading');
    expect(rows.hasAttribute('inert')).toBe(true);
    expect(rows.getAttribute('aria-busy')).toBe('true');
  });

  it('drops the inert guard once the rows are current', () => {
    const element = mount({ loading: false, items: [entry(1)], layout: 'list' })
      .nativeElement as HTMLElement;
    const rows = element.querySelector('.rows')!;
    expect(rows.hasAttribute('inert')).toBe(false);
  });

  describe('a search that is loading (#3076)', () => {
    const searching = {
      loading: true,
      items: [entry(1), entry(2)],
      layout: 'list',
      selection: { kind: 'search', unread: false, term: 'punk' } satisfies Selection,
    };

    it('shows placeholders instead of the rows of the list it replaces', () => {
      const element = mount(searching).nativeElement as HTMLElement;
      expect(element.querySelectorAll('.skeleton').length).toBe(5);
      expect(element.querySelector('app-entry-row')).toBeNull();
    });

    it('raises the loading overlay', () => {
      expect(overlay(mount(searching))).not.toBeNull();
    });

    it('shows its rows again, without the overlay, once it has loaded', () => {
      const fixture = mount({ ...searching, loading: false });
      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('.skeleton')).toBeNull();
      expect(element.querySelector('app-entry-row')).not.toBeNull();
      expect(overlay(fixture)).toBeNull();
    });

    describe('while the reader edits the term of the search shown', () => {
      const editing = { ...searching, editingSearch: true };

      it('keeps the rows, undimmed and clickable', () => {
        const element = mount(editing).nativeElement as HTMLElement;
        const rows = element.querySelector('.rows')!;
        expect(element.querySelector('.skeleton')).toBeNull();
        expect(rows.classList).not.toContain('reloading');
        expect(rows.hasAttribute('inert')).toBe(false);
        expect(rows.getAttribute('aria-busy')).toBe('true');
      });

      it('raises no loading overlay', () => {
        expect(overlay(mount(editing))).toBeNull();
      });

      it('still shows placeholders while it has no rows yet', () => {
        const element = mount({ ...editing, items: [] }).nativeElement as HTMLElement;
        expect(element.querySelectorAll('.skeleton').length).toBe(5);
      });
    });

    it('leaves the rows of a search a mutation changes in place undimmed and clickable', () => {
      const element = mount({ ...searching, loading: false, mutating: true })
        .nativeElement as HTMLElement;
      const rows = element.querySelector('.rows')!;
      expect(rows.classList).not.toContain('reloading');
      expect(rows.hasAttribute('inert')).toBe(false);
    });

    it('raises the loading overlay for a reload outside a search on the switch itself (#2956)', () => {
      const fixture = mount({ loading: true, items: [entry(1), entry(2)], layout: 'list' });
      expect(overlay(fixture)).not.toBeNull();
    });
  });

  describe('a per-selection command on the wire (#1718)', () => {
    const search: Selection = { kind: 'search', unread: false, term: 'punk' };

    function busyList(entries: EntryDto[]): ComponentFixture<EntryListComponent> {
      return mount({ busy: true, items: entries, layout: 'list', selection: search });
    }

    it('raises the wait overlay, the search selection included', () => {
      expect(overlay(busyList([entry(1)]))).not.toBeNull();
    });

    it('raises the wait overlay over an empty result list too', () => {
      expect(overlay(busyList([]))).not.toBeNull();
    });

    it('lowers the overlay once the command has answered', () => {
      const fixture = busyList([entry(1)]);

      fixture.componentRef.setInput('busy', false);
      fixture.detectChanges();

      expect(overlay(fixture)).toBeNull();
    });

    it('leaves the rows undimmed and clickable: they are current, not stale', () => {
      const rows = (busyList([entry(1)]).nativeElement as HTMLElement).querySelector('.rows')!;

      expect(rows.classList).not.toContain('reloading');
      expect(rows.hasAttribute('inert')).toBe(false);
    });
  });

  it('shows skeletons while loading and an empty state when empty', () => {
    expect(
      (mount({ loading: true, items: [] }).nativeElement as HTMLElement).querySelector('.skeleton'),
    ).not.toBeNull();
    expect(
      (mount({ loading: false, items: [] }).nativeElement as HTMLElement).querySelector('.empty'),
    ).not.toBeNull();
  });

  it("puts a magazine's loading placeholders in the column its cards land in (#2329)", () => {
    const loading = (layout: string) =>
      (mount({ loading: true, items: [], layout }).nativeElement as HTMLElement).querySelector(
        '.skeleton',
      )?.parentElement?.classList;

    expect(loading('magazine')).toContain('magazine');
    expect(loading('list')).not.toContain('magazine');
  });

  it('shows the search empty state with the term, and no catalog link', () => {
    const element = mount({
      loading: false,
      items: [],
      selection: { kind: 'search', unread: false, term: 'angular' },
    }).nativeElement as HTMLElement;
    const empty = element.querySelector('.empty')!;
    expect(empty.textContent).toContain('Nothing matches "angular".');
    expect(empty.textContent).not.toContain('Nothing here yet.');
    expect(empty.querySelector('a')).toBeNull();
  });

  describe('the combined saved-search list empty state (#769)', () => {
    it('says there are no saved searches yet when the account keeps none', () => {
      const element = mount({
        loading: false,
        items: [],
        selection: { kind: 'saved-searches', unread: false },
        savedSearchCount: 0,
      }).nativeElement as HTMLElement;

      expect(element.querySelector('.empty')!.textContent).toContain('No saved searches yet');
    });

    it('says the list is empty when saved searches exist but match nothing', () => {
      const element = mount({
        loading: false,
        items: [],
        selection: { kind: 'saved-searches', unread: false },
        savedSearchCount: 2,
      }).nativeElement as HTMLElement;

      expect(element.querySelector('.empty')!.textContent).not.toContain('No saved searches yet');
    });
  });

  it(
    'derives highlighting terms from a trailing-space term without a trailing empty ' +
      "entry (#408 follow-up: the trailing space is the server's whole-word signal, " +
      'not a word of its own)',
    () => {
      const fixture = mount({
        selection: { kind: 'search', unread: false, term: 'punk ' },
      });
      expect(fixture.componentInstance.searchTerms()).toEqual(['punk']);
    },
  );

  // #432: Meilisearch tolerates typos, so the literal typed term may appear
  // nowhere in a row that legitimately matched — rows must mark what the
  // engine matched, not only what was typed.
  describe('searchTerms prefers matchedWords (#432)', () => {
    it('marks the words the engine matched when the page carries them', () => {
      const fixture = mount({
        selection: { kind: 'search', unread: false, term: 'recieve' },
        matchedWords: ['receive'],
      });
      expect(fixture.componentInstance.searchTerms()).toEqual(['receive']);
    });

    it(
      'falls back to the terms split from the selection when the page carries none — ' +
        "exactly as before this feature, which is the database LIKE fallback's normal answer",
      () => {
        const fixture = mount({
          selection: { kind: 'search', unread: false, term: 'punk rock' },
          matchedWords: [],
        });
        expect(fixture.componentInstance.searchTerms()).toEqual(['punk', 'rock']);
      },
    );

    it('defaults to the selection terms when matchedWords is not bound at all', () => {
      const fixture = mount({
        selection: { kind: 'search', unread: false, term: 'punk' },
      });
      expect(fixture.componentInstance.searchTerms()).toEqual(['punk']);
    });
  });

  describe('whole-word search badge (#408 follow-up)', () => {
    it('renders the badge for a whole-word (trailing-space) search selection', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk ' },
      }).nativeElement as HTMLElement;
      const badge = element.querySelector('.whole-word-badge');
      expect(badge).not.toBeNull();
      expect(badge!.textContent).toContain('Whole words');
    });

    it('does not render the badge for a substring search selection', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk' },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.whole-word-badge')).toBeNull();
    });

    it('does not render the badge for a non-search selection', () => {
      const element = mount({
        selection: { kind: 'all', unread: true },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.whole-word-badge')).toBeNull();
    });

    // Round 2: aria-describedby only speaks on focus, so a screen-reader
    // user navigating by headings never heard it. The mode is now part of
    // the heading's own accessible name via a visually-hidden phrase.
    it('announces the mode as part of the heading, not only via focus', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk ' },
      }).nativeElement as HTMLElement;
      const heading = element.querySelector('.list-header h2')!;
      expect(heading.querySelector('.sr-only')!.textContent).toContain('Whole words');
    });

    it('marks the visible badge aria-hidden so it is not announced a second time', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk ' },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.whole-word-badge')!.getAttribute('aria-hidden')).toBe('true');
    });

    it('puts no whole-word phrase in the heading for a substring search', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'punk' },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.list-header h2 .sr-only')).toBeNull();
    });
  });

  describe('phrase search badge (#702)', () => {
    it('renders the phrase badge for a quoted search selection', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: '"climate change"' },
      }).nativeElement as HTMLElement;
      const badge = element.querySelector('.phrase-badge');
      expect(badge).not.toBeNull();
      expect(badge!.textContent).toContain('Phrase');
      expect(badge!.getAttribute('aria-hidden')).toBe('true');
      expect(element.querySelector('.list-header h2 .sr-only')!.textContent).toContain('Phrase');
    });

    it('renders no phrase badge for an unquoted search', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: 'climate change' },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.phrase-badge')).toBeNull();
    });

    it('shows only the phrase badge when a phrase also carries a trailing space', () => {
      const element = mount({
        selection: { kind: 'search', unread: false, term: '"climate change" ' },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.phrase-badge')).not.toBeNull();
      expect(element.querySelector('.whole-word-badge')).toBeNull();
    });
  });

  it('hides the whole-word-mode trailing space from the empty-state message (#408 follow-up)', () => {
    const element = mount({
      loading: false,
      items: [],
      selection: { kind: 'search', unread: false, term: 'punk ' },
    }).nativeElement as HTMLElement;
    const empty = element.querySelector('.empty')!;
    expect(empty.textContent).toContain('Nothing matches "punk".');
    expect(empty.textContent).not.toContain('punk "');
  });

  it('keeps the existing empty state and its catalog link for a non-search selection', () => {
    const element = mount({
      loading: false,
      items: [],
      selection: { kind: 'all', unread: false },
    }).nativeElement as HTMLElement;
    const empty = element.querySelector('.empty')!;
    expect(empty.textContent).toContain('Nothing here yet.');
    expect(empty.querySelector('a')).not.toBeNull();
  });

  describe('the suggested-feeds link in the empty state', () => {
    const emptyAll = {
      loading: false,
      items: [],
      selection: { kind: 'all', unread: true } satisfies Selection,
    };

    beforeEach(() => {
      subscriptionsStore.resolved.set(true);
      catalog.knownEmpty.set(false);
    });

    it('leaves it out once the catalog is known to offer nothing', () => {
      subscribedTo(0);
      catalog.knownEmpty.set(true);
      const element = mount(emptyAll).nativeElement as HTMLElement;

      expect(element.querySelector('.empty a')).toBeNull();
    });

    it('keeps it while the catalog is unknown, as after a failed account load', () => {
      subscribedTo(2);
      const element = mount(emptyAll).nativeElement as HTMLElement;

      expect(element.querySelector('.empty a')).not.toBeNull();
    });

    it('offers the catalog to an account with only a few subscriptions', () => {
      subscribedTo(4);
      const element = mount(emptyAll).nativeElement as HTMLElement;

      expect(element.querySelector('.empty a')).not.toBeNull();
    });

    it('leaves it out once the account follows five or more feeds', () => {
      subscribedTo(5);
      const element = mount(emptyAll).nativeElement as HTMLElement;

      expect(element.querySelector('.empty a')).toBeNull();
    });

    it('leaves it out until the subscriptions have loaded', () => {
      subscriptionsStore.resolved.set(false);
      subscribedTo(0);
      const element = mount(emptyAll).nativeElement as HTMLElement;

      expect(element.querySelector('.empty a')).toBeNull();
    });
  });

  describe('the caught-up illustration (#1198)', () => {
    it('sits in the empty state of an unread selection', () => {
      const element = mount({
        loading: false,
        items: [],
        selection: { kind: 'all', unread: true },
      }).nativeElement as HTMLElement;
      const empty = element.querySelector('.empty')!;

      expect(empty.textContent).toContain("You're all caught up.");
      expect(empty.querySelector('app-caught-up-illustration')).not.toBeNull();
    });

    it('stays out of the "Nothing here yet." state', () => {
      const element = mount({
        loading: false,
        items: [],
        selection: { kind: 'all', unread: false },
      }).nativeElement as HTMLElement;

      expect(element.querySelector('app-caught-up-illustration')).toBeNull();
    });

    it('stays out of an unread search that matches nothing', () => {
      const element = mount({
        loading: false,
        items: [],
        selection: { kind: 'search', unread: true, term: 'angular' },
      }).nativeElement as HTMLElement;

      expect(element.querySelector('app-caught-up-illustration')).toBeNull();
    });
  });

  it('emits loadMore from the fallback button and markAllRead', () => {
    const fixture = mount({ hasMore: true });
    let more = 0,
      mar = 0;
    fixture.componentInstance.loadMore.subscribe(() => more++);
    fixture.componentInstance.markAllRead.subscribe(() => mar++);
    const element = fixture.nativeElement as HTMLElement;
    (element.querySelector('.load-more') as HTMLButtonElement).click();
    (element.querySelector('.mark-all') as HTMLButtonElement).click();
    expect([more, mar]).toEqual([1, 1]);
  });

  it.each(['list', 'magazine'])('offers to load more below an empty %s (#3283)', (layout) => {
    const fixture = mount({ items: [], hasMore: true, layout });
    const loads = jest.fn();
    fixture.componentInstance.loadMore.subscribe(loads);
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('app-list-empty-state')).not.toBeNull();
    element.querySelector<HTMLButtonElement>('app-list-empty-state ~ .foot .load-more')!.click();
    expect(loads).toHaveBeenCalledTimes(1);

    fixture.componentRef.setInput('hasMore', false);
    fixture.detectChanges();
    expect(element.querySelector('.load-more')).toBeNull();
  });

  describe('offline (#2830)', () => {
    const OFFLINE_COPY = "This list isn't available offline.";

    it('greys out Load more while offline and brings it back online', () => {
      const fixture = mount({ hasMore: true });
      const element = fixture.nativeElement as HTMLElement;
      connectivity.offline.set(true);
      fixture.detectChanges();
      expect(element.querySelector<HTMLButtonElement>('.load-more')?.disabled).toBe(true);

      connectivity.offline.set(false);
      fixture.detectChanges();
      expect(element.querySelector<HTMLButtonElement>('.load-more')?.disabled).toBe(false);
    });

    it('does not page when the sentinel comes into view offline', () => {
      installMockIntersectionObserver();
      try {
        const fixture = mount({ hasMore: true });
        const loads = jest.fn();
        fixture.componentInstance.loadMore.subscribe(loads);
        const foot = (fixture.nativeElement as HTMLElement).querySelector('.foot')!;
        connectivity.offline.set(true);
        fixture.detectChanges();
        MockIntersectionObserver.report(foot, 1);
        expect(loads).not.toHaveBeenCalled();

        connectivity.offline.set(false);
        MockIntersectionObserver.report(foot, 1);
        expect(loads).toHaveBeenCalledTimes(1);
      } finally {
        restoreIntersectionObserver();
      }
    });

    it('keeps loaded rows when the app goes offline', () => {
      const fixture = mount({ items: [entry(1), entry(2)] });
      connectivity.offline.set(true);
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelectorAll('.row-slot')).toHaveLength(2);
      expect(element.textContent).not.toContain(OFFLINE_COPY);
    });

    it('says the list is not available offline when no rows are loaded', () => {
      const fixture = mount({ items: [] });
      connectivity.offline.set(true);
      fixture.detectChanges();
      expect((fixture.nativeElement as HTMLElement).textContent).toContain(OFFLINE_COPY);
    });
  });

  it('keeps the sentinel foot inside the scroll container', () => {
    const element = mount({ hasMore: true }).nativeElement as HTMLElement;
    // The observer root is .rows, so the sentinel must be a descendant of it.
    expect(element.querySelector('.rows .load-more')).not.toBeNull();
  });

  // #91: on a slow backend a fixed 300px lead means scrolling into the spinner.
  // The lead scales with the scroller so it is the same number of screens
  // whatever the window height.
  it('observes the sentinel a viewport-scaled distance ahead', () => {
    const seen: IntersectionObserverInit[] = [];
    const real = globalThis.IntersectionObserver;
    globalThis.IntersectionObserver = class {
      constructor(_callback: IntersectionObserverCallback, init?: IntersectionObserverInit) {
        seen.push(init ?? {});
      }
      readonly observe = jest.fn();
      readonly unobserve = jest.fn();
      readonly disconnect = jest.fn();
      takeRecords(): [] {
        return [];
      }
    } as unknown as typeof IntersectionObserver;

    try {
      // No sentinel yet, so no observer — this lets us fake the scroller's
      // height (jsdom lays nothing out) before the one we care about is made.
      const fixture = mount({ hasMore: false });
      const rows = (fixture.nativeElement as HTMLElement).querySelector('.rows')!;
      Object.defineProperty(rows, 'clientHeight', { value: 900, configurable: true });

      fixture.componentRef.setInput('hasMore', true);
      fixture.detectChanges();

      expect(seen.at(-1)).toMatchObject({ root: rows, rootMargin: prefetchMargin(900) });
      expect(seen.at(-1)!.rootMargin).not.toBe('300px');
    } finally {
      globalThis.IntersectionObserver = real;
    }
  });

  it('pauses every video in the list when an entry opens', () => {
    const pause = jest
      .spyOn(HTMLMediaElement.prototype, 'pause')
      .mockImplementation(() => undefined);
    try {
      const fixture = mount();
      const element = fixture.nativeElement as HTMLElement;
      element.querySelector('.rows')!.append(document.createElement('video'));
      fixture.detectChanges();
      expect(pause).not.toHaveBeenCalled();

      fixture.componentRef.setInput('openEntryId', 2);
      fixture.detectChanges();

      expect(pause).toHaveBeenCalledTimes(1);
    } finally {
      pause.mockRestore();
    }
  });

  it('suspends list autoplay while an entry is open and resumes it once closed', () => {
    const fixture = mount();
    const coordinator = fixture.debugElement.injector.get(ListAutoplayCoordinator);
    const suspend = jest.spyOn(coordinator, 'suspend');
    const resume = jest.spyOn(coordinator, 'resume');

    fixture.componentRef.setInput('openEntryId', 2);
    fixture.detectChanges();
    expect(suspend).toHaveBeenCalledTimes(1);

    fixture.componentRef.setInput('openEntryId', null);
    fixture.detectChanges();
    expect(resume).toHaveBeenCalledTimes(1);
  });

  it('hands every tap in the list to autoplay, even one a row stops', () => {
    const fixture = mount();
    const coordinator = fixture.debugElement.injector.get(ListAutoplayCoordinator);
    const tapped = jest.spyOn(coordinator, 'tapped');
    const stopping = document.createElement('button');
    stopping.addEventListener('click', (event) => event.stopPropagation());
    (fixture.nativeElement as HTMLElement).append(stopping);

    stopping.click();

    expect(tapped).toHaveBeenCalledTimes(1);
  });

  it('hides mark-all-read when not applicable', () => {
    const element = mount({ canMarkAllRead: false }).nativeElement as HTMLElement;
    expect(element.querySelector('.mark-all')).toBeNull();
  });

  describe('unread filter switch', () => {
    it('fills the circle and marks the switch on while filtered to unread', () => {
      const element = mount({ selection: { kind: 'all', unread: true } })
        .nativeElement as HTMLElement;
      const sw = element.querySelector('.unread-switch')!;
      expect(sw.getAttribute('aria-checked')).toBe('true');
      const icon = sw.querySelector('app-icon')!;
      expect(icon.textContent?.trim()).toBe('circle');
      expect(icon.classList.contains('filled')).toBe(true);
      expect(sw.querySelector('.txt')?.textContent?.trim()).toBe('only unread');
    });

    it('empties the circle and marks the switch off while showing all', () => {
      const element = mount({ selection: { kind: 'all', unread: false } })
        .nativeElement as HTMLElement;
      const sw = element.querySelector('.unread-switch')!;
      expect(sw.getAttribute('aria-checked')).toBe('false');
      const icon = sw.querySelector('app-icon')!;
      expect(icon.textContent?.trim()).toBe('circle');
      expect(icon.classList.contains('filled')).toBe(false);
      expect(sw.querySelector('.txt')?.textContent?.trim()).toBe('All posts');
    });

    it('shows the switch for every browsable list and a search, not the state views', () => {
      const browsable: readonly Selection[] = [
        { kind: 'all', unread: true },
        { kind: 'tag', id: 1, unread: true },
        { kind: 'subscription', id: 1, unread: true },
        { kind: 'for-you', unread: true },
        { kind: 'search', unread: true, term: 'x' },
      ];
      for (const selection of browsable) {
        const element = mount({ selection }).nativeElement as HTMLElement;
        expect(element.querySelector('.unread-switch')).not.toBeNull();
      }
      for (const kind of ['favorites', 'kept', 'viewed'] as const) {
        const element = mount({
          selection: { kind },
          canMarkAllRead: false,
        }).nativeElement as HTMLElement;
        expect(element.querySelector('.unread-switch')).toBeNull();
      }
    });

    it('shows the switch for an individual saved-search result', () => {
      const element = mount({
        selection: { kind: 'saved-search', id: 7, unread: false },
      }).nativeElement as HTMLElement;

      expect(element.querySelector('.unread-switch')).not.toBeNull();
    });

    it('asks for the opposite state when clicked', () => {
      for (const unread of [true, false]) {
        const fixture = mount({ selection: { kind: 'all', unread } });
        const asked: boolean[] = [];
        fixture.componentInstance.unreadOnlyChange.subscribe((value) => asked.push(value));

        (fixture.nativeElement.querySelector('.unread-switch') as HTMLButtonElement).click();

        expect(asked).toEqual([!unread]);
      }
    });
  });

  describe('list order toggle', () => {
    const toggle = (fixture: ComponentFixture<EntryListComponent>) =>
      fixture.nativeElement.querySelector('.list-order') as HTMLButtonElement;

    it('shows newest first and asks for oldest first', () => {
      const fixture = mount({ selection: { kind: 'tag', id: 3, unread: false } });
      const asked: ListOrder[] = [];
      fixture.componentInstance.orderChange.subscribe((order) => asked.push(order));

      expect(toggle(fixture).querySelector('.txt')?.textContent?.trim()).toBe('Newest first');
      expect(toggle(fixture).querySelector('app-icon')?.textContent?.trim()).toBe('arrow_downward');
      toggle(fixture).click();

      expect(asked).toEqual(['oldest']);
    });

    it('shows oldest first and asks for newest first', () => {
      const fixture = mount({ selection: { kind: 'tag', id: 3, unread: false, order: 'oldest' } });
      const asked: ListOrder[] = [];
      fixture.componentInstance.orderChange.subscribe((order) => asked.push(order));

      expect(toggle(fixture).querySelector('.txt')?.textContent?.trim()).toBe('Oldest first');
      expect(toggle(fixture).querySelector('app-icon')?.textContent?.trim()).toBe('arrow_upward');
      expect(toggle(fixture).getAttribute('aria-label')).toBe(
        'Oldest first, switch to newest first',
      );
      toggle(fixture).click();

      expect(asked).toEqual(['newest']);
    });

    it('offers the toggle on every list but for you', () => {
      const ordered: readonly Selection[] = [
        { kind: 'all', unread: false },
        { kind: 'tag', id: 1, unread: false },
        { kind: 'subscription', id: 1, unread: false },
        { kind: 'favorites' },
        { kind: 'kept' },
        { kind: 'viewed' },
        { kind: 'saved-searches', unread: false },
        { kind: 'saved-search', id: 1, unread: false },
        { kind: 'search', unread: false, term: 'x' },
      ];
      for (const selection of ordered) {
        const fixture = mount({
          selection,
          canMarkAllRead: false,
        });
        expect(toggle(fixture)).not.toBeNull();
      }
      const forYou = mount({ selection: { kind: 'for-you', unread: false } });
      expect(toggle(forYou)).toBeNull();
    });

    it('sits directly before the unread switch', () => {
      const fixture = mount({ selection: { kind: 'all', unread: false } });
      expect(toggle(fixture).nextElementSibling?.classList.contains('unread-switch')).toBe(true);
    });
  });

  it('emits refresh when the scoped refresh button is clicked', () => {
    const fixture = mount();
    let hits = 0;
    fixture.componentInstance.refresh.subscribe(() => hits++);
    (fixture.nativeElement.querySelector('.refresh') as HTMLButtonElement).click();
    expect(hits).toBe(1);
  });

  it('disables the refresh button while a run is in progress', () => {
    const fixture = mount({ refreshing: true });
    expect((fixture.nativeElement.querySelector('.refresh') as HTMLButtonElement).disabled).toBe(
      true,
    );
  });

  it('hides the scoped refresh button in the cross-feed saved views', () => {
    for (const kind of ['favorites', 'kept'] as const) {
      const element = mount({
        selection: { kind },
        canMarkAllRead: false,
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.refresh')).toBeNull();
    }
  });

  it('renders no saved-search button of its own — it is a shell headerActions command', () => {
    const element = mount({
      selection: { kind: 'search', unread: false, term: 'climate' },
    }).nativeElement as HTMLElement;
    expect(element.querySelector('button.save-search')).toBeNull();
  });

  // #105: the gesture had no coverage at all, which is how a threshold that
  // needed ~400px of finger travel shipped. Drive the real listeners on the
  // scroller rather than the handler methods — the wiring is half the feature.
  describe('pull-to-refresh (mobile)', () => {
    it('refreshes on a pull a thumb can actually make', () => {
      const fixture = mount();
      let hits = 0;
      fixture.componentInstance.refresh.subscribe(() => hits++);
      pullBy(fixture, 140);
      expect(hits).toBe(1);
    });

    it('does not refresh on a short pull', () => {
      const fixture = mount();
      let hits = 0;
      fixture.componentInstance.refresh.subscribe(() => hits++);
      pullBy(fixture, 40);
      expect(hits).toBe(0);
    });

    it('shows the indicator, armed only once the pull is far enough', () => {
      const fixture = mount();
      pullBy(fixture, 40, false);
      const chip = (fixture.nativeElement as HTMLElement).querySelector('.pull-indicator .pill');
      expect(chip).not.toBeNull(); // visible feedback from the first pixels
      expect(chip!.classList).not.toContain('is-pressed');

      pullBy(fixture, 140, false);
      expect(
        (fixture.nativeElement as HTMLElement).querySelector('.pull-indicator .pill')!.classList,
      ).toContain('is-pressed');
    });

    it('ignores the gesture in the cross-feed saved views', () => {
      const fixture = mount({ selection: { kind: 'favorites' } });
      let hits = 0;
      fixture.componentInstance.refresh.subscribe(() => hits++);
      pullBy(fixture, 140);
      expect(hits).toBe(0);
    });

    it('ignores the gesture offline (#2830)', () => {
      const fixture = mount();
      connectivity.offline.set(true);
      let hits = 0;
      fixture.componentInstance.refresh.subscribe(() => hits++);
      pullBy(fixture, 140);
      expect(hits).toBe(0);
    });

    it('shows the spinner but no label during the pull (the label is for the running refresh)', () => {
      const fixture = mount();
      pullBy(fixture, 140, false);
      const chip = (fixture.nativeElement as HTMLElement).querySelector('.pull-indicator')!;
      expect(chip).not.toBeNull();
      expect(chip.querySelector('.label')).toBeNull();
    });
  });

  it('labels the refresh button with a refresh icon and text', () => {
    const element = mount().nativeElement as HTMLElement;
    const button = element.querySelector('.refresh') as HTMLButtonElement;
    expect(button.querySelector('app-icon[name="refresh"]')).not.toBeNull();
    expect(button.querySelector('.txt')).not.toBeNull();
  });

  it('shows a last-refreshed hint for a single-feed selection', () => {
    const element = mount({
      selection: { kind: 'subscription', id: 7, unread: true },
      lastRefreshed: '2026-07-25T08:00:00Z',
    }).nativeElement as HTMLElement;
    expect(element.querySelector('.last-refreshed')).not.toBeNull();
  });

  it('shows a last-refreshed hint for the for-you list', () => {
    const element = mount({
      selection: { kind: 'for-you', unread: false },
      lastRefreshed: '2026-08-08T09:00:00Z',
    }).nativeElement as HTMLElement;
    expect(element.querySelector('.last-refreshed')).not.toBeNull();
  });

  it('shows no last-refreshed hint for all/tag or a never-fetched feed', () => {
    expect(
      (
        mount({
          selection: { kind: 'all', unread: true },
          lastRefreshed: '2026-07-25T08:00:00Z',
        }).nativeElement as HTMLElement
      ).querySelector('.last-refreshed'),
    ).toBeNull();
    expect(
      (
        mount({ selection: { kind: 'subscription', id: 7, unread: true }, lastRefreshed: null })
          .nativeElement as HTMLElement
      ).querySelector('.last-refreshed'),
    ).toBeNull();
  });

  describe("a single feed's language", () => {
    const feedLanguage = (over: Record<string, unknown>) =>
      (mount(over).nativeElement as HTMLElement).querySelector('app-list-header .feed-language');

    for (const layout of ['list', 'magazine'] as const) {
      it(`is named in the header in the ${layout} layout`, () => {
        const shown = feedLanguage({
          layout,
          selection: { kind: 'subscription', id: 7, unread: true },
          lastRefreshed: '2026-07-25T08:00:00Z',
          titleLanguage: 'de',
        });
        expect(shown?.textContent?.trim()).toBe('German');
      });
    }

    it('is named even before the first fetch', () => {
      const shown = feedLanguage({
        selection: { kind: 'subscription', id: 7, unread: true },
        lastRefreshed: null,
        titleLanguage: 'fr',
      });
      expect(shown?.textContent?.trim()).toBe('French');
    });

    it('is translated with the UI', () => {
      const fixture = mount({
        selection: { kind: 'subscription', id: 7, unread: true },
        titleLanguage: 'es',
      });
      TestBed.inject(TranslocoService).setActiveLang('de');
      fixture.detectChanges();
      expect(
        (fixture.nativeElement as HTMLElement).querySelector('.feed-language')?.textContent?.trim(),
      ).toBe('Spanisch');
    });

    it('is hidden for a feed without one', () => {
      expect(
        feedLanguage({
          selection: { kind: 'subscription', id: 7, unread: true },
          titleLanguage: null,
        }),
      ).toBeNull();
    });

    it('is hidden outside a single-feed selection', () => {
      expect(
        feedLanguage({ selection: { kind: 'all', unread: true }, titleLanguage: 'de' }),
      ).toBeNull();
    });
  });

  it('shows a next-refresh hint beside the last-refreshed one for a single feed', () => {
    const element = mount({
      selection: { kind: 'subscription', id: 7, unread: true },
      lastRefreshed: '2026-07-25T08:00:00Z',
      nextRefresh: '2099-07-25T09:00:00Z',
    }).nativeElement as HTMLElement;
    expect(element.querySelector('.next-refresh')).not.toBeNull();
  });

  it('shows no next-refresh hint for the for-you list or a gone feed', () => {
    expect(
      (
        mount({
          selection: { kind: 'for-you', unread: false },
          lastRefreshed: '2026-08-08T09:00:00Z',
          nextRefresh: null,
        }).nativeElement as HTMLElement
      ).querySelector('.next-refresh'),
    ).toBeNull();
    expect(
      (
        mount({
          selection: { kind: 'subscription', id: 7, unread: true },
          lastRefreshed: '2026-07-25T08:00:00Z',
          nextRefresh: null,
        }).nativeElement as HTMLElement
      ).querySelector('.next-refresh'),
    ).toBeNull();
  });

  it('renders planned magazine blocks when layout is magazine', () => {
    // The grouped run must not sit at the very start — the planner leads with
    // featured blocks, never a group. Lead with distinct sources so the
    // collapse-enable gate (>= MIN_VIEW_SOURCES active within 24h) is on, and
    // keep the run >= RUN_MIN so it collapses.
    const lead = [1, 2, 3, 4, 5, 6].map((id) =>
      entry(id, { subscriptionId: id, source: `lead${id}` }),
    );
    const run = [11, 12, 13, 14, 15, 16, 17, 18].map((id) =>
      entry(id, { subscriptionId: 99, source: 'Burst' }),
    );
    const tail = [21, 22, 23, 24, 25, 26, 27].map((id) =>
      entry(id, { subscriptionId: id, source: `tail${id}` }),
    );
    const element = mount({
      layout: 'magazine',
      items: [...lead, ...run, ...tail],
    }).nativeElement as HTMLElement;
    expect(element.querySelector('app-source-group')).not.toBeNull();
    expect(element.querySelector('.rows.magazine')).not.toBeNull();
  });

  it('takes a leaving row out of its source group, so a deleted post leaves the widget (#1972)', () => {
    const lead = [1, 2, 3, 4, 5, 6].map((id) =>
      entry(id, { subscriptionId: id, source: `lead${id}` }),
    );
    const run = [11, 12, 13, 14, 15, 16, 17, 18].map((id) =>
      entry(id, { subscriptionId: 99, source: 'Burst' }),
    );
    const tail = [21, 22, 23, 24, 25, 26, 27].map((id) =>
      entry(id, { subscriptionId: id, source: `tail${id}` }),
    );
    const fixture = mount({
      layout: 'magazine',
      items: [...lead, ...run, ...tail],
      leavingIds: new Set([15]),
    });

    const group = fixture.debugElement.query(By.directive(SourceGroupComponent))
      .componentInstance as SourceGroupComponent;
    const groupIds = group.entries().map(({ id }) => id);

    expect(groupIds).toContain(14);
    expect(groupIds).not.toContain(15);
  });

  describe('the gap a leaving row closes (#2948)', () => {
    beforeEach(() => {
      Element.prototype.animate = jest.fn();
    });

    afterEach(() => {
      delete (Element.prototype as Partial<Element>).animate;
    });

    it.each(['list', 'magazine'])('collapses a %s slot once its fade has ended', (layout) => {
      const fixture = mount({
        layout,
        items: [entry(1), entry(2)],
        leavingIds: new Set([1]),
      });
      const slot = (fixture.nativeElement as HTMLElement).querySelector('.row-slot.leaving')!;
      const event = new Event('animationend', { bubbles: true });
      Object.defineProperty(event, 'animationName', { value: '_ngcontent-ng-c1_row-leave' });

      slot.dispatchEvent(event);

      expect(slot.classList).toContain('collapsed');
    });
  });

  describe('the offer to undo a hide (#3192)', () => {
    const offered = (layout: string, expired: boolean, ids = [1, 2]) =>
      mount({
        layout,
        items: ids.map((id) => entry(id)),
        leavingIds: new Set([1]),
        undoOffers: new Map([[1, { undo: jest.fn(), expired }]]),
      }).nativeElement as HTMLElement;
    const placeholderSlot = (element: HTMLElement) =>
      element.querySelector('app-hidden-story-placeholder')?.closest('.row-slot') ?? null;

    it.each(['list', 'magazine'])('stands before the leaving row in the %s layout', (layout) => {
      const slot = placeholderSlot(offered(layout, false))!;

      expect(slot.classList).not.toContain('leaving');
      expect(slot.nextElementSibling!.classList).toContain('leaving');
    });

    it.each(['list', 'magazine'])('leaves as a row does once expired (%s)', (layout) => {
      expect(placeholderSlot(offered(layout, true))!.classList).toContain('leaving');
    });

    it.each(['list', 'magazine'])('keeps the %s up for its last row until it expires', (layout) => {
      const open = offered(layout, false, [1]);
      expect(placeholderSlot(open)).not.toBeNull();
      expect(open.querySelector('app-list-empty-state')).toBeNull();
    });

    it('gives way to the empty state once the last row expired', () => {
      expect(offered('list', true, [1]).querySelector('app-list-empty-state')).not.toBeNull();
    });
  });

  it('renders flat rows when layout is list', () => {
    const element = mount({ layout: 'list' }).nativeElement as HTMLElement;
    expect(element.querySelectorAll('app-entry-row').length).toBe(2);
    expect(element.querySelector('app-source-group')).toBeNull();
  });

  describe('airy style (#723)', () => {
    it('draws the magazine boxed by default', () => {
      const fixture = mount({ layout: 'magazine' });
      const rows = fixture.debugElement.query(By.css('.rows.magazine'));

      expect(rows.nativeElement.classList).not.toContain('airy');
    });

    it('marks the magazine airy when the account chose it', () => {
      const fixture = mount({ layout: 'magazine' });
      TestBed.inject(MagazineStyleService).set('airy');
      fixture.detectChanges();

      const rows = fixture.debugElement.query(By.css('.rows.magazine'));
      expect(rows.nativeElement.classList).toContain('airy');
    });
  });

  describe('a search follows the selected layout (#1747)', () => {
    it('renders magazine blocks for a search selection under the magazine layout', () => {
      const element = mount({
        layout: 'magazine',
        selection: { kind: 'search', unread: false, term: 'fox' },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.rows.magazine')).not.toBeNull();
      expect(element.querySelectorAll('app-entry-row').length).toBe(0);
    });

    it('renders rows for a search selection under the list layout', () => {
      const element = mount({
        layout: 'list',
        selection: { kind: 'search', unread: false, term: 'fox' },
      }).nativeElement as HTMLElement;
      expect(element.querySelectorAll('app-entry-row').length).toBe(2);
      expect(element.querySelector('.rows.magazine')).toBeNull();
    });

    it('still renders magazine blocks for a non-search selection under the magazine layout', () => {
      const element = mount({
        layout: 'magazine',
        selection: { kind: 'all', unread: true },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('.rows.magazine')).not.toBeNull();
    });
  });

  describe('search result live region (#408)', () => {
    it('announces the loaded count for a search selection', () => {
      const element = mount({
        items: [entry(1), entry(2), entry(3)],
        selection: { kind: 'search', unread: false, term: 'fox' },
      }).nativeElement as HTMLElement;
      const region = element.querySelector('[aria-live="polite"]');
      expect(region).not.toBeNull();
      expect(region!.textContent).toContain('3 results');
    });

    it('renders no live region for a non-search selection', () => {
      const element = mount({
        selection: { kind: 'all', unread: true },
      }).nativeElement as HTMLElement;
      expect(element.querySelector('[aria-live="polite"]')).toBeNull();
    });
  });

  it('does not collapse the list header by default', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('.list-header')!.classList).not.toContain('collapsed');
  });

  it('collapses the list header when the collapsed state is set (scrolled down on mobile)', () => {
    const fixture = mount();
    fixture.componentInstance.collapsed.set(true);
    fixture.detectChanges();
    expect(
      (fixture.nativeElement as HTMLElement).querySelector('.list-header')!.classList,
    ).toContain('collapsed');
  });

  it('re-expands the list header when the selection changes', () => {
    const fixture = mount();
    fixture.componentInstance.collapsed.set(true);
    fixture.detectChanges();
    select(fixture, { kind: 'tag', id: 3, unread: true });
    fixture.detectChanges();
    expect(fixture.componentInstance.collapsed()).toBe(false);
  });

  it('remembers the scroll offset per selection as the list is scrolled', () => {
    const fixture = mount();
    fixture.componentInstance.scrolling.onScroll(480);
    expect(memory.save).toHaveBeenCalledWith({ kind: 'all', unread: true }, 480);
  });

  // #501: driven through the real element, not the handler — the wiring is the fix.
  describe('scroll events from the rows element', () => {
    it('reach the handler outside the Angular zone', () => {
      const fixture = mount();
      const zones: boolean[] = [];
      memory.save.mockImplementationOnce(() => zones.push(NgZone.isInAngularZone()));

      fakeScroller(fixture, 480).dispatchEvent(new Event('scroll'));

      expect(zones).toEqual([false]);
    });

    it('request the reading-focus frame outside the Angular zone', () => {
      const requestedInZone: boolean[] = [];
      const raf = jest.spyOn(window, 'requestAnimationFrame').mockImplementation(() => {
        requestedInZone.push(NgZone.isInAngularZone());
        return 1;
      });
      try {
        // The focus effect schedules the first pass during the initial render.
        mount();
        expect(requestedInZone.length).toBeGreaterThan(0);
        expect(requestedInZone).not.toContain(true);
      } finally {
        raf.mockRestore();
      }
    });
  });

  it('restores the saved offset once a fresh load completes (return after a resume-reload)', () => {
    // Mount mid-load (skeletons, no scroll container yet) as on a fresh page boot.
    const fixture = mount({ loading: true, items: [] });
    memory.read.mockReturnValue(420);
    const apply = jest.spyOn(fixture.componentInstance.scrolling, 'applyScroll');

    // The first page lands: loading clears and the rows render.
    fixture.componentRef.setInput('loading', false);
    fixture.componentRef.setInput('items', [entry(1), entry(2)]);
    fixture.detectChanges();

    expect(memory.read).toHaveBeenCalledWith({ kind: 'all', unread: true });
    expect(apply).toHaveBeenCalledWith(expect.anything(), 420);
  });

  it('does not restore scroll while the list is still loading', () => {
    memory.read.mockReturnValue(420);
    const fixture = mount({ loading: true, items: [] });
    const apply = jest.spyOn(fixture.componentInstance.scrolling, 'applyScroll');
    fixture.detectChanges();
    expect(apply).not.toHaveBeenCalled();
  });

  // #267. The outgoing list stays on screen while the next query runs (#254), so
  // the scroll container survives a view switch and carries the previous view's
  // offset with it. Every case below is about handing the incoming view its own
  // place instead of inheriting that one.
  describe('scroll position across a view switch', () => {
    /** Play a load through to completion, which is what marks the rendered rows
     *  as belonging to the current selection. */
    function completeLoad(fixture: ReturnType<typeof mount>): void {
      fixture.componentRef.setInput('loading', true);
      fixture.detectChanges();
      fixture.componentRef.setInput('loading', false);
      fixture.detectChanges();
    }

    it('lands a list built anew, rows already loaded, on its remembered offset (#2038)', () => {
      const apply = jest.spyOn(ListScrollState.prototype, 'applyScroll');

      mount({}, [{ provide: ListScrollMemory, useValue: { save: jest.fn(), read: () => 420 } }]);

      expect(apply).toHaveBeenCalledWith(expect.anything(), 420);
      apply.mockRestore();
    });

    it('does not re-land rows rebuilt without a selection change (#2038)', () => {
      const fixture = mount();
      memory.read.mockReturnValue(420);
      const apply = jest.spyOn(fixture.componentInstance.scrolling, 'applyScroll');

      fixture.componentRef.setInput('items', []);
      fixture.detectChanges();
      fixture.componentRef.setInput('items', [entry(1), entry(2)]);
      fixture.detectChanges();

      expect(apply).not.toHaveBeenCalled();
    });

    it('returns to the top when the incoming view has no remembered offset', () => {
      const fixture = mount();
      const rows = fakeScroller(fixture, 900);
      memory.read.mockReturnValue(0);

      completeLoad(fixture);

      expect(rows.scrollTop).toBe(0);
    });

    it('lands on the incoming view’s remembered offset', () => {
      const fixture = mount();
      const rows = fakeScroller(fixture, 900);
      memory.read.mockReturnValue(420);

      completeLoad(fixture);

      expect(rows.scrollTop).toBe(420);
    });

    it('moves the retained list at once, without waiting for its page', () => {
      const fixture = mount();
      const rows = fakeScroller(fixture, 900);
      memory.read.mockReturnValue(0);

      select(fixture, { kind: 'tag', id: 4, unread: true });
      fixture.componentRef.setInput('loading', true);
      fixture.detectChanges();

      expect(rows.scrollTop).toBe(0);
    });

    it('does not write the outgoing list’s scroll into the incoming view’s key', () => {
      const fixture = mount();
      completeLoad(fixture);
      select(fixture, { kind: 'tag', id: 4, unread: true });
      fixture.componentRef.setInput('loading', true);
      fixture.detectChanges();
      memory.save.mockClear();

      fixture.componentInstance.scrolling.onScroll(480);

      expect(memory.save).not.toHaveBeenCalled();
    });

    // The guard above must not swallow a scroll during a refresh of the very
    // same view: those rows are the user's own, and dropping the save would
    // yank them back to the pre-refresh offset when the response lands.
    it('keeps remembering the offset while the same view refreshes', () => {
      const fixture = mount();
      completeLoad(fixture);
      fixture.componentRef.setInput('loading', true);
      fixture.detectChanges();
      memory.save.mockClear();

      fixture.componentInstance.scrolling.onScroll(480);

      expect(memory.save).toHaveBeenCalledWith({ kind: 'all', unread: true }, 480);
    });
  });

  describe('back to top', () => {
    let springJump: ReturnType<typeof spyOnSpringJump>;

    beforeEach(() => (springJump = spyOnSpringJump()));
    afterEach(() => springJump.mockRestore());

    const expectJumpToTop = (fixture: ReturnType<typeof mount>): void => {
      const rows = (fixture.nativeElement as HTMLElement).querySelector('.rows');
      expect(springJump).toHaveBeenCalledTimes(1);
      expect(springJump).toHaveBeenCalledWith(expect.objectContaining({ content: rows }), rows, 0);
    };

    it('renders the corner slot right of the button (#1997)', () => {
      const tb = topBlockTemplate();
      const fixture = mount({ cornerTrailing: tb });
      const element = fixture.nativeElement as HTMLElement;

      fixture.componentInstance.scrolling.onScroll(900);
      fixture.detectChanges();

      const marker = element.querySelector('.end-corner .top-marker')!;
      expect(marker.parentElement!.previousElementSibling!.tagName).toBe('APP-TO-TOP-BUTTON');
    });

    it('keeps the corner slot when marking all read empties an unread view (#1945)', () => {
      const fixture = mount({ cornerTrailing: topBlockTemplate() });
      const element = fixture.nativeElement as HTMLElement;
      fixture.componentInstance.scrolling.onScroll(900);
      fixture.detectChanges();

      fixture.componentRef.setInput('items', []);
      fixture.detectChanges();

      expect(element.querySelector('.empty')).not.toBeNull();
      expect(element.querySelector('app-to-top-button')).toBeNull();
      expect(element.querySelector('.end-corner .top-marker')).not.toBeNull();
    });

    it('scrolls the container to the top, expands the bar and forgets the offset', () => {
      const fixture = mount();
      fixture.componentInstance.collapsed.set(true);
      memory.save.mockClear();

      fixture.componentInstance.scrollToTop();

      expectJumpToTop(fixture);
      expect(fixture.componentInstance.collapsed()).toBe(false);
      expect(memory.save).toHaveBeenCalledWith({ kind: 'all', unread: true }, 0);
    });

    it('clicking the button scrolls to the top', () => {
      const fixture = mount();
      fixture.componentInstance.scrolling.onScroll(900);
      fixture.detectChanges();

      (
        (fixture.nativeElement as HTMLElement).querySelector(
          'app-to-top-button button',
        ) as HTMLButtonElement
      ).click();
      expectJumpToTop(fixture);
    });

    // #98: a keyboard or screen-reader user lands on the title along with the jump.
    it('moves focus to the list title instead of dropping it to the body', () => {
      const fixture = mount();
      fixture.componentInstance.scrolling.onScroll(900);
      fixture.detectChanges();

      (
        (fixture.nativeElement as HTMLElement).querySelector(
          'app-to-top-button button',
        ) as HTMLButtonElement
      ).click();

      expect(document.activeElement).toBe(
        (fixture.nativeElement as HTMLElement).querySelector('.list-header .heading h2'),
      );
    });

    it('scrolls the magazine layout’s own container too', () => {
      // The magazine branch renders a different #rows element; scrollToTop has to
      // resolve the live one at call time rather than caching it.
      const fixture = mount({ layout: 'magazine' });

      fixture.componentInstance.scrollToTop();
      expectJumpToTop(fixture);
    });

    it('keeps the bar expanded as the smooth scroll travels back up', () => {
      const fixture = mount();
      fixture.componentInstance.scrolling.onScroll(3000);
      fixture.componentInstance.scrollToTop();
      // The animation's own first event, still deep in the list. Against a zeroed
      // baseline this would read as a 2900px scroll *down* and re-collapse the bar.
      fixture.componentInstance.scrolling.onScroll(2900);
      expect(fixture.componentInstance.collapsed()).toBe(false);
    });

    it('does nothing when there is no scroll container yet', () => {
      const fixture = mount({ items: [] });
      memory.save.mockClear();
      expect(() => fixture.componentInstance.scrollToTop()).not.toThrow();
      expect(memory.save).not.toHaveBeenCalled();
    });
  });

  describe('the corner cluster (#2203)', () => {
    const cluster = (fixture: ReturnType<typeof mount>) =>
      (fixture.nativeElement as HTMLElement).querySelector('.corner-cluster')!;

    it('holds the mark-read column before the pair, so the column reads top to bottom', () => {
      const fixture = mount();
      fixture.detectChanges();

      expect([...cluster(fixture).children].map((child) => child.className)).toEqual([
        'corner-actions',
        'end-corner',
      ]);
    });

    it('shows back to top and mark above read before any scroll', () => {
      const element = mount().nativeElement as HTMLElement;

      expect(element.querySelector('.corner-cluster app-to-top-button')).not.toBeNull();
      expect(element.querySelector('.corner-cluster .mark-above')).not.toBeNull();
    });

    it('is right-handed until the account says otherwise', () => {
      expect(cluster(mount()).classList).not.toContain('left-handed');
    });

    it('mirrors to the left for a left-handed account', () => {
      const fixture = mount();
      TestBed.inject(HandednessService).set('left');
      fixture.detectChanges();

      expect(cluster(fixture).classList).toContain('left-handed');
    });
  });

  describe('mark-all-read corner button (#1912)', () => {
    const markAll = (fixture: ReturnType<typeof mount>) =>
      (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>(
        '.corner-actions .mark-all',
      );

    it('shows before any scroll (#1991)', () => {
      expect(markAll(mount())).not.toBeNull();
    });

    it('is absent from an empty list (#1991)', () => {
      expect(markAll(mount({ items: [] }))).toBeNull();
    });

    it('sits left of Mark above read', () => {
      const fixture = mount();
      fixture.detectChanges();

      const buttons = (fixture.nativeElement as HTMLElement).querySelectorAll(
        '.corner-actions button',
      );
      expect([...buttons].map((button) => button.className)).toEqual(['mark-all', 'mark-above']);
    });

    it('is absent where the list cannot be marked read', () => {
      expect(markAll(mount({ canMarkAllRead: false }))).toBeNull();
    });

    it('asks for mark all read when clicked', () => {
      const fixture = mount();
      let emitted = 0;
      fixture.componentInstance.markAllRead.subscribe(() => emitted++);

      markAll(fixture)!.click();

      expect(emitted).toBe(1);
    });
  });

  // #1080: the lower-left "mark everything above as read" button. jsdom lays
  // nothing out, so geometry is driven through fakes of the scroll host's content and
  // the `#listHdr` element (getBoundingClientRect, querySelector/All, getAttribute).
  describe('mark-above-read button (#1080)', () => {
    const measuredEntry = (id: string, bottom: number): HTMLElement =>
      ({
        getAttribute: () => id,
        getBoundingClientRect: () => ({ bottom }),
      }) as unknown as HTMLElement;

    /** Stubs the scroll host's `content`/`viewportTop` and the `listHdr` viewChild with
     *  scripted geometry: `fold.scrollerTop`/`fold.headerBottom` place the fold line,
     *  `entries` become the tagged rows `querySelector(All)` finds. */
    function stubGeometry(
      fixture: ReturnType<typeof mount>,
      entries: HTMLElement[],
      fold: { scrollerTop?: number; headerBottom?: number } = {},
    ): void {
      const content = {
        querySelectorAll: () => entries as unknown as NodeListOf<Element>,
      } as unknown as HTMLElement;
      const scroller = (
        fixture.componentInstance as unknown as { scrollHost: () => ScrollHost }
      ).scrollHost();
      Object.defineProperty(scroller, 'content', { value: content });
      jest.spyOn(scroller, 'viewportTop').mockReturnValue(fold.scrollerTop ?? 0);
      const header = {
        getBoundingClientRect: () => ({ bottom: fold.headerBottom ?? 100 }),
      } as unknown as HTMLElement;

      jest
        .spyOn(fixture.componentInstance as unknown as { listHdr: () => unknown }, 'listHdr')
        .mockReturnValue({ nativeElement: header });
    }

    it('collects ids of entries fully above the fold at click', () => {
      const fixture = mount();
      // fold line = max(scroller.top=0, listHdr.bottom=100) = 100
      stubGeometry(fixture, [
        measuredEntry('1', 40),
        measuredEntry('2', 90),
        measuredEntry('3', 150),
      ]);

      const emitted: number[][] = [];
      fixture.componentInstance.markAboveRead.subscribe((ids) => emitted.push(ids));
      fixture.componentInstance.onMarkAboveRead();

      expect(emitted).toEqual([[1, 2]]);
    });

    it('expands an above-fold entry with its hidden duplicate copies (#1080)', () => {
      const fixture = mount({
        items: [entry(1, { duplicates: [entry(101), entry(102)] }), entry(2)],
      });
      stubGeometry(fixture, [measuredEntry('1', 40)]);

      const emitted: number[][] = [];
      fixture.componentInstance.markAboveRead.subscribe((ids) => emitted.push(ids));
      fixture.componentInstance.onMarkAboveRead();

      expect(emitted).toEqual([[1, 101, 102]]);
    });

    it('emits nothing when no entry has cleared the fold', () => {
      const fixture = mount();
      stubGeometry(fixture, [measuredEntry('1', 150)]);

      const emitted: number[][] = [];
      fixture.componentInstance.markAboveRead.subscribe((ids) => emitted.push(ids));
      fixture.componentInstance.onMarkAboveRead();

      expect(emitted).toEqual([]);
    });

    it('hides both buttons once the list empties to the caught-up state (#1322)', () => {
      const fixture = mount();
      const element = fixture.nativeElement as HTMLElement;
      fixture.detectChanges();
      expect(element.querySelector('app-to-top-button')).not.toBeNull();
      expect(element.querySelector('.mark-above')).not.toBeNull();

      fixture.componentRef.setInput('items', []);
      fixture.detectChanges();

      expect(element.querySelector('app-to-top-button')).toBeNull();
      expect(element.querySelector('.mark-above')).toBeNull();
    });

    it('emits the collected ids when the rendered button is clicked', () => {
      const fixture = mount();
      stubGeometry(fixture, [measuredEntry('7', 40)]);
      fixture.detectChanges();

      const emitted: number[][] = [];
      fixture.componentInstance.markAboveRead.subscribe((ids) => emitted.push(ids));
      (fixture.nativeElement.querySelector('.mark-above') as HTMLButtonElement).click();

      expect(emitted).toEqual([[7]]);
    });

    // A collapsed source-group widget renders only its preview rows; the folded
    // tail has no DOM node to measure. Once the whole preview is above the fold
    // the widget was scrolled past as a unit, so its tail goes with it —
    // otherwise hiding the preview surfaces the tail above the boundary.
    it('marks the folded tail of a group whose whole preview sits above the fold', () => {
      const fixture = mount({
        items: MIXED_SOURCE_RUN,
        selection: { kind: 'all', unread: true },
        layout: 'magazine',
      });
      const group = fixture.componentInstance.content
        .visibleBlocks()
        .find((block) => block.kind === 'group') as Extract<MagazineBlock, { kind: 'group' }>;
      const preview = group.entries.slice(0, group.previewCount).map((groupEntry) => groupEntry.id);
      const tail = group.entries.slice(group.previewCount).map((groupEntry) => groupEntry.id);
      expect(tail.length).toBeGreaterThan(0);
      stubGeometry(fixture, [
        ...preview.map((id) => measuredEntry(String(id), 40)),
        measuredEntry('9', 150),
      ]);

      const emitted: number[][] = [];
      fixture.componentInstance.markAboveRead.subscribe((ids) => emitted.push(ids));
      fixture.componentInstance.onMarkAboveRead();

      expect(emitted).toEqual([[...preview, ...tail]]);
    });

    it('keeps the folded tail of a group while one of its preview rows straddles the fold', () => {
      const fixture = mount({
        items: MIXED_SOURCE_RUN,
        selection: { kind: 'all', unread: true },
        layout: 'magazine',
      });
      const group = fixture.componentInstance.content
        .visibleBlocks()
        .find((block) => block.kind === 'group') as Extract<MagazineBlock, { kind: 'group' }>;
      const preview = group.entries.slice(0, group.previewCount).map((groupEntry) => groupEntry.id);
      const [last, ...above] = [...preview].reverse();
      stubGeometry(fixture, [
        ...above.reverse().map((id) => measuredEntry(String(id), 40)),
        measuredEntry(String(last), 150),
      ]);

      const emitted: number[][] = [];
      fixture.componentInstance.markAboveRead.subscribe((ids) => emitted.push(ids));
      fixture.componentInstance.onMarkAboveRead();

      expect(emitted).toEqual([above]);
    });

    it('labels the button with the playlist_add_check icon', () => {
      const fixture = mount();
      fixture.detectChanges();

      const button = (fixture.nativeElement as HTMLElement).querySelector('.mark-above')!;
      expect(button.querySelector('app-icon[name="playlist_add_check"]')).not.toBeNull();
    });
  });

  describe('refresh reveal', () => {
    it('holds the reveal open while a refresh runs and closes it after', () => {
      const fixture = mount({ refreshing: true });
      expect(fixture.componentInstance.pull.revealOffset()).toBe(REFRESH_REVEAL);

      fixture.componentRef.setInput('refreshing', false);
      fixture.detectChanges();
      expect(fixture.componentInstance.pull.revealOffset()).toBe(0);
    });

    it('carries no transform at rest, so a long list is not promoted to its own layer', () => {
      const fixture = mount();
      expect(fixture.componentInstance.pull.revealTransform()).toBe('none');

      fixture.componentRef.setInput('refreshing', true);
      fixture.detectChanges();
      expect(fixture.componentInstance.pull.revealTransform()).toBe(
        `translateY(${REFRESH_REVEAL}px)`,
      );
    });

    it('opens the reveal from a button refresh with no pull, and labels it', () => {
      // The list-header button and the sidebar button both just flip refreshing();
      // the reveal reads that, not the gesture, so no pull is involved here.
      const element = mount({ refreshing: true }).nativeElement as HTMLElement;
      expect(element.querySelector('.pull-indicator')).not.toBeNull();
      expect(element.querySelector('.pull-indicator .label')).not.toBeNull();
    });

    it('does not paint the tray over the skeleton while a refresh runs during the initial load', () => {
      const element = mount({ loading: true, items: [], refreshing: true })
        .nativeElement as HTMLElement;
      expect(element.querySelector('.pull-indicator')).toBeNull();
    });

    it('does not paint the tray over the empty state while a refresh runs', () => {
      const element = mount({ loading: false, items: [], refreshing: true })
        .nativeElement as HTMLElement;
      expect(element.querySelector('.pull-indicator')).toBeNull();
    });
  });

  describe('posts put above the list (#3300)', () => {
    const burst = (firstId: number, count: number) =>
      Array.from({ length: count }, (_, index) =>
        entry(firstId - index, {
          subscriptionId: 1,
          source: 'a',
          publishedAt: MIXED_SOURCE_RUN_AT,
        }),
      );
    const others = [2, 3, 4].map((subscriptionId) =>
      entry(100 + subscriptionId, {
        subscriptionId,
        source: `source ${subscriptionId}`,
        publishedAt: MIXED_SOURCE_RUN_AT,
      }),
    );
    const loaded = [...others, ...burst(60, 12)];
    const arrived = [...burst(220, 12), ...others.map((item) => ({ ...item, id: item.id + 100 }))];
    const arrivedBatches = [new Set(arrived.map(({ id }) => id))];
    const blocksOf = (fixture: ReturnType<typeof mount>) =>
      fixture.componentInstance.content.visibleBlocks();

    it.each(['list', 'magazine'])('parts them from the earlier posts in a %s', (layout) => {
      const element = mount({ items: [...arrived, ...loaded], arrivedBatches, layout })
        .nativeElement as HTMLElement;

      const dividers = element.querySelectorAll('app-list-divider');
      expect(Array.from(dividers, (divider) => divider.textContent?.trim())).toEqual([
        'Earlier posts',
      ]);
    });

    it('shows every one of them above the divider, a burst of one source included', () => {
      const asLoaded = blocksOf(mount({ items: arrived, layout: 'magazine' }));
      expect(asLoaded.some((block) => block.kind === 'group')).toBe(true);

      const blocks = blocksOf(
        mount({ items: [...arrived, ...loaded], arrivedBatches, layout: 'magazine' }),
      );
      const above = blocks.slice(
        0,
        blocks.findIndex((block) => block.kind === 'earlier-posts'),
      );
      expect(above.map((block) => ('entry' in block ? block.entry.id : null)).sort()).toEqual(
        arrived.map(({ id }) => id).sort(),
      );
    });

    it('leaves the plan of the posts below as it was', () => {
      const fixture = mount({ items: loaded, layout: 'magazine' });
      const before = blocksOf(fixture);
      expect(before.some((block) => block.kind === 'group')).toBe(true);

      fixture.componentRef.setInput('arrivedBatches', arrivedBatches);
      fixture.componentRef.setInput('items', [...arrived, ...loaded]);
      fixture.detectChanges();

      expect(blocksOf(fixture).slice(-before.length)).toEqual(before);
    });

    it('keeps the rows below in the page', () => {
      const fixture = mount({ items: loaded, layout: 'list' });
      const element = fixture.nativeElement as HTMLElement;
      const firstRow = element.querySelector('.row-slot');

      fixture.componentRef.setInput('arrivedBatches', arrivedBatches);
      fixture.componentRef.setInput('items', [...arrived, ...loaded]);
      fixture.detectChanges();

      expect(element.querySelector('app-list-divider')!.nextElementSibling).toBe(firstRow);
    });
  });

  describe('the new posts pill (#3295)', () => {
    const newPosts = { count: 2, more: false };

    const pill = (fixture: ReturnType<typeof mount>) =>
      fixture.debugElement.query(By.directive(NewPostsPillComponent));

    it.each(['list', 'magazine'])('shows the pill over a %s with rows', (layout) => {
      const element = mount({ newPosts, layout }).nativeElement as HTMLElement;
      expect(element.querySelectorAll('.list-frame.lead app-new-posts-pill')).toHaveLength(1);
    });

    it('shows none without new posts', () => {
      expect(pill(mount({ newPosts: null }))).toBeNull();
    });

    it('hides it while the list loads', () => {
      expect(pill(mount({ newPosts, loading: true }))).toBeNull();
    });

    it('hides it while the error banner shows', () => {
      const error = { type: 'about:blank', title: 'x', status: 500 };
      expect(pill(mount({ newPosts, error }))).toBeNull();
    });

    it('hides it while the pull tray is out', () => {
      const fixture = mount({ newPosts });
      expect(pill(fixture)).not.toBeNull();

      pullBy(fixture, 40, false);
      fixture.detectChanges();

      expect(fixture.componentInstance.pull.revealOffset()).toBeGreaterThan(0);
      expect(pill(fixture)).toBeNull();
    });

    it('jumps up like the back-to-top button and asks for the posts on arrival (#3328)', async () => {
      let arrive!: () => void;
      const springJump = spyOnSpringJump().mockReturnValue(
        new Promise((resolve) => (arrive = resolve)),
      );
      const fixture = mount({ newPosts });
      const rows = fakeScroller(fixture, 600);
      fixture.componentInstance.collapsed.set(true);
      let asked = 0;
      fixture.componentInstance.showNewPosts.subscribe(() => asked++);

      pill(fixture).triggerEventHandler('show');

      expect(springJump).toHaveBeenCalledTimes(1);
      expect(springJump).toHaveBeenCalledWith(expect.objectContaining({ content: rows }), rows, 0);
      expect(fixture.componentInstance.collapsed()).toBe(false);
      await Promise.resolve();
      expect(asked).toBe(0);

      arrive();
      await Promise.resolve();
      expect(asked).toBe(1);
      springJump.mockRestore();
    });

    it('asks at once when no row is left to scroll', async () => {
      const fixture = mount({ newPosts });
      fixture.componentInstance.hideAboveMarked([1, 2]);
      fixture.detectChanges();
      expect((fixture.nativeElement as HTMLElement).querySelector('.rows')).toBeNull();
      let asked = 0;
      fixture.componentInstance.showNewPosts.subscribe(() => asked++);

      fixture.componentInstance.onShowNewPosts();
      await Promise.resolve();

      expect(asked).toBe(1);
    });

    it.each(['show', 'dismiss'])('moves focus to the list title on %s (#98)', (button) => {
      const fixture = mount({ newPosts });

      pill(fixture).triggerEventHandler(button);

      expect(document.activeElement).toBe(
        (fixture.nativeElement as HTMLElement).querySelector('.list-header .heading h2'),
      );
    });

    it('passes a close on', () => {
      const fixture = mount({ newPosts });
      memory.save.mockClear();
      let dismissed = 0;
      fixture.componentInstance.dismissNewPosts.subscribe(() => dismissed++);

      pill(fixture).triggerEventHandler('dismiss');

      expect(dismissed).toBe(1);
      expect(memory.save).not.toHaveBeenCalled();
    });
  });

  describe('refresh reveal under prefers-reduced-motion', () => {
    const realMatchMedia = window.matchMedia;

    beforeEach(() => {
      Object.defineProperty(window, 'matchMedia', {
        writable: true,
        value: (query: string) => ({
          matches: query.includes('prefers-reduced-motion'),
          media: query,
          onchange: null,
          addEventListener: () => undefined,
          removeEventListener: () => undefined,
          addListener: () => undefined,
          removeListener: () => undefined,
          dispatchEvent: () => false,
        }),
      });
    });

    afterEach(() => {
      Object.defineProperty(window, 'matchMedia', { writable: true, value: realMatchMedia });
    });

    it('does not reveal, even while refreshing', () => {
      const fixture = mount({ refreshing: true });
      expect(fixture.componentInstance.pull.revealOffset()).toBe(0);
      expect((fixture.nativeElement as HTMLElement).querySelector('.pull-indicator')).toBeNull();
    });

    it('hides the new posts pill all the same (#3295)', () => {
      const fixture = mount({ newPosts: { count: 2, more: false } });
      const pill = () => fixture.debugElement.query(By.directive(NewPostsPillComponent));
      expect(pill()).not.toBeNull();

      fixture.componentRef.setInput('refreshing', true);
      fixture.detectChanges();
      expect(pill()).toBeNull();
    });
  });

  describe('for-you grouping', () => {
    const now = '2026-07-22T11:00:00Z';
    const run = [
      ...Array.from({ length: 8 }, (_, index) =>
        entry(index + 1, { subscriptionId: 1, source: 'a', publishedAt: now }),
      ),
      entry(9, { subscriptionId: 2, source: 'b', publishedAt: now }),
      entry(10, { subscriptionId: 2, source: 'b', publishedAt: now }),
      entry(11, { subscriptionId: 3, source: 'c', publishedAt: now }),
      entry(12, { subscriptionId: 3, source: 'c', publishedAt: now }),
    ];

    it('collapses a same-source run in an aggregated view', () => {
      const fixture = mount({
        items: run,
        selection: { kind: 'all', unread: false },
        layout: 'magazine',
      });
      expect(
        fixture.componentInstance.content.blocks().some((block) => block.kind === 'group'),
      ).toBe(true);
    });

    it('never collapses the run of a home timeline, which carries many people', () => {
      const fixture = mount({
        items: run,
        selection: { kind: 'all', unread: false },
        layout: 'magazine',
      });
      TestBed.inject(SubscriptionRows).stored.set([
        makeSubscription({ id: 1, social: { network: 'bluesky', kind: 'home', accountId: 4 } }),
      ]);
      expect(
        fixture.componentInstance.content.blocks().some((block) => block.kind === 'group'),
      ).toBe(false);
    });

    it("never collapses a network profile's run, while an RSS run beside it still folds", () => {
      const profileRun = [
        ...run,
        ...Array.from({ length: 8 }, (_, index) =>
          entry(index + 13, { subscriptionId: 4, source: 'd', publishedAt: now }),
        ),
      ];
      const fixture = mount({
        items: profileRun,
        selection: { kind: 'all', unread: false },
        layout: 'magazine',
      });
      TestBed.inject(SubscriptionRows).stored.set([
        makeSubscription({
          id: 4,
          social: { network: 'bluesky', kind: 'profile', accountId: null },
        }),
      ]);
      const groups = fixture.componentInstance.content
        .blocks()
        .filter((block) => block.kind === 'group');
      expect(groups.map((group) => group.source)).toEqual(['a']);
    });

    it('never collapses the for-you list', () => {
      const fixture = mount({
        items: run,
        selection: { kind: 'for-you', unread: false },
        layout: 'magazine',
      });
      expect(
        fixture.componentInstance.content.blocks().some((block) => block.kind === 'group'),
      ).toBe(false);
    });
  });

  describe('the order of a list of network feeds (#3321)', () => {
    const tag = makeTag(6, 'People');
    const tags = [{ ...tag, position: 0 }];
    const mastodon = makeSubscription({
      id: 1,
      tags,
      social: { network: 'mastodon', kind: 'home', accountId: 4 },
    });
    const bluesky = makeSubscription({
      id: 2,
      tags,
      social: { network: 'bluesky', kind: 'profile', accountId: null },
    });
    const blog = makeSubscription({ id: 3, tags });
    const pictureLast = [
      ...Array.from({ length: 5 }, (_, index) => entry(index + 1, { subscriptionId: 1 })),
      entry(6, { subscriptionId: 1, imageUrl: 'https://img.example/large.jpg' }),
    ];

    function shownOrder(selection: Selection, feeds: SubscriptionDto[]): number[] {
      subscriptionsStore.subscriptions.set(feeds);
      subscriptionsStore.tagNodeById.set(tagNodesById(buildTagTree(feeds, [tag])));
      const { content } = mount({
        items: pictureLast,
        selection,
        layout: 'magazine',
      }).componentInstance;
      return content.blocks().flatMap((block) => ('entry' in block ? [block.entry.id] : []));
    }

    afterEach(() => {
      subscriptionsStore.subscriptions.set([]);
      subscriptionsStore.tagNodeById.set(new Map());
    });

    it.each<[string, Selection, SubscriptionDto[]]>([
      [
        'one network feed',
        { kind: 'subscription', id: 1, unread: false },
        [mastodon, bluesky, blog],
      ],
      [
        'a network before its feeds have loaded',
        { kind: 'network', network: 'mastodon', unread: false },
        [],
      ],
      [
        'a tag that holds network feeds only',
        { kind: 'tag', id: tag.id, unread: false },
        [mastodon, bluesky],
      ],
      ['All items over network feeds only', { kind: 'all', unread: false }, [mastodon, bluesky]],
    ])('stays for %s', (_list, selection, feeds) => {
      expect(shownOrder(selection, feeds)).toEqual([1, 2, 3, 4, 5, 6]);
    });

    it.each<[string, Selection, SubscriptionDto[]]>([
      ['one ordinary feed', { kind: 'subscription', id: 3, unread: false }, [mastodon, blog]],
      [
        'a tag with an ordinary feed too',
        { kind: 'tag', id: tag.id, unread: false },
        [mastodon, blog],
      ],
      ['a tag before its feeds have loaded', { kind: 'tag', id: tag.id, unread: false }, []],
      ['a list not drawn from feeds', { kind: 'favorites' }, [mastodon, bluesky]],
    ])('still opens on a picture for %s', (_list, selection, feeds) => {
      expect(shownOrder(selection, feeds)).toEqual([6, 1, 2, 3, 4, 5]);
    });
  });

  // #462: rows that appear after mount get the focus pass too, not only a
  // scroll, a resize or the first frame; they must not stay undimmed.
  describe('reading focus', () => {
    let restoreLayout: () => void;
    beforeEach(() => {
      localStorage.setItem('sfr.readingFocus', 'true');
      restoreLayout = layOutElements();
    });
    afterEach(() => restoreLayout());

    const loaded = [entry(1), entry(2), entry(3)];

    it('clears dimming from the open list when disabled', async () => {
      const fixture = mount({ items: loaded });
      await frames();
      expect(rowOpacities(fixture)).not.toContain('');

      TestBed.inject(ReadingFocusService).setEnabled(false);
      fixture.detectChanges();

      expect(rowOpacities(fixture)).toEqual(['', '', '']);
    });

    it('restores dimming in the open list when enabled again', async () => {
      const fixture = mount({ items: loaded });
      await frames();
      const readingFocus = TestBed.inject(ReadingFocusService);
      readingFocus.setEnabled(false);
      fixture.detectChanges();
      expect(rowOpacities(fixture)).toEqual(['', '', '']);

      readingFocus.setEnabled(true);
      fixture.detectChanges();
      await frames();

      expect(rowOpacities(fixture)).not.toContain('');
    });

    it('fades the rows that arrive after the load finishes', async () => {
      const fixture = mount({ loading: true, items: [] });
      // Let the frame scheduled at mount drain while the request is still in
      // flight, which is where the skeleton has no rows to fade.
      await frames();
      fixture.componentRef.setInput('loading', false);
      fixture.componentRef.setInput('items', loaded);
      fixture.detectChanges();
      await frames();
      expect(rowOpacities(fixture)).not.toContain('');
    });

    it('fades the incoming rows when both lists sit at the top', async () => {
      const fixture = mount({ items: loaded });
      await frames();
      // A view switch keeps the outgoing rows on screen until the new page lands
      // (#254). Neither list has a remembered offset, so no scroll event fires.
      select(fixture, { kind: 'tag', id: 7, unread: true });
      fixture.componentRef.setInput('loading', true);
      fixture.detectChanges();
      await frames();
      fixture.componentRef.setInput('loading', false);
      fixture.componentRef.setInput('items', [entry(11), entry(12), entry(13)]);
      fixture.detectChanges();
      await frames();
      expect(rowOpacities(fixture)).not.toContain('');
    });

    it('fades the rows appended by load-more', async () => {
      const fixture = mount({ items: loaded, hasMore: true });
      await frames();
      fixture.componentRef.setInput('items', [...loaded, entry(4), entry(5)]);
      fixture.detectChanges();
      await frames();
      expect(rowOpacities(fixture)).not.toContain('');
    });

    // The central subscriber (#478): a saved-view row collapses in place, moving
    // the rows below it without firing a scroll. Blank the marks the first pass
    // wrote, then prove the resize pass re-touches every row.
    function blankOpacities(fixture: ComponentFixture<EntryListComponent>): HTMLElement {
      const rows = (fixture.nativeElement as HTMLElement).querySelector('.rows') as HTMLElement;
      for (const child of Array.from(rows.children) as HTMLElement[]) child.style.opacity = '';
      return rows;
    }

    it('recomputes focus when a row-collapse animation settles', async () => {
      const fixture = mount({ items: loaded });
      await frames();
      blankOpacities(fixture);
      fireRowsResize(fixture);
      fixture.detectChanges();
      await frames();
      expect(rowOpacities(fixture)).not.toContain('');
    });

    it('recomputes focus on a view change, before the new page lands (#462)', async () => {
      const fixture = mount({ items: loaded });
      await frames();
      blankOpacities(fixture);
      select(fixture, { kind: 'favorites' });
      fixture.detectChanges();
      await frames();
      expect(rowOpacities(fixture)).not.toContain('');
    });

    // A density switch (boxed <-> airy) keeps the same #rows element and only
    // toggles a class on it, resizing every row; the applier's own ResizeObserver
    // is what catches it, not a signal this component tracks.
    it('recomputes focus when the magazine density switches boxed <-> airy', async () => {
      const fixture = mount({ items: loaded, layout: 'magazine' });
      await frames();
      blankOpacities(fixture);
      TestBed.inject(MagazineStyleService).set('airy');
      fixture.detectChanges();
      fireRowsResize(fixture);
      await frames();
      expect(rowOpacities(fixture)).not.toContain('');
    });
  });

  // #501: rendering a whole load-more page in one tick stalls the main thread
  // for hundreds of ms on a long list; iOS keeps scrolling into unpainted rows.
  describe('load-more reveal', () => {
    let restoreLayout: () => void;
    beforeEach(() => {
      localStorage.setItem('sfr.readingFocus', 'true');
      restoreLayout = layOutElements();
    });
    afterEach(() => restoreLayout());

    const rowCount = (fixture: ComponentFixture<EntryListComponent>): number =>
      (fixture.nativeElement as HTMLElement).querySelectorAll('.rows app-entry-row').length;
    const page = (from: number, count: number): EntryDto[] =>
      Array.from({ length: count }, (_, index) => entry(from + index));

    async function settle(fixture: ComponentFixture<EntryListComponent>): Promise<void> {
      for (let index = 0; index < 12; index++) {
        await frames();
        fixture.detectChanges();
      }
    }

    it('reveals an appended page over several frames instead of one tick', async () => {
      const first = page(1, 3);
      const fixture = mount({ items: first, hasMore: true });
      fixture.componentRef.setInput('items', [...first, ...page(4, REVEAL_STEP * 3)]);
      fixture.detectChanges();
      expect(rowCount(fixture)).toBe(3);

      await frames();
      fixture.detectChanges();
      const afterOneFrame = rowCount(fixture);
      expect(afterOneFrame).toBeGreaterThan(3);
      expect(afterOneFrame).toBeLessThan(3 + REVEAL_STEP * 3);

      await settle(fixture);
      expect(rowCount(fixture)).toBe(3 + REVEAL_STEP * 3);
    });

    it('renders a replaced list at once', () => {
      const fixture = mount({ items: page(1, 3) });
      fixture.componentRef.setInput('items', page(100, REVEAL_STEP * 3));
      fixture.detectChanges();
      expect(rowCount(fixture)).toBe(REVEAL_STEP * 3);
    });

    it('converges on the same magazine plan a one-shot render produces', async () => {
      const all = page(1, 6 + REVEAL_STEP * 2);
      const fixture = mount({ items: all.slice(0, 6), hasMore: true, layout: 'magazine' });
      fixture.componentRef.setInput('items', all);
      fixture.componentRef.setInput('hasMore', false);
      fixture.detectChanges();
      await settle(fixture);
      const revealed = (fixture.nativeElement as HTMLElement).querySelectorAll(
        '.magazine-slot',
      ).length;

      const oneShot = mount({ items: all, hasMore: false, layout: 'magazine' });
      expect(revealed).toBe(
        (oneShot.nativeElement as HTMLElement).querySelectorAll('.magazine-slot').length,
      );
    });

    it('fades the rows of an appended page once they are all revealed', async () => {
      const first = page(1, 3);
      const fixture = mount({ items: first, hasMore: true });
      await frames();
      fixture.componentRef.setInput('items', [...first, ...page(4, REVEAL_STEP * 2)]);
      fixture.detectChanges();
      await settle(fixture);
      expect(rowOpacities(fixture)).toHaveLength(3 + REVEAL_STEP * 2);
      expect(rowOpacities(fixture)).not.toContain('');
    });
  });

  describe('freeze & remove after mark-above-read (#1080)', () => {
    it('drops a hidden id from visibleSegments while keeping the rest, in order', () => {
      const fixture = mount({ items: [entry(1), entry(2), entry(3)] });

      fixture.componentInstance.content.hiddenAboveIds.set(new Set([2]));

      expect(
        fixture.componentInstance.content
          .visibleSegments()[0]
          .items.map((segmentEntry) => segmentEntry.id),
      ).toEqual([1, 3]);
    });

    it('drops a hidden single-entry magazine block entirely', () => {
      const fixture = mount({ items: [entry(1), entry(2), entry(3)], layout: 'magazine' });
      const before = fixture.componentInstance.content.blocks();
      const targetId = (before[0] as Extract<MagazineBlock, { entry: EntryDto }>).entry.id;

      fixture.componentInstance.content.hiddenAboveIds.set(new Set([targetId]));
      const after = fixture.componentInstance.content.visibleBlocks();

      expect(after.length).toBe(before.length - 1);
      expect(after.some((block) => 'entry' in block && block.entry.id === targetId)).toBe(false);
    });

    it('shrinks a group block to its remaining entries instead of dropping it', () => {
      const fixture = mount({
        items: MIXED_SOURCE_RUN,
        selection: { kind: 'all', unread: false },
        layout: 'magazine',
      });
      const groupBefore = fixture.componentInstance.content
        .blocks()
        .find((block) => block.kind === 'group') as Extract<MagazineBlock, { kind: 'group' }>;
      expect(groupBefore).toBeDefined();
      const hiddenId = groupBefore.entries[0].id;

      fixture.componentInstance.content.hiddenAboveIds.set(new Set([hiddenId]));
      const groupAfter = fixture.componentInstance.content
        .visibleBlocks()
        .find((block) => block.kind === 'group') as Extract<MagazineBlock, { kind: 'group' }>;

      expect(groupAfter).toBeDefined();
      expect(groupAfter.entries.map((groupEntry) => groupEntry.id)).not.toContain(hiddenId);
      expect(groupAfter.entries.length).toBe(groupBefore.entries.length - 1);
    });

    it('drops a group block entirely once every one of its entries is hidden', () => {
      const fixture = mount({
        items: MIXED_SOURCE_RUN,
        selection: { kind: 'all', unread: false },
        layout: 'magazine',
      });
      const groupBefore = fixture.componentInstance.content
        .blocks()
        .find((block) => block.kind === 'group') as Extract<MagazineBlock, { kind: 'group' }>;

      fixture.componentInstance.content.hiddenAboveIds.set(
        new Set(groupBefore.entries.map((groupEntry) => groupEntry.id)),
      );

      expect(
        fixture.componentInstance.content.visibleBlocks().some((block) => block.kind === 'group'),
      ).toBe(false);
    });

    it('adds the given ids to hiddenAboveIds and scrolls the boundary to the top', async () => {
      const fixture = mount({ items: [entry(1), entry(2), entry(3)] });
      const scroller = fakeScroller(fixture, 400);

      fixture.componentInstance.hideAboveMarked([1, 2]);

      expect(fixture.componentInstance.content.hiddenAboveIds()).toEqual(new Set([1, 2]));
      expect(memory.save).toHaveBeenCalledWith(fixture.componentInstance.selection(), 0);
      await frames();
      expect(scroller.scrollTop).toBe(0);
    });

    it('drops the divider of a run whose blocks are all hidden (magazine)', () => {
      const fixture = mount({
        items: [
          entry(1, { runId: 9, runGeneratedAt: '2026-08-09T10:00:00+00:00' }),
          entry(2, { runId: 7, runGeneratedAt: '2026-08-07T09:05:00+00:00' }),
        ],
        selection: { kind: 'for-you', unread: true },
        newestRunId: 9,
        layout: 'magazine',
      });
      expect((fixture.nativeElement as HTMLElement).querySelectorAll('app-run-header').length).toBe(
        1,
      );

      fixture.componentInstance.hideAboveMarked([2]);
      fixture.detectChanges();

      expect((fixture.nativeElement as HTMLElement).querySelector('app-run-header')).toBeNull();
    });

    it('keeps hiddenAboveIds across a layout toggle — the overlay is keyed by id', () => {
      const fixture = mount({ items: [entry(1), entry(2)] });
      fixture.componentInstance.hideAboveMarked([1]);

      fixture.componentRef.setInput('layout', 'magazine');
      fixture.detectChanges();

      expect(fixture.componentInstance.content.hiddenAboveIds()).toEqual(new Set([1]));
    });

    it('counts the hidden rows out of visibleEntryCount', () => {
      const fixture = mount({ items: [entry(1), entry(2)] });
      fixture.componentInstance.hideAboveMarked([1, 2]);

      expect(fixture.componentInstance.content.visibleEntryCount()).toBe(0);
    });

    it('resets hiddenAboveIds when the selection changes', () => {
      const fixture = mount({ items: [entry(1), entry(2)] });
      fixture.componentInstance.hideAboveMarked([1]);
      expect(fixture.componentInstance.content.hiddenAboveIds().size).toBe(1);

      select(fixture, { kind: 'tag', id: 3, unread: true });
      fixture.detectChanges();

      expect(fixture.componentInstance.content.hiddenAboveIds().size).toBe(0);
    });

    it('keeps hiddenAboveIds once the mark-read mutation settles — it is no reload', () => {
      const fixture = mount({ items: [entry(1), entry(2)] });
      fixture.componentRef.setInput('mutating', true);
      fixture.detectChanges();
      fixture.componentInstance.hideAboveMarked([1]);

      fixture.componentRef.setInput('mutating', false);
      fixture.detectChanges();

      expect(fixture.componentInstance.content.hiddenAboveIds()).toEqual(new Set([1]));
    });

    it('resets hiddenAboveIds on a genuine reload', () => {
      const fixture = mount({ items: [entry(1), entry(2)] });
      fixture.componentInstance.hideAboveMarked([1]);
      expect(fixture.componentInstance.content.hiddenAboveIds().size).toBe(1);

      fixture.componentRef.setInput('loading', true);
      fixture.detectChanges();
      fixture.componentRef.setInput('items', [entry(3), entry(4)]);
      fixture.componentRef.setInput('loading', false);
      fixture.detectChanges();

      expect(fixture.componentInstance.content.hiddenAboveIds().size).toBe(0);
    });
  });

  describe('the list progress rail (#1392)', () => {
    const entriesFrom = (from: number, count: number): EntryDto[] =>
      Array.from({ length: count }, (_, index) => entry(from + index));
    const TEN_ENTRIES = entriesFrom(1, 10);
    const wideLayout: Provider = {
      provide: LayoutService,
      useValue: { isWide: signal(true), isNarrow: signal(false), isCoarse: signal(false) },
    };

    afterEach(() => jest.restoreAllMocks());

    /** jsdom has no layout: give the scroller a height and its row slots a span
     *  from `rowsTop` to `rowsBottom` that moves with `scrollTop`. */
    function layOut(
      fixture: ComponentFixture<EntryListComponent>,
      rowsTop: number,
      rowsBottom: number,
    ): HTMLElement {
      const scroller = fakeScroller(fixture, 0);
      Object.defineProperty(scroller, 'clientHeight', { value: 500, configurable: true });
      scroller.getBoundingClientRect = () => ({ top: 0, bottom: 500 }) as DOMRect;
      const slots = Array.from(scroller.querySelectorAll<HTMLElement>('.row-slot'));
      const slotHeight = (rowsBottom - rowsTop) / slots.length;
      slots.forEach((slot, index) => {
        slot.getBoundingClientRect = () => {
          const top = rowsTop + index * slotHeight - scroller.scrollTop;
          return { top, bottom: top + slotHeight } as DOMRect;
        };
      });
      return scroller;
    }

    function scrollTo(
      fixture: ComponentFixture<EntryListComponent>,
      scroller: HTMLElement,
      top: number,
    ): void {
      scroller.scrollTop = top;
      scroller.dispatchEvent(new Event('scroll'));
      fixture.detectChanges();
    }

    function rail(fixture: ComponentFixture<EntryListComponent>): HTMLElement | null {
      return (fixture.nativeElement as HTMLElement).querySelector('app-progress-rail:not(.idle)');
    }

    const fill = (fixture: ComponentFixture<EntryListComponent>): string =>
      rail(fixture)!.style.getPropertyValue('--rail-fill');

    /** Appends a page whose reveal never gets a frame, so it stays partial. */
    function appendUnrevealed(
      fixture: ComponentFixture<EntryListComponent>,
      hasMore: boolean,
    ): void {
      jest.spyOn(window, 'requestAnimationFrame').mockReturnValue(1);
      fixture.componentRef.setInput('items', [...TEN_ENTRIES, ...entriesFrom(11, 10)]);
      fixture.componentRef.setInput('hasMore', hasMore);
      fixture.detectChanges();
    }

    const pagedList = {
      items: TEN_ENTRIES,
      hasMore: true,
      titleCount: { value: 30, counts: 'items' },
    };
    const search: Selection = { kind: 'search', unread: false, term: 'punk' };

    it('fills by the estimated length of a paged list', () => {
      const fixture = mount(pagedList);
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 0);
      expect(rail(fixture)).not.toBeNull();

      scrollTo(fixture, scroller, 1300);

      expect(fill(fixture)).toBe('50');
    });

    it('fills again once the layer over the list is gone, for what changed beneath it', () => {
      const layer = new PageLayer(document.createElement('section'));
      const fixture = mount(pagedList, [{ provide: PageLayer, useValue: layer }]);
      scrollTo(fixture, layOut(fixture, 100, 1100), 1300);
      layer.pinAt(1300);
      fixture.componentRef.setInput('titleCount', { value: 300, counts: 'items' });
      fixture.detectChanges();
      expect(fill(fixture)).toBe('50');

      layer.uncover();
      fixture.detectChanges();

      expect(Number(fill(fixture))).toBeLessThan(10);
    });

    it('stands on the right edge on a wide layout too', () => {
      const fixture = mount(pagedList, [wideLayout]);
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 0);
      scrollTo(fixture, scroller, 1300);

      expect(rail(fixture)!.classList).not.toContain('horizontal');
      expect(fill(fixture)).toBe('50');
      expect(document.documentElement.classList).toContain(PAGE_SCROLLBAR_HIDDEN_CLASS);
    });

    it('stands on the right edge in place of the scrollbar on a phone', () => {
      const fixture = mount(pagedList);
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 0);

      expect(rail(fixture)!.classList).not.toContain('horizontal');
      expect(document.documentElement.classList).toContain(PAGE_SCROLLBAR_HIDDEN_CLASS);
    });

    it('is not shown for a paged search, which has no total', () => {
      const fixture = mount({ ...pagedList, selection: search });
      scrollTo(fixture, layOut(fixture, 100, 1100), 0);
      expect(rail(fixture)).toBeNull();
    });

    it('keeps the scrollbar of a paged search, which never gets a rail', () => {
      const fixture = mount({ ...pagedList, selection: search });
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 0);
      expect(document.documentElement.classList).not.toContain(PAGE_SCROLLBAR_HIDDEN_CLASS);
    });

    it('gives the page its scrollbar back when the list goes', () => {
      const fixture = mount(pagedList);
      scrollTo(fixture, layOut(fixture, 100, 1100), 0);
      expect(document.documentElement.classList).toContain(PAGE_SCROLLBAR_HIDDEN_CLASS);

      fixture.destroy();

      expect(document.documentElement.classList).not.toContain(PAGE_SCROLLBAR_HIDDEN_CLASS);
    });

    it('keeps the page scrollbar hidden for the list beneath when a list over it goes (#2453)', () => {
      const beneath = mount(pagedList);
      scrollTo(beneath, layOut(beneath, 100, 1100), 0);
      const over = mountAnother(pagedList);
      scrollTo(over, layOut(over, 100, 1100), 0);

      over.destroy();

      expect(document.documentElement.classList).toContain(PAGE_SCROLLBAR_HIDDEN_CLASS);
    });

    it('keeps the page scrollbar hidden for the list beneath while a list over it loads (#2453)', () => {
      const beneath = mount(pagedList);
      scrollTo(beneath, layOut(beneath, 100, 1100), 0);

      mountAnother({ items: [], loading: true });

      expect(document.documentElement.classList).toContain(PAGE_SCROLLBAR_HIDDEN_CLASS);
    });

    it('goes idle when the rows give way to the empty state', () => {
      const fixture = mount(pagedList);
      scrollTo(fixture, layOut(fixture, 100, 1100), 0);
      expect(rail(fixture)).not.toBeNull();

      fixture.componentRef.setInput('items', []);
      fixture.componentRef.setInput('hasMore', false);
      fixture.detectChanges();

      expect(rail(fixture)).toBeNull();
    });

    it('is shown for a search that has loaded every result', () => {
      const fixture = mount({ ...pagedList, hasMore: false, selection: search });
      scrollTo(fixture, layOut(fixture, 100, 1100), 0);
      expect(rail(fixture)).not.toBeNull();
    });

    it('is not shown when the rows fit the scroller', () => {
      const fixture = mount({ ...pagedList, hasMore: false });
      scrollTo(fixture, layOut(fixture, 100, 400), 0);
      expect(rail(fixture)).toBeNull();
    });

    it('holds the total while reading lowers the count', () => {
      const fixture = mount(pagedList);
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 0);

      fixture.componentRef.setInput('titleCount', { value: 25, counts: 'items' });
      fixture.detectChanges();
      scrollTo(fixture, scroller, 1300);

      expect(fill(fixture)).toBe('50');
    });

    it('takes the total afresh on each load', () => {
      const fixture = mount(pagedList);
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 0);

      fixture.componentRef.setInput('loading', true);
      fixture.detectChanges();
      scrollTo(fixture, scroller, 0);
      fixture.componentRef.setInput('loading', false);
      fixture.componentRef.setInput('titleCount', { value: 20, counts: 'items' });
      fixture.detectChanges();
      scrollTo(fixture, scroller, 1300);

      expect(fill(fixture)).toBe('81.25');
    });

    it('takes the total afresh when a page read elsewhere takes the place of the list (#3328)', () => {
      const fixture = mount(pagedList);
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 0);

      fixture.componentRef.setInput('arrivedBatches', []);
      fixture.componentRef.setInput('titleCount', { value: 20, counts: 'items' });
      fixture.detectChanges();
      scrollTo(fixture, scroller, 1300);

      expect(fill(fixture)).toBe('81.25');
    });

    it('does not jump ahead while an appended page is still being revealed', () => {
      const fixture = mount(pagedList);
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 1300);
      appendUnrevealed(fixture, true);
      scrollTo(fixture, scroller, 1300);
      expect(fill(fixture)).toBe('50');
    });

    it('does not take a partly revealed last page for the end of the list', () => {
      const fixture = mount(pagedList);
      const scroller = layOut(fixture, 100, 1100);
      scrollTo(fixture, scroller, 1300);
      appendUnrevealed(fixture, false);
      scrollTo(fixture, scroller, 1300);
      expect(fill(fixture)).toBe('81.25');
    });
  });

  describe('the Trending list (#2017)', () => {
    const trending = (window: 'day' | 'week' = 'day'): Selection => ({
      kind: 'trending',
      window,
    });

    const storyLedBy = (lead: EntryDto, storyId: number) =>
      aStory({
        id: storyId,
        articles: [aStoryArticle(lead), aStoryArticle({ ...entry(lead.id + 100), source: 'z' })],
      });

    it('never folds leads of one source into a group widget', () => {
      const fixture = mount({
        selection: trending(),
        layout: 'magazine',
        items: MIXED_SOURCE_RUN.map((each, index) => storyLedBy(each, index + 1)),
      });

      expect((fixture.nativeElement as HTMLElement).querySelector('app-source-group')).toBeNull();
    });

    describe.each(['magazine', 'list'] as const)('in the %s layout (#2328)', (layout) => {
      it('renders one card per story, keyed by its lead', () => {
        const stories = [storyLedBy(entry(1), 41), storyLedBy(entry(2), 42)];
        const element = mount({ selection: trending(), layout, items: stories })
          .nativeElement as HTMLElement;

        const cardIds = Array.from(element.querySelectorAll('.row-slot'), (slot) =>
          Number(slot.querySelector('[data-entry-id]')!.getAttribute('data-entry-id')),
        );
        expect(cardIds).toEqual(stories.map((story) => story.leadEntryId));
      });

      it('titles each story above its card (#2329)', () => {
        const stories = [
          { ...storyLedBy(entry(1), 41), title: 'First event' },
          { ...storyLedBy(entry(2), 42), title: 'Second event' },
        ];
        const element = mount({ selection: trending(), layout, items: stories })
          .nativeElement as HTMLElement;

        const titles = Array.from(
          element.querySelectorAll('.row-slot app-story-title .title'),
          (title) => title.textContent!.trim(),
        );
        expect(titles).toEqual(['First event', 'Second event']);
      });

      it('titles no row outside Trending (#2329)', () => {
        const element = mount({ layout }).nativeElement as HTMLElement;

        expect(element.querySelector('[data-entry-id]')).not.toBeNull();
        expect(element.querySelector('app-story-title')).toBeNull();
      });

      it("still shows each story's source count on its card", () => {
        const stories = [storyLedBy(entry(1), 41), storyLedBy(entry(2), 42)];
        const element = mount({ selection: trending(), layout, items: stories })
          .nativeElement as HTMLElement;

        expect(element.querySelectorAll('.row-slot app-story-source-count .words')).toHaveLength(2);
      });

      it('names the new sources of a rising story only (#3287)', () => {
        const stories = [
          { ...storyLedBy(entry(1), 41), rising: true, newSourceCount: 4 },
          { ...storyLedBy(entry(2), 42), rising: false, newSourceCount: 2 },
        ];
        const element = mount({ selection: trending(), layout, items: stories })
          .nativeElement as HTMLElement;

        const newSources = Array.from(
          element.querySelectorAll('.row-slot app-story-title .new-sources'),
          (part) => part.textContent!.trim(),
        );
        expect(newSources).toEqual(['+4 in 2 h']);
      });
    });

    it('keeps the ranking although the second story has the larger picture (#3287)', () => {
      const pictured = (id: number, imageWidth: number): EntryDto =>
        entry(id, { imageUrl: `https://i/${id}.jpg`, imageWidth, imageHeight: imageWidth / 1.5 });
      const stories = [
        { ...storyLedBy(pictured(1, 240), 41), title: 'Ranked first' },
        { ...storyLedBy(pictured(2, 1024), 42), title: 'Ranked second' },
      ];
      const element = mount({ selection: trending(), layout: 'magazine', items: stories })
        .nativeElement as HTMLElement;

      const titles = Array.from(
        element.querySelectorAll('.row-slot app-story-title .title'),
        (title) => title.textContent!.trim(),
      );
      expect(titles).toEqual(['Ranked first', 'Ranked second']);
    });

    it('offers no mark-above-read', () => {
      const fixture = mount({ selection: trending(), canMarkAllRead: false });
      fixture.detectChanges();

      expect((fixture.nativeElement as HTMLElement).querySelector('.mark-above')).toBeNull();
    });

    it("states the day's rule when nothing trends", () => {
      const fixture = mount({ selection: trending('day'), items: [] });

      expect((fixture.nativeElement as HTMLElement).querySelector('.empty')!.textContent).toContain(
        'several of your feeds cover it within 24 hours',
      );
    });

    it("states the week's rule when nothing trends", () => {
      const fixture = mount({ selection: trending('week'), items: [] });

      expect((fixture.nativeElement as HTMLElement).querySelector('.empty')!.textContent).toContain(
        'several of your feeds cover it within 7 days',
      );
    });
  });

  describe('on the page (#2038)', () => {
    afterEach(restorePageScroll);

    it('collapses its header when the document scrolls', () => {
      const fixture = mount({}, [{ provide: ScrollHosts, useClass: ScrollHosts }]);
      const page = trackPageScrollTop();

      page.top = 100;
      window.dispatchEvent(new Event('scroll'));
      page.top = 800;
      window.dispatchEvent(new Event('scroll'));
      fixture.detectChanges();

      expect(fixture.componentInstance.collapsed()).toBe(true);
    });

    it('brings its bars back when the list empties, as mark-all-read leaves it (#2080)', () => {
      const fixture = mount({}, [{ provide: ScrollHosts, useClass: ScrollHosts }]);
      const page = trackPageScrollTop();
      page.top = 100;
      window.dispatchEvent(new Event('scroll'));
      page.top = 800;
      window.dispatchEvent(new Event('scroll'));

      fixture.componentRef.setInput('items', []);
      fixture.detectChanges();

      expect(fixture.componentInstance.collapsed()).toBe(false);
    });
  });
});
