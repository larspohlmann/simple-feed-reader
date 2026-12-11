import { EntryDto } from '../../reader/models';
import { isHttpUrl } from '../../shared/url-host';
import { OfflineArticle, OfflineBody, OfflineItem } from '../library/offline-records';

const LEAD_MIN_WIDTH = 640;

/** The http(s) image urls a stored Kept item shows, each once: lead image, media images, then body and article `<img src>`, then the article's original-feed hero. */
export function collectEntryImageUrls(
  item: OfflineItem,
  body: OfflineBody | null,
  article: OfflineArticle | null,
): string[] {
  const urls = [
    pickLeadUrl(item.entry),
    ...item.entry.media.filter((medium) => medium.kind === 'image').map((medium) => medium.url),
    ...collectSources(body?.detail.contentHtml ?? null),
    ...collectSources(article?.content.contentHtml ?? null),
    article?.content.originalHero?.url ?? null,
  ];
  return [...new Set(urls.filter((url): url is string => url !== null && isHttpUrl(url)))];
}

function pickLeadUrl(entry: EntryDto): string | null {
  const rendition = entry.imageRenditions.find(({ width }) => width >= LEAD_MIN_WIDTH);
  return rendition?.url ?? entry.imageUrl;
}

function collectSources(html: string | null): string[] {
  if (!html) return [];
  const document = new DOMParser().parseFromString(html, 'text/html');
  return [...document.querySelectorAll('img[src]')].map((image) => image.getAttribute('src') ?? '');
}
