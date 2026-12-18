import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AndroidShareInstructionsComponent } from './android-share-instructions.component';

describe('AndroidShareInstructionsComponent', () => {
  let element: HTMLElement;

  beforeEach(() => {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    const fixture = TestBed.createComponent(AndroidShareInstructionsComponent);
    fixture.detectChanges();
    element = fixture.nativeElement as HTMLElement;
  });

  function steps(): string[] {
    return Array.from(element.querySelectorAll('ol.steps li')).map(
      (step) => step.textContent ?? '',
    );
  }

  it('walks from installing the app to choosing in the share dialog', () => {
    expect(steps()).toHaveLength(4);
    expect(steps()[0]).toContain('“Install app”');
    expect(steps()[2]).toContain('“Feed Reader”');
    expect(steps()[3]).toContain('“Read the page”');
    expect(steps()[3]).toContain('“Find its feeds”');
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
