import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../../testing/transloco-testing';
import { noFeedAnswerFor } from './no-feed-answer';
import { NoFeedAnswerComponent } from './no-feed-answer.component';

describe('NoFeedAnswerComponent', () => {
  function answerTo(reason?: string): HTMLElement {
    TestBed.configureTestingModule({
      imports: [NoFeedAnswerComponent, provideTranslocoTesting()],
    });
    const fixture = TestBed.createComponent(NoFeedAnswerComponent);
    fixture.componentRef.setInput('answer', noFeedAnswerFor(reason));
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  it.each([
    {
      reason: undefined,
      icon: 'search_off',
      title: 'No feed found',
      text: 'Neither this page nor its site offers a feed.',
    },
    {
      reason: 'not_scrapable',
      icon: 'search_off',
      title: 'No feed found',
      text: 'no article list could be detected',
    },
    {
      reason: 'blocked',
      icon: 'block',
      title: "This site can't be added",
      text: 'It blocks automated access.',
    },
    {
      reason: 'unreachable',
      icon: 'cloud_off',
      title: 'Site not reached',
      text: 'Check the address',
    },
    {
      reason: 'throttled',
      icon: 'hourglass_empty',
      title: 'The site is limiting requests',
      text: 'Wait a moment',
    },
    {
      reason: 'too_large',
      icon: 'block',
      title: "This feed can't be added",
      text: 'larger than the reader accepts',
    },
    {
      reason: 'quantum_flux',
      icon: 'search_off',
      title: "This page can't be added",
      text: 'without a usable feed',
    },
  ])('says what went wrong for $reason', ({ reason, icon, title, text }) => {
    const answer = answerTo(reason);

    expect(answer.getAttribute('role')).toBe('alert');
    expect(answer.querySelector('app-icon')?.textContent?.trim()).toBe(icon);
    expect(answer.querySelector('h3')?.textContent).toBe(title);
    expect(answer.querySelector('p')?.textContent).toContain(text);
  });

  it.each([
    ['unreachable', true],
    ['throttled', true],
    ['blocked', false],
    ['not_scrapable', false],
    [undefined, false],
    ['toString', false],
  ])('knows whether trying %s again can help', (reason, worthRetrying) => {
    expect(noFeedAnswerFor(reason).worthRetrying).toBe(worthRetrying);
  });
});
