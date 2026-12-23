import {
  Component,
  ElementRef,
  NgZone,
  TemplateRef,
  computed,
  effect,
  inject,
  input,
  output,
  viewChild,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { SpinnerComponent } from '../../../shared/spinner/spinner.component';
import { LoadingOverlayComponent } from '../../../shared/loading-overlay/loading-overlay.component';
import { ToTopButtonComponent } from '../../../shared/to-top-button/to-top-button.component';
import { ProgressRailComponent } from '../../../shared/progress-rail/progress-rail.component';
import { EntryRowComponent } from '../entry-row/entry-row.component';
import { RecommendationStripComponent } from '../recommendation-strip/recommendation-strip.component';
import { RunHeaderComponent } from '../run-header/run-header.component';
import { ListDividerComponent } from '../list-divider/list-divider.component';
import { MagazineBlock } from '../magazine/magazine-block';
import { MagazineBlockComponent, NO_TAGS } from '../magazine/magazine-block.component';
import { ListHeaderComponent, TitleCount } from '../list-header/list-header.component';
import { UndoPlaceholderComponent } from '../undo-placeholder/undo-placeholder.component';
import { UndoOffer } from '../../state/undo-offers';
import { ListEmptyStateComponent } from '../list-empty-state/list-empty-state.component';
import { ReadingLayout } from '../../reading-layout.service';
import { EntryDto, ListOrder, SubscriptionTagDto, TagDto } from '../../models';
import { Selection, isFeedList, offersMarkAboveRead, searchTermOf } from '../../query/query';
import { searchWords } from '../../query/search-term';
import { Problem } from '../../../core/problem';
import { LayoutService } from '../../layout.service';
import { ListFrameComponent } from '../list-frame/list-frame.component';
import { observeSentinel } from '../paging';
import { HandednessService } from '../../../core/preferences/handedness.service';
import { MagazineStyleService } from '../../../core/preferences/magazine-style.service';
import { withFoldedEntries } from './above-fold';
import { ListAboveFold } from './list-above-fold';
import { LabelGlyph } from '../../labels/labels.models';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import { UnlockedVideoElements } from '../../media/autoplay/unlocked-video-elements';
import { NearViewportMedia } from '../../media/near-viewport-media';
import { pauseMediaWhileAnEntryIsOpen } from '../magazine/blocks/entry-media/pause-media';
import { listBlockKey } from './hidden-overlay';
import { ListContent } from './list-content';
import { PullToRefresh } from './pull-to-refresh';
import { ListScrollState } from './list-scroll-state';
import { closeLeavingGaps } from './gap-close';
import { ListReadingFocus } from './list-reading-focus';
import { EstimatedListBottom } from './estimated-list-bottom';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { SpringJump } from '../../../shared/scroll-host/spring-jump.service';
import { ScrollHosts } from '../../../shared/scroll-host/scroll-hosts.service';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { ScrollProgressRail } from '../../../shared/progress-rail/scroll-progress-rail';
import { PageScrollbar } from '../../../shared/page-scrollbar/page-scrollbar';
import { prefersReducedMotion } from '../../../core/reduced-motion';
import { FeedLanguage } from '../../feed-language';
import { StoryContextDirective } from '../../trending/story-context';
import { ListItem, leadOf, storyOf } from '../../state/list-item';
import { StoryTitleComponent } from '../../trending/story-title/story-title.component';
import { ListSourceLineComponent } from '../list-source-line/list-source-line.component';
import { ListDebug } from '../../state/list-debug';
import { injectOffline } from '../../../offline/connectivity.service';

@Component({
  selector: 'app-entry-list',
  providers: [ListAutoplayCoordinator, UnlockedVideoElements, NearViewportMedia, SpringJump],
  imports: [
    NgTemplateOutlet,
    TranslocoPipe,
    IconComponent,
    ListFrameComponent,
    SpinnerComponent,
    LoadingOverlayComponent,
    EntryRowComponent,
    StoryContextDirective,
    RecommendationStripComponent,
    RunHeaderComponent,
    ListDividerComponent,
    MagazineBlockComponent,
    StoryTitleComponent,
    UndoPlaceholderComponent,
    ListHeaderComponent,
    ListEmptyStateComponent,
    ToTopButtonComponent,
    ProgressRailComponent,
    ListSourceLineComponent,
  ],
  templateUrl: './entry-list.component.html',
  styleUrl: './entry-list.component.scss',
})
export class EntryListComponent {
  readonly title = input.required<string>();
  /** The search title's lead, quoted term, and count pill, kept as three pieces
   *  (#581 round 2) so the count renders as a pill instead of inline text. Only
   *  meaningful for a search; empty/null otherwise, where `title()` is unsplit. */
  readonly searchTitlePrefix = input<string>('');
  readonly searchTitleTerm = input<string>('');
  /** The pill's text (e.g. `"86"` or `"86+"`), or null to render no pill —
   *  null while the search is still in flight, so the count never flashes a
   *  stale or false number (see `ListHeading.searchCountLabel`). */
  readonly searchCountLabel = input<string | null>(null);
  /** How much this list holds, as a quiet pill beside the name; 0 renders
   *  nothing, matching the sidebar's dropped badge. A search ignores this and
   *  uses `searchCountLabel` instead, which carries its own "+" rule. */
  readonly titleCount = input<TitleCount>({ value: 0, counts: 'items' });
  /** How many saved searches the account keeps. The combined view's empty state
   *  distinguishes "you have none" from "yours match nothing", and only the
   *  shell holds that number. */
  readonly savedSearchCount = input(0);
  /** The tag the heading names, when the list is scoped to one. It carries the
   *  glyph and the colour the sidebar row already shows, so the same tag reads
   *  the same in both places; null for every other selection. */
  readonly titleTag = input<TagDto | null>(null);
  readonly titleLabel = input<LabelGlyph | null>(null);
  /** The favicon of the feed the heading names, when scoped to one subscription
   *  — mirrors the sidebar row's icon so heading and row read as the same feed.
   *  Null, and unrendered, for every other selection. */
  readonly titleFaviconUrl = input<string | null>(null);
  readonly titleLanguage = input<FeedLanguage | null>(null);
  readonly titleAvatarUrl = input<string | null>(null);
  readonly items = input.required<ListItem[]>();
  /** Lead ids of rows collapsed out of the list (un-favourited/un-kept/marked-unread
   *  in their saved view). A leaving row fades then collapses in place, staying
   *  in `items` so the magazine plan keeps its shape; a reload clears it. */
  readonly leavingIds = input<ReadonlySet<number>>(new Set());
  /** By lead id, the offer drawn in the place of a row that just left (#3192). */
  readonly undoOffers = input<ReadonlyMap<number, UndoOffer>>(new Map());
  /** On a followed story, the rows that joined since the last visit, drawn between "Since your last visit" and "Before your last visit". */
  readonly newSinceVisitIds = input<ReadonlySet<number>>(new Set());

  readonly loading = input.required<boolean>();
  readonly mutating = input(false);
  /** A command of the shell's on the wire, such as saving the search (#1718).
   *  Only the overlay: the rows stay current, so they are neither dimmed nor
   *  marked busy; the waiting control carries the accessible state. */
  readonly busy = input(false);
  /** The reader is changing the term of the search shown: its rows stay until the new ones land. */
  readonly editingSearch = input(false);
  readonly loadingMore = input.required<boolean>();
  readonly error = input.required<Problem | null>();
  readonly hasMore = input.required<boolean>();
  readonly canMarkAllRead = input.required<boolean>();
  readonly selection = input.required<Selection>();
  readonly openEntryId = input.required<number | null>();
  readonly layout = input<ReadingLayout>('list');
  /** Feed tags keyed by subscription id, used to render each entry's tag pills. */
  readonly feedTags = input<Map<number, SubscriptionTagDto[]>>(new Map());
  /** True while any refresh runs — disables the button and spins its icon. */
  readonly refreshing = input<boolean>(false);
  /** The selected feed's last-fetched time (ISO), or null. Only meaningful for a
   *  single-feed selection; drives the header's "Last refreshed" hint. */
  readonly lastRefreshed = input<string | null>(null);
  /** When the selected feed is next due to be fetched (ISO), or null. Only a
   *  real feed has a next fetch — the for-you list and a gone feed carry none. */
  readonly nextRefresh = input<string | null>(null);
  /** The id of the run whose picks the header already names ("Last refreshed").
   *  For the for-you list only; that one run's boundary divider is suppressed.
   *  Null off the for-you view, where entries carry no run id anyway (#348). */
  readonly newestRunId = input<number | null>(null);
  /** Rendered at the top of whichever content branch is live (empty state,
   *  magazine or list rows) so it scrolls away with the list instead of
   *  occupying a fixed bar above it (#321). Owned by the shell. */
  readonly topBlock = input<TemplateRef<unknown> | null>(null);
  /** Where the list's first page came from, shown above its first row; null for an account the debug setting leaves out. */
  readonly listDebug = input<ListDebug | null>(null);
  /** Rendered right-aligned in the list header, after the built-in tools — the
   *  shell's per-selection actions (For You run/stop, saved-search Save/Remove),
   *  keeping this generic list unaware of them (#581); same pattern as `topBlock`. */
  readonly headerActions = input<TemplateRef<unknown> | null>(null);
  /** Rendered at the head of the list header's tools, before the built-in
   *  ones. Same arrangement as `headerActions`, at the other end of the row:
   *  what belongs there is the shell's business, where it sits is this list's. */
  readonly leadingActions = input<TemplateRef<unknown> | null>(null);
  /** Rendered at the very start of the header, ahead of the whole heading. The shell
   *  puts its "Show sidebar" button here when the sidebar is collapsed; the list
   *  only owns the slot, not what fills it. */
  readonly headerLeading = input<TemplateRef<unknown> | null>(null);
  /** Rendered in place of the title's own glyph. */
  readonly titleLead = input<TemplateRef<unknown> | null>(null);
  /** Rendered right of the to-top circle, with it. Same arrangement as `headerLeading`. */
  readonly cornerTrailing = input<TemplateRef<unknown> | null>(null);
  /** The words the search engine actually matched, from
   *  `EntriesStore.matchedWords`. Empty outside a search, and also empty when
   *  the LIKE fallback (no engine installed) answered instead. */
  readonly matchedWords = input<string[]>([]);

  readonly loadMore = output<void>();
  /** The error banner's retry: replays whichever request failed (the shell wires
   *  it to `EntriesStore.retry`). */
  readonly retry = output<void>();
  /** The error banner's dismiss: clears the banner without a request. */
  readonly dismiss = output<void>();
  readonly markAllRead = output<void>();
  readonly unreadOnlyChange = output<boolean>();
  readonly orderChange = output<ListOrder>();
  /** The above-fold ids captured at click — a snapshot, so scrolling or a
   *  background refresh while the confirm dialog is open cannot change the set. */
  readonly markAboveRead = output<number[]>();
  readonly refresh = output<void>();

  /** The refresh pull gesture is off in the cross-feed saved views. */
  private readonly canRefresh = computed(() => isFeedList(this.selection()));

  /** The current search's words, passed to every row for marking. Prefers what
   *  the engine actually matched, since it tolerates typos ("recieve" finds
   *  "receive"); falls back to the typed term's words when the page carries
   *  none (the no-engine LIKE fallback). Empty outside a search either way. */
  readonly searchTerms = computed(() => {
    const matched = this.matchedWords();
    return matched.length > 0 ? matched : searchWords(searchTermOf(this.selection()));
  });

  /** Search rows dim their excerpt a shade — the marked term stays the row's
   *  focus, and the surrounding prose recedes behind it. */
  readonly isSearch = computed(() => this.selection().kind === 'search');

  protected readonly marksAboveFold = computed(() => offersMarkAboveRead(this.selection()));

  private readonly reduceMotion = prefersReducedMotion();
  private readonly zone = inject(NgZone);
  private readonly screen = inject(LayoutService);
  private readonly host = inject(ElementRef<HTMLElement>);
  private readonly autoplay = inject(ListAutoplayCoordinator);
  private readonly magazineStyle = inject(MagazineStyleService);
  protected readonly leftHanded = inject(HandednessService).leftHanded;

  private readonly rows = viewChild<ElementRef<HTMLElement>>('rows');
  private readonly nearViewport = inject(NearViewportMedia);
  private readonly sentinel = viewChild<ElementRef<HTMLElement>>('sentinel');
  private readonly offline = injectOffline();
  protected readonly canPage = computed(() => this.hasMore() && !this.offline());
  private readonly frame = viewChild(ListFrameComponent);
  private readonly listHdr = computed(() => this.frame()?.header());
  private readonly header = viewChild(ListHeaderComponent);
  private readonly scrollHosts = inject(ScrollHosts);
  private readonly pageLayer = inject(PageLayer, { optional: true });
  private readonly scrollHost = computed((): ScrollHost | undefined => {
    const rows = this.rows()?.nativeElement;
    return rows ? this.scrollHosts.forPage(rows, this.pageLayer) : undefined;
  });
  private readonly _nearViewportRoot = effect(() => {
    const scroller = this.scrollHost();
    if (scroller) this.nearViewport.scrollWithin(scroller.intersectionRoot);
  });

  readonly content = new ListContent({
    items: this.items,
    hasMore: this.hasMore,
    selection: this.selection,
    newestRunId: this.newestRunId,
    leavingIds: this.leavingIds,
    undoOffers: this.undoOffers,
    newSinceVisitIds: this.newSinceVisitIds,
  });

  /** A new search's rows would answer another list, so placeholders stand in for them. */
  private readonly newSearchLoading = computed(
    () => this.loading() && this.isSearch() && !this.editingSearch(),
  );

  readonly placeholdersShown = computed(
    () => this.newSearchLoading() || (this.loading() && this.items().length === 0),
  );

  /** Whether this list carries the wait cue for its own reload (dim, then veil). */
  readonly reloadCue = computed(() => (this.loading() || this.mutating()) && !this.isSearch());

  /**
   * Whether the wait overlay is up. A reload keeps outgoing rows on screen
   * (#254); the overlay says from the click on that new content is coming (#2956).
   * Not for a first load or paging, which have skeletons and a footer of their own;
   * a command of the shell's waits over an empty list too.
   */
  readonly waitOverlay = computed(
    () => this.busy() || this.newSearchLoading() || (this.reloadCue() && this.items().length > 0),
  );

  private readonly readingFocus = new ListReadingFocus({
    scroller: this.scrollHost,
    rendered: this.content.rendered,
    items: this.items,
    selection: this.selection,
  });

  readonly pull = new PullToRefresh({
    scroller: this.scrollHost,
    enabled: () =>
      this.canRefresh() &&
      !this.offline() &&
      !this.screen.isWide() &&
      !this.reduceMotion &&
      !this.refreshing(),
    refreshing: this.refreshing,
    reduceMotion: this.reduceMotion,
    onTrigger: () => this.refresh.emit(),
  });

  private readonly _pauseMediaOfOpenEntry = pauseMediaWhileAnEntryIsOpen(
    this.openEntryId,
    this.autoplay,
    this.host.nativeElement,
  );

  // Outside the zone: every animation in every row ends here, and none of them is the template's business.
  private readonly _closeGaps = effect((onCleanup) => {
    const rows = this.rows()?.nativeElement;
    if (!rows) return;
    onCleanup(this.zone.runOutsideAngular(() => closeLeavingGaps(rows, this.reduceMotion)));
  });

  // Re-observe whenever the sentinel appears/disappears (hasMore toggles it).
  private readonly _wire = effect((onCleanup) => {
    const node = this.sentinel()?.nativeElement;
    const scroller = this.scrollHost();
    if (!node || !scroller) return;
    onCleanup(
      observeSentinel(scroller, node, () => {
        if (this.canPage() && !this.loadingMore()) this.loadMore.emit();
      }),
    );
  });

  private readonly aboveFold = new ListAboveFold({
    scroller: this.scrollHost,
    header: () => this.listHdr()?.nativeElement,
    groups: () => this.content.visibleBlocks().filter((block) => block.kind === 'group'),
  });

  readonly scrolling = new ListScrollState({
    scroller: this.scrollHost,
    selection: this.selection,
    loading: this.loading,
    layout: this.layout,
    onReloaded: () => this.content.clearHidden(),
  });

  private readonly listBottom = new EstimatedListBottom({
    content: this.content,
    items: this.items,
    hasMore: this.hasMore,
    titleCount: this.titleCount,
    isSearch: this.isSearch,
    loading: this.loading,
  });

  protected readonly progressRail = new ScrollProgressRail({
    scroller: this.scrollHost,
    contentBottom: this.listBottom.measure,
    layout: this.listBottom.layout,
  });

  private readonly pageScrollbar = inject(PageScrollbar);
  private readonly _hidePageScrollbar = effect((onCleanup) => {
    if (this.progressRail.replacesScrollbar()) onCleanup(this.pageScrollbar.hide());
  });

  /** The list header's collapsed state; the shell's app bar mirrors it (#630). */
  readonly collapsed = this.scrolling.collapsed;

  /** The reveal only makes sense over the real list scroller — the skeleton and
   *  empty states have no content to slide, so a refresh started from those must
   *  not paint the tray over them. */
  readonly revealVisible = computed(
    () => this.pull.revealOffset() > 0 && !this.loading() && this.items().length > 0,
  );

  /** Gates the empty state's airy sheet, which has no entries to wait for. */
  protected readonly airyStyle = this.magazineStyle.airy;

  /** Gates `.rows.magazine.airy`. Style first: computeds track dynamically, so
   *  a boxed account never takes a dependency on `items()` at all (#723). */
  protected readonly isAiryMagazine = computed(
    () =>
      this.magazineStyle.airy() &&
      this.layout() === 'magazine' &&
      !(this.loading() && this.items().length === 0) &&
      this.content.visibleEntryCount() !== 0,
  );

  /**
   * Jump the list back to the top. Shared by the corner button and by the tap on
   * the empty middle of the app bar.
   */
  scrollToTop(): void {
    if (!this.scrolling.scrollToTop()) return;
    this.header()?.focusTitle();
  }

  onMarkAboveRead(): void {
    const ids = this.aboveFold.entryIds();
    if (ids.length === 0) return;
    this.markAboveRead.emit(withFoldedEntries(ids, this.items().map(leadOf)));
  }

  /** Freeze & remove: hide the just-marked blocks from the render without
   *  re-planning, and land the boundary at the top. items() is untouched, so
   *  the planner does not re-run and the blocks below keep their positions. */
  hideAboveMarked(ids: number[]): void {
    this.scrolling.cancelSettle();
    this.content.hide(ids);
    this.scrolling.landAtTop();
  }

  tagsFor(subscriptionId: number): SubscriptionTagDto[] {
    return this.feedTags().get(subscriptionId) ?? NO_TAGS;
  }

  protected readonly blockKey = listBlockKey;
  protected readonly leadOf = leadOf;
  protected readonly storyOf = storyOf;

  /** The entry a recommendation strip should read, or null for a group block
   *  (which carries several entries and no single reason to show). */
  strippableEntry(block: MagazineBlock): EntryDto | null {
    return block.kind === 'group' ? null : block.entry;
  }

  protected undoOfferFor(block: MagazineBlock): UndoOffer | null {
    return block.kind === 'group' ? null : (this.undoOffers().get(block.entry.id) ?? null);
  }

  /** Whether a single-entry magazine block is animating out of the list. A group
   *  block never leaves as a unit, so it is never marked leaving. */
  isBlockLeaving(block: MagazineBlock): boolean {
    return block.kind !== 'group' && this.leavingIds().has(block.entry.id);
  }
}
