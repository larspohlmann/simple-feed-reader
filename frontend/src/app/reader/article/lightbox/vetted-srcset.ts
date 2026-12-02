import { isHttpUrl } from '../../../shared/url-host';
import { ImageRenditionDto } from '../../models';

export interface SrcsetCandidate {
  readonly url: string;
  readonly descriptor: string;
  /** The `w` descriptor's pixels; null for a density candidate. */
  readonly width: number | null;
}

const ASCII_WHITESPACE = /[\t\n\f\r ]+/;
const WIDTH_DESCRIPTOR = /^([1-9]\d*)w$/;
const DENSITY_DESCRIPTOR = /^(?=.*[1-9])\d+(?:\.\d+)?x$/;

export function formatSrcset(candidates: readonly SrcsetCandidate[]): string | null {
  if (candidates.length === 0) return null;
  return candidates.map(({ url, descriptor }) => `${url} ${descriptor}`).join(', ');
}

export function widestCandidateWidth(candidates: readonly SrcsetCandidate[]): number | null {
  const widths = candidates.map(({ width }) => width).filter((width) => width !== null);
  return widths.length > 0 ? Math.max(...widths) : null;
}

/** `data-srcset` cut down to absolute http(s) candidates of one descriptor kind. */
export function vettedCandidates(srcset: string | null): SrcsetCandidate[] {
  const candidates = srcsetCandidates(srcset).filter(isSafeCandidate);
  const widths = candidates.filter(({ width }) => width !== null);
  return widths.length > 0 ? widths : candidates;
}

/** The API's renditions, vetted as `data-srcset` is: one list token of absolute http(s), a whole positive width. */
export function renditionCandidates(versions: readonly ImageRenditionDto[]): SrcsetCandidate[] {
  return versions
    .filter(({ url, width }) => Number.isInteger(width) && width > 0 && isListableUrl(url))
    .map(({ url, width }) => ({ url, descriptor: `${width}w`, width }));
}

function isListableUrl(url: string): boolean {
  return !ASCII_WHITESPACE.test(url) && !url.endsWith(',') && isHttpUrl(url);
}

/** As the backend's `Srcset`: a comma separates candidates only where it ends a token, since a URL may hold one. */
function srcsetCandidates(srcset: string | null): SrcsetCandidate[] {
  return candidateTokens(srcset ?? '').map(([url, descriptor, ...rest]) => {
    const single = rest.length === 0 ? (descriptor ?? '') : '';
    const width = WIDTH_DESCRIPTOR.exec(single)?.[1];
    return { url, descriptor: single, width: width === undefined ? null : Number(width) };
  });
}

function candidateTokens(srcset: string): string[][] {
  const candidates: string[][] = [];
  let current: string[] = [];
  for (const token of srcset.split(ASCII_WHITESPACE)) {
    const value = token.replace(/,+$/, '');
    if (value !== '') current.push(value);
    if (value !== token && current.length > 0) {
      candidates.push(current);
      current = [];
    }
  }
  if (current.length > 0) candidates.push(current);
  return candidates;
}

function isSafeCandidate({ url, descriptor, width }: SrcsetCandidate): boolean {
  const described = width !== null || DENSITY_DESCRIPTOR.test(descriptor);
  return described && isHttpUrl(url);
}
