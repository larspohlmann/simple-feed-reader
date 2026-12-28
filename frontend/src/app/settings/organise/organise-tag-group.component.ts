import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  computed,
  inject,
  input,
  output,
  viewChild,
} from '@angular/core';
import { CdkDrag, CdkDragDrop, CdkDropList, moveItemInArray } from '@angular/cdk/drag-drop';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { IconComponent } from '../../shared/icon/icon.component';
import { TagGlyphComponent } from '../../shared/tag-glyph/tag-glyph.component';
import { NetworkLogoComponent } from '../../shared/network-logo/network-logo.component';
import { OrganiseFeedRowComponent } from './organise-feed-row.component';
import { OrganiseGroup, OrganiseStore } from './organise.store';
import { OrganiseNetwork } from './network-feeds';
import { IconButtonDirective } from '../../shared/icon-button/icon-button.directive';
import { ManageActions } from '../../reader/feeds/manage/manage-actions.service';
import { TagActions } from '../../reader/feeds/manage/tag-actions.service';
import { LayoutService } from '../../reader/layout.service';
import { LanguageService } from '../../core/i18n/language.service';
import { SubscriptionDto } from '../../reader/models';
import { isSubscriptionDrag } from '../../reader/drag-payload';
import { keepsSavedFirst, untaggedDropPosition } from '../../reader/state/subscription-derivations';
import { SOCIAL_NETWORK_NAMES } from '../../core/social-network';
import {
  NETWORK_FEED_KIND_DESCRIPTORS,
  networkFeedKindLabels,
  networkOf,
} from '../../reader/state/social-sections';

/** One panel, of a tag, a network or Untagged: a header row, its child panels (projected),
 *  and -- when open -- its feeds.
 *
 *  Two sibling drop lists, never nested: CDK doesn't connect a list inside
 *  another (see sidebar.component.html for the same fix).
 *
 *  A cross-group drop MOVES the feed (removes the source tag, adds this
 *  group's), unlike the sidebar where a drop only ever adds -- on a page
 *  showing the whole arrangement, dragging between groups reads as "put it
 *  there". */
@Component({
  selector: 'app-organise-tag-group',
  imports: [
    TranslocoPipe,
    IconComponent,
    TagGlyphComponent,
    NetworkLogoComponent,
    OrganiseFeedRowComponent,
    CdkDropList,
    CdkDrag,
    IconButtonDirective,
  ],
  templateUrl: './organise-tag-group.component.html',
  styleUrl: './organise-tag-group.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class OrganiseTagGroupComponent {
  readonly group = input.required<OrganiseGroup>();
  readonly canMoveTagUp = input(false);
  readonly canMoveTagDown = input(false);
  readonly nestTarget = input(false);
  readonly host: HTMLElement = inject(ElementRef).nativeElement;
  readonly headDropElement = viewChild.required<string, ElementRef<HTMLElement>>('headDrop', {
    read: ElementRef,
  });

  readonly moveTagUp = output<void>();
  readonly moveTagDown = output<void>();
  readonly tagDragStarted = output<void>();
  readonly tagDragMoved = output<number>();
  readonly tagDragEnded = output<void>();

  protected readonly store = inject(OrganiseStore);
  protected readonly manage = inject(ManageActions);
  protected readonly tagActions = inject(TagActions);
  protected readonly screen = inject(LayoutService);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);
  protected readonly feedKindDescriptors = NETWORK_FEED_KIND_DESCRIPTORS;

  /** Drag is pointer-only: on a phone it fights the page scroll (the sidebar
   *  needed a long-press guard and a whole Organise mode; the arrows do the
   *  same job without that).
   *
   *  Also off under an active filter: `group().subscriptions` is the FILTERED
   *  list, so a reorder or cross-group move would index against a subset of
   *  the real order and either corrupt positions or 422 silently. */
  protected readonly dragDisabled = computed(
    () => this.screen.isCoarse() || this.store.filterActive(),
  );

  /** A group without a tag has no position among tags.reorderTags() to write. */
  protected readonly headerDragDisabled = computed(
    () => this.dragDisabled() || this.group().tag === null,
  );

  /** A network's feeds keep the sidebar's order, which this page cannot change. */
  protected readonly hasOwnOrder = computed(() => this.group().network === null);

  protected readonly acceptsFeeds = (drag: CdkDrag): boolean => {
    const { tag, network } = this.group();
    if (network !== null || !isSubscriptionDrag(drag.data)) return false;
    return tag !== null || networkOf(drag.data) === null;
  };

  protected readonly allowsSortAt = (index: number, drag: CdkDrag): boolean =>
    this.group().tag !== null ||
    !isSubscriptionDrag(drag.data) ||
    keepsSavedFirst(this.group().subscriptions, drag.data, index);

  protected readonly expanded = computed(() => this.store.isExpanded(this.group().key));
  protected readonly state = computed(() => this.store.groupState(this.group()));

  protected readonly label = computed(() => {
    // Read as a dependency, not used directly: translate() is one-shot, so
    // this would keep its first language unless a language signal forces a
    // re-evaluation on switch (same trap as reader-shell's `title`, #411/#659).
    this.language.lang();
    const { tag, network } = this.group();
    if (network !== null) return this.networkLabel(network);
    return tag?.name ?? this.i18n.translate('settings.organise.untagged');
  });

  /** A feed kind's controls name its network too: "Searches" alone repeats between networks. */
  protected readonly controlsName = computed(() => {
    const network = this.group().network;
    if (network === null || network.feedKind === null) return this.label();
    return `${SOCIAL_NETWORK_NAMES[network.name]} – ${this.label()}`;
  });

  protected toggle(): void {
    this.store.toggleGroup(this.group().key);
  }

  protected onGroupSelect(selected: boolean): void {
    this.store.setGroupSelected(this.group(), selected);
  }

  protected canMoveFeed(index: number, offset: number): boolean {
    if (!this.hasOwnOrder()) return false;
    const members = this.group().subscriptions;
    const target = index + offset;
    if (target < 0 || target >= members.length) return false;
    return this.group().tag !== null || keepsSavedFirst(members, members[index], target);
  }

  protected moveFeed(subscription: SubscriptionDto, offset: number): void {
    const ids = this.group().subscriptions.map((member) => member.id);
    const from = ids.indexOf(subscription.id);
    const to = from + offset;
    if (from < 0 || to < 0 || to >= ids.length) return;
    [ids[from], ids[to]] = [ids[to], ids[from]];

    this.persistOrder(ids);
  }

  /** A drop from this group's own feed list reorders it; one from another group moves the feed here. */
  onFeedDropped(event: CdkDragDrop<OrganiseGroup>): void {
    if (!isSubscriptionDrag(event.item.data)) return;
    const subscription = event.item.data;

    if (event.previousContainer === event.container) {
      this.reorderTo(subscription, event.previousIndex, event.currentIndex);
      return;
    }

    this.moveFeedHere(subscription, event.previousContainer.data, event.currentIndex);
  }

  /** A header shows no feed list to index into, so a feed dropped on it appends. */
  onHeaderDropped(event: CdkDragDrop<OrganiseGroup>): void {
    if (!isSubscriptionDrag(event.item.data)) return;
    this.moveFeedHere(event.item.data, event.previousContainer.data, null);
  }

  private reorderTo(subscription: SubscriptionDto, from: number, to: number): void {
    if (from === to) return;
    const ids = this.group().subscriptions.map((member) => member.id);
    moveItemInArray(ids, from, to);

    this.persistOrder(ids);
  }

  /** Persists a reordering of this group's feeds. Guarded here once, not at
   *  each caller: `group().subscriptions` is always FILTERED, so an order
   *  derived from it under a filter would corrupt positions or 422 silently.
   *  The template also disables the arrows/drag handle under a filter; this
   *  is the defense in depth. */
  private persistOrder(ids: number[]): void {
    if (this.store.filterActive() || !this.hasOwnOrder()) return;
    const tag = this.group().tag;
    if (tag === null) {
      this.manage.reorderUntagged(ids);
      return;
    }
    this.manage.reorderTagFeeds(tag.id, ids);
  }

  /** Move a feed into this group at the dropped position: out of the source
   *  tag, into this group's tag (or the untagged "Feeds" list) at `position`.
   *  A null position appends. */
  private moveFeedHere(
    subscription: SubscriptionDto,
    source: OrganiseGroup,
    position: number | null,
  ): void {
    const { tag, subscriptions } = this.group();
    this.manage.moveFeedToTag(subscription, {
      fromTagId: source.tag?.id ?? null,
      toTagId: tag?.id ?? null,
      position:
        tag === null && position !== null
          ? untaggedDropPosition(subscriptions, position)
          : position,
    });
  }

  private networkLabel({ name, feedKind }: OrganiseNetwork): string {
    if (feedKind === null) return SOCIAL_NETWORK_NAMES[name];
    return this.i18n.translate(networkFeedKindLabels(feedKind, name).labelKey);
  }
}
