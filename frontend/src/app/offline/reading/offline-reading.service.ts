import { Injectable, inject } from '@angular/core';
import { StoredBody } from '../../reader/article/content/entry-body.service';
import { SavedSummary } from '../../reader/article/summary/summary.models';
import { LabelFilter } from '../../reader/labels/labels.models';
import { EntryDto, EntryQuery, ReaderArticle } from '../../reader/models';
import { ListPage } from '../../reader/state/list-page';
import { OfflineLibrary } from '../library/offline-library.service';
import { entrySortTime } from '../entry-sort-time';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';
import { AccountIdentity } from '../../core/auth/account-identity';
import { ConnectivityService } from '../connectivity.service';
import { ReaderVersioned, isCurrentArticle } from '../library/offline-records';

@Injectable({ providedIn: 'root' })
export class OfflineReading {
  private readonly library = inject(OfflineLibrary);
  private readonly readerVersion = inject(ReaderOutputVersion);
  private readonly identity = inject(AccountIdentity);
  private readonly connectivity = inject(ConnectivityService);

  /** Null when the library holds nothing, so the caller asks the server as it would without one. */
  async buildKeptPage(query: EntryQuery): Promise<ListPage | null> {
    if (!(await this.isOwnedByAccount())) return null;
    const items = await this.library.listItems();
    if (items.length === 0) return null;
    const direction = query.order === 'oldest' ? 1 : -1;
    const entries = items
      .map((item) => item.entry)
      .filter((entry) => hasLabel(entry, query.label))
      .sort((left, right) => direction * compareByEffectiveDate(left, right));
    return { items: entries, nextCursor: null };
  }

  findArticle(entryId: number): Promise<ReaderArticle | null> {
    return this.whenReadable(entryId, async () => {
      const stored = await this.library.findArticle(entryId);
      return stored && this.isServable(stored) ? stored.content : null;
    });
  }

  async findLinkArticle(url: string): Promise<ReaderArticle | null> {
    if (!(await this.isOwnedByAccount())) return null;
    const stored = await this.library.findLinkArticle(url);
    return stored && this.isServable(stored) ? stored.content : null;
  }

  findBody(entryId: number): Promise<StoredBody | null> {
    return this.whenReadable(entryId, async () => {
      const stored = await this.library.findBody(entryId);
      return stored === null
        ? null
        : { detail: stored.detail, aiSummary: stored.aiSummary ?? null };
    });
  }

  findEntry(entryId: number): Promise<EntryDto | null> {
    return this.whenReadable(
      entryId,
      async () => (await this.library.findItem(entryId))?.entry ?? null,
    );
  }

  /** A reload replaces the stored copy, so the next open shows what the reload showed. */
  async updateArticle(entryId: number, content: ReaderArticle): Promise<void> {
    if (!(await this.isReadable(entryId))) return;
    await this.library.putArticle({
      entryId,
      content,
      readerVersion: this.readerVersion.current(),
    });
  }

  /** Only a stored link article is replaced; a reload never makes one. */
  async updateLinkArticle(url: string, content: ReaderArticle): Promise<void> {
    if (!(await this.isOwnedByAccount())) return;
    await this.library.replaceLinkArticleContent(url, {
      content,
      readerVersion: this.readerVersion.current(),
    });
  }

  /** Only a stored body keeps it; a summary never stores an entry. */
  async keepSummary(entryId: number, summary: SavedSummary): Promise<void> {
    if (!(await this.isReadable(entryId))) return;
    const stored = await this.library.findBody(entryId);
    if (stored !== null) await this.library.putBody({ ...stored, aiSummary: summary });
  }

  async keepLinkSummary(url: string, summary: SavedSummary): Promise<void> {
    if (!(await this.isOwnedByAccount())) return;
    const stored = await this.library.findLinkArticle(url);
    if (stored === null) return;
    await this.library.replaceLinkArticleContent(url, {
      content: { ...stored.content, aiSummary: summary },
      readerVersion: stored.readerVersion,
    });
  }

  private async whenReadable<T>(entryId: number, read: () => Promise<T | null>): Promise<T | null> {
    return (await this.isReadable(entryId)) ? read() : null;
  }

  private async isReadable(entryId: number): Promise<boolean> {
    return (await this.library.isStored(entryId)) && (await this.isOwnedByAccount());
  }

  /** A token from before the `userId` claim names no account; the library is read as it was then. */
  private async isOwnedByAccount(): Promise<boolean> {
    const account = this.identity.userId();
    return account === null || (await this.library.findOwner()) === account;
  }

  /** A stale copy still beats nothing while the server cannot re-extract it. */
  private isServable(stored: ReaderVersioned): boolean {
    return (
      this.connectivity.unreachable() || isCurrentArticle(stored, this.readerVersion.current())
    );
  }
}

function hasLabel(entry: EntryDto, label: LabelFilter | undefined): boolean {
  if (label === undefined) return true;
  if (label === 'unlabeled') return entry.labels.length === 0;
  return entry.labels.some((pill) => pill.id === label);
}

function compareByEffectiveDate(left: EntryDto, right: EntryDto): number {
  return entrySortTime(left) - entrySortTime(right) || left.id - right.id;
}
