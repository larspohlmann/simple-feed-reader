import { SubscriptionDto, TagDto } from '../models';
import { isSavedArticlesFeed, networkOf } from './social-sections';
import { tagsById, withAncestors } from './tag-ancestry';
import { VisibilitySwitches, isVisibleIn } from './visibility';

export interface TagNode {
  tag: TagDto;
  subscriptions: SubscriptionDto[];
  /** The tag's children in position order, each with its own. */
  children: TagNode[];
  unreadCount: number;
  entryCount: number;
  descendantCount: number;
}

/**
 * Build the sidebar tag tree, at every level. Tag NODES and their order come
 * from `orderedTags` (already in `tag.position` order) so every tag shows,
 * including empty ones; each node's feeds come from `subs` carrying the tag.
 * A root's unread count is the API's roll-up; its entry count spans its own
 * feeds and every tag's below it, a feed carrying both counted once. Falls back to
 * the tags embedded on subscriptions, name-ordered, before the tag list has
 * loaded, so tagged feeds never briefly vanish.
 */
export function buildTagTree(
  subscriptions: SubscriptionDto[],
  orderedTags: TagDto[] = [],
  tagUnread: ReadonlyMap<number, number> = new Map(),
): TagNode[] {
  const tags = orderedTags.length > 0 ? orderedTags : embeddedTagsByName(subscriptions);
  const byTagId = bucketByTag(subscriptions);

  const children = childrenByParentId(tags);
  const node = (tag: TagDto): TagNode => {
    const below = (children.get(tag.id) ?? []).map(node);
    const branch: TagNode = {
      tag,
      subscriptions: feedsOf(byTagId, tag.id),
      children: below,
      unreadCount: tagUnread.get(tag.id) ?? 0,
      entryCount: 0,
      descendantCount: countDescendants(below),
    };
    return { ...branch, entryCount: totalEntryCount(distinctFeedsOf(branch)) };
  };
  return rootsOf(tags).map(node);
}

/** Every tag below these nodes, at any depth. */
export function countDescendants(children: readonly TagNode[]): number {
  return children.reduce((count, child) => count + 1 + child.descendantCount, 0);
}

/** Every node, each followed by the tags below it: the order the sidebar shows. */
export function flattenTagTree(nodes: TagNode[]): TagNode[] {
  return nodes.flatMap((node) => [node, ...flattenTagTree(node.children)]);
}

export function tagNodesById(nodes: TagNode[]): Map<number, TagNode> {
  return new Map(flattenTagTree(nodes).map((node) => [node.tag.id, node]));
}

/** A tag whose parent is not among the known ids counts as a root: the fallback tree can lack a feedless parent. */
export function isRootTag(tag: TagDto, knownIds: ReadonlySet<number>): boolean {
  return tag.parentId === null || !knownIds.has(tag.parentId);
}

export function rootsOf(tags: readonly TagDto[]): TagDto[] {
  const knownIds = new Set(tags.map((tag) => tag.id));
  return tags.filter((tag) => isRootTag(tag, knownIds));
}

/** Each parent's children, in the order given. */
export function childrenByParentId(tags: readonly TagDto[]): Map<number, TagDto[]> {
  const byParentId = new Map<number, TagDto[]>();
  for (const tag of tags) {
    if (tag.parentId === null) continue;
    byParentId.set(tag.parentId, [...(byParentId.get(tag.parentId) ?? []), tag]);
  }
  return byParentId;
}

/** Each tag's sibling set (the roots, or one parent's children) as ids in the order given. */
export function siblingIdsByTagId(tags: readonly TagDto[]): Map<number, readonly number[]> {
  const children = childrenByParentId(tags);
  const siblingSets = [rootsOf(tags), ...tags.map((tag) => children.get(tag.id) ?? [])];
  const byTagId = new Map<number, readonly number[]>();
  for (const siblings of siblingSets) {
    const ids = siblings.map((sibling) => sibling.id);
    for (const id of ids) byTagId.set(id, ids);
  }
  return byTagId;
}

/** A fresh, mutable copy of the ids `tag` may be ordered among; empty when `tags` lacks it. */
export function siblingIdsOf(tags: readonly TagDto[], tag: TagDto): number[] {
  return [...(siblingIdsByTagId(tags).get(tag.id) ?? [])];
}

/** Each tag followed by the tags below it, whatever order the caller holds them in. */
export function tagsInTreeOrder(tags: TagDto[]): TagDto[] {
  const children = childrenByParentId(tags);
  const branch = (tag: TagDto): TagDto[] => [tag, ...(children.get(tag.id) ?? []).flatMap(branch)];
  return rootsOf(tags).flatMap(branch);
}

/** A nested tag reads with its ancestors, so a pill never shows a bare child out of context. */
export function tagLabel(tag: TagDto, tags: readonly TagDto[]): string {
  return tagPath(tag, tagsById(tags)).join(' / ');
}

/** The names from the top-most known ancestor down to the tag. */
export function tagPath(tag: TagDto, byId: ReadonlyMap<number, TagDto>): string[] {
  return withAncestors(tag, byId)
    .map(({ name }) => name)
    .reverse();
}

/** A typed title filter as a test, case-insensitive; null while the filter is blank. */
export function titleMatcher(filter: string): ((subscription: SubscriptionDto) => boolean) | null {
  const term = filter.trim().toLocaleLowerCase();
  if (term === '') return null;
  return (subscription) => subscription.title.toLocaleLowerCase().includes(term);
}

export const SUGGESTED_TAG_LIMIT = 4;

/** The tags of the most recently added subscriptions, newest first, minus the ones already picked. */
export function suggestedTags(
  subscriptions: readonly SubscriptionDto[],
  selected: ReadonlySet<number>,
  exceptSubscriptionId: number | null,
): TagDto[] {
  const seen = new Set<number>(selected);
  const suggested: TagDto[] = [];
  const newestFirst = subscriptions
    .filter((subscription) => subscription.id !== exceptSubscriptionId)
    .sort((left, right) => (left.createdAt < right.createdAt ? 1 : -1));
  for (const tag of newestFirst.flatMap((subscription) => subscription.tags)) {
    if (suggested.length === SUGGESTED_TAG_LIMIT) break;
    if (seen.has(tag.id)) continue;
    seen.add(tag.id);
    suggested.push(tag);
  }
  return suggested;
}

interface TaggedFeed {
  sub: SubscriptionDto;
  pos: number;
}

/** One pass over subscriptions buckets each feed under every tag it carries, with its per-tag position. */
function bucketByTag(subscriptions: SubscriptionDto[]): Map<number, TaggedFeed[]> {
  const byTagId = new Map<number, TaggedFeed[]>();
  for (const sub of subscriptions) {
    for (const tag of sub.tags) {
      let bucket = byTagId.get(tag.id);
      if (!bucket) {
        bucket = [];
        byTagId.set(tag.id, bucket);
      }
      bucket.push({ sub, pos: tag.position });
    }
  }
  return byTagId;
}

function feedsOf(byTagId: Map<number, TaggedFeed[]>, tagId: number): SubscriptionDto[] {
  return (byTagId.get(tagId) ?? [])
    .sort((left, right) => left.pos - right.pos || left.sub.title.localeCompare(right.sub.title))
    .map((tagged) => tagged.sub);
}

/** The feeds of a tag and of every tag below it, each once. */
export function distinctFeedsOf(node: TagNode): SubscriptionDto[] {
  const byId = new Map<number, SubscriptionDto>();
  for (const feed of subtreeFeeds(node)) byId.set(feed.id, feed);
  return [...byId.values()];
}

function subtreeFeeds(node: TagNode): SubscriptionDto[] {
  return [...node.subscriptions, ...node.children.flatMap(subtreeFeeds)];
}

export function totalEntryCount(subscriptions: SubscriptionDto[]): number {
  return subscriptions.reduce((total, subscription) => total + subscription.entryCount, 0);
}

/** The id of the last post to arrive in any of `subscriptions`, 0 for none. */
export function findNewestEntryId(subscriptions: readonly SubscriptionDto[]): number {
  return subscriptions.reduce(
    (newest, subscription) => Math.max(newest, subscription.newestEntryId ?? 0),
    0,
  );
}

export interface FeedGroupCounts {
  readonly unreadCount: number;
  readonly entryCount: number;
}

/** Fallback tag set derived from subscriptions (only non-empty tags), by name. */
function embeddedTagsByName(subscriptions: SubscriptionDto[]): TagDto[] {
  const byId = new Map<number, TagDto>();
  for (const subscription of subscriptions) {
    for (const tag of subscription.tags) {
      if (!byId.has(tag.id)) {
        byId.set(tag.id, { ...tag, position: 0 });
      }
    }
  }
  return [...byId.values()].sort((left, right) => left.name.localeCompare(right.name));
}

export function taggedSubscriptions(subscriptions: SubscriptionDto[]): SubscriptionDto[] {
  return subscriptions.filter((subscription) => subscription.tags.length > 0);
}

export function untaggedSubscriptions(subscriptions: SubscriptionDto[]): SubscriptionDto[] {
  return subscriptions
    .filter((subscription) => subscription.tags.length === 0)
    .sort(
      (left, right) =>
        Number(isSavedArticlesFeed(right)) - Number(isSavedArticlesFeed(left)) ||
        left.position - right.position,
    );
}

export function untaggedOutsideNetworks(
  subscriptions: readonly SubscriptionDto[],
): SubscriptionDto[] {
  return untaggedSubscriptions(
    subscriptions.filter((subscription) => networkOf(subscription) === null),
  );
}

/** All-items list total: a feed All items leaves out, by its own flag, a tag or its network, contributes nothing. */
export function sumEntries(
  subscriptions: readonly SubscriptionDto[],
  switches: VisibilitySwitches,
): number {
  return subscriptions.reduce(
    (total, subscription) =>
      isVisibleIn(subscription, 'allItems', switches) ? total + subscription.entryCount : total,
    0,
  );
}

function hasSavedPinned(untagged: readonly SubscriptionDto[]): boolean {
  return untagged.length > 0 && isSavedArticlesFeed(untagged[0]);
}

export function keepsSavedFirst(
  untagged: readonly SubscriptionDto[],
  moving: SubscriptionDto,
  index: number,
): boolean {
  if (!hasSavedPinned(untagged)) return true;
  return isSavedArticlesFeed(moving) === (index === 0);
}

/** The position a move to Untagged sends for a drop at `index`: the server counts below the pin. */
export function untaggedDropPosition(untagged: readonly SubscriptionDto[], index: number): number {
  return hasSavedPinned(untagged) ? Math.max(0, index - 1) : index;
}
