export function parseUrl(url: string): URL | null {
  try {
    return new URL(url.trim());
  } catch {
    return null;
  }
}

export function parseHttpUrl(value: string): URL | null {
  const parsed = parseUrl(value);
  return parsed !== null && /^https?:$/.test(parsed.protocol) ? parsed : null;
}

export function isHttpUrl(value: string): boolean {
  return parseHttpUrl(value) !== null;
}

/** The host a reader names a site by: without its `www.`. */
export function hostOf(url: URL): string {
  return stripWww(url.hostname);
}

/** The host of an address, or the text itself when it is none. */
export function hostLabelOf(url: string): string {
  const parsed = parseUrl(url);
  return parsed === null ? url : hostOf(parsed);
}

export function stripWww(host: string): string {
  return host.startsWith('www.') ? host.slice('www.'.length) : host;
}
