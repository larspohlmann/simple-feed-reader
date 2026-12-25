import { LabelCollection, LabelFilter } from '../labels/labels.models';
import { EpubExportLimits } from './epub-exports-api';

export type ExportFormatId = 'bookmarks' | 'google-reader' | 'epub';

interface ExportFormatCard {
  id: ExportFormatId;
  nameKey: string;
  descriptionKey: string;
  icon: string;
}

export interface DownloadExportFormat extends ExportFormatCard {
  delivery: 'download';
  path: string;
  fallbackFilename: string;
}

/** Built by the server in the background and fetched later, so it has no path to download. */
export interface QueuedExportFormat extends ExportFormatCard {
  delivery: 'queue';
}

export type ExportFormat = DownloadExportFormat | QueuedExportFormat;

export const EXPORT_FORMATS: readonly ExportFormat[] = [
  {
    id: 'bookmarks',
    delivery: 'download',
    nameKey: 'reader.export.bookmarksName',
    descriptionKey: 'reader.export.bookmarksDescription',
    icon: 'bookmark',
    path: '/api/exports/bookmarks',
    fallbackFilename: 'bookmarks.html',
  },
  {
    id: 'google-reader',
    delivery: 'download',
    nameKey: 'reader.export.googleReaderName',
    descriptionKey: 'reader.export.googleReaderDescription',
    icon: 'rss_feed',
    path: '/api/exports/google-reader',
    fallbackFilename: 'starred.json',
  },
  {
    id: 'epub',
    delivery: 'queue',
    nameKey: 'reader.export.epubName',
    descriptionKey: 'reader.export.epubDescription',
    icon: 'menu_book',
  },
];

export const EPUB_AGE_CHOICES: readonly {
  value: EpubExportLimits['maxAgeDays'];
  labelKey: string;
}[] = [
  { value: 1, labelKey: 'reader.export.ageLastDay' },
  { value: 7, labelKey: 'reader.export.ageLastDays' },
  { value: 30, labelKey: 'reader.export.ageLastDays' },
  { value: null, labelKey: 'reader.export.ageAny' },
];

export const EPUB_COUNT_CHOICES: readonly EpubExportLimits['maxArticles'][] = [10, 25, 50];

export const EPUB_DEFAULT_LIMITS: EpubExportLimits = { maxAgeDays: 7, maxArticles: 25 };

/** What an export covers; `title` is the dialog heading's subject, already translated. */
export interface ExportTarget {
  collection: LabelCollection;
  label: LabelFilter | null;
  title: string;
}
