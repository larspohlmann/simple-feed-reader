export interface SrcsetCandidate {
  readonly url: string;
  readonly descriptor: string;
}

const ASCII_WHITESPACE = /[\t\n\f\r ]+/;
const WIDTH_DESCRIPTOR = /^[1-9]\d*w$/;
const DENSITY_DESCRIPTOR = /^(?=.*[1-9])\d+(?:\.\d+)?x$/;
const WEB_URL = /^https?:\/\//i;

/** `data-srcset` cut down to absolute http(s) candidates of one descriptor kind; null when none survives. */
export function vetSrcset(srcset: string | null): string | null {
  const candidates = srcsetCandidates(srcset).filter(isSafeCandidate);
  const widths = candidates.filter(({ descriptor }) => WIDTH_DESCRIPTOR.test(descriptor));
  const kept = widths.length > 0 ? widths : candidates;
  if (kept.length === 0) return null;
  return kept.map(({ url, descriptor }) => `${url} ${descriptor}`).join(', ');
}

/** As the backend's `Srcset`: a comma separates candidates only where it ends a token, since a URL may hold one. */
export function srcsetCandidates(srcset: string | null): SrcsetCandidate[] {
  return candidateTokens(srcset ?? '').map(([url, descriptor, ...rest]) => ({
    url,
    descriptor: rest.length === 0 ? (descriptor ?? '') : '',
  }));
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

function isSafeCandidate({ url, descriptor }: SrcsetCandidate): boolean {
  const described = WIDTH_DESCRIPTOR.test(descriptor) || DENSITY_DESCRIPTOR.test(descriptor);
  return described && WEB_URL.test(url) && URL.canParse(url);
}
