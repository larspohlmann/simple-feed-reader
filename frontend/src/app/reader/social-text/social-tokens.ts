export interface SocialTextPiece {
  text: string;
  kind: 'text' | 'hashtag' | 'mention';
}

const HASHTAG = String.raw`(?<![\p{L}\p{N}_&/#])#[\p{L}\p{N}_]*\p{L}[\p{L}\p{N}_]*`;
const MENTION = String.raw`(?<![\p{L}\p{N}_.@/])@[\p{L}\p{N}_]+(?:[.-][\p{L}\p{N}_]+)*(?:@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+)?`;
const TOKEN = new RegExp(`(${HASHTAG}|${MENTION})`, 'u');

/** Cuts a text into hashtags, mentions and the words between them; split() puts each match at an odd index. */
export function splitSocialTokens(text: string): SocialTextPiece[] {
  return text
    .split(TOKEN)
    .map((piece, index): SocialTextPiece => ({ text: piece, kind: tokenKind(piece, index) }))
    .filter((piece) => piece.text !== '');
}

function tokenKind(piece: string, index: number): SocialTextPiece['kind'] {
  if (index % 2 === 0) return 'text';
  return piece.startsWith('#') ? 'hashtag' : 'mention';
}
