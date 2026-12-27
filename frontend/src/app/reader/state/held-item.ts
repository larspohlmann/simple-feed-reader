import { Signal, computed } from '@angular/core';
import { EntryDto, EntryListRowDto } from '../models';
import { StoryArticleDto, TrendingStoryDto } from '../trending/trending.models';
import { ListItem, isStory } from './list-item';

/** An item one list shows, built from the cached entries it names (#2329). */
export interface HeldItem<T extends ListItem = ListItem> {
  readonly item: Signal<T>;
  /** Every entry the item shows: its row, the copies in its `duplicates` and the posts in its `foldedShares`, or a story's
   *  articles and theirs, and its posts. */
  readonly ids: readonly number[];
}

/** Writes a list row into the cache and hands back its record, which carries the entry's per-user state too. */
export type EntryRecord = (row: EntryListRowDto) => Signal<EntryDto>;

export function heldItem(item: ListItem, record: EntryRecord): HeldItem {
  return isStory(item) ? heldStory(item, record) : heldRow(item, record);
}

/** What a list sends with a row that belongs to the list, not to the entry, stays with the list: another list's copy of the row lacks it or differs in it, so a shared record must not carry it. */
function heldRow(row: EntryDto, record: EntryRecord): HeldItem<EntryDto> {
  const {
    duplicates,
    foldedShares,
    joinedAt,
    effectiveAt,
    recommendationReason,
    recommendationScore,
    runId,
    runGeneratedAt,
    ...own
  } = row;
  const listFields = definedOnly({
    joinedAt,
    effectiveAt,
    recommendationReason,
    recommendationScore,
    runId,
    runGeneratedAt,
  });
  const entry = record(own);
  const copies = heldRows(duplicates, record);
  const sharing = heldRows(foldedShares, record);
  const ids = [row.id, ...[...(copies ?? []), ...(sharing ?? [])].flatMap((held) => held.ids)];
  return {
    item: computed(() => ({
      ...entry(),
      ...listFields,
      ...definedOnly({ duplicates: shownRows(copies), foldedShares: shownRows(sharing) }),
    })),
    ids,
  };
}

function heldRows(
  rows: EntryDto[] | undefined,
  record: EntryRecord,
): HeldItem<EntryDto>[] | undefined {
  return rows?.map((row) => heldRow(row, record));
}

function shownRows(held: HeldItem<EntryDto>[] | undefined): EntryDto[] | undefined {
  return held?.map((row) => row.item());
}

/** A story's own fields and its articles' shares stay with the list; its articles and posts are entries like any row's. */
function heldStory(story: TrendingStoryDto, record: EntryRecord): HeldItem<TrendingStoryDto> {
  const { articles, posts, ...fields } = story;
  const held = articles.map(({ shares, ...article }) => {
    const row = heldRow(article, record);
    const item = computed((): StoryArticleDto => ({ ...row.item(), shares }));
    return { ids: row.ids, item };
  });
  const heldPosts = posts.map((post) => heldRow(post, record));
  return {
    item: computed(() => ({
      ...fields,
      articles: held.map((article) => article.item()),
      posts: heldPosts.map((post) => post.item()),
    })),
    ids: [...held, ...heldPosts].flatMap((row) => row.ids),
  };
}

function definedOnly<T extends object>(fields: T): Partial<T> {
  return Object.fromEntries(
    Object.entries(fields).filter(([, value]) => value !== undefined),
  ) as Partial<T>;
}
