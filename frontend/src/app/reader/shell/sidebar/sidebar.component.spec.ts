import { TextPostComposer } from '../../social/text-post-composer.service';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { Provider, WritableSignal, signal } from '@angular/core';
import { API_BASE_URL } from '../../../core/api';
import { AuthService, CurrentUser } from '../../../core/auth/auth.service';
import { AiAvailabilityService } from '../../../core/ai-availability.service';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { SidebarCountsService } from '../../../core/preferences/sidebar-counts.service';
import { RefreshService } from '../../state/refresh.service';
import { RecommendationsService } from '../../state/recommendations.service';
import { CdkDrag, CdkDragDrop, CdkDropList } from '@angular/cdk/drag-drop';
import { SidebarComponent } from './sidebar.component';
import { SidebarFollowedStoriesComponent } from './sidebar-followed-stories.component';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../../testing/trending-count-testing';
import {
  provideFeatureCountStubs,
  stubForYouCount,
  stubNotificationCount,
  stubOverdueTasks,
  stubYourStreamCount,
} from '../../../../testing/feature-count-testing';
import { SocialAccountRefDto } from '../../social-feed';
import { NotificationCounts } from '../../state/notification-counts';
import { SidebarNotificationsBellComponent } from './sidebar-notifications-bell.component';
import { SidebarTagTreeComponent } from './sidebar-tag-tree.component';
import { DropData } from './sidebar-drops';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SavedSearchesStore } from '../../state/saved-searches.store';
import { Dialog } from '@angular/cdk/dialog';
import { TagNode, countDescendants, flattenTagTree } from '../../state/subscription-derivations';
import { TagsStore } from '../../state/tags.store';
import { SocialSection, socialFeedGroup } from '../../state/social-sections';
import { Selection } from '../../query/query';
import { FeedGroupName } from '../../../core/feed-group';
import { MoveFeedToTag, SavedSearchDto, SubscriptionDto, TagDto } from '../../models';
import { YourStreamTallyDto } from '../../state/your-stream-tally';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { aFollowedStory } from '../../../../testing/entry-testing';
import { aLabelTally } from '../../../../testing/label-testing';
import { savedSearch as aSavedSearch } from '../../../../testing/saved-search-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { makeNetworkSavedFeed } from '../../testing/subscription.factory';
import { LayoutService } from '../../layout.service';
import { SidebarVisibilityService } from '../sidebar-visibility.service';
import {
  ACTION_SHEET_DIVIDER,
  ActionSheetCheck,
  ActionSheetData,
} from '../../../shared/action-sheet/action-sheet.component';
import { ActionSheet } from '../../../shared/action-sheet/action-sheet.service';
import { of } from 'rxjs';
import { By } from '@angular/platform-browser';
import { ManageActions } from '../../feeds/manage/manage-actions.service';
import { TagActions } from '../../feeds/manage/tag-actions.service';
import { SHARING_EVERYTHING } from '../../../core/preferences/sharing';
import { INCLUDED_EVERYWHERE } from '../../tag-inclusion';
import { ExclusionSurface, INCLUSION_FLAG } from '../../feed-exclusions';
import { ConnectivityService } from '../../../offline/connectivity.service';
import { LabelTally } from '../../labels/labels.models';
import { LabelsStore } from '../../labels/labels.store';

const textPosts = { open: jest.fn() };

const manageActions = {
  editSubscription: jest.fn(),
  unsubscribe: jest.fn(),
  setInclusion: jest.fn(),
  moveFeedToTag: jest.fn(),
  reorderUntagged: jest.fn(),
  reorderTagFeeds: jest.fn(),
};

const tagActions = {
  createTag: jest.fn(),
  editTag: jest.fn(),
  deleteTag: jest.fn(),
  reorderTags: jest.fn(),
  moveTag: jest.fn(),
};

beforeEach(() =>
  [...Object.values(manageActions), ...Object.values(tagActions)].forEach((spy) => spy.mockReset()),
);

const account = (trialEndsAt: string | null): CurrentUser => ({
  id: 1,
  email: 'me@x',
  roles: ['ROLE_USER'],
  status: 'active',
  createdAt: '2026-01-01T00:00:00Z',
  locale: 'en',
  trialEndsAt,
  preferences: {
    scrapeFallbackEnabled: false,
    digest: {
      enabled: false,
      cadence: 'daily',
      sendHour: 8,
      weekday: 1,
      format: 'html',
      imageDelivery: 'embedded',
      imageBaseUrl: null,
      imageBaseUrlDefault: 'https://reader.example.com',
      timezone: 'UTC',
    },
    passkeyOfferAnswered: true,
    magazineStyle: 'boxed',
    sidebarStyle: 'boxed',
    theme: 'graphite',
    handedness: 'right',
    readingWidth: 'standard',
    sharing: SHARING_EVERYTHING,
    trendingEnabled: true,
    confirmMarkRead: true,
    articleLinkMenu: false,
    hiddenTraits: {},
  },
  ai: {
    ready: false,
    model: null,
    capabilities: null,
    summaries: { available: false, model: null },
  },
  mail: { enabled: true },
  catalog: { hasEntries: true },
  emailVerified: true,
});

const admin = (): CurrentUser => ({ ...account(null), roles: ['ROLE_USER', 'ROLE_ADMIN'] });

const stubAuth = (user: WritableSignal<CurrentUser>) => ({
  user,
  isAdmin: () => user().roles.includes('ROLE_ADMIN'),
});

const inDays = (days: number): string => new Date(Date.now() + days * 86_400_000).toISOString();

const sub = (id: number, unread = 0): SubscriptionDto => ({
  id,
  feedId: id * 10,
  title: `s${id}`,
  faviconUrl: null,
  customTitle: null,
  feedUrl: `https://f/${id}`,
  siteUrl: null,
  description: null,
  imageUrl: null,
  status: 'active',
  sourceFormat: 'xml',
  createdAt: 'x',
  lastFetchedAt: null,
  lastSuccessfulFetchAt: null,
  lastNewContentAt: null,
  nextFetchAt: null,
  consecutiveFailures: 0,
  lastErrorMessage: null,
  position: 0,
  tags: [],
  unreadCount: unread,
  entryCount: 0,
  newestEntryId: null,
  includeInAllItems: true,
  includeInForYou: true,
  includeInYourStream: true,
  includeInSavedSearches: true,
  includeInTrending: true,
  language: null,
  languageEditable: true,
  social: null,
});

const treeOf = (fixture: ComponentFixture<SidebarComponent>): SidebarTagTreeComponent =>
  fixture.debugElement.query(By.directive(SidebarTagTreeComponent)).componentInstance;

function inputDefaults() {
  return {
    tagTree: [] as TagNode[],
    untagged: [] as SubscriptionDto[],
    socialSections: [] as SocialSection[],
    totalUnread: 0,
    sharedCount: 0,
    likedCount: 0,
    groupUnread: { tags: 0, feeds: 0 },
    selection: { kind: 'all', unread: true } satisfies Selection,
    loading: false,
    searchLoading: false,
    organising: false,
    savedSearches: [] as SavedSearchDto[],
    digestOn: false,
  };
}

function savedSearch(id: number): Selection {
  return { kind: 'saved-search', id, unread: false };
}

function press(fixture: ComponentFixture<unknown>, selector: string): void {
  (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>(selector)!.click();
  fixture.detectChanges();
}

const TAGS_CHEVRON = '.tags-head .section-chevron';
const FEEDS_CHEVRON = '.feeds-head .section-chevron';
const SAVED_CHEVRON = '.savedsearch-head .chevzone';

function provideBadgeCounts(counts: {
  trendingStories?: number;
  yourStream?: YourStreamTallyDto;
  notificationCounts?: NotificationCounts;
  overdueTasks?: number;
}): Provider[] {
  const yourStream = stubYourStreamCount();
  if (counts.yourStream) yourStream.tally.set(counts.yourStream);
  const notifications = stubNotificationCount();
  if (counts.notificationCounts) notifications.counts.set(counts.notificationCounts);
  const overdueTasks = stubOverdueTasks();
  overdueTasks.count.set(counts.overdueTasks ?? 0);
  const trending = { ...stubTrendingCount(), stories: signal(counts.trendingStories ?? 0) };
  return [
    ...provideFeatureCountStubs({ yourStream, notifications, overdueTasks }),
    provideTrendingCountStub(trending),
  ];
}

function mount(
  over: Partial<{
    tagTree: TagNode[];
    untagged: SubscriptionDto[];
    socialSections: SocialSection[];
    totalUnread: number;
    sharedCount: number;
    likedCount: number;
    trendingStories: number;
    yourStream: YourStreamTallyDto;
    notificationCounts: NotificationCounts;
    overdueTasks: number;
    groupUnread: Readonly<Record<FeedGroupName, number>>;
    selection: Selection;
    user: CurrentUser | null;
    coarse: boolean;
    narrow: boolean;
    organising: boolean;
    sheetChoice?: string;
    searchLoading: boolean;
    savedSearches: SavedSearchDto[];
    digestOn: boolean;
    offline: boolean;
  }> = {},
) {
  const user = signal(over.user ?? account(null));
  TestBed.configureTestingModule({
    imports: [SidebarComponent, provideTranslocoTesting()],
    providers: [
      { provide: ManageActions, useValue: manageActions },
      { provide: TagActions, useValue: tagActions },
      { provide: FollowedStoriesStore, useValue: { unfollow: jest.fn() } },
      provideRouter([{ path: '**', children: [] }]),
      provideHttpClient(),
      provideHttpClientTesting(),
      provideAccountIdentity(),
      { provide: API_BASE_URL, useValue: 'https://api.test' },
      { provide: AuthService, useValue: stubAuth(user) },
      {
        provide: LayoutService,
        useValue: {
          isCoarse: signal(over.coarse ?? false),
          isNarrow: signal(over.narrow ?? false),
        },
      },
      { provide: ActionSheet, useValue: { open: jest.fn(() => of(over.sheetChoice)) } },
      { provide: TextPostComposer, useValue: textPosts },
      { provide: ConnectivityService, useValue: { offline: signal(over.offline ?? false) } },
      provideBadgeCounts(over),
    ],
  });
  TestBed.inject(TagsStore).tags.set(flattenTagTree(over.tagTree ?? []).map((node) => node.tag));
  const fixture = TestBed.createComponent(SidebarComponent);
  for (const [name, fallback] of Object.entries(inputDefaults())) {
    fixture.componentRef.setInput(name, over[name as keyof typeof over] ?? fallback);
  }
  fixture.detectChanges();
  return fixture;
}

const tagNodeFixture: TagNode = {
  tag: {
    id: 40,
    name: 'Tech',
    color: null,
    icon: null,
    position: 0,
    parentId: null,
    ...INCLUDED_EVERYWHERE,
  },
  subscriptions: [sub(1, 3)],
  children: [],
  unreadCount: 3,
  entryCount: 0,
  descendantCount: 0,
};

describe('SidebarComponent', () => {
  describe('the background task warning (#3342)', () => {
    const warning = (element: HTMLElement): Element | null =>
      element.querySelector('app-sidebar-task-warning');

    it('stands right before the views card for an admin', () => {
      const element = mount({ user: admin(), overdueTasks: 2 }).nativeElement as HTMLElement;

      const before = element.querySelector('.views-group')!.previousElementSibling!;
      expect(before).toBe(warning(element));
      expect(before.textContent).toContain('2 background tasks are behind');
    });

    it('is absent for a non-admin', () => {
      const element = mount({ overdueTasks: 2 }).nativeElement as HTMLElement;

      expect(warning(element)).toBeNull();
    });

    it('is absent while organising', () => {
      const element = mount({ user: admin(), overdueTasks: 2, coarse: true, organising: true })
        .nativeElement as HTMLElement;

      expect(warning(element)).toBeNull();
    });

    it('is absent offline', () => {
      const element = mount({ user: admin(), overdueTasks: 2, offline: true })
        .nativeElement as HTMLElement;

      expect(warning(element)).toBeNull();
    });

    it('appears when the account loads after the sidebar was built', () => {
      const fixture = mount({ overdueTasks: 2 });
      const signedIn = TestBed.inject(AuthService).user as WritableSignal<CurrentUser>;

      signedIn.set(admin());
      fixture.detectChanges();

      expect(warning(fixture.nativeElement as HTMLElement)).not.toBeNull();
    });
  });

  describe('the pinned saved feed (#3114)', () => {
    const saved = { ...sub(9), sourceFormat: 'saved' };

    const savedFromBluesky = makeNetworkSavedFeed('bluesky', { id: 8 });

    it('draws the divider between Saved articles and the feed below it', () => {
      const fixture = mount({ untagged: [saved, sub(1)] });
      const children = [...fixture.nativeElement.querySelector('.feedlist').children];
      const rule = fixture.nativeElement.querySelector('.pin-rule');
      expect(fixture.nativeElement.querySelectorAll('.pin-rule').length).toBe(1);
      expect(children.indexOf(rule)).toBe(1);
    });

    it.each([
      ['Saved articles alone', () => [saved]],
      ['no saved feed', () => [sub(1), sub(2)]],
      ['a network saved feed first', () => [savedFromBluesky, sub(1)]],
    ])('draws no divider with %s', (_case, untagged) => {
      const fixture = mount({ untagged: untagged() });
      expect(fixture.nativeElement.querySelector('.pin-rule')).toBeNull();
    });

    it('refuses to sort another feed to the top while a saved feed leads', () => {
      const { keepsSavedFirst } = mount({ untagged: [saved, sub(1)] }).componentInstance;
      expect(keepsSavedFirst(0, { data: sub(1) } as CdkDrag)).toBe(false);
      expect(keepsSavedFirst(1, { data: sub(1) } as CdkDrag)).toBe(true);
    });
  });

  describe('the unread counts switch (#3108)', () => {
    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    it('marks the sidebar when its counts are switched off', () => {
      const fixture = mount();
      const host = fixture.nativeElement as HTMLElement;
      expect(host.classList).not.toContain('sidebar-no-counts');

      TestBed.inject(SidebarCountsService).setVisible(false);
      fixture.detectChanges();

      expect(host.classList).toContain('sidebar-no-counts');
    });
  });

  describe('the tag tree (#3116)', () => {
    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    const treeTag = (id: number): TagNode => ({
      ...tagNodeFixture,
      tag: { ...tagNodeFixture.tag, id },
    });

    it("renders the tree as the Tags card's .tags list", () => {
      const fixture = mount({ tagTree: [treeTag(10)] });
      expect(
        fixture.nativeElement.querySelector('.card > app-sidebar-tag-tree.tags'),
      ).not.toBeNull();
      expect(fixture.nativeElement.querySelectorAll('.tags .taghead').length).toBe(1);
    });

    it('hands a feed dropped in a tag list to the sidebar', () => {
      const fixture = mount({ tagTree: [treeTag(10)] });
      treeOf(fixture).toggle(10);
      fixture.detectChanges();
      const container = { data: { kind: 'tag', tag: treeTag(10).tag } };
      const event = {
        previousContainer: container,
        container,
        previousIndex: 0,
        currentIndex: 2,
        item: { data: null },
      } as unknown as CdkDragDrop<DropData>;
      fixture.debugElement.query(By.css('.tagfeeds')).injector.get(CdkDropList).dropped.emit(event);
      expect(manageActions.reorderTagFeeds).toHaveBeenCalledWith(10, [1]);
    });

    it('shows the Feeds drop target while a feed drags out of a tag', () => {
      const fixture = mount({ tagTree: [treeTag(10)] });
      treeOf(fixture).toggle(10);
      fixture.detectChanges();
      const feed = fixture.debugElement.query(By.css('.tagfeeds .feedrow')).injector.get(CdkDrag);
      expect(fixture.nativeElement.querySelector('.feedlist .dropzone-hint')).toBeNull();

      feed.started.emit({ source: feed, event: new MouseEvent('mousedown') });
      fixture.detectChanges();
      expect(fixture.componentInstance.dragging()).toBe(true);
      expect(fixture.nativeElement.querySelector('.feedlist .dropzone-hint')).not.toBeNull();

      feed.ended.emit({
        source: feed,
        distance: { x: 0, y: 0 },
        dropPoint: { x: 0, y: 0 },
        event: new MouseEvent('mouseup'),
      });
      expect(fixture.componentInstance.dragging()).toBe(false);
    });

    it('keeps open tags across collapsing the Tags section', () => {
      const fixture = mount({ tagTree: [{ ...treeTag(10), children: [treeTag(11)] }] });
      treeOf(fixture).toggle(10);
      fixture.detectChanges();

      press(fixture, TAGS_CHEVRON);
      expect(fixture.nativeElement.querySelector('app-sidebar-tag-tree')).toBeNull();
      press(fixture, TAGS_CHEVRON);

      expect([...fixture.componentInstance.expanded()]).toEqual([10]);
      expect(fixture.nativeElement.querySelector('.tag-child')).not.toBeNull();
    });

    it('lays the Organise tag row out with handle, glyph, name, dots and chevron', () => {
      const fixture = mount({ tagTree: [treeTag(10)], coarse: true, organising: true });
      press(fixture, TAGS_CHEVRON);
      const row = fixture.nativeElement.querySelector('.tags .tag') as HTMLElement;
      expect(
        [...row.children].map((child) =>
          [...child.classList].find((name) => !name.startsWith('cdk-')),
        ),
      ).toEqual(['handle', 'rowbody', 'dots', 'chevzone']);
    });
  });

  describe('the views groups (#2593)', () => {
    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    const ALL_ITEMS_KEY = 'sfr.sidebar.all-items.collapsed';
    const groups = (element: HTMLElement): HTMLElement[] => [
      ...element.querySelectorAll<HTMLElement>('.views-group'),
    ];
    const rowLabels = (group: HTMLElement): string[] =>
      [...group.querySelectorAll('.folder-head .label, .nav .name')]
        .filter((label) => label.closest('.sublist') === null)
        .map((label) => label.textContent?.trim() ?? '');
    const childLabels = (element: HTMLElement): string[] =>
      [...element.querySelectorAll('.all-head + .sublist .nav .name')].map(
        (name) => name.textContent?.trim() ?? '',
      );
    const chevron = (element: HTMLElement): HTMLButtonElement =>
      element.querySelector<HTMLButtonElement>('.all-head .chevzone')!;
    const childNav = (element: HTMLElement, label: string): HTMLAnchorElement | undefined =>
      [...element.querySelectorAll<HTMLAnchorElement>('.all-head + .sublist .nav')].find(
        (nav) => nav.querySelector('.name')?.textContent?.trim() === label,
      );
    const openFolder = (fixture: ComponentFixture<SidebarComponent>): HTMLElement => {
      const element = fixture.nativeElement as HTMLElement;
      chevron(element).click();
      fixture.detectChanges();
      return element;
    };

    it('orders the first group All items, Favorites, Kept, Labels and the second Saved searches, For you, Your stream, Trending, Followed stories', () => {
      overrideLabels(1);
      const fixture = mount({
        yourStream: { available: true, unreadCount: 0, entryCount: 9 },
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
        ],
      });
      TestBed.inject(AiAvailabilityService).apply({
        ready: true,
        model: 'model',
        capabilities: null,
      });
      fixture.componentRef.setInput('followedStories', [aFollowedStory()]);
      fixture.detectChanges();
      const [first, second] = groups(fixture.nativeElement as HTMLElement);

      expect(rowLabels(first)).toEqual(['All items', 'Favorites', 'Kept', 'Labels']);
      expect(rowLabels(second)).toEqual([
        'Saved searches',
        'For you',
        'Your stream',
        'Trending',
        'Followed stories',
      ]);
    });

    it('keeps the All items folder closed by default and remembers it', () => {
      const fixture = mount({ sharedCount: 2 });
      const element = fixture.nativeElement as HTMLElement;

      expect(element.querySelector('.all-head + .sublist')).toBeNull();
      expect(element.textContent).not.toContain('Recently read');
      expect(chevron(element).getAttribute('aria-expanded')).toBe('false');
      expect(chevron(element).getAttribute('aria-label')).toBe('Toggle All items');

      openFolder(fixture);

      expect(childLabels(element)).toEqual(['Recently read', 'Liked', 'Shared']);
      expect(chevron(element).getAttribute('aria-expanded')).toBe('true');
      expect(localStorage.getItem(ALL_ITEMS_KEY)).toBe('false');

      TestBed.resetTestingModule();
      const remounted = mount({ sharedCount: 2 }).nativeElement as HTMLElement;
      expect(childLabels(remounted)).toEqual(['Recently read', 'Liked', 'Shared']);
    });

    it('lists Shared last and only once something is shared', () => {
      const element = openFolder(mount({ sharedCount: 0 }));

      expect(childLabels(element)).toEqual(['Recently read', 'Liked']);
    });

    it('opens the folder on a current child without storing it, and the chevron still closes it', () => {
      const fixture = mount({ selection: { kind: 'liked' } });
      const element = fixture.nativeElement as HTMLElement;

      expect(childNav(element, 'Liked')?.classList).toContain('active');
      expect(localStorage.getItem(ALL_ITEMS_KEY)).toBeNull();

      chevron(element).click();
      fixture.detectChanges();

      expect(element.querySelector('.all-head + .sublist')).toBeNull();
    });

    it('falls back to the stored closed folder on leaving a child', () => {
      const fixture = mount({ selection: { kind: 'liked' } });
      fixture.componentRef.setInput('selection', { kind: 'all', unread: true });
      fixture.detectChanges();

      expect(
        (fixture.nativeElement as HTMLElement).querySelector('.all-head + .sublist'),
      ).toBeNull();
    });

    it('marks the All items head current on the all selection', () => {
      const element = mount({ totalUnread: 24 }).nativeElement as HTMLElement;
      const head = element.querySelector('.all-head')!;

      expect(head.classList).toContain('current');
      expect(head.querySelector('.section-count')?.textContent?.trim()).toBe('24');
      expect(head.querySelector('.section-link')?.getAttribute('href')).not.toContain('view=');
    });

    it('draws no second group when none of its views shows', () => {
      const fixture = mount();
      TestBed.inject(PreferencesService).setTrendingEnabled(false);
      fixture.detectChanges();
      const [, second] = groups(fixture.nativeElement as HTMLElement);

      expect(second.querySelector('.nav, .folder-head')).toBeNull();
    });
  });

  describe('the Shared item (#2007)', () => {
    beforeEach(() => localStorage.setItem('sfr.sidebar.all-items.collapsed', 'false'));
    afterEach(() => localStorage.clear());

    const sharedNav = (element: HTMLElement) =>
      [...element.querySelectorAll('.nav')].find((nav) =>
        nav.querySelector('.name')?.textContent?.includes('Shared'),
      );

    it('is hidden while nothing is shared', () => {
      const element = mount({ sharedCount: 0 }).nativeElement as HTMLElement;
      expect(sharedNav(element)).toBeUndefined();
    });

    it('carries its count once something is shared', () => {
      const element = mount({ sharedCount: 2 }).nativeElement as HTMLElement;
      expect(sharedNav(element)?.querySelector('.count')?.textContent?.trim()).toBe('2');
    });

    it('is marked active on the shared selection', () => {
      const element = mount({
        sharedCount: 2,
        selection: { kind: 'shared' },
      }).nativeElement as HTMLElement;
      expect(sharedNav(element)?.classList).toContain('active');
    });
  });

  describe('the Liked item (#2587)', () => {
    beforeEach(() => localStorage.setItem('sfr.sidebar.all-items.collapsed', 'false'));
    afterEach(() => localStorage.clear());

    const likedNav = (element: HTMLElement): HTMLAnchorElement =>
      [...element.querySelectorAll<HTMLAnchorElement>('.nav')].find((nav) =>
        nav.querySelector('.name')?.textContent?.includes('Liked'),
      )!;

    it('shows with no count while nothing is liked', () => {
      const liked = likedNav(mount({ likedCount: 0 }).nativeElement as HTMLElement);

      expect(liked.querySelector('.count')).toBeNull();
    });

    it('carries the thumbs-up, its count and the liked view', () => {
      const liked = likedNav(mount({ likedCount: 3 }).nativeElement as HTMLElement);

      expect(liked.querySelector('app-icon')?.textContent?.trim()).toBe('thumb_up');
      expect(liked.querySelector('.count')?.textContent?.trim()).toBe('3');
      expect(liked.getAttribute('href')).toContain('view=liked');
    });

    it('is marked active on the liked selection', () => {
      const liked = likedNav(mount({ selection: { kind: 'liked' } }).nativeElement as HTMLElement);

      expect(liked.classList).toContain('active');
    });
  });

  describe('Your stream item (#2582)', () => {
    const streamNav = (element: HTMLElement) =>
      element.querySelector<HTMLAnchorElement>('.nav.your-stream');

    it('is hidden while the stream is unavailable', () => {
      const element = mount({
        yourStream: { available: false, unreadCount: 4, entryCount: 4 },
      }).nativeElement as HTMLElement;
      expect(streamNav(element)).toBeNull();
    });

    it('shows its unread count and links to the stream once available', () => {
      const element = mount({
        yourStream: { available: true, unreadCount: 4, entryCount: 9 },
      }).nativeElement as HTMLElement;
      expect(streamNav(element)?.querySelector('.count')?.textContent?.trim()).toBe('4');
      expect(streamNav(element)?.getAttribute('href')).toContain('view=your-stream');
    });

    it('shows when it is the only view of the second group', () => {
      const fixture = mount({
        yourStream: { available: true, unreadCount: 2, entryCount: 9 },
      });
      TestBed.inject(PreferencesService).setTrendingEnabled(false);
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;

      expect(TestBed.inject(AiAvailabilityService).ready()).toBe(false);
      expect(element.querySelector('.nav.trending')).toBeNull();
      expect(streamNav(element)).not.toBeNull();
    });

    it('is active on the stream selection and shows no count at zero', () => {
      const element = mount({
        yourStream: { available: true, unreadCount: 0, entryCount: 9 },
        selection: { kind: 'your-stream', unread: false },
      }).nativeElement as HTMLElement;
      expect(streamNav(element)?.classList).toContain('active');
      expect(streamNav(element)?.querySelector('.count')).toBeNull();
    });
  });

  describe('the Trending item (#2017)', () => {
    beforeEach(() => localStorage.clear());

    const trendingNav = (element: HTMLElement): HTMLAnchorElement | null =>
      element.querySelector<HTMLAnchorElement>('.nav.trending');

    it('closes the second group while no story is followed, even while nothing trends, with no badge', () => {
      const element = mount().nativeElement as HTMLElement;
      const [, second] = [...element.querySelectorAll('.views-group')];

      expect([...second.querySelectorAll('.nav')].at(-1)).toBe(trendingNav(element));
      expect(trendingNav(element)?.querySelector('.count')).toBeNull();
    });

    it('shows the story count the server reported', () => {
      const element = mount({ trendingStories: 9 }).nativeElement as HTMLElement;

      expect(trendingNav(element)?.querySelector('.count')?.textContent?.trim()).toBe('9');
    });

    it('links to the Trending view and is marked active on it', () => {
      const element = mount({
        selection: { kind: 'trending', window: 'day' },
      }).nativeElement as HTMLElement;

      expect(trendingNav(element)?.getAttribute('href')).toContain('view=trending');
      expect(trendingNav(element)?.getAttribute('href')).not.toContain('window=');
      expect(trendingNav(element)?.classList).toContain('active');
    });

    it('is gone, badge and all, once the account switched Trending off (D39)', () => {
      const fixture = mount({ trendingStories: 4 });
      TestBed.inject(PreferencesService).setTrendingEnabled(false);
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;

      const labels = [...element.querySelectorAll('.nav .name')].map((name) =>
        name.textContent?.trim(),
      );
      expect(labels).not.toContain('Trending');
      expect(trendingNav(element)).toBeNull();
    });
  });

  it('emits refresh and addFeed from the action buttons', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    const refresh = jest.fn();
    const addFeed = jest.fn();
    fixture.componentInstance.refresh.subscribe(refresh);
    fixture.componentInstance.addFeed.subscribe(addFeed);
    (element.querySelector('.tool[aria-label="Refresh"]') as HTMLButtonElement).click();
    (element.querySelector('.tool[aria-label="Add feed"]') as HTMLButtonElement).click();
    expect(refresh).toHaveBeenCalledTimes(1);
    expect(addFeed).toHaveBeenCalledTimes(1);
  });

  it('emits openUrl once from its button', () => {
    const fixture = mount();
    const openUrl = jest.fn();
    fixture.componentInstance.openUrl.subscribe(openUrl);
    (fixture.nativeElement as HTMLElement)
      .querySelector<HTMLButtonElement>('.tool[aria-label="Open a web page"]')!
      .click();
    expect(openUrl).toHaveBeenCalledTimes(1);
  });

  it('disables Refresh while refreshing and shows no progress bar of its own', () => {
    const fixture = mount();
    TestBed.inject(RefreshService).running.set(true);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    expect(
      (element.querySelector('.tool[aria-label="Refresh"]') as HTMLButtonElement).disabled,
    ).toBe(true);
    // The refresh has exactly one bar and it belongs to the app bar. A second one
    // here was narrower than the first, sat directly under it on desktop, and drew
    // the same number twice (#721).
    expect(element.querySelector('.prog')).toBeNull();
  });

  it('renders tags with summed counts and reveals subs when expanded', () => {
    const node: TagNode = {
      tag: {
        id: 20,
        name: 'Tech',
        color: null,
        icon: null,
        position: 0,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [sub(1, 3), sub(2, 6)],
      children: [],
      unreadCount: 9,
      entryCount: 0,
      descendantCount: 0,
    };
    const fixture = mount({ tagTree: [node] });
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.tag')!.textContent).toContain('Tech');
    expect(element.querySelector('.tag')!.textContent).toContain('9');
    expect(element.querySelectorAll('.tagfeeds app-sidebar-feed-row').length).toBe(0);
    (element.querySelector('.tag .chevzone') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element.querySelectorAll('.tagfeeds app-sidebar-feed-row').length).toBe(2);
  });

  it('renders the tag icon (tinted with its colour) when set, else the colour dot', () => {
    const withIcon: TagNode = {
      tag: {
        id: 20,
        name: 'World',
        color: '#c08a3e',
        icon: 'public',
        position: 0,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [],
      children: [],
      unreadCount: 0,
      entryCount: 0,
      descendantCount: 0,
    };
    const withoutIcon: TagNode = {
      tag: {
        id: 21,
        name: 'Plain',
        color: null,
        icon: null,
        position: 1,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [],
      children: [],
      unreadCount: 0,
      entryCount: 0,
      descendantCount: 0,
    };
    const fixture = mount({ tagTree: [withIcon, withoutIcon] });
    const leads = (fixture.nativeElement as HTMLElement).querySelectorAll('.tag .lead');

    const icon = leads[0].querySelector('.material-symbols-outlined') as HTMLElement;
    expect(icon.textContent).toBe('public');
    expect(leads[0].querySelector('.dot')).toBeNull();
    // The colour tints the icon rather than a dot (jsdom normalises the hex).
    expect((leads[0].querySelector('app-icon') as HTMLElement).style.color).toBeTruthy();

    expect(leads[1].querySelector('.material-symbols-outlined')).toBeNull();
    expect(leads[1].querySelector('.dot')).not.toBeNull();
  });

  it('calls editTag / deleteTag when a tag row menu action is used', () => {
    const node: TagNode = {
      tag: {
        id: 20,
        name: 'Tech',
        color: null,
        icon: null,
        position: 0,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [],
      children: [],
      unreadCount: 0,
      entryCount: 0,
      descendantCount: 0,
    };
    const fixture = mount({ tagTree: [node] });
    const element = fixture.nativeElement as HTMLElement;
    const editTag = jest.fn();
    const deleteTag = jest.fn();
    tagActions.editTag.mockImplementation(editTag);
    tagActions.deleteTag.mockImplementation(deleteTag);

    (element.querySelector('.tag .dots') as HTMLButtonElement).click();
    fixture.detectChanges();
    const buttons = element.querySelectorAll('.tag .pop [role="menuitem"]');
    (buttons[0] as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(editTag).toHaveBeenCalledWith(node.tag);
    expect(element.querySelector('.tag .pop')).toBeNull();

    (element.querySelector('.tag .dots') as HTMLButtonElement).click();
    fixture.detectChanges();
    const buttons2 = element.querySelectorAll('.tag .pop [role="menuitem"]');
    (buttons2[2] as HTMLButtonElement).click();
    expect(deleteTag).toHaveBeenCalledWith(node.tag);
  });

  describe('Create tag here', () => {
    const child: TagNode = {
      tag: {
        id: 21,
        name: 'Long reads',
        color: null,
        icon: null,
        position: 0,
        parentId: 20,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [],
      children: [],
      unreadCount: 0,
      entryCount: 0,
      descendantCount: 0,
    };
    const root: TagNode = {
      tag: {
        id: 20,
        name: 'Reading',
        color: null,
        icon: null,
        position: 0,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [],
      children: [child],
      unreadCount: 0,
      entryCount: 0,
      descendantCount: countDescendants([child]),
    };

    function openRowMenu(tagName: string) {
      const fixture = mount({ tagTree: [root] });
      const element = fixture.nativeElement as HTMLElement;
      // Child rows render only once their root is expanded (`tagGroups`).
      element.querySelector<HTMLButtonElement>('.tag .chevzone')!.click();
      fixture.detectChanges();
      const row = [...element.querySelectorAll('.tag')].find((candidate) =>
        candidate.textContent?.includes(tagName),
      )!;
      row.querySelector<HTMLButtonElement>('.dots')!.click();
      fixture.detectChanges();
      const items = [...row.querySelectorAll<HTMLButtonElement>('.pop [role="menuitem"]')];
      return { fixture, element, items };
    }

    it('is offered on a child tag, which still has a level below it', () => {
      const { items } = openRowMenu('Long reads');
      expect(items.map((item) => item.textContent?.trim())).toContain('Create tag here');
    });

    it('creates a tag under the root and closes the menu', () => {
      const { fixture, element, items } = openRowMenu('Reading');
      items.find((item) => item.textContent?.trim() === 'Create tag here')!.click();
      fixture.detectChanges();

      expect(tagActions.createTag).toHaveBeenCalledWith(20);
      expect(element.querySelector('.tag .pop')).toBeNull();
    });
  });

  it('creates a top-level tag from the Tags head menu', () => {
    const fixture = mount({ tagTree: [tagNodeFixture] });
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.tags-head .slot')).toBeNull();
    expect(element.querySelector('.feeds-head .dots')).toBeNull();

    element.querySelector<HTMLButtonElement>('.tags-head .dots')!.click();
    fixture.detectChanges();
    const items = element.querySelectorAll<HTMLButtonElement>('.tags-head .pop [role="menuitem"]');
    expect([...items].map((item) => item.textContent?.trim())).toEqual(['New tag']);
    items[0].click();
    fixture.detectChanges();

    expect(tagActions.createTag).toHaveBeenCalledWith();
    expect(element.querySelector('.tags-head .pop')).toBeNull();
  });

  it('closes an open row menu when the pointer goes down elsewhere', () => {
    const fixture = mount({
      tagTree: [
        {
          tag: {
            id: 20,
            name: 'Tech',
            color: null,
            icon: null,
            position: 0,
            parentId: null,
            ...INCLUDED_EVERYWHERE,
          },
          subscriptions: [],
          children: [],
          unreadCount: 0,
          entryCount: 0,
          descendantCount: 0,
        },
      ],
    });
    const element = fixture.nativeElement as HTMLElement;
    (element.querySelector('.tag .dots') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element.querySelector('.tag .pop')).not.toBeNull();

    document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }));
    fixture.detectChanges();

    expect(element.querySelector('.tag .pop')).toBeNull();
  });

  it('opens only one menu when the same feed appears under two expanded tags', () => {
    const shared = sub(1, 0);
    const fixture = mount({
      tagTree: [
        {
          tag: {
            id: 20,
            name: 'Tech',
            color: null,
            icon: null,
            position: 0,
            parentId: null,
            ...INCLUDED_EVERYWHERE,
          },
          subscriptions: [shared],
          children: [],
          unreadCount: 0,
          entryCount: 0,
          descendantCount: 0,
        },
        {
          tag: {
            id: 21,
            name: 'News',
            color: null,
            icon: null,
            position: 0,
            parentId: null,
            ...INCLUDED_EVERYWHERE,
          },
          subscriptions: [shared],
          children: [],
          unreadCount: 0,
          entryCount: 0,
          descendantCount: 0,
        },
      ],
    });
    const element = fixture.nativeElement as HTMLElement;
    element
      .querySelectorAll<HTMLButtonElement>('.tag .chevzone')
      .forEach((chevron) => chevron.click());
    fixture.detectChanges();

    const dots = element.querySelectorAll<HTMLButtonElement>('.feedrow .dots');
    expect(dots.length).toBe(2); // the feed is rendered under both tags
    dots[0].click();
    fixture.detectChanges();

    // Distinct per-(tag,feed) keys mean only the clicked row's menu opens.
    expect(element.querySelectorAll('.pop').length).toBe(1);
  });

  describe('drag-and-drop moving', () => {
    const tag = (id: number): TagDto => ({
      id,
      name: `t${id}`,
      color: null,
      icon: null,
      position: 0,
      parentId: null,
      ...INCLUDED_EVERYWHERE,
    });
    const withTags = (subscription: SubscriptionDto, tags: TagDto[]): SubscriptionDto => ({
      ...subscription,
      tags,
    });

    function drop(
      item: SubscriptionDto,
      target: DropData,
      from: { source?: DropData; currentIndex?: number } = {},
    ): CdkDragDrop<DropData> {
      return {
        previousContainer: { data: from.source ?? { kind: 'untagged' } },
        container: { data: target },
        item: { data: item },
        currentIndex: from.currentIndex ?? 0,
      } as unknown as CdkDragDrop<DropData>;
    }

    const onTag = (id: number): DropData => ({ kind: 'tag', tag: tag(id) });

    function moveOf(event: CdkDragDrop<DropData>, untagged: SubscriptionDto[] = []) {
      const fixture = mount({ untagged });
      const spy = jest.fn();
      manageActions.moveFeedToTag.mockImplementation((sub: SubscriptionDto, move: MoveFeedToTag) =>
        spy({ sub, ...move }),
      );
      fixture.componentInstance.onDrop(event);
      return spy;
    }

    it('moves an untagged feed into a tag at the drop index', () => {
      const spy = moveOf(drop(sub(1), onTag(3), { source: { kind: 'untagged' }, currentIndex: 2 }));
      expect(spy).toHaveBeenCalledWith({ sub: sub(1), fromTagId: null, toTagId: 3, position: 2 });
    });

    it('moves a feed from its source tag to the target tag at the drop index', () => {
      const subscription = withTags(sub(1), [tag(3)]);
      const spy = moveOf(drop(subscription, onTag(7), { source: onTag(3), currentIndex: 1 }));
      expect(spy).toHaveBeenCalledWith({
        sub: subscription,
        fromTagId: 3,
        toTagId: 7,
        position: 1,
      });
    });

    it('moves a feed onto the untagged list at the drop index', () => {
      const subscription = withTags(sub(1), [tag(3)]);
      const spy = moveOf(
        drop(subscription, { kind: 'untagged' }, { source: onTag(3), currentIndex: 0 }),
      );
      expect(spy).toHaveBeenCalledWith({
        sub: subscription,
        fromTagId: 3,
        toTagId: null,
        position: 0,
      });
    });

    const saved = { ...sub(9), sourceFormat: 'saved' };
    it.each([
      {
        case: 'below the pinned Saved articles',
        target: { kind: 'untagged' } as const,
        untagged: [saved, sub(2), sub(3)],
        position: 1,
      },
      {
        case: 'at the drop index without the pin',
        target: { kind: 'untagged' } as const,
        untagged: [sub(2), sub(3)],
        position: 2,
      },
      {
        case: 'at the drop index on a tag',
        target: onTag(7),
        untagged: [saved, sub(2), sub(3)],
        position: 2,
      },
    ])('sends a dropped feed $case', ({ target, untagged, position }) => {
      const spy = moveOf(drop(sub(1), target, { source: onTag(3), currentIndex: 2 }), untagged);
      expect(spy).toHaveBeenCalledWith(expect.objectContaining({ position }));
    });

    it('appends when a feed is dropped on a tag header', () => {
      const subscription = withTags(sub(1), [tag(3)]);
      const fixture = mount({ tagTree: [tagNodeFixture] });
      const spy = jest.fn();
      manageActions.moveFeedToTag.mockImplementation((sub: SubscriptionDto, move: MoveFeedToTag) =>
        spy({ sub, ...move }),
      );
      treeOf(fixture).onTagHeadDrop(drop(subscription, onTag(7), { source: onTag(3) }));
      expect(spy).toHaveBeenCalledWith({
        sub: subscription,
        fromTagId: 3,
        toTagId: 7,
        position: null,
      });
    });
  });

  describe('drag-and-drop reordering', () => {
    const tagNode = (
      id: number,
      subscriptions: SubscriptionDto[] = [],
      parentId: number | null = null,
    ): TagNode => ({
      tag: {
        id,
        name: `t${id}`,
        color: null,
        icon: null,
        position: 0,
        parentId,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions,
      children: [],
      unreadCount: 0,
      entryCount: 0,
      descendantCount: 0,
    });
    const parentNode = (id: number, children: TagNode[]): TagNode => ({
      ...tagNode(id),
      children,
      descendantCount: countDescendants(children),
    });

    function reorder(
      target: DropData,
      previousIndex: number,
      currentIndex: number,
    ): CdkDragDrop<DropData> {
      const container = { data: target };
      return {
        previousContainer: container,
        container,
        previousIndex,
        currentIndex,
        item: { data: null },
      } as unknown as CdkDragDrop<DropData>;
    }

    it('moves a feed onto the tag when it is dropped on the tag header', () => {
      const fixture = mount({ tagTree: [tagNode(10)] });
      const spy = jest.fn();
      manageActions.moveFeedToTag.mockImplementation((sub: SubscriptionDto, move: MoveFeedToTag) =>
        spy({ sub, ...move }),
      );
      const subscription = sub(1);
      treeOf(fixture).onTagHeadDrop({
        previousContainer: { data: { kind: 'untagged' } },
        container: { data: { kind: 'tag', tag: tagNode(10).tag } },
        item: { data: subscription },
      } as unknown as CdkDragDrop<DropData>);
      expect(spy).toHaveBeenCalledWith({
        sub: subscription,
        fromTagId: null,
        toTagId: 10,
        position: null,
      });
    });

    it('calls reorderTagFeeds when a feed is reordered within its tag', () => {
      const feeds = [sub(1), sub(2), sub(3)];
      const fixture = mount({ tagTree: [tagNode(10, feeds)] });
      const spy = jest.fn();
      manageActions.reorderTagFeeds.mockImplementation((tagId: number, subscriptionIds: number[]) =>
        spy({ tagId, subscriptionIds }),
      );
      // Within tag 10, move feed at index 0 to index 2.
      fixture.componentInstance.onDrop(reorder({ kind: 'tag', tag: tagNode(10).tag }, 0, 2));
      expect(spy).toHaveBeenCalledWith({ tagId: 10, subscriptionIds: [2, 3, 1] });
    });

    it('calls reorderUntagged when an untagged feed is reordered', () => {
      const fixture = mount({ untagged: [sub(1), sub(2), sub(3)] });
      const spy = jest.fn();
      manageActions.reorderUntagged.mockImplementation(spy);
      fixture.componentInstance.onDrop(reorder({ kind: 'untagged' }, 2, 0));
      expect(spy).toHaveBeenCalledWith([3, 1, 2]);
    });

    it('does not emit when an item is dropped back at its own index', () => {
      const fixture = mount({ untagged: [sub(1), sub(2)] });
      const spy = jest.fn();
      manageActions.reorderUntagged.mockImplementation(spy);
      fixture.componentInstance.onDrop(reorder({ kind: 'untagged' }, 1, 1));
      expect(spy).not.toHaveBeenCalled();
    });

    describe('child tags (#1736)', () => {
      const tree = (): TagNode[] => [
        parentNode(10, [tagNode(11, [], 10), tagNode(12, [], 10)]),
        tagNode(20),
      ];
      const heads = (fixture: ReturnType<typeof mount>) =>
        [...(fixture.nativeElement as HTMLElement).querySelectorAll('.taghead')].map((head) => ({
          name: head.querySelector('.name')?.textContent?.trim(),
          child: head.closest('.tag-child') !== null,
        }));

      const blockKinds = (parent: Element) =>
        [...parent.children].map((block) =>
          ['taghead', 'tag-child', 'tagfeeds'].find((kind) => block.classList.contains(kind)),
        );

      it('nests children in a box, only while their parent is open', () => {
        const fixture = mount({ tagTree: tree() });
        expect(heads(fixture).map((head) => head.name)).toEqual(['t10', 't20']);

        treeOf(fixture).toggle(10);
        fixture.detectChanges();

        expect(heads(fixture)).toEqual([
          { name: 't10', child: false },
          { name: 't11', child: true },
          { name: 't12', child: true },
          { name: 't20', child: false },
        ]);
      });

      it('nests an open root as a group: its head, a box per child, then its own feeds', () => {
        const fixture = mount({
          tagTree: [{ ...parentNode(10, [tagNode(11, [sub(2)], 10)]), subscriptions: [sub(1)] }],
        });
        treeOf(fixture).toggle(10);
        treeOf(fixture).toggle(11);
        fixture.detectChanges();

        const group = (fixture.nativeElement as HTMLElement).querySelector('.tags > .tag-group')!;
        expect(group.classList).toContain('open');
        expect(blockKinds(group)).toEqual(['taghead', 'tag-child', 'tagfeeds']);
        const box = group.querySelector('.tag-child')!;
        expect(blockKinds(box)).toEqual(['taghead', 'tagfeeds']);
        expect(box.querySelector('.taghead')!.closest('.tag-child')).toBe(box);
      });

      it('nests a grandchild box inside its open parent box, before the parent feeds', () => {
        const fixture = mount({
          tagTree: [
            parentNode(10, [
              { ...parentNode(11, [tagNode(12, [sub(3)], 11)]), subscriptions: [sub(2)] },
            ]),
          ],
        });
        treeOf(fixture).toggle(10);
        treeOf(fixture).toggle(11);
        treeOf(fixture).toggle(12);
        fixture.detectChanges();

        const childBox = (fixture.nativeElement as HTMLElement).querySelector(
          '.tag-group > .tag-child',
        )!;
        expect(blockKinds(childBox)).toEqual(['taghead', 'tag-child', 'tagfeeds']);
        const grandchildBox = childBox.querySelector(':scope > .tag-child')!;
        expect(blockKinds(grandchildBox)).toEqual(['taghead', 'tagfeeds']);
        const nestedDropLists = (fixture.nativeElement as HTMLElement).querySelectorAll(
          '.cdk-drop-list .cdk-drop-list',
        );
        expect(nestedDropLists).toHaveLength(0);
      });

      it('counts every tag below a row in its subtag badge, at any depth (#1802)', () => {
        const fixture = mount({
          tagTree: [parentNode(10, [parentNode(11, [tagNode(12, [], 11)]), tagNode(13, [], 10)])],
        });
        treeOf(fixture).toggle(10);
        fixture.detectChanges();

        const pills = [...(fixture.nativeElement as HTMLElement).querySelectorAll('.taghead')].map(
          (head) => ({
            name: head.querySelector('.name')?.textContent?.trim(),
            pill: head.querySelector('app-sidebar-subtag-badge span')?.textContent?.trim(),
          }),
        );
        expect(pills).toEqual([
          { name: 't10', pill: '3' },
          { name: 't11', pill: '1' },
          { name: 't13', pill: '0' },
        ]);
      });

      it('shows grandchildren only while their parent is open', () => {
        const fixture = mount({
          tagTree: [parentNode(10, [parentNode(11, [tagNode(12, [], 11)])])],
        });
        treeOf(fixture).toggle(10);
        fixture.detectChanges();
        expect(heads(fixture).map((head) => head.name)).toEqual(['t10', 't11']);

        treeOf(fixture).toggle(11);
        fixture.detectChanges();
        expect(heads(fixture).map((head) => head.name)).toEqual(['t10', 't11', 't12']);
      });

      it('shows a closed child as a box with its head only', () => {
        const fixture = mount({ tagTree: [parentNode(10, [tagNode(11, [sub(2)], 10)])] });
        treeOf(fixture).toggle(10);
        fixture.detectChanges();

        const box = (fixture.nativeElement as HTMLElement).querySelector('.tag-child')!;
        expect(blockKinds(box)).toEqual(['taghead']);
      });

      it('leaves a closed root a plain group with only its head', () => {
        const fixture = mount({ tagTree: tree() });

        const group = (fixture.nativeElement as HTMLElement).querySelector('.tags > .tag-group')!;
        expect(group.classList).not.toContain('open');
        expect(blockKinds(group)).toEqual(['taghead']);
      });

      it('keeps every drop list a sibling, never nested in another', () => {
        const fixture = mount({
          tagTree: [{ ...parentNode(10, [tagNode(11, [sub(2)], 10)]), subscriptions: [sub(1)] }],
        });
        treeOf(fixture).toggle(10);
        treeOf(fixture).toggle(11);
        fixture.detectChanges();
        const element = fixture.nativeElement as HTMLElement;

        expect(element.querySelectorAll('.tags .cdk-drop-list')).toHaveLength(4);
        expect(element.querySelectorAll('.cdk-drop-list .cdk-drop-list')).toHaveLength(0);
      });

      it("reorders feeds inside a child's own list", () => {
        const feeds = [sub(1), sub(2)];
        const fixture = mount({ tagTree: [parentNode(10, [tagNode(11, feeds, 10)])] });

        fixture.componentInstance.onDrop(
          reorder({ kind: 'tag', tag: tagNode(11, [], 10).tag }, 0, 1),
        );

        expect(manageActions.reorderTagFeeds).toHaveBeenCalledWith(11, [2, 1]);
      });
    });
  });

  it('calls editFeed / unsubscribe for an untagged feed row', () => {
    const subscription = sub(1, 0);
    const fixture = mount({ untagged: [subscription] });
    const element = fixture.nativeElement as HTMLElement;
    const editFeed = jest.fn();
    const unsub = jest.fn();
    manageActions.editSubscription.mockImplementation(editFeed);
    manageActions.unsubscribe.mockImplementation(unsub);

    (element.querySelector('.feedrow .dots') as HTMLButtonElement).click();
    fixture.detectChanges();
    const buttons = element.querySelectorAll('.feedrow .pop [role="menuitem"]');
    (buttons[0] as HTMLButtonElement).click();
    expect(editFeed).toHaveBeenCalledWith(subscription);

    (element.querySelector('.feedrow .dots') as HTMLButtonElement).click();
    fixture.detectChanges();
    const buttons2 = element.querySelectorAll('.feedrow .pop [role="menuitem"]');
    (buttons2[buttons2.length - 1] as HTMLButtonElement).click();
    expect(unsub).toHaveBeenCalledWith(subscription);
  });

  const popoverItems = (pop: Element) =>
    [...pop.children].map((item) => (item.tagName === 'HR' ? '<hr>' : item.textContent?.trim()));

  it('lists the five switches as checkboxes in the untagged feed row menu', () => {
    const fixture = mount({ untagged: [{ ...sub(1, 0), includeInForYou: false }] });
    const element = fixture.nativeElement as HTMLElement;

    (element.querySelector('.feedrow .dots') as HTMLButtonElement).click();
    fixture.detectChanges();
    const pop = element.querySelector('.feedrow .pop')!;

    expect(popoverItems(pop)).toEqual([
      'Edit feed',
      '<hr>',
      'Show in All items',
      'Show in For You',
      'Show in Your stream',
      'Show in saved searches',
      'Show in Trending',
      '<hr>',
      'Unsubscribe',
    ]);
    expect(
      [...pop.querySelectorAll<HTMLInputElement>('[role="menuitemcheckbox"]')].map(
        (box) => box.checked,
      ),
    ).toEqual([true, false, true, true, true]);
  });

  it('keeps the feed row menu open once a tick has patched and re-rendered the row', () => {
    const subscription = sub(1, 0);
    const fixture = mount({ untagged: [subscription] });
    const element = fixture.nativeElement as HTMLElement;
    manageActions.setInclusion.mockImplementation(
      (patched: SubscriptionDto, surface: ExclusionSurface, included: boolean) =>
        fixture.componentRef.setInput('untagged', [
          { ...patched, [INCLUSION_FLAG[surface]]: included },
        ]),
    );
    (element.querySelector('.feedrow .dots') as HTMLButtonElement).click();
    fixture.detectChanges();
    const rows = fixture.debugElement.injector.get(SidebarRowActions);
    const menuKey = rows.menuFor();

    element
      .querySelectorAll<HTMLInputElement>('.feedrow .pop [role="menuitemcheckbox"]')[1]
      .click();
    fixture.detectChanges();

    expect(manageActions.setInclusion).toHaveBeenCalledWith(subscription, 'forYou', false);
    expect(rows.menuFor()).toBe(menuKey);
    const boxes = element.querySelectorAll<HTMLInputElement>(
      '.feedrow .pop [role="menuitemcheckbox"]',
    );
    expect(boxes).toHaveLength(5);
    expect(boxes[1].checked).toBe(false);
    expect(element.querySelector('.feedrow .feed-exclusion-marker')).not.toBeNull();
  });

  it('lists the five switches in the tagged feed row menu and switches the feed', () => {
    const subscription = sub(1, 0);
    const node: TagNode = {
      tag: {
        id: 20,
        name: 'Tech',
        color: null,
        icon: null,
        position: 0,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [subscription],
      children: [],
      unreadCount: 0,
      entryCount: 0,
      descendantCount: 0,
    };
    const fixture = mount({ tagTree: [node] });
    const element = fixture.nativeElement as HTMLElement;
    (element.querySelector('.tag .chevzone') as HTMLButtonElement).click();
    fixture.detectChanges();

    (element.querySelector('.tagfeeds .nav + .rowmenu .dots') as HTMLButtonElement).click();
    fixture.detectChanges();
    const pop = element.querySelector('.tagfeeds .nav + .rowmenu .pop')!;
    expect(popoverItems(pop)).toEqual([
      'Edit feed',
      '<hr>',
      'Show in All items',
      'Show in For You',
      'Show in Your stream',
      'Show in saved searches',
      'Show in Trending',
      '<hr>',
      'Unsubscribe',
    ]);

    pop.querySelectorAll<HTMLInputElement>('[role="menuitemcheckbox"]')[0].click();
    expect(manageActions.setInclusion).toHaveBeenCalledWith(subscription, 'allItems', false);
  });

  it('marks the selected subscription’s row host current', () => {
    const selection: Selection = { kind: 'subscription', id: 2, unread: true };
    const element = mount({ untagged: [sub(1, 0), sub(2, 0)], selection })
      .nativeElement as HTMLElement;
    const hosts = [...element.querySelectorAll('.feedlist app-sidebar-feed-row')];

    expect(hosts.map((host) => host.classList.contains('current'))).toEqual([false, true]);
  });

  it('greys a hidden feed’s favicon and badges it with the eye, keeping the count', () => {
    const fixture = mount({ untagged: [{ ...sub(2, 4), includeInForYou: false }] });
    const row = (fixture.nativeElement as HTMLElement).querySelector('.feedrow')!;
    const slot = row.querySelector('.favicon-slot')!;
    const marker = slot.querySelector('.feed-exclusion-marker')!;

    expect(slot.classList).toContain('hidden-feed');
    expect(slot.querySelector('app-favicon')).not.toBeNull();
    expect(marker.textContent).toContain('visibility_off');
    expect(marker.getAttribute('role')).toBe('img');
    expect(marker.getAttribute('title')).toBe('Hidden from For you');
    expect(marker.getAttribute('aria-label')).toBe('Hidden from For you');
    expect(row.querySelector('.count')?.textContent).toContain('4');
  });

  it('leaves a visible feed’s favicon unmarked', () => {
    const fixture = mount({ untagged: [sub(2, 4)] });
    const slot = (fixture.nativeElement as HTMLElement).querySelector('.feedrow .favicon-slot')!;

    expect(slot.classList).not.toContain('hidden-feed');
    expect(slot.querySelector('.feed-exclusion-marker')).toBeNull();
  });

  it('renders the exclusion marker when only includeInAllItems is false', () => {
    const excludedAllItems = { ...sub(2, 4), includeInAllItems: false };
    const fixture = mount({ untagged: [excludedAllItems] });
    const element = fixture.nativeElement as HTMLElement;
    const row = element.querySelector('.feedrow')!;
    expect(row.querySelector('.feed-exclusion-marker')).not.toBeNull();
    expect(row.querySelector('.count')?.textContent).toContain('4');
  });

  it('renders the exclusion marker when only includeInSavedSearches is false', () => {
    const fixture = mount({ untagged: [{ ...sub(2, 4), includeInSavedSearches: false }] });
    const marker = (fixture.nativeElement as HTMLElement).querySelector(
      '.feedrow .feed-exclusion-marker',
    );
    expect(marker?.getAttribute('title')).toBe('Hidden from Saved searches');
  });

  it('greys a tag switched out of For You and badges it with the eye', () => {
    const offTag: TagNode = {
      ...tagNodeFixture,
      tag: { ...tagNodeFixture.tag, includeInForYou: false },
    };
    const row = (mount({ tagTree: [offTag] }).nativeElement as HTMLElement).querySelector(
      '.tag app-sidebar-group-row',
    )!;
    const slot = row.querySelector('.lead')!;
    const marker = slot.querySelector('.feed-exclusion-marker')!;

    expect(slot.classList).toContain('hidden-feed');
    expect(marker.textContent).toContain('visibility_off');
    expect(marker.getAttribute('title')).toBe('Hidden from For you');
    expect(marker.getAttribute('aria-label')).toBe('Hidden from For you');
  });

  it('leaves a tag that is in every surface unmarked', () => {
    const row = (mount({ tagTree: [tagNodeFixture] }).nativeElement as HTMLElement).querySelector(
      '.tag app-sidebar-group-row',
    )!;

    expect(row.querySelector('.lead')!.classList).not.toContain('hidden-feed');
    expect(row.querySelector('.feed-exclusion-marker')).toBeNull();
  });

  it('renders no exclusion marker when every switch is on', () => {
    const fixture = mount({ untagged: [sub(2, 4)] });
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.feedrow .feed-exclusion-marker')).toBeNull();
  });

  describe('revealing the active tag (#1910)', () => {
    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    const tagNode = (id: number, parentId: number | null, children: TagNode[] = []): TagNode => ({
      tag: {
        id,
        name: `t${id}`,
        color: null,
        icon: null,
        position: 0,
        parentId,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [],
      children,
      unreadCount: 0,
      entryCount: 0,
      descendantCount: countDescendants(children),
    });
    const tree = (): TagNode[] => [
      tagNode(1, null, [tagNode(2, 1, [tagNode(3, 2)])]),
      tagNode(4, null),
    ];
    const tagSelection = (id: number): Selection => ({ kind: 'tag', id, unread: true });

    it('expands every parent of a nested tag when its list opens', () => {
      const fixture = mount({ tagTree: tree(), selection: tagSelection(3) });

      expect([...fixture.componentInstance.expanded()].sort()).toEqual([1, 2]);
      expect(
        (fixture.nativeElement as HTMLElement).querySelector('[data-tag-id="3"]'),
      ).not.toBeNull();
    });

    it('expands nothing for a top-level tag', () => {
      const fixture = mount({ tagTree: tree(), selection: tagSelection(4) });

      expect(fixture.componentInstance.expanded().size).toBe(0);
    });

    it('opens a collapsed Tags section when a tag list opens', () => {
      localStorage.setItem('sfr.tags.collapsed', 'true');
      const fixture = mount({ tagTree: tree(), selection: tagSelection(4) });

      expect(
        (fixture.nativeElement as HTMLElement)
          .querySelector(TAGS_CHEVRON)!
          .getAttribute('aria-expanded'),
      ).toBe('true');
    });

    it('keeps a parent collapsed by hand while the list stays open', () => {
      const fixture = mount({ tagTree: tree(), selection: tagSelection(3) });
      treeOf(fixture).toggle(1);
      fixture.detectChanges();

      TestBed.inject(TagsStore).tags.set(flattenTagTree(tree()).map((node) => node.tag));
      fixture.componentRef.setInput('selection', { ...tagSelection(3), unread: false });
      fixture.detectChanges();

      expect(fixture.componentInstance.expanded().has(1)).toBe(false);
    });

    it('expands the parents of a tag whose tags arrive after the selection', () => {
      const fixture = mount({ tagTree: [], selection: tagSelection(3) });
      TestBed.inject(TagsStore).tags.set(flattenTagTree(tree()).map((node) => node.tag));
      fixture.detectChanges();

      expect([...fixture.componentInstance.expanded()].sort()).toEqual([1, 2]);
    });
  });

  describe('dragging tags (#1765)', () => {
    const root = (id: number, position: number): TagDto => ({
      id,
      name: `t${id}`,
      color: null,
      icon: null,
      position,
      parentId: null,
      ...INCLUDED_EVERYWHERE,
    });
    const child = (id: number, parentId: number, position: number): TagDto => ({
      ...root(id, position),
      parentId,
    });
    const node = (tag: TagDto, children: TagNode[] = []): TagNode => ({
      tag,
      subscriptions: [],
      children,
      unreadCount: 0,
      entryCount: 0,
      descendantCount: countDescendants(children),
    });

    /** Headers 40 tall at index * 50 inside a list whose top is 0. */
    function mountTree(tree: TagNode[], expanded: number[] = []) {
      const fixture = mount({ tagTree: tree });
      fixture.componentInstance.expanded.set(new Set(expanded));
      fixture.detectChanges();
      const list = fixture.debugElement.query(By.css('.tags')).nativeElement as HTMLElement;
      const heads = fixture.debugElement.queryAll(By.css('.taghead'));
      jest
        .spyOn(list, 'getBoundingClientRect')
        .mockReturnValue({ top: 0, bottom: heads.length * 50 } as DOMRect);
      heads.forEach((head, index) =>
        jest
          .spyOn(head.nativeElement as HTMLElement, 'getBoundingClientRect')
          .mockReturnValue({ top: index * 50, bottom: index * 50 + 40, height: 40 } as DOMRect),
      );
      return fixture;
    }

    function dragTo(fixture: ComponentFixture<SidebarComponent>, dragged: TagDto, y: number): void {
      treeOf(fixture).startTagDrag(dragged);
      treeOf(fixture).moveTagDrag(y);
      fixture.detectChanges();
    }

    it('nests a tag dropped on the middle of another top-level tag and opens the parent', () => {
      const [first, second] = [root(1, 0), root(2, 1)];
      const fixture = mountTree([node(first), node(second)]);
      dragTo(fixture, second, 20);
      expect(fixture.debugElement.query(By.css('.taghead.drop-active'))).not.toBeNull();

      treeOf(fixture).endTagDrag();

      expect(tagActions.moveTag).toHaveBeenCalledWith(second, {
        parentId: 1,
        order: [2],
        mark: { kind: 'nest', tagId: 1 },
      });
      expect(fixture.componentInstance.expanded().has(1)).toBe(true);
    });

    it('draws a line above the block a tag will land before', () => {
      const [first, second] = [root(1, 0), root(2, 1)];
      const fixture = mountTree([node(first), node(second)]);
      dragTo(fixture, second, 2);
      const groups = fixture.debugElement.queryAll(By.css('.tag-group'));
      expect(groups.map((group) => group.nativeElement.classList.contains('drop-before'))).toEqual([
        true,
        false,
      ]);
    });

    it('un-nests a child dropped on the top edge of a top-level tag', () => {
      const [first, second] = [root(1, 0), root(2, 1)];
      const nested = child(21, 2, 0);
      const fixture = mountTree([node(first), node(second, [node(nested)])], [2]);
      dragTo(fixture, nested, 2);
      treeOf(fixture).endTagDrag();
      expect(tagActions.moveTag).toHaveBeenCalledWith(
        nested,
        expect.objectContaining({ parentId: null, order: [21, 1, 2] }),
      );
    });

    it('lands a tag as the first child of an open parent whose child header is queried later', () => {
      const [parent, other, dragged] = [root(1, 0), root(3, 1), root(2, 2)];
      const nested = child(11, 1, 0);
      const fixture = mountTree([node(parent, [node(nested)]), node(other), node(dragged)], [1]);
      dragTo(fixture, dragged, 38);
      treeOf(fixture).endTagDrag();
      expect(tagActions.moveTag).toHaveBeenCalledWith(
        dragged,
        expect.objectContaining({ parentId: 1, order: [2, 11] }),
      );
    });

    it('writes nothing for a drop that changes nothing', () => {
      const [first, second] = [root(1, 0), root(2, 1)];
      const fixture = mountTree([node(first), node(second)]);
      dragTo(fixture, first, 2);
      treeOf(fixture).endTagDrag();
      expect(tagActions.moveTag).not.toHaveBeenCalled();
    });

    it('keeps tag drags out of the header drop lists', () => {
      const fixture = mountTree([node(root(1, 0))]);
      expect(treeOf(fixture).isFeedDrag({ data: root(2, 1) } as CdkDrag)).toBe(false);
    });
  });

  describe('search field', () => {
    it('renders on a wide screen', () => {
      const fixture = mount({ narrow: false });
      expect(fixture.nativeElement.querySelector('app-search-field')).toBeTruthy();
    });

    it('is absent on a narrow screen, where the mobile header owns search', () => {
      const fixture = mount({ narrow: true });
      expect(fixture.nativeElement.querySelector('app-search-field')).toBeNull();
    });

    it('forwards the settled term as the search output', () => {
      const fixture = mount({ narrow: false });
      const search = jest.fn();
      fixture.componentInstance.search.subscribe(search);

      const searchField = fixture.debugElement.query(
        (de) => de.name === 'app-search-field',
      )?.componentInstance;
      searchField.search.emit('cats');

      expect(search).toHaveBeenCalledWith('cats');
    });

    it('forwards searchLoading to the field, distinct from the subscriptions loading input', () => {
      const fixture = mount({ narrow: false, searchLoading: true });

      const searchField = fixture.debugElement.query(
        (de) => de.name === 'app-search-field',
      )?.componentInstance;

      expect(searchField.loading()).toBe(true);
    });
  });

  describe('sidebar head', () => {
    it('puts the search field, refresh, add feed, open a web page and hide sidebar into one card on a wide layout', () => {
      const element = mount({ narrow: false }).nativeElement as HTMLElement;
      const card = element.querySelector('.search-card')!;
      expect(card.querySelector('app-search-field.inset')).not.toBeNull();
      expect(
        [...card.querySelectorAll('.tool')].map((tool) => tool.getAttribute('aria-label')),
      ).toEqual(['Refresh', 'Add feed', 'Open a web page', 'Hide sidebar']);
      expect(element.querySelector('.drawer-head')).toBeNull();
    });

    it('titles the drawer Feeds and offers refresh, add feed, open a web page and close on a narrow layout', () => {
      const element = mount({ narrow: true }).nativeElement as HTMLElement;
      const head = element.querySelector('.drawer-head')!;
      expect(head.querySelector('.drawer-title')!.textContent?.trim()).toBe('Feeds');
      expect(
        [...head.querySelectorAll('.tool')].map((tool) => tool.getAttribute('aria-label')),
      ).toEqual(['Refresh', 'Add feed', 'Open a web page', 'Close sidebar']);
      expect(element.querySelector('.search-card')).toBeNull();
    });

    it('emits closeDrawer from the close button', () => {
      const fixture = mount({ narrow: true });
      const closed = jest.fn();
      fixture.componentInstance.closeDrawer.subscribe(closed);

      (fixture.nativeElement as HTMLElement)
        .querySelector<HTMLButtonElement>('.close-drawer')!
        .click();

      expect(closed).toHaveBeenCalledTimes(1);
    });
  });

  // The build/version link, the update badge and the trial countdown moved to
  // SidebarFootComponent; they are covered by sidebar-foot.component.spec.ts.

  describe('saved searches', () => {
    it('renders no saved-searches section when the list is empty', () => {
      const fixture = mount({ savedSearches: [] });
      expect(fixture.nativeElement.textContent).not.toContain('Saved searches');
    });

    it('renders collapsed by default, showing the header with the summed unread count', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
          {
            id: 2,
            slug: '2-space',
            term: 'space',
            wholeWord: false,
            phrase: false,
            position: 1,
            unreadCount: 4,
            memberCount: 4,
            includeInDigest: false,
          },
        ],
      });
      const text = fixture.nativeElement.textContent;
      expect(text).toContain('Saved searches');
      expect(text).not.toContain('climate');
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(0);
      const head = fixture.nativeElement.querySelector('.savedsearch-head')!;
      expect(head.querySelector('.count')?.textContent).toContain('7');
    });

    it('expands on a chevron click, revealing the term rows while keeping the summed count', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
          {
            id: 2,
            slug: '2-space',
            term: 'space',
            wholeWord: false,
            phrase: false,
            position: 1,
            unreadCount: 4,
            memberCount: 4,
            includeInDigest: false,
          },
        ],
      });
      const head: HTMLElement = fixture.nativeElement.querySelector('.savedsearch-head');
      const chevron: HTMLButtonElement = head.querySelector('.chevzone')!;
      expect(chevron.getAttribute('aria-expanded')).toBe('false');
      chevron.click();
      fixture.detectChanges();

      const text = fixture.nativeElement.textContent;
      expect(text).toContain('climate');
      expect(text).toContain('space');
      // The header keeps its summed unread count when expanded, the same way
      // a tag row keeps its own count — it does not disappear like the old
      // Task-12 behaviour.
      expect(head.querySelector('.count')?.textContent).toContain('7');
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(2);
      expect(chevron.getAttribute('aria-expanded')).toBe('true');
    });

    it('leads the head with the saved-search glyph and hangs the terms on the shared sublist', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
        ],
      });
      const head: HTMLElement = fixture.nativeElement.querySelector('.savedsearch-head');
      expect(head.querySelector('.section-link > app-icon')?.textContent?.trim()).toBe(
        'saved_search',
      );
      head.querySelector<HTMLButtonElement>('.chevzone')!.click();
      fixture.detectChanges();

      expect(fixture.nativeElement.querySelectorAll('.sublist > .savedsearch-item')).toHaveLength(
        1,
      );
    });

    it('navigates to the combined view instead of expanding', async () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
        ],
      });
      const label: HTMLAnchorElement = fixture.nativeElement.querySelector('.savedsearch-toggle')!;
      expect(label.tagName).toBe('A');

      label.click();
      await fixture.whenStable();
      fixture.detectChanges();

      expect(TestBed.inject(Router).url).toBe('/searches/saved/all');
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(0);
    });

    it('expands and collapses from the chevron', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
        ],
      });
      const chevron: HTMLButtonElement = fixture.nativeElement.querySelector(
        '.savedsearch-head .chevzone',
      );
      chevron.click();
      fixture.detectChanges();

      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(1);

      chevron.click();
      fixture.detectChanges();

      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(0);
    });

    it('marks the row active while the combined view is on screen', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
        ],
        selection: { kind: 'saved-searches', unread: false },
      });

      expect(fixture.nativeElement.querySelector('.savedsearch-head')!.classList).toContain(
        'current',
      );
    });

    it('also expands on a click of its trailing chevron button', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
        ],
      });
      const chevron: HTMLButtonElement = fixture.nativeElement.querySelector(
        '.savedsearch-head .chevzone',
      );
      chevron.click();
      fixture.detectChanges();

      expect(fixture.nativeElement.textContent).toContain('climate');
    });

    it('places the chevron in the same right-edge column as a tag chevron', () => {
      const node: TagNode = {
        tag: {
          id: 30,
          name: 'Tech',
          color: null,
          icon: null,
          position: 0,
          parentId: null,
          ...INCLUDED_EVERYWHERE,
        },
        subscriptions: [],
        children: [],
        unreadCount: 0,
        entryCount: 0,
        descendantCount: 0,
      };
      const fixture = mount({
        tagTree: [node],
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
        ],
      });
      const savedChev: HTMLElement = fixture.nativeElement.querySelector(
        '.savedsearch-head .chevzone',
      );
      const tagChev: HTMLElement = fixture.nativeElement.querySelector('.taghead .chevzone');
      expect(savedChev.className).toBe(tagChev.className);
    });

    // The header chevron follows the same convention as the Tags and Feeds
    // section chevrons: it points down (`expand_more`) when the list is open
    // and right (`chevron_right`) when it is collapsed — never up.
    it('points the header chevron down when expanded and right when collapsed', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 3,
            memberCount: 3,
            includeInDigest: false,
          },
        ],
      });
      const chevronIcon = (): string | null =>
        fixture.nativeElement.querySelector(
          '.savedsearch-head .chevzone .material-symbols-outlined',
        )?.textContent ?? null;

      expect(chevronIcon()).toBe('chevron_right');

      press(fixture, SAVED_CHEVRON);

      expect(chevronIcon()).toBe('expand_more');
    });

    it('shows a compact "W" pill on a whole-word row and none on a plain row', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: true,
            phrase: false,
            position: 0,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
          {
            id: 2,
            slug: '2-space',
            term: 'space',
            wholeWord: false,
            phrase: false,
            position: 1,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
        ],
      });
      press(fixture, SAVED_CHEVRON);

      const items = [...fixture.nativeElement.querySelectorAll('.savedsearch-item')];
      const wholeWordRow = items.find((item) => item.textContent?.includes('climate'))!;
      const plainRow = items.find((item) => item.textContent?.includes('space'))!;

      const badge = wholeWordRow.querySelector('.whole-word-badge')!;
      expect(badge.textContent?.trim()).toBe('W');
      expect(wholeWordRow.querySelector('.sr-only')?.textContent).toContain('Whole words');
      expect(plainRow.querySelector('.whole-word-badge')).toBeNull();
    });

    it('shows a compact "P" pill on a phrase row, with no quotes on the term', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate-change',
            term: 'climate change',
            wholeWord: false,
            phrase: true,
            position: 0,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
        ],
      });
      press(fixture, SAVED_CHEVRON);

      const row = fixture.nativeElement.querySelector('.savedsearch-item')!;
      expect(row.querySelector('.phrase-badge')?.textContent?.trim()).toBe('P');
      expect(row.querySelector('.sr-only')?.textContent).toContain('Phrase');
      // The mode rides in the pill, so the stored bare term shows without quotes.
      expect(row.querySelector('.saved-term')?.textContent?.trim()).toBe('climate change');
      expect(row.querySelector('.whole-word-badge')).toBeNull();
    });

    // The active row is decided by id, handed down by the shell. The sidebar
    // does NOT re-encode a term to string-match it against the selection: that
    // was a second, subtly different identity rule, and it disagreed with the
    // shell's whenever the whole-word signal was a tab or a no-break space.
    it('marks the row the shell names active, and only that one', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: true,
            phrase: false,
            position: 0,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
          {
            id: 2,
            slug: '2-space',
            term: 'space',
            wholeWord: false,
            phrase: false,
            position: 1,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
        ],
        selection: savedSearch(1),
      });
      press(fixture, SAVED_CHEVRON);

      const items = [...fixture.nativeElement.querySelectorAll('.savedsearch-item')];
      const active = items.filter((item) => item.classList.contains('active'));
      expect(active).toHaveLength(1);
      expect(active[0].textContent).toContain('climate');
    });

    it('marks no row active when the shell names none', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: true,
            phrase: false,
            position: 0,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
        ],
      });
      press(fixture, SAVED_CHEVRON);

      expect(fixture.nativeElement.querySelector('.savedsearch-item.active')).toBeNull();
    });

    it('links a saved search row to its slug path', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 42,
            slug: '42-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
        ],
      });
      press(fixture, SAVED_CHEVRON);

      const link: HTMLAnchorElement = fixture.nativeElement.querySelector('.savedsearch-item .nav');
      expect(link.getAttribute('href')).toContain('/searches/saved/42-climate');
    });

    it('links the saved-searches header to the combined path', () => {
      const fixture = mount({
        savedSearches: [
          {
            id: 1,
            slug: '1-climate',
            term: 'climate',
            wholeWord: false,
            phrase: false,
            position: 0,
            unreadCount: 0,
            memberCount: 0,
            includeInDigest: false,
          },
        ],
      });
      const head: HTMLAnchorElement = fixture.nativeElement.querySelector('.savedsearch-toggle');
      expect(head.getAttribute('href')).toContain('/searches/saved/all');
    });

    const openSaved = (fixture: ReturnType<typeof mount>) => {
      (
        fixture.nativeElement.querySelector('.savedsearch-head .chevzone') as HTMLButtonElement
      ).click();
      fixture.detectChanges();
    };
    const terms = (fixture: ReturnType<typeof mount>) =>
      Array.from(fixture.nativeElement.querySelectorAll('.savedsearch-item .saved-term')).map(
        (term) => (term as HTMLElement).textContent?.trim(),
      );
    const saved = (id: number, term: string, unreadCount: number): SavedSearchDto => ({
      id,
      slug: `${id}-saved`,
      term,
      wholeWord: false,
      phrase: false,
      position: 0,
      unreadCount,
      memberCount: unreadCount,
      includeInDigest: false,
    });

    it('orders saved searches unread-first, then by id descending', () => {
      const fixture = mount({
        savedSearches: [
          saved(1, 'oldest', 0),
          saved(2, 'busy', 5),
          saved(3, 'quiet', 0),
          saved(4, 'busier', 5),
        ],
      });
      openSaved(fixture);
      // unread>0 first, by count desc then id desc: busier(4,5), busy(2,5) -> id desc; then quiet(3,0), oldest(1,0)
      expect(terms(fixture)).toEqual(['busier', 'busy', 'quiet', 'oldest']);
    });

    it('moves a saved search down as soon as its count drops', () => {
      const fixture = mount({ savedSearches: [saved(1, 'a', 3), saved(2, 'b', 5)] });
      openSaved(fixture);
      expect(terms(fixture)).toEqual(['b', 'a']);
      fixture.componentRef.setInput('savedSearches', [saved(1, 'a', 3), saved(2, 'b', 1)]);
      fixture.detectChanges();
      expect(terms(fixture)).toEqual(['a', 'b']);
    });

    it('re-ranks immediately when a saved search is deleted (structural change)', () => {
      const fixture = mount({
        savedSearches: [saved(1, 'a', 3), saved(2, 'b', 5), saved(3, 'c', 4)],
      });
      openSaved(fixture); // b(5), c(4), a(3)
      fixture.componentRef.setInput('savedSearches', [saved(1, 'a', 3), saved(3, 'c', 4)]);
      fixture.detectChanges();
      expect(terms(fixture)).toEqual(['c', 'a']); // c(4) before a(3), no stale b
    });

    const many = Array.from({ length: 8 }, (_, index) =>
      saved(index + 1, `s${index + 1}`, 8 - index),
    );
    // counts 8..1, so id 1 (count 8) ... id 8 (count 1): already ranked by both keys.

    it('shows only six rows and a "Show more" link when there are more than six', () => {
      const fixture = mount({ savedSearches: many });
      openSaved(fixture);
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(6);
      const more = fixture.nativeElement.querySelector('.show-more') as HTMLButtonElement;
      expect(more).not.toBeNull();
      expect(more.textContent).toContain('Show 2 more');
    });

    it('reveals the full list on "Show more" and collapses again on "Show less"', () => {
      const fixture = mount({ savedSearches: many });
      openSaved(fixture);
      (fixture.nativeElement.querySelector('.show-more') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(8);
      expect(
        (fixture.nativeElement.querySelector('.show-more') as HTMLElement).textContent,
      ).toContain('Show less');
      (fixture.nativeElement.querySelector('.show-more') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(6);
    });

    it('shows no "Show more" link at exactly six saved searches', () => {
      const fixture = mount({ savedSearches: many.slice(0, 6) });
      openSaved(fixture);
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(6);
      expect(fixture.nativeElement.querySelector('.show-more')).toBeNull();
    });

    it('resets to the top six when the section is re-opened after expanding', () => {
      const fixture = mount({ savedSearches: many });
      openSaved(fixture);
      (fixture.nativeElement.querySelector('.show-more') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(8);
      openSaved(fixture); // close
      openSaved(fixture); // open again
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(6);
    });

    it('pins the active saved search as an extra row when it is outside the top six', () => {
      const fixture = mount({ savedSearches: many, selection: savedSearch(8) }); // id 8 has the lowest count -> last
      openSaved(fixture);
      const rows = fixture.nativeElement.querySelectorAll('.savedsearch-item');
      expect(rows.length).toBe(7); // top 6 + the pinned active
      const last = rows[rows.length - 1] as HTMLElement;
      expect(last.querySelector('.saved-term')?.textContent?.trim()).toBe('s8');
      expect(last.classList).toContain('active');
    });

    it('does not pin when the active search is already in the top six', () => {
      const fixture = mount({ savedSearches: many, selection: savedSearch(1) }); // id 1 has the highest count -> first
      openSaved(fixture);
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(6);
    });

    it('shows no duplicate pinned row once the list is expanded', () => {
      const fixture = mount({ savedSearches: many, selection: savedSearch(8) });
      openSaved(fixture);
      (fixture.nativeElement.querySelector('.show-more') as HTMLButtonElement).click();
      fixture.detectChanges();
      const rows = Array.from(
        fixture.nativeElement.querySelectorAll('.savedsearch-item .saved-term'),
      ).map((term) => (term as HTMLElement).textContent?.trim());
      expect(rows.length).toBe(8);
      expect(rows.filter((term) => term === 's8').length).toBe(1);
    });

    it('excludes the pinned active row from the hidden count', () => {
      const fixture = mount({ savedSearches: many, selection: savedSearch(8) });
      openSaved(fixture);
      // 8 total, 6 in the top + 1 pinned active on screen -> 1 hidden.
      expect(
        (fixture.nativeElement.querySelector('.show-more') as HTMLElement).textContent,
      ).toContain('Show 1 more');
    });

    it('shows a downward chevron on the "Show more" link and an upward one on "Show less"', () => {
      const fixture = mount({ savedSearches: many });
      openSaved(fixture);
      const moreButton = fixture.nativeElement.querySelector('.show-more') as HTMLElement;
      const moreIcon = moreButton.querySelector('app-icon') as HTMLElement;
      expect(moreIcon).not.toBeNull();
      expect(moreIcon.textContent).toContain('expand_more');

      moreButton.click();
      fixture.detectChanges();
      const lessButton = fixture.nativeElement.querySelector('.show-more') as HTMLElement;
      const lessIcon = lessButton.querySelector('app-icon') as HTMLElement;
      expect(lessIcon).not.toBeNull();
      expect(lessIcon.textContent).toContain('expand_less');
    });

    it('does not pin when the active id is absent from the saved-search list', () => {
      const fixture = mount({ savedSearches: many, selection: savedSearch(999) });
      openSaved(fixture);
      expect(fixture.nativeElement.querySelectorAll('.savedsearch-item').length).toBe(6);
    });
  });

  describe('followed stories in the digest (#3200)', () => {
    const followedStoriesOf = (
      fixture: ComponentFixture<SidebarComponent>,
    ): SidebarFollowedStoriesComponent =>
      fixture.debugElement.query(By.directive(SidebarFollowedStoriesComponent)).componentInstance;

    it('tells the followed stories whether the digest is on', () => {
      const fixture = mount({ savedSearches: [], digestOn: true });

      expect(followedStoriesOf(fixture).digestOn()).toBe(true);

      fixture.componentRef.setInput('digestOn', false);
      fixture.detectChanges();

      expect(followedStoriesOf(fixture).digestOn()).toBe(false);
    });
  });

  describe('a saved search’s row menu (#3200)', () => {
    const climate: SavedSearchDto = {
      id: 1,
      slug: '1-climate',
      term: 'climate',
      wholeWord: false,
      phrase: false,
      position: 0,
      unreadCount: 3,
      memberCount: 3,
      includeInDigest: false,
    };
    const space: SavedSearchDto = {
      id: 2,
      slug: '2-space',
      term: 'space',
      wholeWord: false,
      phrase: false,
      position: 1,
      unreadCount: 4,
      memberCount: 4,
      includeInDigest: true,
    };

    const mountRows = (over: Parameters<typeof mount>[0] = {}) => {
      const fixture = mount({ savedSearches: [climate, space], digestOn: true, ...over });
      press(fixture, SAVED_CHEVRON);
      return fixture;
    };
    const rowOf = (fixture: ComponentFixture<SidebarComponent>, term: string): HTMLElement =>
      [
        ...(fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>(
          '.savedsearch-item',
        ),
      ].find((row) => row.querySelector('.saved-term')?.textContent?.trim() === term)!;
    const openMenu = (fixture: ComponentFixture<SidebarComponent>, term: string): HTMLElement => {
      rowOf(fixture, term).querySelector<HTMLButtonElement>('.dots')!.click();
      fixture.detectChanges();
      return rowOf(fixture, term).querySelector<HTMLElement>('[role="menu"]')!;
    };
    const digestSwitch = (menu: HTMLElement): HTMLInputElement | null =>
      menu.querySelector<HTMLInputElement>('[role="menuitemcheckbox"]');

    it('marks a saved search in the digest, and only that one', () => {
      const fixture = mountRows();

      expect(fixture.nativeElement.querySelectorAll('app-digest-marker')).toHaveLength(1);
      expect(rowOf(fixture, 'space').querySelector('.nav > app-digest-marker + .count')).not.toBe(
        null,
      );
    });

    it('keeps an empty count beside the marker of a search with nothing unread', () => {
      const fixture = mountRows({ savedSearches: [{ ...space, unreadCount: 0 }] });

      expect(rowOf(fixture, 'space').querySelector('.count')?.textContent).toBe('');
    });

    it('offers the digest switch, a rule and the removal in the row menu', () => {
      const fixture = mountRows();

      const unmarked = openMenu(fixture, 'climate');
      expect(unmarked.closest('app-sidebar-row-menu')).not.toBeNull();
      expect(digestSwitch(unmarked)?.checked).toBe(false);
      expect(unmarked.textContent).toContain('Include in digest');
      expect(unmarked.querySelectorAll('hr')).toHaveLength(1);
      const removal = unmarked.querySelector('[role="menuitem"]');
      expect(removal?.textContent?.trim()).toBe('Remove saved search');
      expect(removal?.classList).toContain('danger');
      expect(rowOf(fixture, 'climate').querySelector('.dots')?.getAttribute('aria-label')).toBe(
        'Saved search actions',
      );

      expect(digestSwitch(openMenu(fixture, 'space'))?.checked).toBe(true);
    });

    it('flips the digest from the menu without a dialog', () => {
      const fixture = mountRows();
      const setIncludeInDigest = jest
        .spyOn(TestBed.inject(SavedSearchesStore), 'setIncludeInDigest')
        .mockImplementation(() => undefined);
      const dialog = jest.spyOn(TestBed.inject(Dialog), 'open');

      digestSwitch(openMenu(fixture, 'climate'))!.click();
      expect(setIncludeInDigest).toHaveBeenLastCalledWith(1, true);

      digestSwitch(openMenu(fixture, 'space'))!.click();
      expect(setIncludeInDigest).toHaveBeenLastCalledWith(2, false);
      expect(dialog).not.toHaveBeenCalled();
    });

    it('stays open after the digest was flipped', () => {
      const fixture = mountRows();
      jest
        .spyOn(TestBed.inject(SavedSearchesStore), 'setIncludeInDigest')
        .mockImplementation(() => undefined);

      digestSwitch(openMenu(fixture, 'climate'))!.click();
      fixture.detectChanges();

      expect(rowOf(fixture, 'climate').querySelector('[role="menu"]')).not.toBeNull();
    });

    it('shows neither switch nor marker while the digest is off', () => {
      const fixture = mountRows({ digestOn: false });
      const menu = openMenu(fixture, 'space');

      expect(digestSwitch(menu)).toBeNull();
      expect(menu.querySelector('hr')).toBeNull();
      expect(fixture.nativeElement.querySelector('app-digest-marker')).toBeNull();
      expect(menu.querySelector('[role="menuitem"]')?.textContent?.trim()).toBe(
        'Remove saved search',
      );
    });

    it('asks the shell to remove the search', () => {
      const fixture = mountRows();
      const emitted: number[] = [];
      fixture.componentInstance.removeSavedSearch.subscribe((id) => emitted.push(id));
      const menu = openMenu(fixture, 'climate');

      menu.querySelector<HTMLButtonElement>('[role="menuitem"]')!.click();
      fixture.detectChanges();

      expect(emitted).toEqual([1]);
      expect(fixture.nativeElement.querySelector('[role="menu"]')).toBeNull();
    });
  });

  describe('collapsible tag list', () => {
    const tagNode = tagNodeFixture;

    // The collapsed state persists in localStorage, so each test starts and
    // ends from a clean slate to keep the default-expanded assumption honest.
    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    // The borderless header chevron is its own `.section-chevron`, never the
    // bordered `.chevzone` box the tag rows carry.
    const headChevronIcon = (element: HTMLElement) =>
      element.querySelector('.tags-head .section-chevron .material-symbols-outlined')!.textContent;

    it('shows the tags expanded by default, with a downward chevron on the header', () => {
      const element = mount({ tagTree: [tagNode] }).nativeElement as HTMLElement;
      const head = element.querySelector('.tags-head')!;
      expect(head.textContent).toContain('Tags');
      expect(head.querySelector('.section-chevron')!.getAttribute('aria-expanded')).toBe('true');
      expect(headChevronIcon(element)).toBe('expand_more');
      expect(head.querySelector('.chevzone')).toBeNull();
      expect(element.querySelector('.tags .taghead')).not.toBeNull();
    });

    it('leads the Tags head with the tag icon in the favicon slot, so its label aligns', () => {
      const element = mount({ tagTree: [tagNode] }).nativeElement as HTMLElement;
      const leadIcon = element.querySelector('.tags-head .section-link > .favicon-slot');
      expect(leadIcon?.textContent?.trim()).toBe('sell');
    });

    it('collapses the list and points the chevron right when the chevron is clicked', () => {
      const fixture = mount({ tagTree: [tagNode] });
      const element = fixture.nativeElement as HTMLElement;
      (element.querySelector('.tags-head .section-chevron') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect(
        element.querySelector('.tags-head .section-chevron')!.getAttribute('aria-expanded'),
      ).toBe('false');
      expect(headChevronIcon(element)).toBe('chevron_right');
      expect(element.querySelector('.tags .taghead')).toBeNull();
      // The header itself stays put so the section can be reopened.
      expect(element.querySelector('.tags-head')).not.toBeNull();
    });

    it('also collapses via the trailing chevron button', () => {
      const fixture = mount({ tagTree: [tagNode] });
      const element = fixture.nativeElement as HTMLElement;
      (element.querySelector('.tags-head .section-chevron') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect(element.querySelector('.tags .taghead')).toBeNull();
    });

    it('leaves the untag list mounted but empty when every feed is tagged, so the card gap stays single', () => {
      const fixture = mount({ tagTree: [tagNodeFixture], untagged: [] });
      const element = fixture.nativeElement as HTMLElement;

      expect(element.querySelector('.feeds-card')!.classList).not.toContain('card');
      expect(element.querySelector('.feeds-card > .feedlist')!.matches(':empty')).toBe(true);

      fixture.componentInstance.dragging.set(true);
      fixture.detectChanges();

      expect(element.querySelector('.feeds-card')!.classList).toContain('card');
      expect(element.querySelector('.feeds-card > .feedlist')!.matches(':empty')).toBe(false);
    });

    it('restores the collapsed state on a fresh mount (persisted)', () => {
      const first = mount({ tagTree: [tagNode] });
      press(first, TAGS_CHEVRON);

      TestBed.resetTestingModule();
      const element = mount({ tagTree: [tagNode] }).nativeElement as HTMLElement;
      expect(
        element.querySelector('.tags-head .section-chevron')!.getAttribute('aria-expanded'),
      ).toBe('false');
      expect(element.querySelector('.tags .taghead')).toBeNull();
    });
  });

  describe('section header links', () => {
    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    it('links the Tags title to the combined tags list and shows its count', () => {
      const element = mount({ tagTree: [tagNodeFixture], groupUnread: { tags: 4, feeds: 0 } })
        .nativeElement as HTMLElement;
      const link = element.querySelector('.tags-head a.section-link') as HTMLAnchorElement;
      expect(link.getAttribute('href')).toContain('group=tags');
      expect(link.querySelector('.section-count')?.textContent?.trim()).toBe('4');
    });

    it('links the Feeds title to the combined feeds list and hides a zero count', () => {
      const element = mount({ untagged: [sub(1, 2)] }).nativeElement as HTMLElement;
      const link = element.querySelector('.feeds-head a.section-link') as HTMLAnchorElement;
      expect(link.getAttribute('href')).toContain('group=feeds');
      expect(link.querySelector('.section-count')).toBeNull();
    });

    it('opens the list from the title without collapsing the section', () => {
      const fixture = mount({ untagged: [sub(1, 2)] });
      const element = fixture.nativeElement as HTMLElement;
      (element.querySelector('.feeds-head a.section-link') as HTMLAnchorElement).click();
      fixture.detectChanges();
      expect(element.querySelector('.feedlist .feedrow')).not.toBeNull();
    });

    it("marks only the open group's head row current", () => {
      const selection: Selection = { kind: 'group', unread: true, group: 'feeds' };
      const element = mount({ tagTree: [tagNodeFixture], untagged: [sub(1, 2)], selection })
        .nativeElement as HTMLElement;
      expect(element.querySelector('.feeds-head.current')).not.toBeNull();
      expect(element.querySelector('.tags-head.current')).toBeNull();
    });
  });

  describe('collapsible feed list', () => {
    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    const headChevronIcon = (element: HTMLElement) =>
      element.querySelector('.feeds-head .section-chevron .material-symbols-outlined')!.textContent;

    it('shows the feeds expanded by default, with a downward chevron on the header', () => {
      const element = mount({ untagged: [sub(1, 2)] }).nativeElement as HTMLElement;
      const head = element.querySelector('.feeds-head')!;
      expect(head.textContent).toContain('Feeds');
      expect(head.querySelector('.section-chevron')!.getAttribute('aria-expanded')).toBe('true');
      expect(headChevronIcon(element)).toBe('expand_more');
      expect(element.querySelector('.feedlist .feedrow')).not.toBeNull();
    });

    it('collapses the untagged feeds and points the chevron right when the chevron is clicked', () => {
      const fixture = mount({ untagged: [sub(1, 2)] });
      const element = fixture.nativeElement as HTMLElement;
      (element.querySelector('.feeds-head .section-chevron') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect(headChevronIcon(element)).toBe('chevron_right');
      expect(element.querySelector('.feedlist .feedrow')).toBeNull();
      // The drop list itself stays mounted so an untag drag still has a target.
      expect(element.querySelector('.feedlist')).not.toBeNull();
    });

    it('also collapses via the trailing chevron button', () => {
      const fixture = mount({ untagged: [sub(1, 2)] });
      const element = fixture.nativeElement as HTMLElement;
      (element.querySelector('.feeds-head .section-chevron') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect(element.querySelector('.feedlist .feedrow')).toBeNull();
    });

    it('reveals the feeds while a drag is in progress, even when collapsed', () => {
      const fixture = mount({ untagged: [sub(1, 2)] });
      const element = fixture.nativeElement as HTMLElement;
      press(fixture, FEEDS_CHEVRON);
      expect(element.querySelector('.feedlist .feedrow')).toBeNull();

      fixture.componentInstance.dragging.set(true);
      fixture.detectChanges();
      expect(element.querySelector('.feedlist .feedrow')).not.toBeNull();
    });

    it('restores the collapsed state on a fresh mount (persisted)', () => {
      const first = mount({ untagged: [sub(1, 2)] });
      press(first, FEEDS_CHEVRON);

      TestBed.resetTestingModule();
      const element = mount({ untagged: [sub(1, 2)] }).nativeElement as HTMLElement;
      expect(
        element.querySelector('.feeds-head .section-chevron')!.getAttribute('aria-expanded'),
      ).toBe('false');
      expect(element.querySelector('.feedlist .feedrow')).toBeNull();
    });
  });
});

describe('for-you row', () => {
  // AiAvailabilityService and RecommendationsService are faked with plain
  // signals — structural typing accepts them in place of the readonly ones
  // the real services expose.
  function mountWithAi(ready: boolean, running = false, forYouUnread = 0) {
    const forYou = stubForYouCount();
    forYou.unread.set(forYouUnread);
    TestBed.configureTestingModule({
      imports: [SidebarComponent, provideTranslocoTesting()],
      providers: [
        { provide: ManageActions, useValue: manageActions },
        { provide: TagActions, useValue: tagActions },
        { provide: FollowedStoriesStore, useValue: { unfollow: jest.fn() } },
        provideRouter([]),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: AuthService, useValue: stubAuth(signal(account(null))) },
        { provide: LayoutService, useValue: { isCoarse: signal(false), isNarrow: signal(false) } },
        { provide: ActionSheet, useValue: { open: jest.fn(() => of(undefined)) } },
        { provide: AiAvailabilityService, useValue: { ready: signal(ready) } },
        {
          provide: RecommendationsService,
          useValue: { running: signal(running) },
        },
        provideFeatureCountStubs({ forYou }),
        provideTrendingCountStub(),
      ],
    });
    const fixture = TestBed.createComponent(SidebarComponent);
    fixture.componentRef.setInput('tagTree', []);
    fixture.componentRef.setInput('untagged', []);
    fixture.componentRef.setInput('totalUnread', 0);
    fixture.componentRef.setInput('selection', { kind: 'all', unread: true });
    fixture.componentRef.setInput('loading', false);
    fixture.componentRef.setInput('organising', false);
    fixture.detectChanges();
    return fixture;
  }

  it('is absent when AI is not ready', () => {
    const element = mountWithAi(false).nativeElement as HTMLElement;
    expect(element.querySelector('.nav.for-you')).toBeNull();
  });

  it('is present when AI is ready', () => {
    const element = mountWithAi(true).nativeElement as HTMLElement;
    expect(element.querySelector('.nav.for-you')).not.toBeNull();
  });

  it('pulses the icon while a recommendation run is in progress', () => {
    const element = mountWithAi(true, true).nativeElement as HTMLElement;
    expect(element.querySelector('.nav.for-you app-icon.pulse')).not.toBeNull();
  });

  it('shows the for-you item count as a badge', () => {
    const element = mountWithAi(true, false, 12).nativeElement as HTMLElement;
    expect(element.querySelector('.nav.for-you .count')!.textContent).toContain('12');
  });

  it('hides the badge when the for-you list is empty', () => {
    const element = mountWithAi(true, false, 0).nativeElement as HTMLElement;
    expect(element.querySelector('.nav.for-you .count')).toBeNull();
  });
});

describe('organise mode', () => {
  const tag: TagDto = {
    id: 1,
    name: 'News',
    color: null,
    icon: null,
    position: 0,
    parentId: null,
    ...INCLUDED_EVERYWHERE,
  };
  const tree: TagNode[] = [
    {
      tag,
      subscriptions: [sub(5)],
      children: [],
      unreadCount: 3,
      entryCount: 0,
      descendantCount: 0,
    },
  ];

  it('the Tags head carries a ⋯ that opens the Tags sheet while organising', () => {
    const fixture = mount({ coarse: true, organising: true, tagTree: tree, sheetChoice: 'new' });
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.feeds-head .dots')).toBeNull();

    element.querySelector<HTMLButtonElement>('.tags-head .dots')!.click();

    expect(TestBed.inject(ActionSheet).open).toHaveBeenCalledWith(
      expect.objectContaining({ title: 'Tags' }),
    );
    expect(tagActions.createTag).toHaveBeenCalledWith();
  });

  it('badges a hidden feed while organising too', () => {
    const fixture = mount({
      coarse: true,
      organising: true,
      untagged: [{ ...sub(9), includeInAllItems: false }],
    });
    press(fixture, FEEDS_CHEVRON);
    const element = fixture.nativeElement as HTMLElement;

    expect(
      element.querySelector('.feedrow .favicon-slot.hidden-feed .feed-exclusion-marker'),
    ).not.toBeNull();
  });

  it('offers the Organise switch on coarse pointers only', () => {
    const isCoarse = signal(false);
    TestBed.configureTestingModule({
      imports: [SidebarComponent, provideTranslocoTesting()],
      providers: [
        { provide: ManageActions, useValue: manageActions },
        { provide: TagActions, useValue: tagActions },
        { provide: FollowedStoriesStore, useValue: { unfollow: jest.fn() } },
        provideRouter([]),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: AuthService, useValue: stubAuth(signal(account(null))) },
        { provide: LayoutService, useValue: { isCoarse, isNarrow: signal(false) } },
        provideFeatureCountStubs(),
        provideTrendingCountStub(),
      ],
    });
    const fixture = TestBed.createComponent(SidebarComponent);
    fixture.componentRef.setInput('tagTree', []);
    fixture.componentRef.setInput('untagged', []);
    fixture.componentRef.setInput('totalUnread', 0);
    fixture.componentRef.setInput('selection', { kind: 'all', unread: true });
    fixture.componentRef.setInput('loading', false);
    fixture.componentRef.setInput('organising', false);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.organise')).toBeNull();

    isCoarse.set(true);
    fixture.detectChanges();
    const organiseSwitch = element.querySelector('.organise')!;
    expect(organiseSwitch.getAttribute('role')).toBe('switch');
    expect(organiseSwitch.getAttribute('aria-checked')).toBe('false');
    expect(organiseSwitch.textContent).toContain('Organise');
  });

  it('clicking the switch flips the organising model', () => {
    const fixture = mount({ coarse: true });
    (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>('.organise')!.click();
    fixture.detectChanges();
    expect(fixture.componentInstance.organising()).toBe(true);
    expect(
      (fixture.nativeElement as HTMLElement)
        .querySelector('.organise')!
        .getAttribute('aria-checked'),
    ).toBe('true');
  });

  it('organising hides the actions, global views, view controls and trial line', () => {
    const fixture = mount({
      coarse: true,
      organising: true,
      tagTree: tree,
      user: account(inDays(5)),
    });
    press(fixture, TAGS_CHEVRON);
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.tool')).toBeNull();
    expect(element.querySelector('.all-head')).toBeNull();
    expect(element.querySelector('app-view-controls')).toBeNull();
    expect(element.querySelector('.trial')).toBeNull();
    expect(element.querySelector('.version')).not.toBeNull();
    expect(element.querySelector('.tags')).not.toBeNull();
  });

  it('navigation mode keeps all of them', () => {
    const element = mount({
      coarse: true,
      tagTree: tree,
      user: account(inDays(5)),
    }).nativeElement as HTMLElement;
    expect(element.querySelector('.tool[aria-label="Refresh"]')).not.toBeNull();
    expect(element.querySelector('.all-head')).not.toBeNull();
    expect(element.querySelector('app-view-controls')).not.toBeNull();
    expect(element.querySelector('.trial')).not.toBeNull();
  });

  it('organising always shows the Feeds label as the untag drop target', () => {
    const element = mount({ coarse: true, organising: true, untagged: [] })
      .nativeElement as HTMLElement;
    expect(element.textContent).toContain('Feeds');
  });

  it('coarse navigation shows the trailing chevron and no inline menu', () => {
    const element = mount({ coarse: true, tagTree: tree }).nativeElement as HTMLElement;
    const zone = element.querySelector('.tag .chevzone')!;
    expect(zone).not.toBeNull();
    expect(zone.getAttribute('aria-expanded')).toBe('false');
    expect(element.querySelector('.tag .nav.grow')).not.toBeNull();
    expect(element.querySelector('.dots')).toBeNull();
  });

  it('the chevron zone expands the tag without navigating', () => {
    const fixture = mount({ coarse: true, tagTree: tree });
    const element = fixture.nativeElement as HTMLElement;
    element.querySelector<HTMLElement>('.tag .chevzone')!.click();
    fixture.detectChanges();
    expect(element.querySelector('.tagfeeds')).not.toBeNull();
    expect(element.querySelector('.tag .chevzone')!.getAttribute('aria-expanded')).toBe('true');
    expect(TestBed.inject(Router).url).toBe('/'); // expand must not select the tag
  });

  it('draws Favorites, Kept and Labels in their own card before Tags while organising (#2585)', () => {
    overrideLabels(1);
    const fixture = mount({ coarse: true, organising: true, tagTree: tree });
    const element = fixture.nativeElement as HTMLElement;
    const card = element.querySelector('app-sidebar-collection')!.closest('.card')!;

    expect(
      [...card.querySelectorAll('.collection-head .label')].map((label) =>
        label.textContent?.trim(),
      ),
    ).toEqual(['Favorites', 'Kept', 'Labels']);
    expect(card.querySelectorAll('.collection-head .dots')).toHaveLength(3);
    expect(card.nextElementSibling?.nextElementSibling?.querySelector('.tags-head')).not.toBeNull();
  });

  it('organise tag rows carry a handle, a body, ⋯ and a chevron that expands', () => {
    const fixture = mount({ coarse: true, organising: true, tagTree: tree });
    press(fixture, TAGS_CHEVRON);
    const element = fixture.nativeElement as HTMLElement;
    const row = element.querySelector('.tag')!;

    const ownClass = (child: Element) =>
      [...child.classList].find((name) => !name.startsWith('cdk-'));

    expect([...row.children].map(ownClass)).toEqual(['handle', 'rowbody', 'dots', 'chevzone']);
    expect(row.querySelector('.rowbody')!.tagName).toBe('BUTTON');
    expect(row.querySelector('.nav.grow')).toBeNull();
    expect(row.querySelector('.chevzone')!.getAttribute('aria-expanded')).toBe('false');

    row.querySelector<HTMLButtonElement>('.chevzone')!.click();
    fixture.detectChanges();

    expect(element.querySelector('.tag .chevzone')!.getAttribute('aria-expanded')).toBe('true');
    expect(element.querySelector('.tagfeeds .handle')).not.toBeNull();
  });

  it('swaps the drawer head for Organise and Done, and Done ends organising', () => {
    const fixture = mount({ coarse: true, organising: true, narrow: true });
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.drawer-head')).toBeNull();
    expect(element.querySelector('.organise-head .drawer-title')!.textContent?.trim()).toBe(
      'Organise',
    );
    expect(element.querySelector('.organise-hint')).not.toBeNull();

    element.querySelector<HTMLButtonElement>('.organise-done')!.click();
    fixture.detectChanges();

    expect(fixture.componentInstance.organising()).toBe(false);
    expect(element.querySelector('.drawer-head')).not.toBeNull();
  });

  it('collapses the Organise head once the sidebar scrolls, and restores it at the top', () => {
    const fixture = mount({ coarse: true, organising: true });
    const element = fixture.nativeElement as HTMLElement;
    const scroller = element.querySelector<HTMLElement>('.sidebar-body')!;
    const head = (): DOMTokenList => element.querySelector('.organise-head')!.classList;
    const scrollTo = (top: number): void => {
      scroller.scrollTop = top;
      scroller.dispatchEvent(new Event('scroll'));
      fixture.detectChanges();
    };

    expect(head()).not.toContain('collapsed');

    scrollTo(120);
    expect(head()).toContain('collapsed');

    scrollTo(0);
    expect(head()).not.toContain('collapsed');
  });

  it('keeps the Organise head outside the scroller, so iOS delivers a tap mid-fling', () => {
    const element = mount({ coarse: true, organising: true }).nativeElement as HTMLElement;

    expect(element.querySelector('.sidebar > .organise-head')).not.toBeNull();
  });

  describe('collapsed folders (#3257)', () => {
    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    const organise = (fixture: ComponentFixture<SidebarComponent>, organising: boolean): void => {
      fixture.componentRef.setInput('organising', organising);
      fixture.detectChanges();
    };
    const mountWithOpenTag = (): ComponentFixture<SidebarComponent> => {
      const fixture = mount({ coarse: true, tagTree: tree, untagged: [sub(9)] });
      fixture.componentInstance.expanded.set(new Set([1]));
      fixture.detectChanges();
      return fixture;
    };
    const expandedState = (element: HTMLElement, selector: string): string | null =>
      element.querySelector(selector)!.getAttribute('aria-expanded');

    it('starts organising with Tags, Feeds and every tag collapsed, whatever the drawer has open', () => {
      const fixture = mountWithOpenTag();
      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('.tagfeeds')).not.toBeNull();

      organise(fixture, true);

      expect(element.querySelector('.taghead')).toBeNull();
      expect(element.querySelector('.feedlist .feedrow')).toBeNull();
      expect(expandedState(element, TAGS_CHEVRON)).toBe('false');
      expect(expandedState(element, FEEDS_CHEVRON)).toBe('false');

      press(fixture, TAGS_CHEVRON);

      expect(expandedState(element, TAGS_CHEVRON)).toBe('true');
      expect(expandedState(element, '.taghead .chevzone')).toBe('false');
      expect(element.querySelector('.tagfeeds')).toBeNull();
      expect(element.querySelector('.feedlist .feedrow')).toBeNull();
    });

    it('opens Tags from the title too', () => {
      const fixture = mount({ coarse: true, organising: true, tagTree: tree });
      const element = fixture.nativeElement as HTMLElement;
      const title = '.tags-head button.section-link';
      expect(expandedState(element, title)).toBe('false');
      expect(element.querySelector(`${title} .label`)!.textContent?.trim()).toBe('Tags');

      press(fixture, title);
      expect(element.querySelector('.taghead')).not.toBeNull();
      expect(expandedState(element, title)).toBe('true');

      press(fixture, title);
      expect(element.querySelector('.taghead')).toBeNull();
    });

    it('opens a tag from its name', () => {
      const fixture = mount({ coarse: true, organising: true, tagTree: tree });
      const element = fixture.nativeElement as HTMLElement;
      press(fixture, TAGS_CHEVRON);

      press(fixture, '.tag button.rowbody');

      expect(element.querySelector('.tagfeeds')).not.toBeNull();
      expect(expandedState(element, '.tag button.rowbody')).toBe('true');
      expect(TestBed.inject(Router).url).toBe('/');
    });

    it('collapses everything again on the next start, and leaves the drawer as it was', () => {
      const fixture = mountWithOpenTag();
      const element = fixture.nativeElement as HTMLElement;
      organise(fixture, true);
      press(fixture, TAGS_CHEVRON);
      press(fixture, '.tag .chevzone');
      press(fixture, FEEDS_CHEVRON);
      expect(element.querySelector('.feedlist .feedrow')).not.toBeNull();

      organise(fixture, false);

      expect(element.querySelector('.tagfeeds')).not.toBeNull();
      expect(element.querySelector('.feedlist .feedrow')).not.toBeNull();
      expect(localStorage.getItem('sfr.tags.collapsed')).toBeNull();
      expect(localStorage.getItem('sfr.feeds.collapsed')).toBeNull();

      organise(fixture, true);

      expect(element.querySelector('.taghead')).toBeNull();
      expect(element.querySelector('.feedlist .feedrow')).toBeNull();
      press(fixture, TAGS_CHEVRON);
      expect(element.querySelector('.tagfeeds')).toBeNull();
    });

    it('shows the untagged feeds as soon as a feed drag starts with Feeds collapsed', () => {
      const fixture = mount({ coarse: true, organising: true, untagged: [sub(9)] });
      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('.feedlist .feedrow')).toBeNull();

      fixture.componentInstance.onFeedDragStart();
      expect(element.querySelector('.feedlist .feedrow')).not.toBeNull();

      fixture.componentInstance.onDragEnd();
      fixture.detectChanges();
      expect(element.querySelector('.feedlist .feedrow')).toBeNull();
    });

    it('shows the drop hint as soon as a feed drag starts with Feeds collapsed and empty', () => {
      const fixture = mount({ coarse: true, organising: true, untagged: [] });
      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('.dropzone-hint')).toBeNull();

      fixture.componentInstance.onFeedDragStart();

      expect(element.querySelector('.feedlist .dropzone-hint')).not.toBeNull();
    });

    it('keeps the collections and their card when organising starts', () => {
      const fixture = mount({ coarse: true });
      const element = fixture.nativeElement as HTMLElement;
      const favorites = element.querySelector('app-sidebar-collection')!;
      const card = favorites.closest('.card')!;

      organise(fixture, true);

      expect(element.querySelector('app-sidebar-collection')).toBe(favorites);
      expect(favorites.closest('.card')).toBe(card);
      expect([...card.classList]).toEqual(['card', 'views-group']);
    });
  });

  describe('saved searches and followed stories (#3257)', () => {
    const climate = aSavedSearch({ term: 'climate' });
    const mountLists = (
      over: Parameters<typeof mount>[0] = {},
    ): ComponentFixture<SidebarComponent> => {
      const fixture = mount({ coarse: true, tagTree: tree, savedSearches: [climate], ...over });
      fixture.componentRef.setInput('followedStories', [aFollowedStory()]);
      fixture.detectChanges();
      return fixture;
    };
    const digestCard = (fixture: ComponentFixture<SidebarComponent>): Element =>
      (fixture.nativeElement as HTMLElement)
        .querySelector('app-sidebar-saved-searches')!
        .closest('.card')!;

    it('puts them in one card between the collections and Tags while organising', () => {
      const fixture = mountLists({
        organising: true,
        yourStream: { available: true, unreadCount: 0, entryCount: 9 },
      });
      TestBed.inject(AiAvailabilityService).apply({
        ready: true,
        model: 'model',
        capabilities: null,
      });
      fixture.detectChanges();
      const card = digestCard(fixture);

      expect(
        [...card.querySelectorAll('.folder-head .label')].map((label) => label.textContent?.trim()),
      ).toEqual(['Saved searches', 'Followed stories']);
      expect(card.querySelector('app-sidebar-views')).toBeNull();
      expect([...card.classList]).toEqual(['card', 'views-group']);
      expect(card.previousElementSibling?.querySelector('app-sidebar-collection')).not.toBeNull();
      expect(card.nextElementSibling?.querySelector('.tags-head')).not.toBeNull();
    });

    it('forwards the removal of a saved search while organising', () => {
      const fixture = mountLists({ organising: true, sheetChoice: 'remove' });
      const removed: number[] = [];
      fixture.componentInstance.removeSavedSearch.subscribe((id) => removed.push(id));

      press(fixture, SAVED_CHEVRON);
      press(fixture, '.savedsearch-item .dots');

      expect(removed).toEqual([climate.id]);
    });

    it('keeps the digest rows inert offline while organising', () => {
      expect(
        digestCard(mountLists({ organising: true, offline: true })).hasAttribute('inert'),
      ).toBe(true);
    });

    it('keeps saved searches open in the drawer after organising', () => {
      const fixture = mountLists();
      const element = fixture.nativeElement as HTMLElement;
      press(fixture, SAVED_CHEVRON);
      expect(element.querySelector('.savedsearch-item')).not.toBeNull();

      fixture.componentRef.setInput('organising', true);
      fixture.detectChanges();
      expect(element.querySelector('.savedsearch-item')).toBeNull();

      fixture.componentRef.setInput('organising', false);
      fixture.detectChanges();
      expect(element.querySelector('.savedsearch-item')).not.toBeNull();
    });
  });

  describe('organise layout', () => {
    afterEach(() => localStorage.clear());

    it('keeps the section heads neutral while organising, even for the open group', () => {
      const selection: Selection = { kind: 'group', unread: true, group: 'tags' };
      const element = mount({ coarse: true, organising: true, tagTree: tree, selection })
        .nativeElement as HTMLElement;

      expect(element.querySelector('.tags-head')).not.toBeNull();
      expect(element.querySelector('.section-head.current')).toBeNull();
    });
  });

  it('the tag dots open the action sheet and route the choice', () => {
    const fixture = mount({ coarse: true, organising: true, tagTree: tree, sheetChoice: 'delete' });
    press(fixture, TAGS_CHEVRON);
    const deleted = jest.fn();
    tagActions.deleteTag.mockImplementation(deleted);
    fixture.nativeElement.querySelector('.tag .dots').click();
    const sheet = TestBed.inject(ActionSheet);
    expect(sheet.open).toHaveBeenCalledWith({
      title: 'News',
      actions: [
        { id: 'edit', label: 'Edit tag', symbol: 'edit' },
        { id: 'createHere', label: 'Create tag here', symbol: 'add' },
        { id: 'moveUp', label: 'Move up', symbol: 'arrow_upward', disabled: true },
        { id: 'moveDown', label: 'Move down', symbol: 'arrow_downward', disabled: true },
        ACTION_SHEET_DIVIDER,
        expect.objectContaining({ id: 'allItems', label: 'Show in All items' }),
        expect.objectContaining({ id: 'forYou', label: 'Show in For You' }),
        expect.objectContaining({ id: 'yourStream', label: 'Show in Your stream' }),
        expect.objectContaining({ id: 'savedSearches', label: 'Show in saved searches' }),
        expect.objectContaining({ id: 'trending', label: 'Show in Trending' }),
        ACTION_SHEET_DIVIDER,
        { id: 'delete', label: 'Delete tag', symbol: 'delete', danger: true },
      ],
    });
    expect(deleted).toHaveBeenCalledWith(tag);
  });

  it('the feed dots offer edit, the five switches, and unsubscribe', () => {
    const fixture = mount({
      coarse: true,
      organising: true,
      untagged: [sub(9)],
      sheetChoice: 'edit',
    });
    press(fixture, FEEDS_CHEVRON);
    const edited = jest.fn();
    manageActions.editSubscription.mockImplementation(edited);
    fixture.nativeElement.querySelector('.feedrow .dots').click();
    const sheet = TestBed.inject(ActionSheet);
    expect(sheet.open).toHaveBeenCalledWith({
      title: 's9',
      actions: [
        { id: 'edit', label: 'Edit feed' },
        ACTION_SHEET_DIVIDER,
        expect.objectContaining({ id: 'allItems', label: 'Show in All items' }),
        expect.objectContaining({ id: 'forYou', label: 'Show in For You' }),
        expect.objectContaining({ id: 'yourStream', label: 'Show in Your stream' }),
        expect.objectContaining({ id: 'savedSearches', label: 'Show in saved searches' }),
        expect.objectContaining({ id: 'trending', label: 'Show in Trending' }),
        ACTION_SHEET_DIVIDER,
        { id: 'unsubscribe', label: 'Unsubscribe', danger: true },
      ],
    });
    expect(edited).toHaveBeenCalledWith(expect.objectContaining({ id: 9 }));
  });

  it('routes each feed sheet switch to its own setter and nothing else', () => {
    const fixture = mount({ coarse: true, organising: true, untagged: [sub(9)] });
    press(fixture, FEEDS_CHEVRON);
    fixture.nativeElement.querySelector('.feedrow .dots').click();
    const checks = (
      (TestBed.inject(ActionSheet).open as jest.Mock).mock.calls[0][0] as ActionSheetData
    ).actions.filter((item): item is ActionSheetCheck => 'toggle' in item);

    checks.forEach((check) => check.toggle());

    expect(manageActions.setInclusion).toHaveBeenCalledWith(
      expect.objectContaining({ id: 9 }),
      'allItems',
      false,
    );
    expect(manageActions.setInclusion).toHaveBeenCalledWith(
      expect.objectContaining({ id: 9 }),
      'forYou',
      false,
    );
    expect(manageActions.setInclusion).toHaveBeenCalledWith(
      expect.objectContaining({ id: 9 }),
      'yourStream',
      false,
    );
    expect(manageActions.setInclusion).toHaveBeenCalledWith(
      expect.objectContaining({ id: 9 }),
      'savedSearches',
      false,
    );
    expect(manageActions.setInclusion).toHaveBeenCalledWith(
      expect.objectContaining({ id: 9 }),
      'trending',
      false,
    );
    expect(manageActions.unsubscribe).not.toHaveBeenCalled();
  });

  it('routes the tag edit choice to editTag and only that', () => {
    const fixture = mount({ coarse: true, organising: true, tagTree: tree, sheetChoice: 'edit' });
    press(fixture, TAGS_CHEVRON);
    const edited = jest.fn();
    const deleted = jest.fn();
    tagActions.editTag.mockImplementation(edited);
    tagActions.deleteTag.mockImplementation(deleted);
    fixture.nativeElement.querySelector('.tag .dots').click();
    expect(edited).toHaveBeenCalledWith(tag);
    expect(deleted).not.toHaveBeenCalled();
  });

  it('routes the feed unsubscribe choice to unsubscribe and only that', () => {
    const fixture = mount({
      coarse: true,
      organising: true,
      untagged: [sub(9)],
      sheetChoice: 'unsubscribe',
    });
    press(fixture, FEEDS_CHEVRON);
    const unsubscribed = jest.fn();
    const edited = jest.fn();
    manageActions.unsubscribe.mockImplementation(unsubscribed);
    manageActions.editSubscription.mockImplementation(edited);
    fixture.nativeElement.querySelector('.feedrow .dots').click();
    expect(unsubscribed).toHaveBeenCalledWith(expect.objectContaining({ id: 9 }));
    expect(edited).not.toHaveBeenCalled();
  });

  it('a dismissed sheet emits nothing', () => {
    const fixture = mount({
      coarse: true,
      organising: true,
      tagTree: tree,
      sheetChoice: undefined,
    });
    press(fixture, TAGS_CHEVRON);
    const emitted = jest.fn();
    tagActions.editTag.mockImplementation(emitted);
    tagActions.deleteTag.mockImplementation(emitted);
    fixture.nativeElement.querySelector('.tag .dots').click();
    expect(TestBed.inject(ActionSheet).open).toHaveBeenCalled();
    expect(emitted).not.toHaveBeenCalled();
  });

  it('resets organising when the pointer stops being coarse', () => {
    const isCoarse = signal(true);
    TestBed.configureTestingModule({
      imports: [SidebarComponent, provideTranslocoTesting()],
      providers: [
        { provide: ManageActions, useValue: manageActions },
        { provide: TagActions, useValue: tagActions },
        { provide: FollowedStoriesStore, useValue: { unfollow: jest.fn() } },
        provideRouter([]),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: AuthService, useValue: stubAuth(signal(account(null))) },
        { provide: LayoutService, useValue: { isCoarse, isNarrow: signal(false) } },
        { provide: ActionSheet, useValue: { open: jest.fn(() => of(undefined)) } },
        provideFeatureCountStubs(),
        provideTrendingCountStub(),
      ],
    });
    const fixture = TestBed.createComponent(SidebarComponent);
    fixture.componentRef.setInput('tagTree', tree);
    fixture.componentRef.setInput('untagged', []);
    fixture.componentRef.setInput('totalUnread', 0);
    fixture.componentRef.setInput('selection', { kind: 'all', unread: true });
    fixture.componentRef.setInput('loading', false);
    fixture.componentRef.setInput('organising', true);
    fixture.detectChanges();
    press(fixture, TAGS_CHEVRON);
    expect((fixture.nativeElement as HTMLElement).querySelector('.tag .handle')).not.toBeNull();

    isCoarse.set(false);
    fixture.detectChanges();
    // The exit switch only renders on coarse pointers, so a stuck true would
    // leave the organise DOM with no way out — the component resets instead.
    expect(fixture.componentInstance.organising()).toBe(false);
    expect((fixture.nativeElement as HTMLElement).querySelector('.tag .handle')).toBeNull();
    expect((fixture.nativeElement as HTMLElement).querySelector('.tag .chevzone')).not.toBeNull();
  });

  it('locks dragging in coarse navigation mode and frees it while organising', () => {
    function mountWithLayout(coarse: boolean, organising: boolean) {
      TestBed.resetTestingModule();
      TestBed.configureTestingModule({
        imports: [SidebarComponent, provideTranslocoTesting()],
        providers: [
          { provide: ManageActions, useValue: manageActions },
          { provide: TagActions, useValue: tagActions },
          { provide: FollowedStoriesStore, useValue: { unfollow: jest.fn() } },
          provideRouter([]),
          provideHttpClient(),
          provideHttpClientTesting(),
          { provide: API_BASE_URL, useValue: 'https://api.test' },
          { provide: AuthService, useValue: stubAuth(signal(account(null))) },
          {
            provide: LayoutService,
            useValue: { isCoarse: signal(coarse), isNarrow: signal(false) },
          },
          { provide: ActionSheet, useValue: { open: jest.fn(() => of(undefined)) } },
          provideFeatureCountStubs(),
          provideTrendingCountStub(),
        ],
      });
      const fixture = TestBed.createComponent(SidebarComponent);
      fixture.componentRef.setInput('tagTree', tree);
      fixture.componentRef.setInput('untagged', []);
      fixture.componentRef.setInput('totalUnread', 0);
      fixture.componentRef.setInput('selection', { kind: 'all', unread: true });
      fixture.componentRef.setInput('loading', false);
      fixture.componentRef.setInput('organising', organising);
      fixture.detectChanges();
      return fixture;
    }

    const nav = mountWithLayout(true, false);
    expect(nav.debugElement.query(By.directive(CdkDrag)).injector.get(CdkDrag).disabled).toBe(true);
    const org = mountWithLayout(true, true);
    press(org, TAGS_CHEVRON);
    expect(org.debugElement.query(By.directive(CdkDrag)).injector.get(CdkDrag).disabled).toBe(
      false,
    );
    expect(org.componentInstance.dragDelay()).toBe(0);
    const desktop = mountWithLayout(false, false);
    expect(desktop.debugElement.query(By.directive(CdkDrag)).injector.get(CdkDrag).disabled).toBe(
      false,
    );
    expect(desktop.componentInstance.dragDelay()).toEqual({ touch: 180, mouse: 0 });
  });

  it('desktop shows the trailing chevron, inline menu and popover', () => {
    const element = mount({ tagTree: tree }).nativeElement as HTMLElement;
    expect(element.querySelector('.tag .chevzone')).not.toBeNull();
    expect(element.querySelector('.handle')).toBeNull();
    expect(element.querySelector('.rowmenu .dots')).not.toBeNull();
  });

  describe('collapse button', () => {
    beforeEach(() => localStorage.clear());

    it('shows a collapse button on a wide layout', () => {
      const element = mount().nativeElement as HTMLElement;
      expect(element.querySelector('.collapse[aria-label="Hide sidebar"]')).not.toBeNull();
    });

    it('omits the collapse button on a narrow layout', () => {
      const element = mount({ narrow: true }).nativeElement as HTMLElement;
      expect(element.querySelector('.collapse')).toBeNull();
    });

    it('omits the collapse button while organising', () => {
      // Organise mode only holds on a coarse pointer; a fine pointer resets it.
      const element = mount({ organising: true, coarse: true }).nativeElement as HTMLElement;
      expect(element.querySelector('.collapse')).toBeNull();
    });

    it('hides the sidebar when the collapse button is clicked', () => {
      const fixture = mount();
      const element = fixture.nativeElement as HTMLElement;
      (element.querySelector('.collapse') as HTMLButtonElement).click();
      expect(TestBed.inject(SidebarVisibilityService).hidden()).toBe(true);
    });

    it('focuses the collapse button without scrolling the page when the sidebar returns', () => {
      const fixture = mount();
      const visibility = TestBed.inject(SidebarVisibilityService);
      visibility.hide();
      fixture.detectChanges();
      const collapse = (fixture.nativeElement as HTMLElement).querySelector(
        '.collapse',
      ) as HTMLButtonElement;
      const focus = jest.spyOn(collapse, 'focus');

      visibility.show();
      fixture.detectChanges();

      expect(focus).toHaveBeenCalledWith({ preventScroll: true });
    });
  });

  describe('social sections', () => {
    const section: SocialSection = {
      network: 'bluesky',
      networkAccounts: [],
      groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([], 0) },
      unreadCount: 2,
      entryCount: 0,
      saved: null,
      showsHandles: false,
      accounts: [
        {
          accountId: 3,
          handle: '@alice.bsky.social',
          subscriptions: [
            {
              ...sub(9, 2),
              title: 'Home',
              social: { network: 'bluesky', accountId: 3, kind: 'home' },
            },
          ],
        },
      ],
    };
    const node: TagNode = {
      tag: {
        id: 20,
        name: 'Tech',
        color: null,
        icon: null,
        position: 0,
        parentId: null,
        ...INCLUDED_EVERYWHERE,
      },
      subscriptions: [],
      children: [],
      unreadCount: 0,
      entryCount: 0,
      descendantCount: 0,
    };

    beforeEach(() => localStorage.clear());
    afterEach(() => localStorage.clear());

    it("gives each network's bell its own count", () => {
      const networkAccounts: SocialAccountRefDto[] = [
        {
          id: 3,
          network: 'bluesky',
          handle: '@alice.bsky.social',
          status: 'connected',
          serviceUrl: 'https://example.test',
        },
      ];
      const fixture = mount({
        socialSections: [
          { ...section, networkAccounts },
          { ...section, network: 'mastodon', networkAccounts },
        ],
        notificationCounts: new Map([['bluesky', 4]]),
      });

      const bells = fixture.debugElement.queryAll(By.directive(SidebarNotificationsBellComponent));

      expect(bells.map((bell) => bell.componentInstance.count())).toEqual([4, 0]);
    });

    it("start a post on a network from its '+', giving the drawer way first", () => {
      textPosts.open.mockReset();
      const order: string[] = [];
      textPosts.open.mockImplementation((network: string) => order.push(`open ${network}`));
      const fixture = mount({
        narrow: true,
        socialSections: [
          {
            ...section,
            networkAccounts: [
              {
                id: 3,
                network: 'bluesky',
                handle: '@alice.bsky.social',
                status: 'connected',
                serviceUrl: 'https://bsky.social',
              },
            ],
          },
        ],
      });
      fixture.componentInstance.closeDrawer.subscribe(() => order.push('close drawer'));

      (fixture.nativeElement as HTMLElement)
        .querySelector<HTMLButtonElement>('app-sidebar-compose-button button')!
        .click();

      expect(order).toEqual(['close drawer', 'open bluesky']);
    });

    it('come last, after the tags and the untagged feeds', () => {
      const element = mount({ tagTree: [node], untagged: [sub(4)], socialSections: [section] })
        .nativeElement as HTMLElement;
      const social = element.querySelector('app-sidebar-social-section') as Element;
      const tags = element.querySelector('.tags-head') as Element;
      const feeds = element.querySelector('.feedlist') as Element;

      expect(tags.compareDocumentPosition(social) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(feeds.compareDocumentPosition(social) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('stay while organising, their rows managed through the sheet but never dragged', () => {
      const fixture = mount({
        organising: true,
        coarse: true,
        socialSections: [section],
        sheetChoice: 'edit',
      });
      const social = (fixture.nativeElement as HTMLElement).querySelector(
        'app-sidebar-social-section',
      ) as HTMLElement;
      const edited = jest.fn();
      manageActions.editSubscription.mockImplementation(edited);

      press(fixture, 'app-sidebar-social-section .section-chevron');
      social.querySelector<HTMLButtonElement>('.feedrow .dots')!.click();

      expect(social.querySelector('.handle')).toBeNull();
      expect(edited).toHaveBeenCalledWith(section.accounts[0].subscriptions[0]);
    });
  });
});

/** The sidebar's label store with this many labelled articles; the returned signal changes the number. */
function overrideLabels(count: number, labels: LabelTally[] = []): WritableSignal<number> {
  const labeledCount = signal(count);
  TestBed.overrideProvider(LabelsStore, {
    useValue: {
      labels: signal(labels),
      unlabeled: signal({ favoriteCount: 0, keptCount: 0 }),
      labeledCount,
      unreadLabeledCount: signal(0),
      order: signal(new Map<number, number>()),
    },
  });
  return labeledCount;
}

describe('sidebar Labels entry (#3215)', () => {
  const labelsEntry = (fixture: ComponentFixture<SidebarComponent>): Element | null =>
    (fixture.nativeElement as HTMLElement).querySelector(
      'app-sidebar-collection[collection="labeled"]',
    );

  it.each([false, true])(
    'shows only while an article has a label (organising: %s)',
    (organising) => {
      const labeledCount = overrideLabels(0);
      const fixture = mount({ organising });
      expect(labelsEntry(fixture)).toBeNull();

      labeledCount.set(1);
      fixture.detectChanges();
      expect(labelsEntry(fixture)).not.toBeNull();

      labeledCount.set(0);
      fixture.detectChanges();
      expect(labelsEntry(fixture)).toBeNull();
    },
  );
});

describe('sidebar offline (#2830)', () => {
  const inert = (element: Element | null): boolean => element?.closest('[inert]') != null;

  it('greys out and makes inert every section but Kept', () => {
    overrideLabels(1);
    const element = mount({ offline: true, tagTree: [tagNodeFixture], untagged: [sub(4)] })
      .nativeElement as HTMLElement;
    expect(element.querySelector('nav.sidebar')!.classList).toContain('offline');
    expect(inert(element.querySelector('app-sidebar-collection[collection="kept"]'))).toBe(false);
    expect(inert(element.querySelector('app-sidebar-collection[collection="favorites"]'))).toBe(
      true,
    );
    expect(inert(element.querySelector('app-sidebar-collection[collection="labeled"]'))).toBe(true);
    expect(inert(element.querySelector('app-sidebar-views'))).toBe(true);
    expect(inert(element.querySelector('app-sidebar-saved-searches'))).toBe(true);
    expect(inert(element.querySelector('.tags-head'))).toBe(true);
    expect(inert(element.querySelector('.feeds-card'))).toBe(true);
    expect(inert(element.querySelector('.search-card app-search-field'))).toBe(true);
    expect(inert(element.querySelector('.search-card [aria-label="Refresh"]'))).toBe(true);
    expect(inert(element.querySelector('.search-card [aria-label="Add feed"]'))).toBe(true);
    expect(inert(element.querySelector('.search-card [aria-label="Open a web page"]'))).toBe(true);
    expect(inert(element.querySelector('.search-card .collapse'))).toBe(false);
  });

  it('makes the Labels block inert while organising too (#3215)', () => {
    overrideLabels(1);
    const element = mount({ offline: true, organising: true }).nativeElement as HTMLElement;

    expect(inert(element.querySelector('app-sidebar-collection[collection="labeled"]'))).toBe(true);
    expect(inert(element.querySelector('app-sidebar-collection[collection="kept"]'))).toBe(false);
  });

  it("keeps Kept's label folders usable", () => {
    overrideLabels(2, [aLabelTally({ favoriteCount: 1, keptCount: 1, articleCount: 2 })]);
    const fixture = mount({ offline: true });
    const kept = (fixture.nativeElement as HTMLElement).querySelector(
      'app-sidebar-collection[collection="kept"]',
    )!;
    kept.querySelector<HTMLButtonElement>('.chevzone')!.click();
    fixture.detectChanges();

    const folder = kept.querySelector<HTMLAnchorElement>('.label-row a')!;
    expect(folder.textContent).toContain('Work');
    expect(inert(folder)).toBe(false);
  });

  it('makes the drawer tools inert on a narrow layout, not its close button', () => {
    const element = mount({ offline: true, narrow: true }).nativeElement as HTMLElement;
    expect(inert(element.querySelector('.drawer-head [aria-label="Refresh"]'))).toBe(true);
    expect(inert(element.querySelector('.drawer-head [aria-label="Open a web page"]'))).toBe(true);
    expect(inert(element.querySelector('.drawer-head .close-drawer'))).toBe(false);
  });

  it('leaves everything usable online', () => {
    const element = mount({ tagTree: [tagNodeFixture], untagged: [sub(4)] })
      .nativeElement as HTMLElement;
    expect(element.querySelector('nav.sidebar')!.classList).not.toContain('offline');
    expect(element.querySelector('[inert]')).toBeNull();
  });
});
