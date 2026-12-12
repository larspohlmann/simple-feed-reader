import { textOf } from '../../../shared/text-of';
import { TranscriptDto } from '../../episode-detail';

const BLOCK_BOUNDARY =
  /<\/?(?:p|div|li|ul|ol|h[1-6]|blockquote|pre|tr|td|th|figure|figcaption|section|article)\b[^>]*>|<br\b[^>]*>/gi;

/** The text html reads as, on one line, with a space where a block ended so its words do not run together. */
export function plainTextOf(html: string): string {
  return textOf(html.replace(BLOCK_BOUNDARY, (tag) => ` ${tag} `)).replace(/\s+/g, ' ');
}

export function transcriptTextOf(transcript: TranscriptDto): string {
  return transcript.paragraphs
    .map((paragraph) => paragraph.text.trim())
    .filter((text) => text !== '')
    .join('\n\n');
}
