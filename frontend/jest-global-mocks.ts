// jest-global-mocks.ts
import * as v8 from 'node:v8';

// jsdom lacks matchMedia (ThemeService) and, in some Node versions, an
// exposed crypto.subtle (ALTCHA solver). Provide both for tests.
// A `@jest-environment node` spec (zip.js needs TransformStream, which jsdom
// lacks) has no `window` at all, so this block is skipped there.
if (typeof window !== 'undefined') {
  Object.defineProperty(window, 'matchMedia', {
    writable: true,
    value: (query: string) => ({
      matches: false,
      media: query,
      onchange: null,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
      addListener: () => undefined,
      removeListener: () => undefined,
      dispatchEvent: () => false,
    }),
  });

  // jsdom has no TransformStream; zip.js's ZipReader needs one even for the
  // read-only path a jsdom-hosted component (backup-section) exercises.
  if (typeof (globalThis as unknown as { TransformStream?: unknown }).TransformStream === 'undefined') {
    const { TransformStream } = require('node:stream/web');
    Object.defineProperty(globalThis, 'TransformStream', { value: TransformStream });
  }
}

if (!globalThis.crypto?.subtle) {
  // Node's WebCrypto, exposed under the same API the browser uses.
  const { webcrypto } = require('node:crypto');
  Object.defineProperty(globalThis, 'crypto', { value: webcrypto });
}

// Minimal IntersectionObserver stub — jsdom has none. Components only need it
// to construct without throwing; tests exercise the Load-more button directly.
class IntersectionObserverStub {
  observe(): void {}
  unobserve(): void {}
  disconnect(): void {}
  takeRecords(): [] {
    return [];
  }
}
(globalThis as unknown as { IntersectionObserver: unknown }).IntersectionObserver =
  IntersectionObserverStub;

// jsdom's Blob/File has no text(); the catalog importer reads the chosen file
// with it. Resolve synchronously from the buffer jsdom keeps internally so the
// promise settles as a microtask — a real FileReader load is an untracked
// macrotask that ComponentFixture.whenStable() would race past.
if (typeof Blob !== 'undefined' && typeof Blob.prototype.text !== 'function') {
  Blob.prototype.text = function readBlobText(this: Blob): Promise<string> {
    const implSymbol = Object.getOwnPropertySymbols(this).find(
      (symbol) => symbol.toString() === 'Symbol(impl)',
    );
    const impl = implSymbol
      ? (this as unknown as Record<symbol, { _buffer?: Buffer }>)[implSymbol]
      : undefined;
    return Promise.resolve(impl?._buffer?.toString('utf8') ?? '');
  };
}

// CDK's focus trap calls it "not focusable" whenever the element reports no
// geometry, and jsdom computes no layout -- so every genuinely focusable
// cdkFocusInitial input/button trips this dev-mode warning. Drop that one
// known-false line; every other warning passes through.
const warnAboutRealProblems = console.warn.bind(console);
console.warn = (...args: unknown[]): void => {
  if (typeof args[0] === 'string' && args[0].includes("'[cdkFocusInitial]' is not focusable")) {
    return;
  }
  warnAboutRealProblems(...args);
};

// jsdom's global scope lacks structuredClone, which fake-indexeddb needs to store records.
globalThis.structuredClone ??= <T>(value: T): T => v8.deserialize(v8.serialize(value)) as T;
