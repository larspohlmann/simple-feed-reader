import { Injectable, Signal, computed, effect, inject, signal, untracked } from '@angular/core';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import {
  tagsInTreeOrder,
  titleMatcher,
  untaggedOutsideNetworks,
} from '../../reader/state/subscription-derivations';
import { TagHierarchy } from '../../reader/state/tag-hierarchy';
import { TagsStore } from '../../reader/state/tags.store';
import { toggled } from '../../core/toggled-set';
import { SubscriptionDto, TagDto } from '../../reader/models';
import { networkOf } from '../../reader/state/social-sections';
import { SOCIAL_NETWORKS, SocialNetworkName } from '../../core/social-network';
import { NetworkGroupKey, OrganiseNetwork, networkFeeds } from './network-feeds';

/** A tag, a network, one of its feed kinds, or the untagged bucket, which sits last. */
export type GroupKey = number | 'untagged' | NetworkGroupKey;
export type OrganiseView = 'tree' | 'list';
/** The column the flat list sorts on. */
export type OrganiseSortField = 'title' | 'added' | 'checked' | 'updated' | 'due';
export type SortDirection = 'asc' | 'desc';
/** What a group's checkbox shows: nothing, some of its feeds, or all of them. */
export type GroupState = 'none' | 'some' | 'all';

export interface OrganiseGroup {
  readonly key: GroupKey;
  /** null for a network group and the untagged group. */
  readonly tag: TagDto | null;
  /** null for a tag and the untagged group. */
  readonly network: OrganiseNetwork | null;
  /** The group this one belongs under, whether or not a filter shows it. */
  readonly parentKey: GroupKey | null;
  /** Levels below the top; 0 for a root tag, a network and the untagged group. */
  readonly depth: number;
  /** The feeds this group shows, already filtered and in their stored order. */
  readonly subscriptions: SubscriptionDto[];
  /** The filtered feeds its checkbox covers: a network's include its subgroups'. */
  readonly members: SubscriptionDto[];
  /** How many members there are before the filter — the header's count. */
  readonly totalCount: number;
}

/** A group with the groups shown below it. */
export interface OrganiseGroupNode {
  readonly group: OrganiseGroup;
  readonly children: readonly OrganiseGroupNode[];
}

/** Its own key, deliberately not the sidebar's `sfr.tags.collapsed`: collapsing
 *  a group here must not collapse the sidebar the user navigates with. */
const EXPANDED_KEY = 'sfr.organise.expanded';

function readExpanded(): ReadonlySet<GroupKey> {
  try {
    const raw = localStorage.getItem(EXPANDED_KEY);
    if (raw === null) return new Set();
    const parsed: unknown = JSON.parse(raw);
    return Array.isArray(parsed) ? new Set(parsed as GroupKey[]) : new Set();
  } catch {
    // A corrupt or unreadable value is not worth a broken page: start closed.
    return new Set();
  }
}

/** The feeds carrying one tag, in that tag's own order.
 *
 *  `buildTagTree` in subscriptions.store.ts sorts the same way but also
 *  computes unread counts this page doesn't need, so it sorts here instead
 *  of bending that function to two callers. Both build tag NODES from the
 *  full tag list; `buildTagTree` drops a tag only in its no-`orderedTags`
 *  fallback, which this page's `tags()` signal never hits. */
function feedsInTag(subscriptions: SubscriptionDto[], tagId: number): SubscriptionDto[] {
  const position = (subscription: SubscriptionDto): number =>
    subscription.tags.find((tag) => tag.id === tagId)?.position ?? 0;

  return subscriptions
    .filter((subscription) => subscription.tags.some((tag) => tag.id === tagId))
    .sort((left, right) => position(left) - position(right));
}

/** The page's own state: what is selected, what is open, what is filtered.
 *
 *  Performs no writes and injects no write-capable service; every data
 *  change goes through the page's own action layer, keeping this page and
 *  the sidebar's Organise mode from drifting apart.
 *
 *  Provided by the page component, not in root: leaving the page must drop
 *  the selection rather than leave it waiting. */
@Injectable()
export class OrganiseStore {
  private readonly subs = inject(SubscriptionsStore);
  private readonly tagsStore = inject(TagsStore);

  readonly selectedIds = signal<ReadonlySet<number>>(new Set());
  readonly expandedKeys = signal<ReadonlySet<GroupKey>>(readExpanded());

  /** A selected feed that another tab, or the row menu's own "Unsubscribe",
   *  removes from the loaded subscriptions must drop out of the selection
   *  too — the backend 422s a bulk request whole when ANY id in it no longer
   *  exists, so a stale id would silently fail every later bulk action for
   *  the rest of the selection as well. */
  private readonly pruneSelectionOfRemovedFeeds = effect(() => {
    const known = new Set(this.subs.subscriptions().map((subscription) => subscription.id));
    untracked(() => {
      this.selectedIds.update((current) => {
        const next = new Set([...current].filter((id) => known.has(id)));

        return next.size === current.size ? current : next;
      });
    });
  });
  readonly view = signal<OrganiseView>('tree');
  readonly titleFilter = signal('');
  readonly tagFilter = signal<ReadonlySet<GroupKey>>(new Set());
  readonly sortField = signal<OrganiseSortField>('title');
  readonly sortDirection = signal<SortDirection>('asc');
  /** True while a bulk write is in flight; the bulk bar disables itself. */
  readonly busy = signal(false);

  readonly tags: Signal<TagDto[]> = this.tagsStore.tags;

  private readonly allNetworkFeeds = computed(() => networkFeeds(this.subs.subscriptions()));

  /** The networks that hold a feed, whatever the filter shows, and those the tag filter has ticked. */
  readonly networks = computed<SocialNetworkName[]>(() => {
    const holding = new Set(this.allNetworkFeeds().map((entry) => entry.network.name));
    const ticked = this.tagFilter();

    return SOCIAL_NETWORKS.filter((network) => holding.has(network) || ticked.has(network));
  });

  readonly filterActive = computed(
    () => this.titleFilter().trim() !== '' || this.tagFilter().size > 0,
  );

  readonly filteredSubscriptions = computed<SubscriptionDto[]>(() => {
    const matchesTitle = titleMatcher(this.titleFilter());
    const tagKeys = this.tagFilter();

    return this.subs.subscriptions().filter((subscription) => {
      if (matchesTitle !== null && !matchesTitle(subscription)) return false;
      if (tagKeys.size === 0) return true;
      const untagged = subscription.tags.length === 0 ? 'untagged' : null;
      const groupBesideTags = networkOf(subscription) ?? untagged;
      if (groupBesideTags !== null && tagKeys.has(groupBesideTags)) return true;
      return subscription.tags.some((tag) => tagKeys.has(tag.id));
    });
  });

  /** Each group's total feed count before any filter. Kept out of `groups()`
   *  itself: it depends only on `subs.subscriptions()`/`tags()`, never on
   *  the filters, so sharing `groups()`'s body would re-derive every tag's
   *  total on every filter keystroke for nothing. */
  private readonly totalCounts = computed<ReadonlyMap<GroupKey, number>>(() => {
    const all = this.subs.subscriptions();
    const counts = new Map<GroupKey, number>();
    for (const tag of this.tags()) {
      counts.set(tag.id, feedsInTag(all, tag.id).length);
    }
    for (const { key, members } of this.allNetworkFeeds()) {
      counts.set(key, members.length);
    }
    counts.set('untagged', untaggedOutsideNetworks(all).length);

    return counts;
  });

  readonly groups = computed<OrganiseGroup[]>(() => {
    const visible = this.filteredSubscriptions();
    const totalCounts = this.totalCounts();

    const orderedTags = tagsInTreeOrder(this.tags());
    const hierarchy = new TagHierarchy(orderedTags);
    const flatGroup = (
      key: GroupKey,
      tag: TagDto | null,
      subscriptions: SubscriptionDto[],
    ): OrganiseGroup => ({
      key,
      tag,
      network: null,
      parentKey: tag?.parentId ?? null,
      depth: tag === null ? 0 : hierarchy.depthOf(tag.id),
      subscriptions,
      members: subscriptions,
      totalCount: totalCounts.get(key) ?? 0,
    });
    const networkGroups: OrganiseGroup[] = networkFeeds(visible).map((entry) => ({
      ...entry,
      tag: null,
      depth: entry.parentKey === null ? 0 : 1,
      totalCount: totalCounts.get(entry.key) ?? 0,
    }));

    const groups: OrganiseGroup[] = [
      ...orderedTags.map((tag) => flatGroup(tag.id, tag, feedsInTag(visible, tag.id))),
      ...networkGroups,
      flatGroup('untagged', null, untaggedOutsideNetworks(visible)),
    ];

    // With no filter every tag shows, empty ones included — that IS the
    // arrangement. With a filter, a group that matches nothing is noise.
    return this.filterActive() ? groups.filter((group) => group.members.length > 0) : groups;
  });

  /** `groups()` as a tree: each group under its nearest ancestor the filter still shows. */
  readonly groupTree = computed<OrganiseGroupNode[]>(() => {
    const groups = this.groups();
    const shownKeys = new Set(groups.map((group) => group.key));
    const tagsById = new Map(this.tags().map((tag) => [tag.id, tag]));
    const shownAncestorOf = (group: OrganiseGroup): GroupKey | null => {
      let ancestorKey = group.parentKey;
      // Only a tag can be hidden while a group below it shows: a network's members include its kinds'.
      while (typeof ancestorKey === 'number' && !shownKeys.has(ancestorKey)) {
        ancestorKey = tagsById.get(ancestorKey)?.parentId ?? null;
      }
      return ancestorKey;
    };
    const nodesUnder = (key: GroupKey | null): OrganiseGroupNode[] =>
      groups
        .filter((group) => shownAncestorOf(group) === key)
        .map((group) => ({ group, children: nodesUnder(group.key) }));
    return nodesUnder(null);
  });

  /** The flat view's rows: every filtered feed once, in the chosen sort. */
  readonly listRows = computed<SubscriptionDto[]>(() => {
    const rows = [...this.filteredSubscriptions()];

    return rows.sort(compareBy(this.sortField(), this.sortDirection()));
  });

  /** Every feed the filter currently shows, counted once. */
  readonly visibleIds = computed<ReadonlySet<number>>(
    () => new Set(this.filteredSubscriptions().map((subscription) => subscription.id)),
  );

  readonly selectedCount = computed(() => this.selectedIds().size);

  readonly hiddenSelectedCount = computed(() => {
    const visible = this.visibleIds();
    return [...this.selectedIds()].filter((id) => !visible.has(id)).length;
  });

  readonly selectedSubscriptions = computed<SubscriptionDto[]>(() => {
    const selected = this.selectedIds();
    return this.subs.subscriptions().filter((subscription) => selected.has(subscription.id));
  });

  readonly allVisibleSelected = computed(() => {
    const visible = this.visibleIds();
    if (visible.size === 0) return false;
    const selected = this.selectedIds();

    return [...visible].every((id) => selected.has(id));
  });

  toggleFeed(id: number): void {
    this.selectedIds.update((current) => toggled(current, id));
  }

  setGroupSelected(group: OrganiseGroup, selected: boolean): void {
    this.selectedIds.update((current) => {
      const next = new Set(current);
      for (const subscription of group.members) {
        if (selected) next.add(subscription.id);
        else next.delete(subscription.id);
      }

      return next;
    });
  }

  groupState(group: OrganiseGroup): GroupState {
    if (group.members.length === 0) return 'none';
    const selected = this.selectedIds();
    const hits = group.members.filter((subscription) => selected.has(subscription.id)).length;
    if (hits === 0) return 'none';

    return hits === group.members.length ? 'all' : 'some';
  }

  toggleSelectAllVisible(): void {
    const visible = this.visibleIds();
    const selectAll = !this.allVisibleSelected();
    this.selectedIds.update((current) => {
      const next = new Set(current);
      for (const id of visible) {
        if (selectAll) next.add(id);
        else next.delete(id);
      }

      return next;
    });
  }

  clearSelection(): void {
    this.selectedIds.set(new Set());
  }

  /** A filter forces its matching groups open — a match inside a closed group
   *  is a match the user cannot see. */
  isExpanded(key: GroupKey): boolean {
    return this.filterActive() || this.expandedKeys().has(key);
  }

  toggleGroup(key: GroupKey): void {
    const next = toggled(this.expandedKeys(), key);
    this.expandedKeys.set(next);
    persistExpanded(next);
  }

  /** Every group key that exists, independent of the title/tag filter —
   *  `groups()` drops a group with no filter match, and expandAll/collapseAll
   *  must persist a choice about ALL of the user's groups, not just the ones
   *  a filter happens to be showing right now. */
  private readonly allGroupKeys = computed<GroupKey[]>(() => [
    ...this.tags().map((tag) => tag.id),
    ...this.allNetworkFeeds().map((entry) => entry.key),
    'untagged',
  ]);

  expandAll(): void {
    const next = new Set<GroupKey>(this.allGroupKeys());
    persistExpanded(next);
    this.expandedKeys.set(next);
  }

  collapseAll(): void {
    const next = new Set<GroupKey>();
    persistExpanded(next);
    this.expandedKeys.set(next);
  }

  /** Whether every group — not only the ones a filter currently shows — is
   *  open. Drives the toolbar's single Expand/Collapse toggle: a mixed state
   *  (some groups open, some closed) reads as "not all expanded", so the
   *  toggle offers "Expand all" and, true to its word, opens the rest. */
  readonly allExpanded = computed(() => {
    const keys = this.allGroupKeys();
    if (keys.length === 0) return false;
    const expanded = this.expandedKeys();

    return keys.every((key) => expanded.has(key));
  });

  /** One control instead of two: collapses if every group is already open,
   *  otherwise expands the rest. See `allExpanded` for why a mixed state is
   *  never ambiguous here. */
  toggleExpandAll(): void {
    if (this.allExpanded()) this.collapseAll();
    else this.expandAll();
  }
}

/** The value a feed sorts on for a column. `title` is always present; a timing
 *  column is null until the feed reaches that state (never fetched, no next run). */
function sortKey(field: OrganiseSortField, subscription: SubscriptionDto): string | null {
  switch (field) {
    case 'added':
      return subscription.createdAt;
    case 'checked':
      return subscription.lastFetchedAt;
    case 'updated':
      return subscription.lastNewContentAt;
    case 'due':
      return subscription.nextFetchAt;
    default:
      return subscription.title;
  }
}

/** Orders the flat list by one column: alphabetical for the title, chronological
 *  for the timestamps since ISO strings compare by time. A null always sorts
 *  last, in BOTH directions — a feed with no such time belongs at the bottom
 *  whether the user reads the column up or down, so the direction never flips it. */
function compareBy(
  field: OrganiseSortField,
  direction: SortDirection,
): (left: SubscriptionDto, right: SubscriptionDto) => number {
  const sign = direction === 'asc' ? 1 : -1;

  return (left, right) => {
    const first = sortKey(field, left);
    const second = sortKey(field, right);
    if (first === null) return second === null ? 0 : 1;
    if (second === null) return -1;

    return sign * first.localeCompare(second);
  };
}

function persistExpanded(keys: ReadonlySet<GroupKey>): void {
  try {
    localStorage.setItem(EXPANDED_KEY, JSON.stringify([...keys]));
  } catch {
    // A full or blocked storage must not break the page; the state simply
    // does not survive a reload.
  }
}
