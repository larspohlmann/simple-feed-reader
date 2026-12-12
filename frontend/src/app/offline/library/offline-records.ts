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

export interface OfflineLinkArticle {
  url: string;
  content: ReaderArticle;
  readerVersion: string | null;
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

export function isCurrentArticle(
  article: Pick<OfflineArticle, 'readerVersion'>,
  readerVersion: string | null,
): boolean {
  return readerVersion === null || article.readerVersion === readerVersion;
}
