import { parseHttpUrl } from '../../shared/url-host';

const MAX_LENGTH = 255;

// What the server's `Url` constraint takes, within what the URL parser leaves of a host and a path.
const IPV6_HOST = /^\[[\da-f:]+\]$/;
const BARE_HOST = /^[\w-]+\.?$/;
const DOTTED_HOST = /^(?:[\w-]+\.)+(?:xn--[\da-z-]+|[\da-z]+)\.?$/;
const PATH = /^(?:[^[\]%]|%[\da-f]{2})*$/i;

function acceptsHost(host: string): boolean {
  return [IPV6_HOST, BARE_HOST, DOTTED_HOST].some((pattern) => pattern.test(host));
}

/** The typed address as the server keeps it; null when the server would refuse it. */
export function parseImageAddress(typed: string): string | null {
  const url = parseHttpUrl(typed);
  if (url === null || /[?#]/.test(url.href) || url.username || url.password) return null;
  if (!acceptsHost(url.hostname) || !PATH.test(url.pathname)) return null;

  const address = url.href.replace(/\/+$/, '');
  return address.length <= MAX_LENGTH ? address : null;
}
