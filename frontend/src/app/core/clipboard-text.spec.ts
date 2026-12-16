import { removeClipboardStub, stubClipboard } from '../../testing/clipboard-testing';
import { canReadClipboard, readClipboardText } from './clipboard-text';

describe('clipboard text', () => {
  afterEach(removeClipboardStub);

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
