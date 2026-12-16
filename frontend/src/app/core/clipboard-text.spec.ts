import { canReadClipboard, readClipboardText } from './clipboard-text';

describe('clipboard text', () => {
  function stubClipboard(clipboard: Partial<Clipboard> | undefined): void {
    Object.defineProperty(navigator, 'clipboard', { value: clipboard, configurable: true });
  }

  afterEach(() => stubClipboard(undefined));

  it('can be read where the browser offers it', async () => {
    stubClipboard({ readText: () => Promise.resolve('copied') });

    expect(canReadClipboard()).toBe(true);
    await expect(readClipboardText()).resolves.toBe('copied');
  });

  it('cannot be read on an insecure page, which has no clipboard', () => {
    stubClipboard(undefined);

    expect(canReadClipboard()).toBe(false);
  });

  it('cannot be read where the browser only writes', () => {
    stubClipboard({ writeText: () => Promise.resolve() });

    expect(canReadClipboard()).toBe(false);
  });
});
