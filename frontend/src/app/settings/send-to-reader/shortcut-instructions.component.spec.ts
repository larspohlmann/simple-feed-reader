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

  function stepLists(): HTMLOListElement[] {
    return Array.from(element.querySelectorAll<HTMLOListElement>('ol.steps'));
  }

  function fields(): HTMLInputElement[] {
    return Array.from(element.querySelectorAll<HTMLInputElement>('input.code'));
  }

  function copyButtons(): HTMLButtonElement[] {
    return Array.from(element.querySelectorAll<HTMLButtonElement>('.copy button'));
  }

  it('offers one shortcut to read the page and one to find its feeds', () => {
    expect(titles()).toEqual(['Read the page', "Find the page's feeds"]);
  });

  it('walks through each shortcut in eight steps named after it', () => {
    const lists = stepLists();
    expect(lists.map((list) => list.querySelectorAll('li').length)).toEqual([8, 8]);
    const first = Array.from(lists[0].querySelectorAll('li')).map((step) => step.textContent ?? '');
    expect(first[0]).toContain('Tap the arrow next to “New Shortcut”');
    expect(first[0]).toContain('name it “Open in Feed Reader”');
    expect(lists[1].querySelector('li')?.textContent).toContain('“Subscribe in Feed Reader”');
    expect(first[1]).toContain('“URL Encode”');
    expect(first[2]).toContain('Tap ⓘ in the bar at the bottom');
    expect(first[3]).toContain('Turn on only “URLs”');
    expect(first[4]).toContain('“Shortcut Input”');
    expect(first[5]).toContain('“URL Encoded Text”');
    expect(first[6]).toContain('“Open URLs”');
    expect(first[7]).toContain('“View More”');
    expect(first[7]).toContain('pick “Open in Feed Reader”');
  });

  it('keeps the screenshots behind a closed disclosure below the shortcuts', () => {
    const details = element.querySelector<HTMLDetailsElement>('.screenshots details');
    expect(details?.open).toBe(false);
    expect(details?.querySelector('summary')?.textContent?.trim()).toBe('Show screenshots');
    expect(details?.querySelector('.screenshots-note')?.textContent).toContain(
      'the shortcut that reads the page, with an example address',
    );
  });

  it('labels each screenshot with its step and describes it', () => {
    const shots = Array.from(element.querySelectorAll('.screenshot'));
    expect(shots.map((shot) => shot.querySelector('figcaption')?.textContent?.trim())).toEqual([
      'Step 1',
      'Step 3',
      'Step 4',
      'Step 5',
      'Step 6',
      'Step 7',
      'Step 8',
    ]);
    const images = shots.map((shot) => shot.querySelector('img') as HTMLImageElement);
    expect(images[0].getAttribute('src')).toBe('send-to-reader/shortcut-rename.webp');
    expect(images[6].getAttribute('src')).toBe('send-to-reader/shortcut-share-sheet.webp');
    const publicFolder = join(__dirname, '../../../../public');
    for (const image of images) {
      expect(existsSync(join(publicFolder, image.getAttribute('src') ?? ''))).toBe(true);
      expect(image.alt).not.toBe('');
      expect(image.alt).not.toContain('settings.');
      expect(image.getAttribute('loading')).toBe('lazy');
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
