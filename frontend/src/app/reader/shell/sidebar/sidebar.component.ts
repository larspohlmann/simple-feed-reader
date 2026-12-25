import {
  ChangeDetectorRef,
  Component,
  ElementRef,
  computed,
  effect,
  inject,
  input,
  model,
  output,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { RouterLink } from '@angular/router';
import {
  CdkDrag,
  CdkDragDrop,
  CdkDropList,
  CdkDropListGroup,
  moveItemInArray,
} from '@angular/cdk/drag-drop';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { SectionHeadTemplateDirective, SectionHeadView } from './section-head-template.directive';
import { SearchFieldComponent } from '../search-field/search-field.component';
import { ScrollOutsideZoneDirective } from '../../scroll/scroll-outside-zone.directive';
import { atTop } from '../../reader-gestures';
import { SidebarFootComponent } from './sidebar-foot.component';
import { SidebarFeedRowComponent } from './sidebar-feed-row.component';
import { DropData, feedMove, isFeedDrag } from './sidebar-drops';
import { SidebarFollowedStoriesComponent } from './sidebar-followed-stories.component';
import { SidebarCollectionComponent } from './sidebar-collection.component';
import { SidebarSavedSearchesComponent } from './sidebar-saved-searches.component';
import { SidebarSocialSectionComponent } from './sidebar-social-section.component';
import { OrganiseFolders } from './organise-folders.service';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarTagTreeComponent } from './sidebar-tag-tree.component';
import { SidebarTagsHeadMenuComponent } from './sidebar-tags-head-menu.component';
import { SidebarViewsComponent } from './sidebar-views.component';
import { TagNode, keepsSavedFirst, tagNodesById } from '../../state/subscription-derivations';
import { TagDragSession } from '../../tag-drag-session';
import { SocialSection, isSavedArticlesFeed } from '../../state/social-sections';
import { ForYouCountStore } from '../../state/for-you-count.store';
import { YourStreamCountStore } from '../../state/your-stream-count.store';
import { NotificationCountStore } from '../../notifications/notification-count.store';
import { TrendingCountStore } from '../../trending/trending-count.store';
import {
  Selection,
  searchTermOf,
  selectedGroupOf,
  selectedSavedSearchIdOf,
  selectedTagIdOf,
} from '../../query/query';
import { selectionQueryParams } from '../../query/selection-params';
import { FeedGroupName } from '../../../core/feed-group';
import { SavedSearchDto, SubscriptionDto } from '../../models';
import { FollowedStoryDto } from '../../trending/trending.models';
import { isSubscriptionDrag } from '../../drag-payload';
import { RefreshService } from '../../state/refresh.service';
import { LayoutService } from '../../layout.service';
import { SidebarVisibilityService } from '../sidebar-visibility.service';
import { focusCollapseButtonOnReturn } from '../show-sidebar-focus';
import { ManageActions } from '../../feeds/manage/manage-actions.service';
import { TOUCH_DRAG_START_DELAY } from '../../../shared/touch-drag-delay';
import { SidebarCountsService } from '../../../core/preferences/sidebar-counts.service';
import { persistedToggle } from '../../../core/preferences/persisted-toggle';
import { sameIds } from '../../../core/same-ids';
import { LabelsStore } from '../../labels/labels.store';
import { TagsStore } from '../../state/tags.store';
import { injectOffline } from '../../../offline/connectivity.service';

/** localStorage keys holding whether each sidebar section is collapsed.
 *  Namespaced under `sfr.*` like the other persisted UI preferences. */
const TAGS_COLLAPSED_KEY = 'sfr.tags.collapsed';
const FEEDS_COLLAPSED_KEY = 'sfr.feeds.collapsed';

@Component({
  selector: 'app-sidebar',
  imports: [
    RouterLink,
    IconComponent,
    SectionHeadTemplateDirective,
    SearchFieldComponent,
    SidebarFootComponent,
    SidebarFeedRowComponent,
    SidebarCollectionComponent,
    SidebarFollowedStoriesComponent,
    SidebarSavedSearchesComponent,
    SidebarSocialSectionComponent,
    TranslocoPipe,
    CdkDropListGroup,
    CdkDropList,
    CdkDrag,
    SidebarTagTreeComponent,
    SidebarTagsHeadMenuComponent,
    SidebarViewsComponent,
    NgTemplateOutlet,
    ScrollOutsideZoneDirective,
  ],
  templateUrl: './sidebar.component.html',
  styleUrl: './sidebar.component.scss',
  providers: [SidebarRowActions, TagDragSession, OrganiseFolders],
  host: { '[class.sidebar-no-counts]': '!counts.visible()' },
})
export class SidebarComponent {
  protected readonly selectionQueryParams = selectionQueryParams;
  protected readonly manage = inject(ManageActions);
  protected readonly forYouCount = inject(ForYouCountStore);
  protected readonly yourStreamCount = inject(YourStreamCountStore);
  protected readonly notificationCount = inject(NotificationCountStore);
  protected readonly trendingCount = inject(TrendingCountStore);
  protected readonly labels = inject(LabelsStore);

  readonly tagTree = input.required<TagNode[]>();
  private readonly tagNodeById = computed(() => tagNodesById(this.tagTree()));
  readonly untagged = input.required<SubscriptionDto[]>();
  readonly socialSections = input<SocialSection[]>([]);
  readonly totalUnread = input.required<number>();
  readonly sharedCount = input(0);
  readonly likedCount = input(0);
  readonly viewedCount = input(0);
  readonly groupUnread = input<Readonly<Record<FeedGroupName, number>>>({ tags: 0, feeds: 0 });
  readonly activeStoryId = input<number | null>(null);
  readonly followedStories = input<FollowedStoryDto[]>([]);
  readonly savedSearches = input<SavedSearchDto[]>([]);
  readonly mailEnabled = input<boolean>(false);
  readonly digestEnabled = input<boolean>(false);

  /** Mail can send AND the account digest is on: the sidebar's digest controls show only then (#636). */
  protected readonly digestOn = computed(() => this.mailEnabled() && this.digestEnabled());
  readonly selection = input.required<Selection>();
  protected readonly activeGroup = computed(() => selectedGroupOf(this.selection()));
  protected readonly searchTerm = computed(() => searchTermOf(this.selection()));
  private readonly activeTagId = computed(() => selectedTagIdOf(this.selection()));
  protected readonly activeSavedSearchId = computed(() =>
    selectedSavedSearchIdOf(this.selection()),
  );
  readonly loading = input(false);
  /** A search request is in flight — distinct from `loading` above, which is
   *  the subscriptions store's own loading flag; conflating the two would show
   *  the search spinner while an unrelated subscriptions fetch runs. */
  readonly searchLoading = input(false);

  readonly refresh = output<void>();
  readonly addFeed = output<void>();
  readonly openUrl = output<void>();
  readonly closeDrawer = output<void>();
  /** The settled search term from the field, or '' when it is cleared. */
  // Semantic "settled search term" output, not a DOM element's search event.
  // eslint-disable-next-line @angular-eslint/no-output-native
  readonly search = output<string>();
  readonly removeSavedSearch = output<number>();

  readonly isFeedDrag = isFeedDrag;

  readonly isSavedArticlesFeed = isSavedArticlesFeed;

  readonly keepsSavedFirst = (index: number, drag: CdkDrag): boolean =>
    keepsSavedFirst(this.untagged(), drag.data, index);

  readonly refreshSvc = inject(RefreshService);
  protected readonly offline = injectOffline();
  protected readonly offlineInert = computed(() => (this.offline() ? '' : null));
  readonly screen = inject(LayoutService);
  readonly visibility = inject(SidebarVisibilityService);
  protected readonly counts = inject(SidebarCountsService);
  private readonly tagsStore = inject(TagsStore);
  private readonly folders = inject(OrganiseFolders);
  private readonly changeDetector = inject(ChangeDetectorRef);
  readonly organising = model(false);

  private readonly collapseButton = viewChild<ElementRef<HTMLButtonElement>>('collapseButton');
  private readonly focusOnReturn = focusCollapseButtonOnReturn(
    this.visibility.hidden,
    this.collapseButton,
  );

  /** A convertible losing its coarse pointer (docked keyboard, DevTools
   *  emulation off) must not strand Organise mode — its exit switch only
   *  renders on coarse pointers, so a stuck `true` leaves no way out. Reset
   *  instead. */
  private readonly exitOrganiseOnFinePointer = effect(() => {
    if (!this.screen.isCoarse()) untracked(() => this.organising.set(false));
  });

  private readonly collapseFoldersOnOrganise = effect(() => {
    if (this.organising()) untracked(() => this.folders.closeAll());
  });

  readonly expanded = signal<ReadonlySet<number>>(new Set());
  protected readonly openTags = computed(() =>
    this.organising() ? this.folders.openTags() : this.expanded(),
  );

  /** Unlike the in-memory Saved-searches and per-tag toggles, the Tags section persists across reloads. */
  private readonly tagsSection = persistedToggle(() => TAGS_COLLAPSED_KEY);
  readonly tagsExpanded = this.tagsSection.expanded;
  protected readonly tagsHead: SectionHeadView = {
    group: 'tags',
    section: this.tagsSection,
    icon: 'sell',
    label: 'reader.tags',
    toggleLabel: 'reader.toggleTags',
  };
  protected readonly tagsOpen = computed(() => this.isSectionOpen(this.tagsHead));

  /** The active tag's id followed by its ancestors' ids; empty while the list is not a tag's. */
  private readonly activeTagPath = computed(
    () => {
      const tagId = this.activeTagId();
      if (tagId === null) return [];
      return [tagId, ...this.tagsStore.hierarchy().ancestorIdsOf(tagId)];
    },
    { equal: sameIds },
  );

  /** Opening a tag's list reveals its row; a parent collapsed while that list stays open stays collapsed. */
  private readonly revealActiveTag = effect(() => {
    const [tagId, ...ancestorIds] = this.activeTagPath();
    if (tagId === undefined) return;
    untracked(() => {
      this.tagsSection.open();
      this.expanded.update((open) => new Set([...open, ...ancestorIds]));
    });
  });

  /** The drop list the Feeds section heads stays mounted while collapsed (see the template), so a feed drag out of
   *  a tag still lands. */
  private readonly feedsSection = persistedToggle(() => FEEDS_COLLAPSED_KEY);
  protected readonly feedsHead: SectionHeadView = {
    group: 'feeds',
    section: this.feedsSection,
    icon: 'rss_feed',
    label: 'reader.feeds',
    toggleLabel: 'reader.toggleFeeds',
  };
  protected readonly feedsOpen = computed(() => this.isSectionOpen(this.feedsHead));

  /** True while a feed row is being dragged (reveals the empty Feeds drop zone). */
  readonly dragging = signal(false);
  protected readonly scrolled = signal(false);
  protected readonly onScroll = (event: Event): void =>
    this.scrolled.set(!atTop((event.currentTarget as Element).scrollTop));
  protected readonly feedsSectionShown = computed(
    () => this.untagged().length > 0 || this.dragging() || this.organising(),
  );
  /** Hold-to-drag on touch so a normal swipe still scrolls the sidebar. Desktop
   *  keeps the long-press guard; while organising, drags start from the explicit
   *  handle so no guard is needed. */
  readonly dragDelay = computed(() => (this.organising() ? 0 : TOUCH_DRAG_START_DELAY));

  /** Coarse pointers may drag only in Organise mode; navigation is read-only. */
  readonly dragLocked = computed(() => this.screen.isCoarse() && !this.organising());

  /** Stable drop-target for the untagged bucket. */
  readonly untaggedDrop: DropData = { kind: 'untagged' };

  protected isSectionOpen({ group, section }: SectionHeadView): boolean {
    return this.organising() ? this.folders.isOpen(group) : section.expanded();
  }

  protected toggleSection({ group, section }: SectionHeadView): void {
    if (this.organising()) this.folders.toggle(group);
    else section.toggle();
  }

  protected setOpenTags(tagIds: ReadonlySet<number>): void {
    if (this.organising()) this.folders.setOpenTags(tagIds);
    else this.expanded.set(tagIds);
  }

  onFeedDragStart(): void {
    this.dragging.set(true);
    // CDK measures the drop lists right after this event; a Feeds list still collapsed then takes no drop.
    this.changeDetector.detectChanges();
  }

  onDragEnd(): void {
    this.dragging.set(false);
  }

  /** A drop on a feed list: reorder within it (same list) or move the feed's
   *  tags (from another list). */
  onDrop(event: CdkDragDrop<DropData>): void {
    const target = event.container.data;

    if (event.previousContainer === event.container) {
      if (event.previousIndex === event.currentIndex) return;
      if (target.kind === 'tag') {
        const ids = (this.tagNodeById().get(target.tag.id)?.subscriptions ?? []).map(
          (subscription) => subscription.id,
        );
        moveItemInArray(ids, event.previousIndex, event.currentIndex);
        this.manage.reorderTagFeeds(target.tag.id, ids);
      } else {
        const ids = this.untagged().map((subscription) => subscription.id);
        moveItemInArray(ids, event.previousIndex, event.currentIndex);
        this.manage.reorderUntagged(ids);
      }
      return;
    }

    if (isSubscriptionDrag(event.item.data)) {
      this.manage.moveFeedToTag(
        event.item.data,
        feedMove(event.previousContainer.data, target, event.currentIndex),
      );
    }
  }
}
