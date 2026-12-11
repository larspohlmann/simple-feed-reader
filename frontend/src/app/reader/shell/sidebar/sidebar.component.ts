import {
  Component,
  ElementRef,
  afterRenderEffect,
  computed,
  effect,
  inject,
  input,
  model,
  output,
  signal,
  untracked,
  viewChild,
  viewChildren,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { RouterLink } from '@angular/router';
import {
  CdkDrag,
  CdkDragDrop,
  CdkDragHandle,
  CdkDropList,
  CdkDropListGroup,
  moveItemInArray,
} from '@angular/cdk/drag-drop';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { TagGlyphComponent } from '../../../shared/tag-glyph/tag-glyph.component';
import { SectionHeadTemplateDirective, SectionHeadView } from './section-head-template.directive';
import { SearchFieldComponent } from '../search-field/search-field.component';
import { ScrollOutsideZoneDirective } from '../../scroll/scroll-outside-zone.directive';
import { atTop } from '../../reader-gestures';
import { SidebarFootComponent } from './sidebar-foot.component';
import { SidebarFeedRowComponent } from './sidebar-feed-row.component';
import { SidebarGroupRowComponent } from './sidebar-group-row.component';
import { SidebarFollowedStoriesComponent } from './sidebar-followed-stories.component';
import { SidebarCollectionComponent } from './sidebar-collection.component';
import { SidebarSavedSearchesComponent } from './sidebar-saved-searches.component';
import { SidebarSocialSectionComponent } from './sidebar-social-section.component';
import { SidebarSubtagBadgeComponent } from './sidebar-subtag-badge.component';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarTagRowMenuComponent } from './sidebar-tag-row-menu.component';
import { SidebarTagsHeadMenuComponent } from './sidebar-tags-head-menu.component';
import { SidebarViewsComponent } from './sidebar-views.component';
import { TagNode, tagNodesById } from '../../state/subscription-derivations';
import { TagDragSession } from '../../tag-drag-session';
import { SocialSection } from '../../state/social-sections';
import {
  Selection,
  searchTermOf,
  selectedGroupOf,
  selectedSavedSearchIdOf,
  selectedTagIdOf,
} from '../../query/query';
import { selectionQueryParams } from '../../query/selection-params';
import { FeedGroupName } from '../../../core/feed-group';
import { MoveFeedToTag, SavedSearchDto, SubscriptionDto, TagDto } from '../../models';
import { YourStreamTallyDto, NO_YOUR_STREAM_TALLY } from '../../sidebar-totals';
import { FollowedStoryDto, TrendingUnopened } from '../../trending/trending.models';
import { NO_TRENDING_UNOPENED } from '../../trending/trending-window';
import { isSubscriptionDrag } from '../../drag-payload';
import { RefreshService } from '../../state/refresh.service';
import { LayoutService } from '../../layout.service';
import { SidebarVisibilityService } from '../sidebar-visibility.service';
import { ManageActions } from '../../feeds/manage/manage-actions.service';
import { TagActions } from '../../feeds/manage/tag-actions.service';
import { TOUCH_DRAG_START_DELAY } from '../../../shared/touch-drag-delay';
import { persistedToggle } from '../../../core/preferences/persisted-toggle';
import { sameIds } from '../../../core/same-ids';
import { TagsStore } from '../../state/tags.store';
import { ConnectivityService } from '../../../offline/connectivity.service';
import { toggled } from '../../../core/toggled-set';

/** What a sidebar drop source or target represents: a tag, or the untagged bucket. */
export type DropData = { kind: 'tag'; tag: TagDto } | { kind: 'untagged' };

export interface TagBranchView {
  readonly node: TagNode;
  readonly open: boolean;
  readonly depth: number;
  readonly children: readonly TagBranchView[];
}

const tagIdOf = (data: DropData): number | null => (data.kind === 'tag' ? data.tag.id : null);

/** A feed dragged from one list to another at a dropped position. A drop back
 *  onto the list it came from is a reorder, handled before this. */
const feedMove = (source: DropData, target: DropData, position: number | null): MoveFeedToTag => ({
  fromTagId: tagIdOf(source),
  toTagId: tagIdOf(target),
  position,
});

/** localStorage keys holding whether each sidebar section is collapsed.
 *  Namespaced under `sfr.*` like the other persisted UI preferences. */
const TAGS_COLLAPSED_KEY = 'sfr.tags.collapsed';
const FEEDS_COLLAPSED_KEY = 'sfr.feeds.collapsed';

@Component({
  selector: 'app-sidebar',
  imports: [
    RouterLink,
    IconComponent,
    TagGlyphComponent,
    SectionHeadTemplateDirective,
    SearchFieldComponent,
    SidebarFootComponent,
    SidebarFeedRowComponent,
    SidebarGroupRowComponent,
    SidebarCollectionComponent,
    SidebarFollowedStoriesComponent,
    SidebarSavedSearchesComponent,
    SidebarSocialSectionComponent,
    SidebarSubtagBadgeComponent,
    TranslocoPipe,
    CdkDropListGroup,
    CdkDropList,
    CdkDrag,
    CdkDragHandle,
    SidebarTagRowMenuComponent,
    SidebarTagsHeadMenuComponent,
    SidebarViewsComponent,
    NgTemplateOutlet,
    ScrollOutsideZoneDirective,
  ],
  templateUrl: './sidebar.component.html',
  styleUrl: './sidebar.component.scss',
  providers: [SidebarRowActions, TagDragSession],
})
export class SidebarComponent {
  protected readonly selectionQueryParams = selectionQueryParams;
  protected readonly manage = inject(ManageActions);
  private readonly tagActions = inject(TagActions);
  protected readonly rows = inject(SidebarRowActions);
  protected readonly tagSession = inject(TagDragSession);
  private readonly tagList = viewChild<ElementRef<HTMLElement>>('tagList');
  private readonly tagHeadRows = viewChildren<ElementRef<HTMLElement>>('tagHeadRow');

  readonly tagTree = input.required<TagNode[]>();
  private readonly tagNodeById = computed(() => tagNodesById(this.tagTree()));
  readonly untagged = input.required<SubscriptionDto[]>();
  readonly socialSections = input<SocialSection[]>([]);
  readonly totalUnread = input.required<number>();
  readonly sharedCount = input(0);
  readonly likedCount = input(0);
  readonly viewedCount = input(0);
  readonly forYouUnread = input(0);
  readonly trendingUnopened = input<TrendingUnopened>(NO_TRENDING_UNOPENED);
  readonly yourStream = input<YourStreamTallyDto>(NO_YOUR_STREAM_TALLY);
  readonly groupUnread = input<Readonly<Record<FeedGroupName, number>>>({ tags: 0, feeds: 0 });
  readonly activeStoryId = input<number | null>(null);
  readonly followedStories = input<FollowedStoryDto[]>([]);
  readonly savedSearches = input<SavedSearchDto[]>([]);
  /** The saved search the list is currently showing, by id, or null. The shell
   *  decides it — re-encoding the term to string-compare made a subtly
   *  different rule (a trailing tab/nbsp reads whole-word to the decoder, not
   *  to a string match). An id compares one way only. */
  /** Whether the account has mail sending enabled. The per-search digest
   *  toggle only renders when this is true — with mail off there is nowhere
   *  for the flag to send to. */
  readonly mailEnabled = input<boolean>(false);
  /** Whether the account's own digest is on. The per-search toggle needs this
   *  too: with the digest off, per-search inclusion has no digest to appear
   *  in, so the envelope button would control nothing (#636). */
  readonly digestEnabled = input<boolean>(false);

  /** The trailing envelope button shows only when mail can send AND the account
   *  digest is on. The saved-search row styles itself around its presence,
   *  restoring plain nav-row height/padding when absent (#636). */
  protected readonly showDigestToggles = computed(() => this.mailEnabled() && this.digestEnabled());
  readonly selection = input.required<Selection>();
  protected readonly activeGroup = computed(() => selectedGroupOf(this.selection()));
  protected readonly searchTerm = computed(() => searchTermOf(this.selection()));
  protected readonly activeTagId = computed(() => selectedTagIdOf(this.selection()));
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
  readonly closeDrawer = output<void>();
  /** The settled search term from the field, or '' when it is cleared. */
  // Semantic "settled search term" output, not a DOM element's search event.
  // eslint-disable-next-line @angular-eslint/no-output-native
  readonly search = output<string>();
  /** The mail icon on a saved-search row was clicked; the shell confirms and
   *  flips `includeInDigest`. */
  readonly toggleDigest = output<SavedSearchDto>();

  /** Feed lists accept only feed drags. */
  readonly isFeedDrag = (drag: CdkDrag): boolean => isSubscriptionDrag(drag.data);

  readonly refreshSvc = inject(RefreshService);
  protected readonly offline = inject(ConnectivityService).offline;
  protected readonly offlineInert = computed(() => (this.offline() ? '' : null));
  readonly screen = inject(LayoutService);
  readonly visibility = inject(SidebarVisibilityService);
  private readonly tagsStore = inject(TagsStore);
  readonly organising = model(false);

  private readonly collapseButton = viewChild<ElementRef<HTMLButtonElement>>('collapseButton');
  /** Skips the mount run so a page load does not pull focus onto the collapse
   *  button before the user has asked for anything. */
  private returningFromHidden = false;

  /** When the sidebar comes back from hidden, focus its collapse button so a
   *  keyboard user who clicked "Show sidebar" is not dropped to `<body>`. Its
   *  counterpart, the shell's "Show sidebar" button, focuses itself the same
   *  way when the sidebar hides. `afterRenderEffect` because the button must be
   *  in the DOM already — a plain effect fires while the column is still hidden. */
  private readonly focusOnReturn = afterRenderEffect(() => {
    const hidden = this.visibility.hidden();
    if (hidden) {
      this.returningFromHidden = true;
      return;
    }
    if (!this.returningFromHidden) return;
    this.returningFromHidden = false;
    this.collapseButton()?.nativeElement.focus({ preventScroll: true });
  });

  /** A convertible losing its coarse pointer (docked keyboard, DevTools
   *  emulation off) must not strand Organise mode — its exit switch only
   *  renders on coarse pointers, so a stuck `true` leaves no way out. Reset
   *  instead. */
  private readonly exitOrganiseOnFinePointer = effect(() => {
    if (!this.screen.isCoarse()) untracked(() => this.organising.set(false));
  });
  readonly expanded = signal<ReadonlySet<number>>(new Set());

  readonly tagGroups = computed<TagBranchView[]>(() => {
    const expanded = this.expanded();
    const branch = (node: TagNode, depth: number): TagBranchView => {
      const open = expanded.has(node.tag.id);
      const children = open ? node.children.map((child) => branch(child, depth + 1)) : [];
      return { node, open, depth, children };
    };
    return this.tagTree().map((root) => branch(root, 0));
  });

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
  readonly feedsExpanded = this.feedsSection.expanded;
  protected readonly feedsHead: SectionHeadView = {
    group: 'feeds',
    section: this.feedsSection,
    icon: 'rss_feed',
    label: 'reader.feeds',
    toggleLabel: 'reader.toggleFeeds',
  };

  /** True while a feed row is being dragged (reveals the empty Feeds drop zone). */
  readonly dragging = signal(false);
  protected readonly scrolled = signal(false);
  protected readonly onScroll = (event: Event): void =>
    this.scrolled.set(!atTop((event.currentTarget as Element).scrollTop));
  protected readonly feedsSectionShown = computed(
    () => this.untagged().length > 0 || this.dragging() || this.organising(),
  );
  /** Key of the drop target currently under the pointer, for the hover outline. */
  readonly dropHover = signal<string | null>(null);
  /** Hold-to-drag on touch so a normal swipe still scrolls the sidebar. Desktop
   *  keeps the long-press guard; while organising, drags start from the explicit
   *  handle so no guard is needed. */
  readonly dragDelay = computed(() => (this.organising() ? 0 : TOUCH_DRAG_START_DELAY));

  /** Coarse pointers may drag only in Organise mode; navigation is read-only. */
  readonly dragLocked = computed(() => this.screen.isCoarse() && !this.organising());

  /** Stable drop-target for the untagged bucket. */
  readonly untaggedDrop: DropData = { kind: 'untagged' };
  /** Typed drop-target for a tag (a template literal wouldn't narrow to DropData). */
  readonly tagDrop = (tag: TagDto): DropData => ({ kind: 'tag', tag });

  onFeedDragStart(): void {
    this.dragging.set(true);
  }

  onDragEnd(): void {
    this.dragging.set(false);
    this.dropHover.set(null);
  }

  startTagDrag(tag: TagDto): void {
    const list = this.tagList()?.nativeElement;
    if (list === undefined) return;
    const headers = this.tagHeadRows().map(({ nativeElement }) => ({
      tagId: Number(nativeElement.dataset['tagId']),
      element: nativeElement,
    }));
    this.tagSession.start(tag, { headers, listEnd: list, origin: list });
  }

  moveTagDrag(clientY: number): void {
    this.tagSession.move(clientY);
  }

  endTagDrag(): void {
    const ended = this.tagSession.end();
    if (ended === null) return;
    this.tagActions.moveTag(ended.tag, ended.drop);
    const parentId = ended.drop.parentId;
    if (parentId !== null) this.expanded.update((open) => new Set(open).add(parentId));
  }

  onTagHeadDrop(event: CdkDragDrop<DropData>): void {
    this.dropHover.set(null);
    if (!isSubscriptionDrag(event.item.data)) return;
    // A tag header shows no feed list, so a feed dropped on it appends.
    this.manage.moveFeedToTag(
      event.item.data,
      feedMove(event.previousContainer.data, event.container.data, null),
    );
  }

  /** A drop on a feed list: reorder within it (same list) or move the feed's
   *  tags (from another list). */
  onDrop(event: CdkDragDrop<DropData>): void {
    this.dropHover.set(null);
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

  toggle(tagId: number): void {
    this.expanded.update((set) => toggled(set, tagId));
  }
}
