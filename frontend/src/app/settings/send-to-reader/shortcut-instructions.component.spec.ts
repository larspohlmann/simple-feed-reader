import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { Clipboard } from '@angular/cdk/clipboard';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../shared/toast/toast.service';
import { ShortcutInstructionsComponent } from './shortcut-instructions.component';

describe('ShortcutInstructionsComponent', () => {
  const address = 'https://example.org/reader/?share_url=';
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

  function steps(): HTMLLIElement[] {
    return Array.from(element.querySelectorAll<HTMLLIElement>('ol.tutorial > li'));
  }

  function fields(): HTMLInputElement[] {
    return Array.from(element.querySelectorAll<HTMLInputElement>('input.code'));
  }

  function copyButtons(): HTMLButtonElement[] {
    return Array.from(element.querySelectorAll<HTMLButtonElement>('.copy button'));
  }

  it('keeps everything for iPhone collapsed behind “Show the steps”', () => {
    expect(element.querySelector('.g-title')?.textContent).toBe('Share with a shortcut');
    const details = element.querySelector('details') as HTMLDetailsElement;
    expect(details.open).toBe(false);
    expect(details.querySelector('summary')?.textContent?.trim()).toBe('Show the steps');
    for (const selector of ['.intro', 'input.code', 'ol.tutorial', 'dl.explanation']) {
      expect(details.querySelector(selector)).not.toBeNull();
    }
  });

  it('names its one shortcut beside the address', () => {
    const rows = Array.from(element.querySelectorAll('app-settings-row'));
    expect(rows.map((row) => row.querySelector('.row-label')?.textContent?.trim())).toEqual([
      'Send to Feed Reader',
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
    expect(texts[5]).toContain('the blue “Shortcut Input” between the two blocks, then ✓');
    expect(texts[6]).toContain('A new “Text” block appears with an empty field');
    expect(texts[6]).toContain('“URL Encoded Text”');
    expect(texts[7]).toContain('The shortcut is done.');
    expect(texts[7]).not.toContain('second');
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

  it('offers a one-minute video of the whole flow, loaded only when played', () => {
    const folder = join(__dirname, '../../../../public');
    const video = element.querySelector('figure.tutorial-video video') as HTMLVideoElement;
    expect(video.getAttribute('preload')).toBe('none');
    expect(video.getAttribute('aria-label')).toBe(
      'Video: making the shortcut and sharing a page with it',
    );
    const poster = video.getAttribute('poster') ?? '';
    const source = video.querySelector('source')?.getAttribute('src') ?? '';
    expect(source).toBe('send-to-reader/shortcut-tutorial.mp4');
    expect(existsSync(join(folder, poster))).toBe(true);
    expect(existsSync(join(folder, source))).toBe(true);
    expect(element.querySelector('figure.tutorial-video figcaption')?.textContent).toBe(
      'Watch the whole flow in one minute',
    );
  });

  it("shows this install's address, which asks the reader what to do, in a read-only field", () => {
    expect(fields()).toHaveLength(1);
    expect(fields()[0].value).toBe(address);
    expect(fields()[0].readOnly).toBe(true);
    expect(fields()[0].getAttribute('aria-label')).toBe('Address for Send to Feed Reader');
  });

  it('copies the address and confirms', () => {
    copyButtons()[0].click();

    expect(copy.mock.calls).toEqual([[address]]);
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
