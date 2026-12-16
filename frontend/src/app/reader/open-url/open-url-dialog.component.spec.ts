import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Dialog } from '@angular/cdk/dialog';
import { EMPTY, Observable, Subject, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { Problem } from '../../core/problem';
import { LayoutService } from '../layout.service';
import { OpenUrlDialogComponent, OpenUrlDialogData } from './open-url-dialog.component';

const REFUSED: Problem = {
  type: 'validation_error',
  title: 'Validation failed',
  status: 422,
  errors: { url: ['This is not a web address.'] },
};
const CLIPBOARD_REFUSED = 'The clipboard could not be read. Paste the address into the field.';
const CLIPBOARD_NO_URL = 'The clipboard holds no web address.';

describe('OpenUrlDialogComponent', () => {
  let open: jest.Mock<Observable<void>, [string]>;
  let readText: jest.Mock<Promise<string>, []>;
  const isCoarse = signal(false);

  beforeEach(() => {
    open = jest.fn<Observable<void>, [string]>(() => EMPTY);
    readText = jest.fn(() => Promise.resolve('https://copied.test/page'));
    stubClipboard({ readText });
    isCoarse.set(false);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: LayoutService, useValue: { isCoarse } }],
    });
  });

  afterEach(() => {
    TestBed.inject(Dialog).closeAll();
    stubClipboard(undefined);
  });

  function stubClipboard(clipboard: Partial<Clipboard> | undefined): void {
    Object.defineProperty(navigator, 'clipboard', { value: clipboard, configurable: true });
  }

  async function mount() {
    const closed = jest.fn();
    const ref = TestBed.inject(Dialog).open<void, OpenUrlDialogData>(OpenUrlDialogComponent, {
      data: { open },
    });
    ref.closed.subscribe(closed);
    await settle();
    const panel = document.querySelector<HTMLElement>('app-open-url-dialog')!;
    return {
      closed,
      panel,
      field: panel.querySelector('input')!,
      buttonLabels: (area: '.body' | 'footer') =>
        [...panel.querySelectorAll(`${area} button`)].map((button) => button.textContent?.trim()),
      button: (label: string) =>
        [...panel.querySelectorAll<HTMLButtonElement>('button')].find(
          (button) => button.textContent?.trim() === label,
        )!,
      error: () => panel.querySelector('[role="alert"]')?.textContent ?? null,
    };
  }

  async function settle(): Promise<void> {
    TestBed.tick();
    await new Promise((resolve) => setTimeout(resolve));
    TestBed.tick();
  }

  async function type(field: HTMLInputElement, url: string): Promise<void> {
    field.value = url;
    field.dispatchEvent(new Event('input'));
    await settle();
  }

  async function click(button: HTMLButtonElement): Promise<void> {
    button.click();
    await settle();
  }

  it('asks for a web address, with the field taking the focus', async () => {
    const { panel, field, buttonLabels } = await mount();

    expect(panel.querySelector('h2')?.textContent).toBe('Open a web page');
    expect(panel.querySelector('label')?.textContent?.trim()).toBe('Web address');
    expect(buttonLabels('.body')).toEqual(['Paste and open']);
    expect(panel.querySelector('app-field + app-button.block')).not.toBeNull();
    expect(buttonLabels('footer')).toEqual(['Cancel', 'Open']);
    expect(field.hasAttribute('cdkFocusInitial')).toBe(true);
  });

  it('lets the server judge the address, so a bare host passes', async () => {
    const { field } = await mount();

    expect(field.type).toBe('text');
    expect(field.getAttribute('inputmode')).toBe('url');
  });

  it('opens the trimmed address and closes once that completes', async () => {
    const opening = new Subject<void>();
    open.mockReturnValue(opening);
    const { field, button, closed } = await mount();

    await type(field, '  news.test/story ');
    await click(button('Open'));
    expect(open.mock.calls).toEqual([['news.test/story']]);
    expect(closed).not.toHaveBeenCalled();

    opening.complete();
    expect(closed).toHaveBeenCalledTimes(1);
  });

  it('submits the typed address on Enter, which presses the first submit button', async () => {
    const { panel, field } = await mount();
    await type(field, 'news.test/story');

    await click(panel.querySelector<HTMLButtonElement>('form button[type="submit"]')!);

    expect(open.mock.calls).toEqual([['news.test/story']]);
    expect(readText).not.toHaveBeenCalled();
  });

  it('shows a refused address at the field and stays usable', async () => {
    const opening = new Subject<void>();
    open.mockReturnValueOnce(opening);
    const { field, button, error, closed } = await mount();
    await type(field, 'nonsense');
    await click(button('Open'));

    opening.error(REFUSED);
    await settle();

    expect(error()).toBe('This is not a web address.');
    expect(closed).not.toHaveBeenCalled();

    await click(button('Open'));
    expect(open).toHaveBeenCalledTimes(2);
    expect(closed).toHaveBeenCalledTimes(1);
  });

  it('clears the error on typing', async () => {
    const opening = new Subject<void>();
    open.mockReturnValue(opening);
    const { field, button, error } = await mount();
    await type(field, 'nonsense');
    await click(button('Open'));
    opening.error(REFUSED);
    await settle();

    await type(field, 'nonsense.test');

    expect(error()).toBeNull();
  });

  it('runs one request at a time', async () => {
    open.mockReturnValue(new Subject<void>());
    const { panel, field, button } = await mount();
    await type(field, 'news.test');
    await click(button('Open'));

    expect(button('Open').disabled).toBe(true);
    expect(button('Paste and open').disabled).toBe(true);
    panel.querySelector('form')!.dispatchEvent(new Event('submit'));
    await settle();

    expect(open).toHaveBeenCalledTimes(1);
  });

  it.each(['', '   '])('does not submit an empty field (%j)', async (url) => {
    const { panel, field, button } = await mount();
    await type(field, url);

    expect(button('Open').disabled).toBe(true);
    panel.querySelector('form')!.dispatchEvent(new Event('submit'));
    await settle();

    expect(open).not.toHaveBeenCalled();
  });

  it('holds the address still while it opens, and frees it after a refusal', async () => {
    const opening = new Subject<void>();
    open.mockReturnValue(opening);
    const { field, button } = await mount();
    await type(field, 'nonsense');
    expect(field.readOnly).toBe(false);

    await click(button('Open'));
    expect(field.readOnly).toBe(true);
    expect(field.disabled).toBe(false);

    opening.error(REFUSED);
    await settle();
    expect(field.readOnly).toBe(false);
  });

  it('holds the address still while the clipboard is read', async () => {
    readText.mockReturnValue(new Promise(() => undefined));
    const { field, button } = await mount();

    await click(button('Paste and open'));

    expect(field.readOnly).toBe(true);
  });

  describe('the focus after a failure', () => {
    const failures: Record<string, { label: string; arrange: () => void }> = {
      'a refused address': {
        label: 'Open',
        arrange: () => open.mockReturnValue(throwError(() => REFUSED)),
      },
      'a refused clipboard': {
        label: 'Paste and open',
        arrange: () => readText.mockRejectedValue(new DOMException('denied', 'NotAllowedError')),
      },
      'a clipboard without an address': {
        label: 'Paste and open',
        arrange: () => readText.mockResolvedValue('two words'),
      },
    };

    async function failWith({ label, arrange }: (typeof failures)[string]) {
      arrange();
      const { field, button, error } = await mount();
      await type(field, 'nonsense');
      button(label).focus();
      await click(button(label));
      expect(error()).not.toBeNull();
      return field;
    }

    it.each(Object.entries(failures))('returns to the field after %s', async (_, failure) => {
      const field = await failWith(failure);

      expect(document.activeElement).toBe(field);
    });

    it.each(Object.entries(failures))(
      'stays out of the field on a touch screen after %s, so no keyboard opens',
      async (_, failure) => {
        isCoarse.set(true);

        const field = await failWith(failure);

        expect(document.activeElement).not.toBe(field);
      },
    );
  });

  describe('closed while a request runs', () => {
    const closings: Record<string, (cancel: HTMLButtonElement) => void> = {
      Cancel: (cancel) => cancel.click(),
      Escape: () =>
        document.body.dispatchEvent(
          new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true }),
        ),
      'the backdrop': () => document.querySelector<HTMLElement>('.cdk-overlay-backdrop')!.click(),
    };

    it.each(Object.entries(closings))('by %s, it drops the answer', async (_, close) => {
      const opening = new Subject<void>();
      open.mockReturnValue(opening);
      const { field, button, closed } = await mount();
      await type(field, 'news.test');
      await click(button('Open'));
      expect(opening.observed).toBe(true);

      close(button('Cancel'));
      await settle();

      expect(opening.observed).toBe(false);
      expect(closed).toHaveBeenCalledTimes(1);
    });

    it('opens nothing from a clipboard read that answers late', async () => {
      let answer!: (text: string) => void;
      readText.mockReturnValue(new Promise((resolve) => (answer = resolve)));
      const { button } = await mount();
      await click(button('Paste and open'));

      await click(button('Cancel'));
      answer('https://copied.test/page');
      await settle();

      expect(open).not.toHaveBeenCalled();
    });
  });

  describe('paste and open', () => {
    it.each([undefined, {}])('is absent without a readable clipboard (%j)', async (clipboard) => {
      stubClipboard(clipboard);
      const { panel, buttonLabels } = await mount();

      expect(panel.querySelector('.body')!.children).toHaveLength(1);
      expect(buttonLabels('footer')).toEqual(['Cancel', 'Open']);
    });

    it('reads the clipboard only on the tap', async () => {
      const { button } = await mount();
      expect(readText).not.toHaveBeenCalled();

      await click(button('Paste and open'));

      expect(readText).toHaveBeenCalledTimes(1);
    });

    it('puts the copied address in the field and opens it', async () => {
      readText.mockResolvedValue(' https://copied.test/page\n');
      const opening = new Subject<void>();
      open.mockReturnValue(opening);
      const { field, button, closed } = await mount();

      await click(button('Paste and open'));
      expect(field.value).toBe('https://copied.test/page');
      expect(open.mock.calls).toEqual([['https://copied.test/page']]);

      opening.complete();
      expect(closed).toHaveBeenCalledTimes(1);
    });

    it('is disabled, with Open, while the clipboard is read', async () => {
      readText.mockReturnValue(new Promise(() => undefined));
      const { field, button } = await mount();
      await type(field, 'news.test');

      await click(button('Paste and open'));

      expect(button('Paste and open').disabled).toBe(true);
      expect(button('Open').disabled).toBe(true);
    });

    it('says so when the read is refused, and stays usable', async () => {
      readText.mockRejectedValue(new DOMException('denied', 'NotAllowedError'));
      const { button, error } = await mount();

      await click(button('Paste and open'));

      expect(error()).toBe(CLIPBOARD_REFUSED);
      expect(open).not.toHaveBeenCalled();
      expect(button('Paste and open').disabled).toBe(false);
    });

    it.each(['', '  \n', 'two words', 'https://a.test\nhttps://b.test'])(
      'says so when the clipboard holds no address (%j), and keeps what was typed',
      async (text) => {
        readText.mockResolvedValue(text);
        const { field, button, error } = await mount();
        await type(field, 'typed.test');

        await click(button('Paste and open'));

        expect(error()).toBe(CLIPBOARD_NO_URL);
        expect(field.value).toBe('typed.test');
        expect(open).not.toHaveBeenCalled();
        expect(button('Paste and open').disabled).toBe(false);
      },
    );
  });
});
