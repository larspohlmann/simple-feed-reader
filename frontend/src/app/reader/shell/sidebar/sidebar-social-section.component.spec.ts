import { TextPostComposer } from '../../social/text-post-composer.service';
import { signal } from '@angular/core';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { TranslocoService } from '@jsverse/transloco';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { API_BASE_URL } from '../../../core/api';
import {
  ActionSheetAction,
  ActionSheetCheck,
} from '../../../shared/action-sheet/action-sheet.component';
import { ManageActions } from '../../feeds/manage/manage-actions.service';
import { LayoutService } from '../../layout.service';
import { SubscriptionDto } from '../../models';
import { ExclusionSurface } from '../../feed-exclusions';
import { Selection } from '../../query/query';
import { SocialNetworkName } from '../../../core/social-network';
import { SocialSection, socialFeedGroup } from '../../state/social-sections';
import { makeSubscription } from '../../testing/subscription.factory';
import { OrganiseFolders } from './organise-folders.service';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarSocialSectionComponent } from './sidebar-social-section.component';

const person = (id: number, title: string): SubscriptionDto =>
  makeSubscription({ id, title, social: { network: 'bluesky', accountId: null, kind: 'profile' } });

const feed = (
  id: number,
  kind: 'home' | 'list',
  over: Partial<SubscriptionDto> = {},
): SubscriptionDto =>
  makeSubscription({
    id,
    title: 'Feed',
    unreadCount: id,
    social: { network: 'bluesky', accountId: 3, kind },
    ...over,
  });

const ONE_ACCOUNT: SocialSection = {
  network: 'bluesky',
  networkAccounts: [
    {
      id: 3,
      network: 'bluesky',
      handle: '@alice.bsky.social',
      status: 'connected',
      serviceUrl: 'https://example.test',
    },
  ],
  groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([], 0) },
  unreadCount: 3,
  entryCount: 0,
  saved: null,
  showsHandles: false,
  accounts: [
    {
      accountId: 3,
      handle: '@alice.bsky.social',
      subscriptions: [
        feed(1, 'home', { title: 'Home@bsky' }),
        feed(2, 'list', { title: 'Writers' }),
      ],
    },
  ],
};

const expandProfiles = (network: SocialSection['network']): void =>
  localStorage.setItem(`sfr.${network}.profiles.collapsed`, 'false');

const NETWORK_CHEVRON = '.section-head .section-chevron';

const ALL: Selection = { kind: 'all', unread: true };

const LONE_ACCOUNT_ACTIONS: ActionSheetAction[] = [
  { id: '3', label: 'Manage feeds…', disabled: false },
];
let socialActions = LONE_ACCOUNT_ACTIONS;
const savedSearchesChecked = signal(false);
const surfaceToggles = { allItems: jest.fn(), forYou: jest.fn(), savedSearches: jest.fn() };
const networkChecks: ActionSheetCheck[] = [
  {
    id: 'allItems',
    label: 'Show in All items',
    checked: signal(true),
    toggle: () => surfaceToggles.allItems(),
  },
  {
    id: 'forYou',
    label: 'Show in For You',
    checked: signal(true),
    toggle: () => surfaceToggles.forYou(),
  },
  {
    id: 'savedSearches',
    label: 'Show in saved searches',
    checked: savedSearchesChecked,
    toggle: () => surfaceToggles.savedSearches(),
  },
];
const forYouNetworksStore = {
  excludedNetworks: signal<ReadonlySet<SocialNetworkName>>(new Set()),
};

const savedSearchesStore = {
  includedNetworks: signal<ReadonlySet<SocialNetworkName>>(new Set()),
};

const rowActions = {
  menuFor: signal<string | null>(null),
  toggleMenu: jest.fn(),
  closeMenu: jest.fn(),
  openFeedSheet: jest.fn(),
  openSocialSheet: jest.fn(),
  socialAccountActions: jest.fn(() => socialActions),
  manageSocialFeeds: jest.fn(),
  networkSurfaceChecks: jest.fn(() => networkChecks),
  networkExcludedSurfaces: (network: SocialNetworkName): ExclusionSurface[] => {
    const surfaces: ExclusionSurface[] = [];
    if (forYouNetworksStore.excludedNetworks().has(network)) surfaces.push('forYou');
    if (!savedSearchesStore.includedNetworks().has(network)) surfaces.push('savedSearches');
    return surfaces;
  },
};

const textPosts = { open: jest.fn() };

function mount(
  section: SocialSection,
  selection: Selection = ALL,
  coarse = false,
): ComponentFixture<SidebarSocialSectionComponent> {
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({
    imports: [SidebarSocialSectionComponent, provideTranslocoTesting()],
    providers: [
      provideRouter([{ path: '**', children: [] }]),
      provideHttpClient(),
      provideHttpClientTesting(),
      { provide: API_BASE_URL, useValue: 'https://api.test' },
      { provide: LayoutService, useValue: { isCoarse: signal(coarse), isNarrow: signal(false) } },
      { provide: ManageActions, useValue: {} },
      OrganiseFolders,
      { provide: SidebarRowActions, useValue: rowActions },
      { provide: TextPostComposer, useValue: textPosts },
    ],
  });
  const fixture = TestBed.createComponent(SidebarSocialSectionComponent);
  fixture.componentRef.setInput('section', section);
  fixture.componentRef.setInput('selection', selection);
  fixture.detectChanges();
  return fixture;
}

const element = (fixture: ComponentFixture<SidebarSocialSectionComponent>): HTMLElement =>
  fixture.nativeElement as HTMLElement;

function organise(
  fixture: ComponentFixture<SidebarSocialSectionComponent>,
  organising: boolean,
): void {
  fixture.componentRef.setInput('organising', organising);
  fixture.detectChanges();
}

function press(fixture: ComponentFixture<SidebarSocialSectionComponent>, selector: string): void {
  element(fixture).querySelector<HTMLButtonElement>(selector)!.click();
  fixture.detectChanges();
}

describe('SidebarSocialSectionComponent', () => {
  describe('Notifications bell', () => {
    const bellOf = (root: HTMLElement): HTMLElement | null =>
      root.querySelector('app-sidebar-notifications-bell');
    const headOf = (root: HTMLElement): HTMLElement =>
      root.querySelector('[data-testid=sidebar-social-bluesky]') as HTMLElement;

    it('sits between the network name and the count', () => {
      const head = headOf(element(mount(ONE_ACCOUNT)));
      const label = head.querySelector('.label') as HTMLElement;
      const bell = head.querySelector('app-sidebar-notifications-bell') as HTMLElement;
      const count = head.querySelector('.section-rest .section-count') as HTMLElement;

      expect(label.compareDocumentPosition(bell) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      expect(bell.compareDocumentPosition(count) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('keeps the head opening the network on both sides of the bell', () => {
      const root = element(mount(ONE_ACCOUNT));

      const links = [...headOf(root).querySelectorAll('a.section-link')];
      expect(links.map((link) => link.getAttribute('href'))).toEqual([
        '/?network=bluesky',
        '/?network=bluesky',
      ]);
      expect(bellOf(root)?.closest('a.section-link')).toBeNull();
    });

    it('passes the unseen count', () => {
      const fixture = mount({ ...ONE_ACCOUNT, unreadCount: 3 });
      fixture.componentRef.setInput('notificationsUnseen', 4);
      fixture.detectChanges();
      const root = element(fixture);

      expect(bellOf(root)?.querySelector('.badge')?.textContent?.trim()).toBe('4');
      expect(root.querySelector('.section-count')?.textContent?.trim()).toBe('3');
    });

    it("keeps the unread count in the network link's accessible text", () => {
      const linkOf = (unreadCount: number) =>
        element(mount({ ...ONE_ACCOUNT, unreadCount })).querySelector('a.section-link');

      expect(linkOf(3)?.textContent).toContain('3');
      expect(linkOf(0)?.textContent).not.toMatch(/\d/);
    });

    it("marks the bell current for this network's notifications", () => {
      const on = (network: SocialNetworkName) =>
        bellOf(element(mount(ONE_ACCOUNT, { kind: 'notifications', network })));

      expect(on('bluesky')?.classList).toContain('current');
      expect(on('mastodon')?.classList).not.toContain('current');
    });

    it('shows the bell on a collapsed card', () => {
      localStorage.setItem('sfr.bluesky.collapsed', 'true');
      const root = element(mount(ONE_ACCOUNT));

      expect(bellOf(root)).not.toBeNull();
      expect(root.querySelector('.sublist')).toBeNull();
    });

    it('offers no bell without a connected account', () => {
      const root = element(mount({ ...ONE_ACCOUNT, networkAccounts: [] }));

      expect(bellOf(root)).toBeNull();
    });

    it('hides the bell while organising', () => {
      const fixture = mount(ONE_ACCOUNT);
      organise(fixture, true);

      expect(bellOf(element(fixture))).toBeNull();
    });
  });

  describe('New post button', () => {
    const composeOf = (root: HTMLElement): HTMLButtonElement | null =>
      root.querySelector('app-sidebar-compose-button button');
    const lemmy: SocialSection = {
      ...ONE_ACCOUNT,
      network: 'lemmy',
      networkAccounts: [{ ...ONE_ACCOUNT.networkAccounts[0]!, network: 'lemmy' }],
    };

    it('sits right before the bell and opens a post on its network, the drawer giving way first', () => {
      const fixture = mount(ONE_ACCOUNT);
      const order: string[] = [];
      fixture.componentInstance.composing.subscribe(() => order.push('composing'));
      textPosts.open.mockImplementation((network: string) => order.push(`open ${network}`));
      const root = element(fixture);
      const button = composeOf(root)!;
      const bell = root.querySelector('app-sidebar-notifications-bell') as HTMLElement;

      expect(button.closest('app-sidebar-compose-button')!.nextElementSibling).toBe(bell);
      expect(button.closest('a')).toBeNull();
      button.click();

      expect(order).toEqual(['composing', 'open bluesky']);
    });

    it('shows wherever the bell shows, and nowhere else', () => {
      expect(composeOf(element(mount({ ...ONE_ACCOUNT, networkAccounts: [] })))).toBeNull();
      const organising = mount(ONE_ACCOUNT);
      organise(organising, true);
      expect(composeOf(element(organising))).toBeNull();
    });

    it('offers no post on Lemmy', () => {
      const root = element(mount(lemmy));

      expect(root.querySelector('app-sidebar-notifications-bell')).not.toBeNull();
      expect(composeOf(root)).toBeNull();
    });

    it('is disabled, saying why, while no account of the network is connected', () => {
      const fixture = mount({
        ...ONE_ACCOUNT,
        networkAccounts: [{ ...ONE_ACCOUNT.networkAccounts[0]!, status: 'needs_reconnect' }],
      });
      const button = composeOf(element(fixture))!;

      expect(button.disabled).toBe(true);
      expect(button.getAttribute('title')).toBe('Reconnect your Bluesky account to post');
      expect(button.getAttribute('aria-label')).toBe('Reconnect your Bluesky account to post');
      button.click();
      expect(textPosts.open).not.toHaveBeenCalled();
    });

    it('is labelled by its network while it can post', () => {
      const button = composeOf(element(mount(ONE_ACCOUNT)))!;

      expect(button.disabled).toBe(false);
      expect(button.getAttribute('aria-label')).toBe('New post on Bluesky');
      expect(button.getAttribute('title')).toBeNull();
    });
  });

  beforeEach(() => {
    localStorage.clear();
    rowActions.menuFor.set(null);
    savedSearchesStore.includedNetworks.set(new Set());
    forYouNetworksStore.excludedNetworks.set(new Set());
    socialActions = LONE_ACCOUNT_ACTIONS;
    savedSearchesChecked.set(false);
    jest.clearAllMocks();
  });
  afterEach(() => localStorage.clear());

  it('titles the section by its network and lists each feed by its display title', () => {
    const root = element(mount(ONE_ACCOUNT));

    expect(root.querySelector('.section-link')?.textContent).toContain('Bluesky');
    const rows = [...root.querySelectorAll('app-sidebar-feed-row')].map(
      (row) => row.textContent ?? '',
    );
    expect(rows[0]).toContain('Home@bsky');
    expect(rows[1]).toContain('Writers');
    expect(root.querySelector('.account-handle')).toBeNull();
  });

  it('hangs its feed rows on the shared sidebar sublist', () => {
    const root = element(mount(ONE_ACCOUNT));

    expect(root.querySelectorAll('.sublist .feedrow')).toHaveLength(
      root.querySelectorAll('.feedrow').length,
    );
    expect(root.querySelectorAll('.feedrow').length).toBeGreaterThan(0);
  });

  it('keeps a renamed Home under the name it was given', () => {
    const renamed: SocialSection = {
      network: 'bluesky',
      unreadCount: 0,
      entryCount: 0,
      saved: null,
      showsHandles: false,
      networkAccounts: [],
      groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([], 0) },
      accounts: [
        {
          accountId: 3,
          handle: null,
          subscriptions: [feed(1, 'home', { title: 'Main', customTitle: 'Main' })],
        },
      ],
    };

    expect(element(mount(renamed)).querySelector('app-sidebar-feed-row')?.textContent).toContain(
      'Main',
    );
  });

  it('heads each account with its handle when the network has several', () => {
    const twoAccounts: SocialSection = {
      network: 'bluesky',
      unreadCount: 0,
      entryCount: 0,
      saved: null,
      showsHandles: true,
      networkAccounts: [],
      groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([], 0) },
      accounts: [
        {
          accountId: 3,
          handle: '@alice.bsky.social',
          subscriptions: [feed(1, 'home', { title: 'Home' })],
        },
        {
          accountId: 4,
          handle: '@work.bsky.social',
          subscriptions: [
            feed(2, 'home', {
              title: 'Home',
              social: { network: 'bluesky', accountId: 4, kind: 'home' },
            }),
          ],
        },
      ],
    };

    const handles = [...element(mount(twoAccounts)).querySelectorAll('.account-handle')].map(
      (handle) => handle.textContent?.trim(),
    );
    expect(handles).toEqual(['@alice.bsky.social', '@work.bsky.social']);
  });

  it("shows each feed's unread count", () => {
    const counts = [...element(mount(ONE_ACCOUNT)).querySelectorAll('.count')].map((count) =>
      count.textContent?.trim(),
    );

    expect(counts).toEqual(['1', '2']);
  });

  it('collapses and remembers it for its own network only', () => {
    const fixture = mount(ONE_ACCOUNT);

    (element(fixture).querySelector('.section-chevron') as HTMLButtonElement).click();
    fixture.detectChanges();

    expect(element(fixture).querySelectorAll('app-sidebar-feed-row').length).toBe(0);
    expect(localStorage.getItem('sfr.bluesky.collapsed')).toBe('true');
    expect(localStorage.getItem('sfr.mastodon.collapsed')).toBeNull();
    expect(element(mount(ONE_ACCOUNT)).querySelectorAll('app-sidebar-feed-row').length).toBe(0);
  });

  it('leaves out the heading of an account whose handle is unknown', () => {
    const unknownHandle: SocialSection = {
      network: 'bluesky',
      unreadCount: 0,
      entryCount: 0,
      saved: null,
      showsHandles: true,
      networkAccounts: [],
      groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([], 0) },
      accounts: [
        { accountId: 3, handle: null, subscriptions: [feed(1, 'home')] },
        { accountId: 4, handle: '@work.bsky.social', subscriptions: [feed(2, 'home')] },
      ],
    };

    const handles = [...element(mount(unknownHandle)).querySelectorAll('.account-handle')].map(
      (handle) => handle.textContent?.trim(),
    );
    expect(handles).toEqual(['@work.bsky.social']);
  });

  it('marks a private feed only for saved searches and Trending, not for the surfaces it is out of by design', () => {
    const excluded = (id: number) =>
      feed(id, 'list', {
        includeInAllItems: false,
        includeInForYou: false,
        includeInSavedSearches: false,
        includeInTrending: false,
      });
    const section: SocialSection = {
      network: 'bluesky',
      unreadCount: 0,
      entryCount: 0,
      saved: null,
      showsHandles: false,
      networkAccounts: [],
      groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([], 0) },
      accounts: [{ accountId: 3, handle: null, subscriptions: [excluded(1)] }],
    };

    const marker = element(mount(section)).querySelector(
      'app-sidebar-feed-row .feed-exclusion-marker',
    );
    expect(marker?.getAttribute('title')).toBe('Hidden from Saved searches, Trending');
  });

  it('lists the saved feed as a row of its own after the accounts', () => {
    const savedFeed = makeSubscription({
      id: 9,
      title: 'Saved from Bluesky',
      sourceFormat: 'saved',
      entryCount: 2,
      social: { network: 'bluesky', accountId: null, kind: 'saved' },
    });
    const root = element(mount({ ...ONE_ACCOUNT, saved: savedFeed }));

    const row = root.querySelector('[data-testid="sidebar-social-saved"]');
    expect(row?.textContent).toContain('Saved from Bluesky');
    expect(
      element(mount(ONE_ACCOUNT)).querySelector('[data-testid="sidebar-social-saved"]'),
    ).toBeNull();
  });

  const WITH_PROFILES: SocialSection = {
    ...ONE_ACCOUNT,
    groups: {
      search: socialFeedGroup([], 0),
      profile: socialFeedGroup(
        [
          { ...person(7, 'Amy'), unreadCount: 2 },
          { ...person(8, 'Zed'), unreadCount: 3 },
        ],
        5,
      ),
    },
  };
  const feedsRow = (root: HTMLElement) =>
    root.querySelector('[data-testid="sidebar-social-feeds"]') as HTMLElement | null;

  it('leads the Feeds row with the handle gap only while organising, as the feed rows do', () => {
    const fixture = mount(WITH_PROFILES);
    expect(feedsRow(element(fixture))!.querySelector(':scope > .handle-gap')).toBeNull();

    organise(fixture, true);
    press(fixture, NETWORK_CHEVRON);

    expect(feedsRow(element(fixture))!.querySelector(':scope > .handle-gap')).not.toBeNull();
  });

  describe('collapsed folders while organising (#3257)', () => {
    const NETWORK_TITLE = '.section-head button.section-link';
    const FEEDS_TITLE = '[data-testid="sidebar-social-feeds"] button.nav';
    const feedRowCount = (fixture: ComponentFixture<SidebarSocialSectionComponent>) =>
      element(fixture).querySelectorAll('app-sidebar-feed-row').length;
    const groupRowCount = (fixture: ComponentFixture<SidebarSocialSectionComponent>) =>
      element(fixture).querySelectorAll('.tagfeeds app-sidebar-feed-row').length;
    const expandedState = (
      fixture: ComponentFixture<SidebarSocialSectionComponent>,
      selector: string,
    ) => element(fixture).querySelector(selector)!.getAttribute('aria-expanded');

    it('starts collapsed while organising, and opens from the title or the chevron', () => {
      const fixture = mount(ONE_ACCOUNT);
      organise(fixture, true);

      expect(feedRowCount(fixture)).toBe(0);
      expect(element(fixture).querySelector('.section-head a')).toBeNull();
      expect(expandedState(fixture, NETWORK_CHEVRON)).toBe('false');
      expect(expandedState(fixture, NETWORK_TITLE)).toBe('false');

      press(fixture, NETWORK_TITLE);
      expect(feedRowCount(fixture)).toBe(2);
      expect(expandedState(fixture, NETWORK_CHEVRON)).toBe('true');
      expect(expandedState(fixture, NETWORK_TITLE)).toBe('true');

      press(fixture, NETWORK_CHEVRON);
      expect(feedRowCount(fixture)).toBe(0);
    });

    it('leaves the stored state of the network and its groups alone while organising', () => {
      const fixture = mount(WITH_PROFILES);
      organise(fixture, true);
      press(fixture, NETWORK_TITLE);
      press(fixture, FEEDS_TITLE);
      expect(groupRowCount(fixture)).toBe(2);

      organise(fixture, false);

      expect(localStorage.getItem('sfr.bluesky.collapsed')).toBeNull();
      expect(localStorage.getItem('sfr.bluesky.profiles.collapsed')).toBeNull();
      expect(feedRowCount(fixture)).toBe(2);
      expect(groupRowCount(fixture)).toBe(0);
    });

    it('opens a feed group from its title while organising, without a link', () => {
      expandProfiles('bluesky');
      const fixture = mount(WITH_PROFILES);
      organise(fixture, true);
      press(fixture, NETWORK_TITLE);

      expect(feedsRow(element(fixture))!.querySelector('a')).toBeNull();
      expect(groupRowCount(fixture)).toBe(0);

      press(fixture, FEEDS_TITLE);
      expect(groupRowCount(fixture)).toBe(2);

      press(fixture, '[data-testid="sidebar-social-feeds"] .chevzone');
      expect(groupRowCount(fixture)).toBe(0);
    });

    it('orders the head as title, ⋯ and chevron', () => {
      const fixture = mount(ONE_ACCOUNT);
      organise(fixture, true);

      const head = element(fixture).querySelector('.section-head') as HTMLElement;
      expect([...head.children].map((child) => child.className)).toEqual([
        'section-link section-toggle',
        'dots',
        'section-chevron',
      ]);
    });
  });

  it('shows the profile feeds as a collapsed Feeds row with their summed count', () => {
    const root = element(mount(WITH_PROFILES));

    expect(feedsRow(root)?.textContent).toContain('Feeds');
    expect(feedsRow(root)?.querySelector('app-tag-glyph')).not.toBeNull();
    expect(feedsRow(root)?.querySelector('.count')?.textContent?.trim()).toBe('5');
    expect(root.querySelectorAll('app-sidebar-feed-row').length).toBe(2);
  });

  it("heads Lemmy's community feeds as Communities", () => {
    const root = element(mount({ ...WITH_PROFILES, network: 'lemmy' }));

    expect(feedsRow(root)?.textContent).toContain('Communities');
    expect(feedsRow(root)?.textContent).not.toContain('Feeds');
  });

  it('lists the profiles under the row once its chevron opens it, and remembers that', () => {
    const fixture = mount(WITH_PROFILES);

    (feedsRow(element(fixture))?.querySelector('.chevzone') as HTMLButtonElement).click();
    fixture.detectChanges();

    const names = [
      ...element(fixture).querySelectorAll('.tagfeeds app-sidebar-feed-row .nav > .name'),
    ].map((name) => name.textContent);
    expect(names).toEqual(['Amy', 'Zed']);
    expect(localStorage.getItem('sfr.bluesky.profiles.collapsed')).toBe('false');
    expect(
      element(mount(WITH_PROFILES)).querySelectorAll('.tagfeeds app-sidebar-feed-row').length,
    ).toBe(2);
  });

  it("links the row to the network's combined profile list without expanding it", () => {
    const fixture = mount(WITH_PROFILES);
    const link = feedsRow(element(fixture))?.querySelector('a.nav') as HTMLAnchorElement;

    expect(link.getAttribute('href')).toContain('network=bluesky');
    expect(link.getAttribute('href')).toContain('feedKind=profile');
    link.click();
    fixture.detectChanges();
    expect(element(fixture).querySelector('.tagfeeds')).toBeNull();
  });

  it('marks the row, not the network title, active while the profile list is open', () => {
    const profiles: Selection = {
      kind: 'network',
      unread: true,
      network: 'bluesky',
      feedKind: 'profile',
    };
    const root = element(mount(WITH_PROFILES, profiles));

    expect(feedsRow(root)?.querySelector('a.nav.active')).not.toBeNull();
    expect(root.querySelector('.section-head.current')).toBeNull();
  });

  it('shows no Feeds row without profile feeds', () => {
    expect(feedsRow(element(mount(ONE_ACCOUNT)))).toBeNull();
  });

  const search = (id: number, title: string): SubscriptionDto =>
    makeSubscription({
      id,
      title,
      unreadCount: id,
      social: { network: 'bluesky', accountId: 3, kind: 'search', query: 'rss' },
    });
  const WITH_SEARCHES: SocialSection = {
    ...WITH_PROFILES,
    groups: {
      ...WITH_PROFILES.groups,
      search: socialFeedGroup([search(4, 'atproto'), search(5, 'rust')], 9),
    },
  };
  const searchesRow = (root: HTMLElement) =>
    root.querySelector('[data-testid="sidebar-social-searches"]') as HTMLElement | null;

  it('shows the searches as a collapsed Searches row between the accounts and Feeds', () => {
    const root = element(mount(WITH_SEARCHES));

    expect(searchesRow(root)?.textContent).toContain('Searches');
    expect(searchesRow(root)?.querySelector('app-tag-glyph')?.textContent?.trim()).toBe('search');
    expect(searchesRow(root)?.querySelector('.count')?.textContent?.trim()).toBe('9');
    expect(root.querySelectorAll('app-sidebar-feed-row').length).toBe(2);
    const order = [
      ...root.querySelectorAll(
        '[data-testid="sidebar-social-searches"], [data-testid="sidebar-social-feeds"]',
      ),
    ].map((row) => row.getAttribute('data-testid'));
    expect(order).toEqual(['sidebar-social-searches', 'sidebar-social-feeds']);
    expect(root.querySelectorAll('.divider').length).toBe(1);
  });

  it('opens the searches on their own chevron and remembers that apart from Feeds', () => {
    const fixture = mount(WITH_SEARCHES);

    (searchesRow(element(fixture))?.querySelector('.chevzone') as HTMLButtonElement).click();
    fixture.detectChanges();

    const names = [
      ...element(fixture).querySelectorAll('.tagfeeds app-sidebar-feed-row .nav > .name'),
    ].map((name) => name.textContent);
    expect(names).toEqual(['atproto', 'rust']);
    expect(localStorage.getItem('sfr.bluesky.searches.collapsed')).toBe('false');
    expect(localStorage.getItem('sfr.bluesky.profiles.collapsed')).toBeNull();
  });

  it("links the Searches row to the network's combined search list and marks it active there", () => {
    const searches: Selection = {
      kind: 'network',
      unread: true,
      network: 'bluesky',
      feedKind: 'search',
    };
    const root = element(mount(WITH_SEARCHES, searches));
    const link = searchesRow(root)?.querySelector('a.nav') as HTMLAnchorElement;

    expect(link.getAttribute('href')).toContain('feedKind=search');
    expect(link.classList).toContain('active');
    expect(feedsRow(root)?.querySelector('a.nav.active')).toBeNull();
    expect(root.querySelector('.section-head.current')).toBeNull();
  });

  it('shows no Searches row without search feeds', () => {
    expect(searchesRow(element(mount(WITH_PROFILES)))).toBeNull();
  });

  it('shows a network that has only people, without an account heading', () => {
    const section: SocialSection = {
      network: 'mastodon',
      unreadCount: 0,
      entryCount: 0,
      saved: null,
      showsHandles: false,
      networkAccounts: [],
      accounts: [],
      groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([person(7, 'Amy')], 0) },
    };

    expandProfiles('mastodon');
    const root = element(mount(section));

    expect(root.querySelector('.section-link')?.textContent).toContain('Mastodon');
    expect(root.querySelector('.account-handle')).toBeNull();
    expect(root.querySelectorAll('app-sidebar-feed-row').length).toBe(1);
  });

  it('keeps the exclusion marker on an excluded profile feed, which is ordinary RSS', () => {
    const excluded = { ...person(7, 'Amy'), includeInAllItems: false };
    const section: SocialSection = {
      network: 'bluesky',
      accounts: [],
      groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([excluded], 0) },
      unreadCount: 0,
      entryCount: 0,
      saved: null,
      showsHandles: false,
      networkAccounts: [],
    };

    expandProfiles('bluesky');

    expect(
      element(mount(section)).querySelector('app-sidebar-feed-row .feed-exclusion-marker'),
    ).not.toBeNull();
  });

  describe("the head's saved-search mark", () => {
    const headSlot = (fixture: ComponentFixture<SidebarSocialSectionComponent>) =>
      element(fixture).querySelector('.section-head .favicon-slot')!;

    it('leaves the logo of an included network unmarked', () => {
      savedSearchesStore.includedNetworks.set(new Set(['bluesky']));
      const slot = headSlot(mount(ONE_ACCOUNT));

      expect(slot.querySelector('app-network-logo')).not.toBeNull();
      expect(slot.classList).not.toContain('hidden-feed');
      expect(slot.querySelector('.feed-exclusion-marker')).toBeNull();
    });

    it('fades the logo of an excluded network and badges it with the exact condition', () => {
      const slot = headSlot(mount(ONE_ACCOUNT));
      const marker = slot.querySelector('.feed-exclusion-marker')!;

      expect(slot.classList).toContain('hidden-feed');
      expect(marker.getAttribute('role')).toBe('img');
      expect(marker.getAttribute('title')).toBe('Hidden from Saved searches');
      expect(marker.getAttribute('aria-label')).toBe('Hidden from Saved searches');
      expect(marker.textContent).toContain('visibility_off');
    });

    it('names For You alone when only For you leaves the network out', () => {
      savedSearchesStore.includedNetworks.set(new Set(['bluesky']));
      forYouNetworksStore.excludedNetworks.set(new Set(['bluesky']));
      const marker = headSlot(mount(ONE_ACCOUNT)).querySelector('.feed-exclusion-marker')!;

      expect(marker.getAttribute('title')).toBe('Hidden from For you');
    });

    it('names both surfaces when the network is out of For you and saved searches', () => {
      forYouNetworksStore.excludedNetworks.set(new Set(['bluesky']));
      const marker = headSlot(mount(ONE_ACCOUNT)).querySelector('.feed-exclusion-marker')!;

      expect(marker.getAttribute('title')).toBe('Hidden from For you, Saved searches');
    });

    it('re-titles the mark when the language switches', () => {
      const fixture = mount(ONE_ACCOUNT);
      TestBed.inject(TranslocoService).setActiveLang('de');
      fixture.detectChanges();

      expect(headSlot(fixture).querySelector('.feed-exclusion-marker')!.getAttribute('title')).toBe(
        'Ausgeblendet aus Gespeicherte Suchen',
      );
    });

    it('keeps the mark while organising', () => {
      const fixture = mount(ONE_ACCOUNT);
      organise(fixture, true);

      expect(headSlot(fixture).querySelector('.feed-exclusion-marker')).not.toBeNull();
    });
  });

  it("links the title to the network's combined view", () => {
    const link = element(mount(ONE_ACCOUNT)).querySelector('a.section-link') as HTMLAnchorElement;

    expect(link.getAttribute('href')).toContain('network=bluesky');
  });

  it('opens the view from the title without collapsing the section', () => {
    const fixture = mount(ONE_ACCOUNT);

    (element(fixture).querySelector('a.section-link') as HTMLAnchorElement).click();
    fixture.detectChanges();

    expect(element(fixture).querySelectorAll('app-sidebar-feed-row').length).toBe(2);
    expect(localStorage.getItem('sfr.bluesky.collapsed')).toBeNull();
  });

  it("marks the head row current while the network's view is open", () => {
    const bluesky: Selection = { kind: 'network', unread: true, network: 'bluesky' };
    const mastodon: Selection = { ...bluesky, network: 'mastodon' };

    expect(
      element(mount(ONE_ACCOUNT, bluesky)).querySelector('.section-head.current'),
    ).not.toBeNull();
    expect(element(mount(ONE_ACCOUNT, mastodon)).querySelector('.section-head.current')).toBeNull();
  });

  it('keeps the head neutral while organising, even with its view open', () => {
    const bluesky: Selection = { kind: 'network', unread: true, network: 'bluesky' };
    const fixture = mount(ONE_ACCOUNT, bluesky);
    organise(fixture, true);

    expect(element(fixture).querySelector('.section-head.current')).toBeNull();
  });

  it("shows the network's unread count between the title and the chevron", () => {
    const head = element(mount(ONE_ACCOUNT)).querySelector('.section-head') as HTMLElement;

    expect(head.querySelector('.section-link .section-count')?.textContent?.trim()).toBe('3');
    expect(head.lastElementChild?.classList).toContain('section-chevron');
  });

  it('shows no count for a network with nothing unread', () => {
    const quiet: SocialSection = { ...ONE_ACCOUNT, unreadCount: 0 };

    expect(element(mount(quiet)).querySelector('.section-count')).toBeNull();
  });

  describe("the head's menu", () => {
    const itemsOf = (fixture: ComponentFixture<SidebarSocialSectionComponent>) => [
      ...element(fixture).querySelectorAll<HTMLButtonElement>(
        '[data-testid="sidebar-social-bluesky"] .pop button',
      ),
    ];

    it('opens Manage feeds for the network’s only account from the head’s menu', () => {
      const fixture = mount(ONE_ACCOUNT);
      rowActions.menuFor.set('social-bluesky');
      fixture.detectChanges();

      const [item] = itemsOf(fixture);
      expect(item.textContent?.trim()).toBe('Manage feeds…');
      item.click();

      expect(rowActions.socialAccountActions).toHaveBeenCalledWith(ONE_ACCOUNT);
      expect(rowActions.manageSocialFeeds).toHaveBeenCalledWith(ONE_ACCOUNT.networkAccounts[0]);
    });

    const checkboxesOf = (fixture: ComponentFixture<SidebarSocialSectionComponent>) => [
      ...element(fixture).querySelectorAll<HTMLInputElement>(
        '[data-testid="sidebar-social-bluesky"] .pop [role="menuitemcheckbox"]',
      ),
    ];
    const openMenu = (section: SocialSection) => {
      const fixture = mount(section);
      rowActions.menuFor.set('social-bluesky');
      fixture.detectChanges();
      return fixture;
    };

    it('renders one item per account action, disabling the disabled ones', () => {
      const bob = {
        id: 9,
        network: 'bluesky' as const,
        handle: '@bob.bsky.social',
        status: 'needs_reconnect' as const,
        serviceUrl: 'https://example.test',
      };
      socialActions = [
        { id: '3', label: 'Manage feeds of @alice.bsky.social', disabled: false },
        { id: '9', label: 'Reconnect @bob.bsky.social in settings', disabled: true },
      ];
      const fixture = openMenu({
        ...ONE_ACCOUNT,
        networkAccounts: [...ONE_ACCOUNT.networkAccounts, bob],
      });

      expect(itemsOf(fixture).map((item) => [item.textContent?.trim(), item.disabled])).toEqual([
        ['Manage feeds of @alice.bsky.social', false],
        ['Reconnect @bob.bsky.social in settings', true],
      ]);
    });

    it('lists the three switches as checkboxes after the accounts, behind a rule', () => {
      const pop = element(openMenu(ONE_ACCOUNT)).querySelector(
        '[data-testid="sidebar-social-bluesky"] .pop',
      )!;

      expect(
        [...pop.children].map((item) =>
          item.tagName === 'HR' ? '<hr>' : item.textContent?.trim(),
        ),
      ).toEqual([
        'Manage feeds…',
        '<hr>',
        'Show in All items',
        'Show in For You',
        'Show in saved searches',
      ]);
      expect(rowActions.networkSurfaceChecks).toHaveBeenCalledWith(ONE_ACCOUNT);
    });

    it('still offers the switches, without a rule, for a network without accounts', () => {
      socialActions = [];
      const fixture = openMenu({ ...ONE_ACCOUNT, networkAccounts: [] });

      expect(itemsOf(fixture)).toEqual([]);
      expect(element(fixture).querySelector('.pop hr')).toBeNull();
      expect(checkboxesOf(fixture)).toHaveLength(3);
    });

    it('ticks each box by whether the network is in that surface', () => {
      const fixture = openMenu(ONE_ACCOUNT);
      expect(checkboxesOf(fixture).map((box) => box.checked)).toEqual([true, true, false]);

      savedSearchesChecked.set(true);
      fixture.detectChanges();

      expect(checkboxesOf(fixture).map((box) => box.checked)).toEqual([true, true, true]);
    });

    it('switches the network from a checkbox and keeps the menu open', () => {
      const fixture = openMenu(ONE_ACCOUNT);

      checkboxesOf(fixture)[1].click();
      fixture.detectChanges();

      expect(surfaceToggles.forYou).toHaveBeenCalled();
      expect(rowActions.closeMenu).not.toHaveBeenCalled();
      expect(checkboxesOf(fixture)).toHaveLength(3);
    });

    const profileSection = (subscription: SubscriptionDto): SocialSection => ({
      ...ONE_ACCOUNT,
      networkAccounts: [],
      accounts: [],
      groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([subscription], 0) },
    });

    it('leaves a profile row of an unincluded network unmarked while its own flags are on', () => {
      expandProfiles('bluesky');
      const root = element(mount(profileSection(person(7, 'Amy'))));

      expect(root.querySelector('app-sidebar-feed-row .favicon-slot.hidden-feed')).toBeNull();
      expect(root.querySelector('app-sidebar-feed-row .feed-exclusion-marker')).toBeNull();
    });

    it('marks a profile row whose own saved-search switch is off, network included or not', () => {
      expandProfiles('bluesky');
      const fixture = mount(profileSection({ ...person(7, 'Amy'), includeInSavedSearches: false }));
      const title = () =>
        element(fixture)
          .querySelector('app-sidebar-feed-row .feed-exclusion-marker')
          ?.getAttribute('title');

      expect(title()).toBe('Hidden from Saved searches');

      savedSearchesStore.includedNetworks.set(new Set(['bluesky']));
      fixture.detectChanges();

      expect(title()).toBe('Hidden from Saved searches');
    });

    it('offers no manage control on a coarse pointer outside Organise', () => {
      const root = element(mount(ONE_ACCOUNT, ALL, true));

      expect(root.querySelector('.section-head .dots')).toBeNull();
      expect(root.querySelector('.section-head app-sidebar-row-menu')).toBeNull();
    });

    it('opens the sheet from the head while organising', () => {
      const fixture = mount(ONE_ACCOUNT, ALL, true);
      organise(fixture, true);

      (element(fixture).querySelector('.section-head .dots') as HTMLButtonElement).click();

      expect(rowActions.openSocialSheet).toHaveBeenCalledWith(ONE_ACCOUNT);
    });
  });

  describe('row avatars', () => {
    const avatarOf = (subscription: SubscriptionDto): string | null => {
      const section: SocialSection = {
        network: 'bluesky',
        accounts: [],
        groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([subscription], 0) },
        unreadCount: 0,
        entryCount: 0,
        saved: null,
        showsHandles: false,
        networkAccounts: [],
      };
      expandProfiles('bluesky');
      const row = element(mount(section)).querySelector('app-sidebar-feed-row') as HTMLElement;
      return row.querySelector('img.avatar')?.getAttribute('src') ?? null;
    };

    it("shows a profile feed's image as a round avatar", () => {
      const amy = { ...person(7, 'Amy'), imageUrl: 'https://cdn.example/amy.jpg' };

      expect(avatarOf(amy)).toBe('https://cdn.example/amy.jpg');
    });

    it("shows a list's image as its avatar", () => {
      expect(avatarOf(feed(2, 'list', { imageUrl: 'https://cdn.example/list.jpg' }))).toBe(
        'https://cdn.example/list.jpg',
      );
    });

    it('keeps the favicon for a Home timeline', () => {
      expect(avatarOf(feed(1, 'home', { imageUrl: 'https://cdn.example/me.jpg' }))).toBeNull();
    });

    it("never shows an ordinary feed's channel logo as an avatar", () => {
      expect(
        avatarOf(makeSubscription({ id: 9, imageUrl: 'https://example.com/logo.png' })),
      ).toBeNull();
    });

    it('falls back to the favicon without an image', () => {
      const amy = { ...person(7, 'Amy'), faviconUrl: 'https://bsky.app/favicon.ico' };
      const section: SocialSection = {
        network: 'bluesky',
        accounts: [],
        groups: { search: socialFeedGroup([], 0), profile: socialFeedGroup([amy], 0) },
        unreadCount: 0,
        entryCount: 0,
        saved: null,
        showsHandles: false,
        networkAccounts: [],
      };
      expandProfiles('bluesky');
      const row = element(mount(section)).querySelector('app-sidebar-feed-row') as HTMLElement;

      expect(row.querySelector('img.avatar')).toBeNull();
      expect(row.querySelector('img.favicon')?.getAttribute('src')).toBe(
        'https://bsky.app/favicon.ico',
      );
    });
  });
});
