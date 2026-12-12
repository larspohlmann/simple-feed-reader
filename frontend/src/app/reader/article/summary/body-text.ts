import { TranscriptDto } from '../../episode-detail';

const BLOCK_BOUNDARY =
  /<\/?(?:p|div|li|ul|ol|h[1-6]|blockquote|pre|tr|td|th|figure|figcaption|section|article)\b[^>]*>|<br\b[^>]*>/gi;

export function plainTextOf(html: string): string {
  const separated = html.replace(BLOCK_BOUNDARY, (tag) => ` ${tag} `);
  const text = new DOMParser().parseFromString(separated, 'text/html').body.textContent ?? '';

  return text.replace(/\s+/g, ' ').trim();
}

export function countWords(text: string): number {
  const trimmed = text.trim();

  return trimmed === '' ? 0 : trimmed.split(/\s+/).length;
}

export function transcriptTextOf(transcript: TranscriptDto): string {
  return transcript.paragraphs
    .map((paragraph) => paragraph.text.trim())
    .filter((text) => text !== '')
    .join('\n\n');
}
