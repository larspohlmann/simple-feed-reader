import { parseHttpUrl } from '../../shared/url-host';

const MAX_LENGTH = 255;

/** The typed address as the server keeps it; null when the server would refuse it. */
export function parseImageAddress(typed: string): string | null {
  const url = parseHttpUrl(typed);
  if (url === null || /[?#]/.test(url.href) || url.username || url.password) return null;

  const address = url.href.replace(/\/+$/, '');
  return address.length <= MAX_LENGTH ? address : null;
}
