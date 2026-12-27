import { ListItem, entriesOf } from './list-item';
import { ListPage } from './list-page';

/** The rows a list lacks; `more` when the page read was full of them and another page follows. */
export interface NewPosts {
  readonly count: number;
  readonly more: boolean;
}

/** The highest post id in `items`, 0 for none. */
export function newestPostId(items: readonly ListItem[]): number {
  return items.flatMap(entriesOf).reduce((newest, entry) => Math.max(newest, entry.id), 0);
}

/** The rows of `fresh` holding a post above `newestShownId`; null when there is none. */
export function findNewPosts(fresh: ListPage, newestShownId: number): NewPosts | null {
  const count = fresh.items.filter((item) => newestPostId([item]) > newestShownId).length;
  if (count === 0) return null;
  return { count, more: count === fresh.items.length && fresh.nextCursor !== null };
}
