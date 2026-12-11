import { Injectable, inject } from '@angular/core';
import { BodyOfDetail } from '../../reader/article/content/entry-body.service';
import { LabelFilter } from '../../reader/labels/labels.models';
import { EntryDto, EntryQuery, ReaderArticle } from '../../reader/models';
import { ListPage } from '../../reader/state/list-page';
import { OfflineLibrary } from '../library/offline-library.service';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';

/** The Kept list, its articles and their feed bodies as the offline library holds them. */
@Injectable({ providedIn: 'root' })
export class OfflineReading {
  private readonly library = inject(OfflineLibrary);
  private readonly readerVersion = inject(ReaderOutputVersion);

  /** Null when the library holds nothing, so the caller asks the server as it would without one. */
  async buildKeptPage(query: EntryQuery): Promise<ListPage | null> {
    const items = await this.library.listItems();
    if (items.length === 0) return null;
    const direction = query.order === 'oldest' ? 1 : -1;
    const entries = items
      .map((item) => item.entry)
      .filter((entry) => hasLabel(entry, query.label))
      .sort((left, right) => direction * compareByEffectiveDate(left, right));
    return { items: entries, nextCursor: null };
  }

  /** Whatever reader version made it: offline, or before any response names the current one, it is all there is. */
  async findArticle(entryId: number): Promise<ReaderArticle | null> {
    if (!(await this.library.isStored(entryId))) return null;
    return (await this.library.findArticle(entryId))?.content ?? null;
  }

  async findBody(entryId: number): Promise<BodyOfDetail | null> {
    if (!(await this.library.isStored(entryId))) return null;
    return (await this.library.findBody(entryId))?.detail ?? null;
  }

  async findEntry(entryId: number): Promise<EntryDto | null> {
    if (!(await this.library.isStored(entryId))) return null;
    return (await this.library.findItem(entryId))?.entry ?? null;
  }

  /** A reload replaces the stored copy, so the next open shows what the reload showed. */
  async updateArticle(entryId: number, content: ReaderArticle): Promise<void> {
    if (!(await this.library.isStored(entryId))) return;
    await this.library.putArticle({
      entryId,
      content,
      readerVersion: this.readerVersion.current(),
    });
  }
}

function hasLabel(entry: EntryDto, label: LabelFilter | undefined): boolean {
  if (label === undefined) return true;
  if (label === 'unlabeled') return entry.labels.length === 0;
  return entry.labels.some((pill) => pill.id === label);
}

function compareByEffectiveDate(left: EntryDto, right: EntryDto): number {
  return effectiveTime(left) - effectiveTime(right) || left.id - right.id;
}

function effectiveTime(entry: EntryDto): number {
  return Date.parse(entry.publishedAt ?? entry.createdAt);
}
