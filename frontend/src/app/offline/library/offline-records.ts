import { BodyOfDetail } from '../../reader/article/content/entry-body.service';
import { EntryDto } from '../../reader/models';
import { ReaderArticle } from '../../reader/reader-content';

export interface OfflineItem {
  entryId: number;
  entry: EntryDto;
  enteredAt: number;
}

export interface OfflineBody {
  entryId: number;
  detail: BodyOfDetail;
}

export interface OfflineArticle {
  entryId: number;
  content: ReaderArticle;
  readerVersion: string | null;
}

export interface OfflineImage {
  url: string;
  bytes: ArrayBuffer;
  type: string;
  size: number;
  entryIds: number[];
}

export interface OfflineImageSummary {
  size: number;
  entryIds: number[];
}

export interface OfflineStats {
  items: number;
  itemsWithImages: number;
  imageBytes: number;
}

export function isCurrentArticle(article: OfflineArticle, readerVersion: string | null): boolean {
  return readerVersion === null || article.readerVersion === readerVersion;
}
