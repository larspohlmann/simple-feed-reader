import {
  AfterViewInit,
  Component,
  ElementRef,
  NgZone,
  OnDestroy,
  OnInit,
  computed,
  effect,
  inject,
  signal,
  viewChild,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { EntryActionHandler } from '../entry/entry-actions/entry-action-handler';
import { provideLinkNavigation } from './link-reader-navigation.service';
import { UrlOpener } from './url-opener.service';
import { SubscribeRequest } from './subscribe-request.service';
import { ShareRequest } from './share-request.service';
import { provideAddressRequests } from './address-requests';
import { ReaderRouteState } from './reader-route-state.service';
import { ArticleLayers } from './article-layers.service';
import { ListHeading } from './list-heading.service';
import { EntryStateActions } from './entry-state-actions.service';
import { provideTrendingStoryActions } from '../trending/story-actions/story-actions';
import { provideTrendingCardContext } from '../trending/trending-card-context';
import { MarkReadActions } from './mark-read-actions.service';
import { ReaderOnboarding } from './reader-onboarding.service';
import { PasskeyFirstBootOffer } from './passkey-first-boot-offer.service';
import { SavedSearchToggle } from './saved-search-toggle.service';
import { StoryOverlay } from './story-overlay.service';
import { injectSwipeReturnsToArticle } from './search-back-swipe';
import { injectListOnScreen } from './list-cover';
import { provideRouteList } from './route-list-context';
import { ListContext } from '../state/list-context';
import { RefreshActions } from './refresh-actions.service';
import { ListReload } from './list-reload.service';
import { NewPostsWatch } from './new-posts-watch.service';
import { PageArticleSwap } from './page-article-swap.service';
import { OpenLinkTitle } from './open-link-title';
import { ReaderTabTitle } from './reader-tab-title.service';
import { RouterLink } from '@angular/router';
import { AuthService } from '../../core/auth/auth.service';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { flattenTagTree } from '../state/subscription-derivations';
import { StoryLayerComponent } from './story-layer/story-layer.component';
import { RefreshService } from '../state/refresh.service';
import { RecommendationsService } from '../state/recommendations.service';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { SavedSearchesStore } from '../state/saved-searches.store';
import { AiAvailabilityService } from '../../core/ai-availability.service';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { SidebarStyleService } from '../../core/preferences/sidebar-style.service';
import { ReadingLayoutService } from '../reading-layout.service';
import { LayoutService } from '../layout.service';
import { SidebarVisibilityService } from './sidebar-visibility.service';
import { searchTermOf, selectedTagIdOf, trendingWindowOf } from '../query/query';
import { SearchNavigation } from '../query/search-navigation.service';
import { ListOrderService } from '../list/list-order.service';
import { ListPreferences } from '../list/list-preferences.service';
import { ListScrollReset } from '../scroll/list-scroll-reset';
import { SubscriptionTagDto, TagDto } from '../models';
import { ReaderHeaderComponent } from './header/reader-header.component';
import { SidebarComponent } from './sidebar/sidebar.component';
import { EntryListComponent } from '../list/entry-list/entry-list.component';
import { NotificationListComponent } from '../notifications/notification-list/notification-list.component';
import { ReaderViewComponent } from '../article/reader-view/reader-view.component';
import { LinkReaderComponent } from '../article/link-reader/link-reader.component';
import { PendingReaderComponent } from '../article/pending-reader/pending-reader.component';
import { RelatedTrail } from '../article/related-articles/related-trail';
import { AudioPlayerBarComponent } from './audio-player-bar/audio-player-bar.component';
import { ManageActions } from '../feeds/manage/manage-actions.service';
import { TagActions } from '../feeds/manage/tag-actions.service';
import { DrawerSwipeDirective } from './drawer-swipe.directive';
import { PaneResizeDirective } from './pane-resize.directive';
import { SidebarCountsPoll, provideSidebarCountsPoll } from './sidebar-counts-poll.service';
import { ReaderBootLoads } from './reader-boot-loads.service';
import { CompletedEntriesMerge } from './completed-entries-merge';
import { PendingEntriesPoll } from './pending-entries-poll.service';
import { holdReaderPage } from './reader-page';
import { focusShowSidebarButtonOnCollapse } from './show-sidebar-focus';
import { closeDrawerOnNavigation } from './drawer-navigation';
import { PageChromeGeometry } from './page-chrome-geometry';
import { PageScrollOwner } from './page-scroll-owner';
import { EntersStillDirective } from './enters-still.directive';
import { PageLayerDirective } from './page-layer.directive';
import { observeResize } from '../../shared/observe-resize';
import { SightedPreviews } from './sighted-previews.service';
import { PreviewProgress } from '../link-card/preview-progress';
import { IconComponent } from '../../shared/icon/icon.component';
import { IconButtonDirective } from '../../shared/icon-button/icon-button.directive';
import { ListActionDirective } from '../../shared/list-action/list-action.directive';
import { FeedIntroComponent } from './feed-intro/feed-intro.component';
import { TrendingWindowSwitchComponent } from '../trending/trending-window-switch/trending-window-switch.component';
import { UrlDropZoneComponent } from './url-drop/url-drop-zone.component';
import { TranslocoPipe } from '@jsverse/transloco';

@Component({
  selector: 'app-reader-shell',
  imports: [
    NgTemplateOutlet,
    ReaderHeaderComponent,
    SidebarComponent,
    EntryListComponent,
    NotificationListComponent,
    ReaderViewComponent,
    LinkReaderComponent,
    PendingReaderComponent,
    StoryLayerComponent,
    AudioPlayerBarComponent,
    UrlDropZoneComponent,
    DrawerSwipeDirective,
    PaneResizeDirective,
    PageLayerDirective,
    EntersStillDirective,
    IconComponent,
    IconButtonDirective,
    ListActionDirective,
    FeedIntroComponent,
    TrendingWindowSwitchComponent,
    RouterLink,
    TranslocoPipe,
  ],
  templateUrl: './reader-shell.component.html',
  styleUrl: './reader-shell.component.scss',
  // Per-reader state: provided here so none of it outlives the reader.
  providers: [
    ReaderBootLoads,
    ...provideSidebarCountsPoll(),
    CompletedEntriesMerge,
    SightedPreviews,
    PendingEntriesPoll,
    PageScrollOwner,
    { provide: PreviewProgress, useExisting: PendingEntriesPoll },
    ReaderRouteState,
    ...provideRouteList(),
    provideLinkNavigation(),
    EntryStateActions,
    ...provideTrendingStoryActions(),
    provideTrendingCardContext(),
    MarkReadActions,
    ReaderOnboarding,
    PasskeyFirstBootOffer,
    SavedSearchToggle,
    StoryOverlay,
    RefreshActions,
    OpenLinkTitle,
    ReaderTabTitle,
    RelatedTrail,
    PageArticleSwap,
    ArticleLayers,
    ...provideAddressRequests(),
    { provide: EntryActionHandler, useExisting: EntryStateActions },
  ],
})
export class ReaderShellComponent implements OnInit, AfterViewInit, OnDestroy {
  protected readonly searchNavigation = inject(SearchNavigation);
  protected readonly auth = inject(AuthService);
  private readonly hostRef = inject(ElementRef<HTMLElement>);
  private readonly zone = inject(NgZone);

  readonly manage = inject(ManageActions);
  readonly tagActions = inject(TagActions);
  readonly subs = inject(SubscriptionsStore);
  readonly refreshSvc = inject(RefreshService);
  readonly recs = inject(RecommendationsService);
  readonly savedSearchesStore = inject(SavedSearchesStore);
  readonly followedStoriesStore = inject(FollowedStoriesStore);
  private readonly bootLoads = inject(ReaderBootLoads);
  readonly ai = inject(AiAvailabilityService);
  protected readonly digestAvailability = inject(DigestAvailabilityService);
  readonly layout = inject(ReadingLayoutService);
  readonly screen = inject(LayoutService);
  readonly sidebarVisibility = inject(SidebarVisibilityService);
  protected readonly sidebarStyle = inject(SidebarStyleService);
  /** Injected for its effect: it watches navigations so that a clicked list
   *  starts at the top while a list returned to keeps its place (#286). The
   *  reader is the only place that imports it, which is what keeps it out of
   *  the initial bundle. */
  private readonly listScrollReset = inject(ListScrollReset);
  /** Injected for its timer: it keeps every count on screen — sidebar badges,
   *  list heading, tab title (#709) — moving on its own while the reader is
   *  open (#708). Holding it starts it. */
  private readonly countsPoll = inject(SidebarCountsPoll);
  protected readonly pendingPoll = inject(PendingEntriesPoll);

  protected readonly onboarding = inject(ReaderOnboarding);
  /** Injected for its effect: holding it opens the passkey offer when due. */
  private readonly passkeyOffer = inject(PasskeyFirstBootOffer);

  /** Holding it also opens the page an `?open=` address names. */
  protected readonly urlOpener = inject(UrlOpener);

  /** Injected for their effects: they act on a `?subscribe=` address and on a shared page. */
  private readonly subscribeRequest = inject(SubscribeRequest);
  private readonly shareRequest = inject(ShareRequest);

  readonly listOrder = inject(ListOrderService);
  protected readonly listPreferences = inject(ListPreferences);
  protected readonly routeList = inject(ListContext);
  protected readonly routeState = inject(ReaderRouteState);
  readonly selection = this.routeState.selection;
  readonly entryId = this.routeState.entryId;
  protected readonly articleLayers = inject(ArticleLayers);
  readonly heading = inject(ListHeading);
  readonly entryActions = inject(EntryStateActions);
  readonly markRead = inject(MarkReadActions);
  readonly savedSearch = inject(SavedSearchToggle);
  readonly storyOverlay = inject(StoryOverlay);
  /** What the sidebar marks: a story's list over the route's while it is open (#2329). */
  protected readonly listOnScreen = injectListOnScreen();
  readonly refresh = inject(RefreshActions);

  /** Feed tags keyed by subscription id — feeds the tag pills on entries and the
   *  article view without threading tags through each entry DTO. */
  readonly feedTags = computed(() => {
    const tagsBySubscription = new Map<number, SubscriptionTagDto[]>();
    for (const subscription of this.subs.subscriptions())
      tagsBySubscription.set(subscription.id, subscription.tags);
    return tagsBySubscription;
  });
  readonly paneMode = computed(() => this.layout.mode() === 'pane' && this.screen.isWide());
  readonly searchPane = computed(
    () =>
      this.screen.isWide() && this.selection().kind === 'search' && this.layout.mode() === 'list',
  );
  readonly splitView = computed(() => this.paneMode() || this.searchPane());
  /** An article or link card filling the whole main area (not the split pane). */
  readonly articleFullscreen = computed(
    () => this.articleLayers.layers().length > 0 && !this.splitView(),
  );

  /** The user's tags for the mobile swipe row (the sidebar covers wider screens). */
  readonly headerTags = computed<TagDto[]>(() =>
    flattenTagTree(this.subs.tagTree()).map((node) => node.tag),
  );
  readonly activeTagId = computed(() => selectedTagIdOf(this.selection()));
  readonly searchTerm = computed(() => searchTermOf(this.selection()));
  readonly trendingWindow = computed(() => trendingWindowOf(this.selection()));
  readonly allItemsActive = computed(() => this.selection().kind === 'all');

  readonly headerHeight = signal(0);
  private readonly hdr = viewChild('hdr', { read: ElementRef });
  /** Only one of the two template branches renders a list at a time. */
  private readonly list = viewChild(EntryListComponent);
  private readonly storyLayer = viewChild(StoryLayerComponent);
  /** The list the shell's chrome acts on: a story's over the route's while it is open (#2329). */
  protected readonly visibleList = computed(() => this.storyLayer()?.list() ?? this.list());
  private readonly header = viewChild(ReaderHeaderComponent);
  /** Whether the mobile header's own search bar covers it — read from the
   *  child rather than owned here, since the bar's open/closed state (trigger,
   *  close button, Escape, outside click) is entirely the header's business. */
  private readonly headerSearchOpen = computed(() => this.header()?.searchOpen() ?? false);
  // Mobile hide-on-scroll app bar — the LIST's chrome, not a separate state: it
  // mirrors the list's own `collapsed` (same scroll logic, reset on selection
  // change), so the bar reacts to the list scroller alone, never an article's or
  // the tag row's (#128), and follows a view switch without a stale-offset
  // recompute (#630). An open overlay (drawer/search bar) force-shows it; a
  // full-screen article sits above the bar with its own toolbar, untouched (#128).
  readonly headerHidden = computed(
    () => !this.sidebarOpen() && !this.headerSearchOpen() && (this.list()?.collapsed() ?? false),
  );
  private stopHeaderResize?: () => void;
  /** Mobile drawer state; the sidebar is a fixed overlay below 720px. */
  readonly sidebarOpen = signal(false);
  /** Mirror of the sidebar's Organise model. Owned here so closing the drawer
   *  can reset it, and so the close-swipe pauses while a drag is possible. */
  readonly sidebarOrganising = signal(false);

  protected readonly swipeReturnsToArticle = injectSwipeReturnsToArticle();

  /** The open drawer covers the list; nothing may scroll it beneath. A full-screen article
   *  pins the list itself (PageScrollOwner, #2038). */
  private readonly _holdPage = holdReaderPage(
    computed(() => this.sidebarOpen() && this.screen.isNarrow()),
  );

  /** The wide-layout sidebar is collapsed: the user hid it, and the layout is
   *  not the narrow drawer, where `sidebarOpen` governs instead. Drives both the
   *  `.body` class the stylesheet keys the column's `display` to, and the "Show
   *  sidebar" button the list header offers as the way back. */
  readonly sidebarCollapsed = computed(
    () => this.sidebarVisibility.hidden() && !this.screen.isNarrow(),
  );
  /** Closed drawer or collapsed column: what `openSidebar()` reveals. */
  readonly sidebarOutOfView = computed(() => this.screen.isNarrow() || this.sidebarCollapsed());

  private readonly listColumn = viewChild<ElementRef<HTMLElement>>('listColumn');
  private readonly storyColumn = viewChild<ElementRef<HTMLElement>>('storyColumn');
  private readonly mainColumn = viewChild<ElementRef<HTMLElement>>('mainEl');
  private readonly audioBar = viewChild('audioBar', { read: ElementRef });
  private readonly _chromeGeometry = new PageChromeGeometry({
    host: this.hostRef.nativeElement,
    // Off split view the list column is main's box, which stays in flow while the list is pinned.
    // In split view an open story is the column: the list it covers leaves the render tree (#2815).
    listColumn: () =>
      (this.splitView() ? (this.storyColumn() ?? this.listColumn()) : this.mainColumn())
        ?.nativeElement,
    main: () => this.mainColumn()?.nativeElement,
    audioBar: () => this.audioBar()?.nativeElement as HTMLElement | undefined,
  });
  private readonly _focusShowButton = focusShowSidebarButtonOnCollapse(
    this.sidebarCollapsed,
    this.hostRef.nativeElement,
  );

  ngOnInit(): void {
    this.bootLoads.start();
  }

  ngAfterViewInit(): void {
    const headerElement = this.hdr()?.nativeElement as HTMLElement | undefined;
    if (headerElement) {
      // Floor the *fractional* rendered height, not `offsetHeight`: with the
      // mobile tag row present the bar's real height is fractional, and
      // rounding up drops elements anchored at `--app-bar-h` a sub-pixel
      // below the bar's true edge, opening a hairline on iOS Safari (#122).
      this.stopHeaderResize = observeResize(this.zone, [headerElement], () =>
        this.headerHeight.set(Math.floor(headerElement.getBoundingClientRect().height)),
      );
    }
    // This height drives the content area's top padding, not just the header's
    // slide. Until the observer's first callback lands, the stylesheet's own 56px holds.
  }

  ngOnDestroy(): void {
    this.stopHeaderResize?.();
  }

  /**
   * Publish the bar's geometry to everything under the shell as inherited
   * custom properties (#87):
   *
   *   --app-bar-h      how much space a scrolling pane reserves at its top
   *   --app-bar-shift  how far a pane's own sticky furniture travels with the
   *                    bar when it retracts, so nothing is left hanging in the
   *                    gap the bar leaves behind
   *
   * Both are constants from the panes' point of view: `--app-bar-h` never
   * changes with hidden state, and the bar never changes with an article
   * either (a full-screen article sits above it with its own toolbar, #128).
   * Set imperatively, not via `[style.--x]`, for certain compiler support.
   */
  private readonly _publishBarVars = effect(() => {
    const style = this.hostRef.nativeElement.style;
    const height = this.headerHeight();
    if (height > 0) style.setProperty('--app-bar-h', `${height}px`);
    style.setProperty('--app-bar-shift', this.headerHidden() ? `-${height}px` : '0px');
  });

  private readonly listReload = inject(ListReload);
  /** After `ListReload`, so that a list switch has set `loading` before the watch looks. */
  protected readonly newPosts = inject(NewPostsWatch);

  private readonly _closeDrawerOnNavigation = closeDrawerOnNavigation(this.sidebarOpen, () =>
    this.setSidebarOpen(false),
  );

  private readonly tabTitle = inject(ReaderTabTitle);

  /** The drawer on a narrow layout, the collapsed column on a wide one. */
  openSidebar(): void {
    if (this.screen.isNarrow()) this.setSidebarOpen(true);
    else this.sidebarVisibility.show();
  }

  setSidebarOpen(open: boolean): void {
    if (!open) this.sidebarOrganising.set(false);
    this.sidebarOpen.set(open);
  }

  /** The top bar's empty middle was tapped: send the list back to the top. */
  onScrollListTop(): void {
    this.visibleList()?.scrollToTop();
  }

  onMarkAboveRead(ids: number[]): void {
    this.markRead.confirmMarkAboveRead(ids, () => this.list()?.hideAboveMarked(ids));
  }

  onUnreadOnlyChange(unreadOnly: boolean): void {
    this.listPreferences.setUnreadOnly(this.selection(), unreadOnly);
  }

  onSearch(term: string): void {
    this.searchNavigation.search(term);
  }
}
