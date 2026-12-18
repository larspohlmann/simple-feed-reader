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

  it('walks through each shortcut in five steps named after it', () => {
    const lists = stepLists();
    expect(lists.map((list) => list.querySelectorAll('li').length)).toEqual([5, 5]);
    expect(lists[0].querySelector('li')?.textContent).toContain('“Open in Feed Reader”');
    expect(lists[1].querySelector('li')?.textContent).toContain('“Subscribe in Feed Reader”');
    expect(lists[0].querySelectorAll('li')[1].textContent).toContain('select only “URLs”');
    expect(lists[0].textContent).not.toContain('Safari web pages');
    expect(lists[0].textContent).toContain('“URL Encode”');
    expect(lists[0].textContent).toContain('“Open URLs”');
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
