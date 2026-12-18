export const SHARE_URL_PARAMETER = 'share_url';

export function buildShareAddress(baseUri: string): string {
  return new URL(`?${SHARE_URL_PARAMETER}=`, baseUri).href;
}
