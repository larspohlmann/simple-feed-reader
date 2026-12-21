import { parseHttpUrl } from '../../../shared/url-host';
import { isInIsland } from '../article-content/article-islands';

const HASHTAG_OR_MENTION = /^[#@]\S+$/;

/** The web link in an article's text under `target`; the lightbox owns the links around pictures. */
export function findInlineLink(
  target: EventTarget | null,
  region: HTMLElement,
): HTMLAnchorElement | null {
  if (!(target instanceof Element)) return null;
  const link = target.closest<HTMLAnchorElement>('a[href]');
  if (link === null || !region.contains(link) || isInIsland(link)) return null;
  return isPlainWebLink(link) ? link : null;
}

/** Hashtags and mentions lead to tag and profile pages, which the reader cannot show. */
export function leadsToReadablePage(link: HTMLAnchorElement): boolean {
  return !HASHTAG_OR_MENTION.test(link.textContent.trim());
}

function isPlainWebLink(link: HTMLAnchorElement): boolean {
  return (
    parseHttpUrl(link.getAttribute('href') ?? '') !== null && link.querySelector('img') === null
  );
}
