/** Missing on an insecure page and in browsers that only let a page write. */
export function canReadClipboard(): boolean {
  return typeof navigator.clipboard?.readText === 'function';
}

/** Call it inside the click: the browser may ask for permission, and rejects the read when refused. */
export function readClipboardText(): Promise<string> {
  return navigator.clipboard.readText();
}
