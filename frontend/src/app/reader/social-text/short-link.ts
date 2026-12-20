/** A link in post text, written out or without its scheme; sentence punctuation after it stays outside,
 *  the three dots a network shortened it with stay inside. */
export const LINK = String.raw`(?<!\S)(?:https?:\/\/|(?:[\w-]+\.)+[a-z]{2,}\/)\S*[^\s.,;:!?'"()\[\]](?:\.{3})?`;

const WHOLE_LINK = new RegExp(`^${LINK}[.,;:!?]*$`, 'i');
const LONGEST = 30;

export function isLink(word: string): boolean {
  return WHOLE_LINK.test(word);
}

/** A link as a list shows it: no scheme, no `www.`, no trailing slash, a long one cut with an ellipsis. */
export function shortLink(link: string): string {
  const bare = link
    .replace(/^https?:\/\//i, '')
    .replace(/^www\./i, '')
    .replace(/\/$/, '');
  const uncut = bare.replace(/\.{3}$/, '');
  if (uncut.length > LONGEST) return `${uncut.slice(0, LONGEST - 1)}…`;
  return uncut === bare ? bare : `${uncut}…`;
}

/** A link the excerpt cut off before its host was complete, as `https://www.`. */
export function isCutOffLink(word: string): boolean {
  return /^https?:\/\//i.test(word) && !shortLink(word).includes('.');
}
