import { SharedLinkDto } from '../../social/composer/compose-request';
import { SelectedQuote } from '../selection-share/selected-quote';
import { quoteShareUrl } from './quote-share-url';
import { stripTracking } from './tracking-params';

/** The longest quote the composer is sent; `LinkComposerRequest::QUOTE_MAX` refuses more. */
export const QUOTE_MAX = 2500;

export interface SharedPage {
  readonly url: string;
  readonly title: string;
}

/** What a share target is filled with. `quote` is the selection in typographic quotes, null when sharing the page. */
export interface ShareContent {
  readonly url: string;
  readonly title: string;
  readonly text: string;
  readonly quote: string | null;
}

export function sharedPage(url: string, title: string): SharedPage {
  return { url: stripTracking(url), title };
}

/** The page with a text fragment that opens it scrolled to the quote. */
export function pageAtQuote(page: SharedPage, quote: SelectedQuote): SharedPage {
  return { ...page, url: quoteShareUrl(page.url, quote) };
}

export function linkContent(page: SharedPage): ShareContent {
  const text = page.title === '' ? page.url : `${page.title} ${page.url}`;
  return { url: page.url, title: page.title, text, quote: null };
}

export function quoteContent(page: SharedPage, quote: SelectedQuote): ShareContent {
  const quoted = `“${quote.text}”`;
  return { url: page.url, title: page.title, text: `${quoted} ${page.url}`, quote: quoted };
}

export function clipboardText(content: ShareContent): string {
  return content.quote === null ? content.url : `${content.quote}\n\n${content.url}`;
}

export function sharedLink(page: SharedPage, quote: SelectedQuote | null): SharedLinkDto {
  if (quote === null) return { url: page.url, title: page.title, quote: null };
  return {
    url: page.url,
    title: page.title,
    quote: clippedAtWord(quote.text, QUOTE_MAX),
  };
}

/** The text, or its head cut before a space and closed by an ellipsis, at most `max` characters in all. */
export function clippedAtWord(text: string, max: number): string {
  if (text.length <= max) return text;
  const head = text.slice(0, max - 1);
  const lastSpace = head.lastIndexOf(' ');
  return `${lastSpace > 0 ? head.slice(0, lastSpace) : head}…`;
}
