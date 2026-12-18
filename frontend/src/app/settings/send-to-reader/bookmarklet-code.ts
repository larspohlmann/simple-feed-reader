export const BOOKMARKLET_PREFIX = 'javascript:void(window.open(';

export function buildOpenAddress(baseUri: string): string {
  return new URL('?open=', baseUri).href;
}

export function buildSubscribeAddress(baseUri: string): string {
  return new URL('?subscribe=', baseUri).href;
}

export function buildShareAddress(baseUri: string): string {
  return new URL('?share_url=', baseUri).href;
}

export function buildBookmarkletCode(readerAddress: string): string {
  const code = `${BOOKMARKLET_PREFIX}${JSON.stringify(readerAddress)}+encodeURIComponent(location.href),"_blank","noopener"))`;
  return code.replaceAll('%', '%25');
}
