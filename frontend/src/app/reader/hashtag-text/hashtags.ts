export interface HashtagTextPiece {
  text: string;
  hashtag: boolean;
}

const HASHTAG = /(?<![\p{L}\p{N}_&/#])(#[\p{L}\p{N}_]*\p{L}[\p{L}\p{N}_]*)/u;

/** Cuts a text into hashtags and the words between them; split() puts each match at an odd index. */
export function splitHashtags(text: string): HashtagTextPiece[] {
  return text
    .split(HASHTAG)
    .map((piece, index) => ({ text: piece, hashtag: index % 2 === 1 }))
    .filter((piece) => piece.text !== '');
}
