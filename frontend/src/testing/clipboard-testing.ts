/** jsdom has no clipboard: give the page the parts a spec needs, or `undefined` for an insecure page. */
export function stubClipboard(clipboard: Partial<Clipboard> | undefined): void {
  Object.defineProperty(navigator, 'clipboard', { value: clipboard, configurable: true });
}

export function removeClipboardStub(): void {
  Reflect.deleteProperty(navigator, 'clipboard');
}
