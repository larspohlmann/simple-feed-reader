import { existsSync } from 'node:fs';
import { join } from 'node:path';
import { TranslocoService } from '@jsverse/transloco';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AndroidShareInstructionsComponent } from './android-share-instructions.component';

describe('AndroidShareInstructionsComponent', () => {
  let element: HTMLElement;
  let translate: (key: string) => string;

  beforeEach(() => {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    const fixture = TestBed.createComponent(AndroidShareInstructionsComponent);
    fixture.detectChanges();
    element = fixture.nativeElement as HTMLElement;
    const transloco = TestBed.inject(TranslocoService);
    translate = (key) => transloco.translate(key);
  });

  function steps(): string[] {
    return Array.from(element.querySelectorAll('ol.tutorial .tutorial-text')).map(
      (step) => step.textContent ?? '',
    );
  }

  it('keeps everything for Android collapsed behind “Show the steps”', () => {
    const details = element.querySelector('details') as HTMLDetailsElement;
    expect(details.open).toBe(false);
    expect(details.querySelector('summary')?.textContent?.trim()).toBe('Show the steps');
    expect(details.querySelector('ol.tutorial')).not.toBeNull();
    expect(details.querySelector('dl.explanation')).not.toBeNull();
    expect(element.querySelectorAll('app-settings-group')).toHaveLength(1);
  });

  it('walks from installing the app to choosing in the share dialog, one screenshot a step', () => {
    expect(steps()).toHaveLength(6);
    expect(steps()[0]).toContain('“Install and create shortcut”');
    expect(steps()[1]).toContain('Choose “Install”, not “Create shortcut”');
    expect(steps()[3]).toContain('“Share…”');
    expect(steps()[4]).toContain('“Feed Reader”');
    expect(element.querySelectorAll('ol.tutorial img')).toHaveLength(6);
  });

  it('quotes the share dialog’s own buttons in the last step', () => {
    const last = steps()[5];
    expect(last).toContain(`“${translate('dialog.share.read')}”`);
    expect(last).toContain(`“${translate('dialog.share.subscribe')}”`);
  });

  it('ships every screenshot it shows, small and large', () => {
    const folder = join(__dirname, '../../../../public');
    for (const image of Array.from(element.querySelectorAll('ol.tutorial img'))) {
      const path = image.getAttribute('src') ?? '';
      expect(existsSync(join(folder, path))).toBe(true);
      expect(existsSync(join(folder, path.replace('.webp', '-large.webp')))).toBe(true);
    }
  });

  it('points Firefox for Android to opening a web page', () => {
    const terms = Array.from(element.querySelectorAll('dl.explanation dt'));
    const notes = Array.from(element.querySelectorAll('dl.explanation dd'));
    expect(terms.map((term) => term.textContent)).toEqual(['Firefox for Android']);
    expect(notes[0].textContent).toContain('“Open a web page”');
  });

  it('marks the section experimental beside its first title', () => {
    const badges = element.querySelectorAll('[data-testid="send-to-reader-experimental"]');
    const firstTitleLine = element.querySelector('.g-title-line');
    expect(badges).toHaveLength(1);
    expect(firstTitleLine?.contains(badges[0])).toBe(true);
    expect(badges[0].textContent?.trim()).toBe('Experimental');
  });
});
