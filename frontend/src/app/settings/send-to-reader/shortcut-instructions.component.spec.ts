import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { Clipboard } from '@angular/cdk/clipboard';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../shared/toast/toast.service';
import { ShortcutInstructionsComponent } from './shortcut-instructions.component';

describe('ShortcutInstructionsComponent', () => {
  const openAddress = 'https://example.org/reader/?open=';
  const subscribeAddress = 'https://example.org/reader/?subscribe=';
  let copy: jest.Mock;
  let show: jest.Mock;
  let element: HTMLElement;

  beforeEach(() => {
    copy = jest.fn().mockReturnValue(true);
    show = jest.fn();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: Clipboard, useValue: { copy } },
        { provide: ToastService, useValue: { show } },
      ],
    });
    Object.defineProperty(document, 'baseURI', {
      value: 'https://example.org/reader/',
      configurable: true,
    });
    const fixture = TestBed.createComponent(ShortcutInstructionsComponent);
    fixture.detectChanges();
    element = fixture.nativeElement as HTMLElement;
  });

  afterEach(() => {
    Reflect.deleteProperty(document, 'baseURI');
  });

  function titles(): string[] {
    return Array.from(element.querySelectorAll('.g-title')).map((title) => title.textContent ?? '');
  }

  function steps(): HTMLLIElement[] {
    return Array.from(element.querySelectorAll<HTMLLIElement>('ol.tutorial > li'));
  }

  function fields(): HTMLInputElement[] {
    return Array.from(element.querySelectorAll<HTMLInputElement>('input.code'));
  }

  function copyButtons(): HTMLButtonElement[] {
    return Array.from(element.querySelectorAll<HTMLButtonElement>('.copy button'));
  }

  it('lists both shortcuts above one tutorial', () => {
    expect(titles()).toEqual(['Your shortcuts', 'Make a shortcut']);
    const rows = Array.from(element.querySelectorAll('app-settings-row'));
    expect(rows.map((row) => row.querySelector('.row-label')?.textContent?.trim())).toEqual([
      'Open in Feed Reader',
      'Subscribe in Feed Reader',
    ]);
    expect(rows.map((row) => row.querySelector('.row-desc')?.textContent?.trim())).toEqual([
      'Read the page',
      "Find the page's feeds",
    ]);
  });

  it('walks through the tutorial once, in ten short steps', () => {
    const texts = steps().map((step) => step.querySelector('.tutorial-text')?.textContent ?? '');
    expect(texts).toHaveLength(10);
    expect(element.querySelectorAll('ol.tutorial')).toHaveLength(1);
    expect(texts[0]).toContain('Tap the arrow next to “New Shortcut”');
    expect(texts[1]).toContain('name from above');
    expect(texts[2]).toContain('“URL Encode”');
    expect(texts[3]).toContain('Tap ⓘ in the bar at the bottom');
    expect(texts[4]).toContain('Turn on only “URLs”');
    expect(texts[5]).toContain('“Shortcut Input”');
    expect(texts[6]).toContain('“URL Encoded Text”');
    expect(texts[7]).toContain('Make the second one the same way');
    expect(texts[9]).toContain('“View More”');
  });

  it('ships every screenshot it shows, small and large', () => {
    const folder = join(__dirname, '../../../../public');
    const images = Array.from(element.querySelectorAll('ol.tutorial img'));
    expect(images).toHaveLength(10);
    expect(images[0].getAttribute('src')).toBe('send-to-reader/shortcut-rename.webp');
    for (const image of images) {
      const path = image.getAttribute('src') ?? '';
      expect(existsSync(join(folder, path))).toBe(true);
      expect(existsSync(join(folder, path.replace('.webp', '-large.webp')))).toBe(true);
    }
  });

  it("shows this install's address for each shortcut in a read-only field", () => {
    expect(fields().map((field) => field.value)).toEqual([openAddress, subscribeAddress]);
    for (const field of fields()) {
      expect(field.readOnly).toBe(true);
    }
    expect(fields().map((field) => field.getAttribute('aria-label'))).toEqual([
      'Address for Open in Feed Reader',
      'Address for Subscribe in Feed Reader',
    ]);
  });

  it('copies each address and confirms', () => {
    copyButtons()[0].click();
    copyButtons()[1].click();

    expect(copy.mock.calls).toEqual([[openAddress], [subscribeAddress]]);
    expect(show).toHaveBeenLastCalledWith({
      message: 'Address copied',
      durationMs: CONFIRMATION_DURATION_MS,
    });
  });

  it('says so when the copy fails', () => {
    copy.mockReturnValue(false);

    copyButtons()[0].click();

    expect(show).toHaveBeenCalledWith({
      message: "Couldn't copy the address",
      durationMs: CONFIRMATION_DURATION_MS,
    });
  });

  it("explains Safari's own login and the way without a shortcut", () => {
    const terms = Array.from(element.querySelectorAll('dl.explanation dt'));
    const notes = Array.from(element.querySelectorAll('dl.explanation dd'));
    expect(terms.map((term) => term.textContent)).toEqual([
      "Safari's own login",
      'Without a shortcut',
    ]);
    expect(notes[1].textContent).toContain('“Open a web page”');
    expect(notes[1].textContent).toContain('“Paste and open”');
  });

  it('marks the section experimental beside its first title', () => {
    const badges = element.querySelectorAll('[data-testid="send-to-reader-experimental"]');
    const firstTitleLine = element.querySelector('.g-title-line');
    expect(badges).toHaveLength(1);
    expect(firstTitleLine?.contains(badges[0])).toBe(true);
    expect(badges[0].textContent?.trim()).toBe('Experimental');
  });
});
