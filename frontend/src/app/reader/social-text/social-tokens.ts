import { isCutOffLink, LINK, shortLink } from './short-link';

export interface SocialTextPiece {
  text: string;
  kind: 'text' | 'hashtag' | 'mention' | 'link';
}

const HASHTAG = String.raw`(?<![\p{L}\p{N}_&/#])#[\p{L}\p{N}_]*\p{L}[\p{L}\p{N}_]*`;
const MENTION = String.raw`(?<![\p{L}\p{N}_.@/])@[\p{L}\p{N}_]+(?:[.-][\p{L}\p{N}_]+)*(?:@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+)?`;
const TOKEN = new RegExp(`(${LINK}|${HASHTAG}|${MENTION})`, 'iu');

/** Cuts a text into links, hashtags, mentions and the words between them; split() puts each match at
 *  an odd index. A link shows short, and one the excerpt cut off goes. */
export function splitSocialTokens(text: string): SocialTextPiece[] {
  return text
    .split(TOKEN)
    .map((piece, index) => readPiece(piece, index))
    .filter((piece) => piece.text !== '');
}

function readPiece(piece: string, index: number): SocialTextPiece {
  if (index % 2 === 0) return { text: piece, kind: 'text' };
  if (piece.startsWith('#')) return { text: piece, kind: 'hashtag' };
  if (piece.startsWith('@')) return { text: piece, kind: 'mention' };
  return { text: isCutOffLink(piece) ? '' : shortLink(piece), kind: 'link' };
}
