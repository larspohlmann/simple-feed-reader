import { LINK_ARTICLE_OWNERS, OfflineDatabase } from './offline-database';
import { OfflineLinkArticle } from './offline-records';
import { dropOwner } from './stored-indexes';

export function findLinkArticle(
  database: OfflineDatabase,
  url: string,
): Promise<OfflineLinkArticle | null> {
  return database.read<OfflineLinkArticle>('linkArticles', url);
}

export function putLinkArticle(
  database: OfflineDatabase,
  article: OfflineLinkArticle,
): Promise<void> {
  return changeLinkArticle(database, article.url, (stored) => ({
    ...article,
    entryIds: mergeOwners(stored?.entryIds ?? [], article.entryIds),
  }));
}

export function addLinkArticleOwner(
  database: OfflineDatabase,
  url: string,
  entryId: number,
): Promise<void> {
  return changeLinkArticle(database, url, (stored) =>
    stored && !stored.entryIds.includes(entryId)
      ? { ...stored, entryIds: [...stored.entryIds, entryId] }
      : null,
  );
}

export function replaceLinkArticleContent(
  database: OfflineDatabase,
  url: string,
  replacement: Pick<OfflineLinkArticle, 'content' | 'readerVersion'>,
): Promise<void> {
  return changeLinkArticle(database, url, (stored) =>
    stored ? { ...stored, ...replacement } : null,
  );
}

export function dropLinkArticleOwner(linkArticles: IDBObjectStore, entryId: number): void {
  const owned = linkArticles.index(LINK_ARTICLE_OWNERS).getAll(entryId);
  owned.onsuccess = () => {
    for (const article of owned.result as OfflineLinkArticle[]) {
      const remaining = dropOwner(article, entryId);
      if (remaining) linkArticles.put(remaining);
      else linkArticles.delete(article.url);
    }
  };
}

function changeLinkArticle(
  database: OfflineDatabase,
  url: string,
  change: (stored: OfflineLinkArticle | undefined) => OfflineLinkArticle | null,
): Promise<void> {
  return database.transact({
    stores: 'linkArticles',
    work: (tx) => {
      const linkArticles = tx.objectStore('linkArticles');
      const read = linkArticles.get(url);
      read.onsuccess = () => {
        const changed = change(read.result as OfflineLinkArticle | undefined);
        if (changed) linkArticles.put(changed);
      };
    },
    outcome: () => undefined,
    fallback: undefined,
  });
}

function mergeOwners(stored: readonly number[], added: readonly number[]): number[] {
  return [...new Set([...stored, ...added])];
}
