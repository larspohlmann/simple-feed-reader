import { Clipboard } from '@angular/cdk/clipboard';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../shared/toast/toast.service';
import { buildBookmarkletCode } from './bookmarklet-code';
import { BookmarkletInstructionsComponent } from './bookmarklet-instructions.component';

describe('BookmarkletInstructionsComponent', () => {
  const openCode = buildBookmarkletCode('https://example.org/reader/?open=');
  const subscribeCode = buildBookmarkletCode('https://example.org/reader/?subscribe=');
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
    const fixture = TestBed.createComponent(BookmarkletInstructionsComponent);
    fixture.detectChanges();
    element = fixture.nativeElement as HTMLElement;
  });

  afterEach(() => {
    Reflect.deleteProperty(document, 'baseURI');
  });

  function links(): HTMLAnchorElement[] {
    return Array.from(element.querySelectorAll<HTMLAnchorElement>('a.drag-link'));
  }

  function fields(): HTMLInputElement[] {
    return Array.from(element.querySelectorAll<HTMLInputElement>('input.code'));
  }

  function copyButtons(): HTMLButtonElement[] {
    return Array.from(element.querySelectorAll<HTMLButtonElement>('button.copy, .copy button'));
  }

  it('offers the bookmarklet for this install as the drag link', () => {
    expect(links()[0].getAttribute('href')).toBe(openCode);
    expect(links()[0].textContent).toContain('Open in Feed Reader');
  });

  it('offers the discovery bookmarklet as the second drag link', () => {
    expect(links()[1].getAttribute('href')).toBe(subscribeCode);
    expect(links()[1].textContent).toContain('Subscribe in Feed Reader');
  });

  it('shows each code in its read-only copy field', () => {
    expect(fields().map((field) => field.value)).toEqual([openCode, subscribeCode]);
    for (const field of fields()) {
      expect(field.readOnly).toBe(true);
    }
    expect(fields().map((field) => field.getAttribute('aria-label'))).toEqual([
      'Code for Open in Feed Reader',
      'Code for Subscribe in Feed Reader',
    ]);
  });

  it('names the bookmark with the link name alone', () => {
    expect(links().map((link) => link.textContent?.trim())).toEqual([
      'Open in Feed Reader',
      'Subscribe in Feed Reader',
    ]);
  });

  it('does not run the bookmarklet on a click in settings', () => {
    const click = new MouseEvent('click', { cancelable: true, bubbles: true });

    links()[0].dispatchEvent(click);

    expect(click.defaultPrevented).toBe(true);
    expect(show).toHaveBeenCalledWith(
      expect.objectContaining({ message: 'Drag this link to your bookmarks bar' }),
    );
  });

  it('copies each code and confirms', () => {
    copyButtons()[0].click();
    copyButtons()[1].click();

    expect(copy.mock.calls).toEqual([[openCode], [subscribeCode]]);
    expect(show).toHaveBeenLastCalledWith({
      message: 'Bookmarklet copied',
      durationMs: CONFIRMATION_DURATION_MS,
    });
  });

  it('says so when the copy fails', () => {
    copy.mockReturnValue(false);

    copyButtons()[0].click();

    expect(show).toHaveBeenCalledWith({
      message: "Couldn't copy the bookmarklet",
      durationMs: CONFIRMATION_DURATION_MS,
    });
  });

  it('explains each browser below the controls', () => {
    const terms = Array.from(element.querySelectorAll('dl dt'));
    expect(terms).toHaveLength(3);
    expect(terms[2].textContent).toBe('If nothing opens');
  });

  it('marks the section experimental beside its first title', () => {
    const badges = element.querySelectorAll('[data-testid="send-to-reader-experimental"]');
    const firstTitleLine = element.querySelector('.g-title-line');
    expect(badges).toHaveLength(1);
    expect(firstTitleLine?.contains(badges[0])).toBe(true);
    expect(badges[0].textContent?.trim()).toBe('Experimental');
  });
});
