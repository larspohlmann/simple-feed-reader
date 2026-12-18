export interface SharedFields {
  readonly url: string | null;
  readonly text: string | null;
  readonly title: string | null;
}

const ADDRESS = /https?:\/\/[^\s<>"]+/i;
const TRAILING_PUNCTUATION = /[.,;:!?'"\]}]+$/;

function countOf(value: string, character: string): number {
  return value.split(character).length - 1;
}

function trimAddress(match: string): string {
  let address = match;
  for (;;) {
    const stripped = address.replace(TRAILING_PUNCTUATION, '');
    if (stripped !== address) {
      address = stripped;
      continue;
    }
    if (address.endsWith(')') && countOf(address, ')') > countOf(address, '(')) {
      address = address.slice(0, -1);
      continue;
    }
    return address;
  }
}

function findAddress(field: string | null): string | null {
  const match = field === null ? null : ADDRESS.exec(field);
  if (match === null) {
    return null;
  }
  return trimAddress(match[0]) || null;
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
