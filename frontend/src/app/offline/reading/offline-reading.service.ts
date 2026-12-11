import { Injectable, inject } from '@angular/core';
import { BodyOfDetail } from '../../reader/article/content/entry-body.service';
import { LabelFilter } from '../../reader/labels/labels.models';
import { EntryDto, EntryQuery, ReaderArticle } from '../../reader/models';
import { ListPage } from '../../reader/state/list-page';
import { OfflineLibrary } from '../library/offline-library.service';
import { entrySortTime } from '../entry-sort-time';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';
import { AccountIdentity } from '../../core/auth/account-identity';
import { ConnectivityService } from '../connectivity.service';
import { OfflineArticle } from '../library/offline-records';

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

  async findArticle(entryId: number): Promise<ReaderArticle | null> {
    if (!(await this.isReadable(entryId))) return null;
    const stored = await this.library.findArticle(entryId);
    return stored && this.isServable(stored) ? stored.content : null;
  }

  async findBody(entryId: number): Promise<BodyOfDetail | null> {
    if (!(await this.isReadable(entryId))) return null;
    return (await this.library.findBody(entryId))?.detail ?? null;
  }

  async findEntry(entryId: number): Promise<EntryDto | null> {
    if (!(await this.isReadable(entryId))) return null;
    return (await this.library.findItem(entryId))?.entry ?? null;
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

  private async isReadable(entryId: number): Promise<boolean> {
    return (await this.library.isStored(entryId)) && (await this.isOwnedByAccount());
  }

  /** A token from before the `userId` claim names no account; the library is read as it was then. */
  private async isOwnedByAccount(): Promise<boolean> {
    const account = this.identity.userId();
    return account === null || (await this.library.findOwner()) === account;
  }

  /** A stale copy still beats nothing while the server cannot re-extract it. */
  private isServable(stored: OfflineArticle): boolean {
    const current = this.readerVersion.current();
    return this.connectivity.unreachable() || current === null || stored.readerVersion === current;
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
