export interface SharedFields {
  readonly url: string | null;
  readonly text: string | null;
  readonly title: string | null;
}

const ADDRESS = /https?:\/\/[^\s<>"]+/i;
const SCHEME_ONLY = /^https?:\/\/$/i;
const TRAILING_PUNCTUATION = /[.,;:!?'"\]}]+$/;

function countOf(value: string, character: string): number {
  return value.split(character).length - 1;
}

function trimOnce(address: string): string {
  const stripped = address.replace(TRAILING_PUNCTUATION, '');
  if (stripped !== address) {
    return stripped;
  }
  const hasExtraClosingParenthesis =
    address.endsWith(')') && countOf(address, ')') > countOf(address, '(');
  return hasExtraClosingParenthesis ? address.slice(0, -1) : address;
}

function trimAddress(match: string): string {
  let address = match;
  let previous: string;
  do {
    previous = address;
    address = trimOnce(address);
  } while (address !== previous);
  return address;
}

function findAddress(field: string | null): string | null {
  const match = field === null ? null : ADDRESS.exec(field);
  if (match === null) {
    return null;
  }
  const address = trimAddress(match[0]);
  return SCHEME_ONLY.test(address) ? null : address;
}

export function findSharedUrl(fields: SharedFields): string | null {
  for (const field of [fields.url, fields.text, fields.title]) {
    const address = findAddress(field);
    if (address !== null) {
      return address;
    }
  }
  return null;
}
