export const BOOKMARKLET_PREFIX = 'javascript:void(location.href=';

export function buildOpenAddress(baseUri: string): string {
  return new URL('?open=', baseUri).href;
}

export function buildSubscribeAddress(baseUri: string): string {
  return new URL('?subscribe=', baseUri).href;
}

export function buildBookmarkletCode(openAddress: string): string {
  const code = `${BOOKMARKLET_PREFIX}${JSON.stringify(openAddress)}+encodeURIComponent(location.href))`;
  return code.replaceAll('%', '%25');
}
