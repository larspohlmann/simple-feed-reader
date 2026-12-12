import { BodyOfDetail } from '../../reader/article/content/entry-body.service';
import { EntryDto } from '../../reader/models';
import { ReaderArticle } from '../../reader/reader-content';
import { SavedSummary } from '../../reader/article/summary/summary.models';

export interface OfflineItem {
  entryId: number;
  entry: EntryDto;
  enteredAt: number;
}

export interface OfflineBody {
  entryId: number;
  detail: BodyOfDetail;
  /** Absent on a body stored before summaries were kept with it. */
  aiSummary?: SavedSummary | null;
}

export interface ReaderVersioned {
  readerVersion: string | null;
}

export interface OfflineArticle extends ReaderVersioned {
  entryId: number;
  content: ReaderArticle;
}

export interface OfflineLinkArticle extends ReaderVersioned {
  url: string;
  content: ReaderArticle;
  entryIds: number[];
}

export interface OfflineImage {
  url: string;
  bytes: ArrayBuffer;
  type: string;
}

export type ImageToStore = OfflineImage & { compressed?: true };

export interface OfflineImageSummary {
  url: string;
  size: number;
  entryIds: number[];
  compressed?: true;
}

export interface OfflineStats {
  items: number;
  itemsWithImages: number;
  imageBytes: number;
}

export function isCurrentArticle(article: ReaderVersioned, readerVersion: string | null): boolean {
  return readerVersion === null || article.readerVersion === readerVersion;
}
