import { parseHttpUrl } from '../../../shared/url-host';
import { isInIsland } from '../article-content/article-islands';

const HASHTAG_OR_MENTION = /^\s*[#@]/;

/** The web link in an article's text under `target`; the lightbox owns the links around pictures. */
export function findInlineLink(
  target: EventTarget | null,
  region: HTMLElement,
): HTMLAnchorElement | null {
  if (!(target instanceof Element)) return null;
  const link = target.closest<HTMLAnchorElement>('a[href]');
  if (link === null || !region.contains(link) || isInIsland(link)) return null;
  return leadsToPage(link) ? link : null;
}

function leadsToPage(link: HTMLAnchorElement): boolean {
  return (
    parseHttpUrl(link.getAttribute('href') ?? '') !== null &&
    link.querySelector('img') === null &&
    !HASHTAG_OR_MENTION.test(link.textContent)
  );
}
