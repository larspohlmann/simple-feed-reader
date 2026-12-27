/** Neither jsdom nor Playwright has a way to set it. Runs inside the page too, so it may use nothing but `document`. */
export function setVisibility(state: DocumentVisibilityState): void {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state });
  document.dispatchEvent(new Event('visibilitychange'));
}
