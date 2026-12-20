/** A link in post text; trailing punctuation stays outside, the `...` a network shortened it with inside. */
export const LINK = String.raw`(?<!\S)(?:https?:\/\/|(?:[\w-]+\.)+[a-z]{2,}\/)\S*[^\s.,;:!?'"()\[\]](?:\.{3})?`;

const WHOLE_LINK = new RegExp(`^${LINK}[.,;:!?]*$`, 'i');
const CUT_OFF_LINK = /^https?:\/\/(?:www\.?)?[^./]*$/i;
const LONGEST = 30;

export function isLink(word: string): boolean {
  return WHOLE_LINK.test(word);
}

/** A link the excerpt cut off before its host was complete, as `https://www.`. */
export function isCutOffLink(link: string): boolean {
  return CUT_OFF_LINK.test(link);
}

/** A link as a list shows it: no scheme, no `www.`, no trailing slash, a long one cut with an ellipsis. */
export function shortLink(link: string): string {
  const bare = link
    .replace(/^https?:\/\//i, '')
    .replace(/^www\./i, '')
    .replace(/\/$/, '');
  const shortened = bare.endsWith('...');
  const uncut = shortened ? bare.slice(0, -3) : bare;
  if (uncut.length > LONGEST) return `${uncut.slice(0, LONGEST - 1)}…`;
  return shortened ? `${uncut}…` : uncut;
}
