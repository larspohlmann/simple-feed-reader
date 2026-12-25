import { TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { of, throwError } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { AuthService } from '../../core/auth/auth.service';
import { DigestService } from '../../core/preferences/digest.service';
import { DigestTestMailResult } from '../../core/preferences/digest-writer';
import { DigestTestMailComponent } from './digest-test-mail.component';
import en from '../../../../public/i18n/en.json';

describe('DigestTestMailComponent', () => {
  let digest: DigestService;

  function mount(nothingIncluded = false, sourcesPending = false) {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [{ provide: AuthService, useValue: { user: signal(null) } }],
    });
    digest = TestBed.inject(DigestService);
    const fixture = TestBed.createComponent(DigestTestMailComponent);
    fixture.componentRef.setInput('nothingIncluded', nothingIncluded);
    fixture.componentRef.setInput('sourcesPending', sourcesPending);
    fixture.detectChanges();
    return fixture;
  }

  describe('nothing-included note', () => {
    function note(element: HTMLElement): HTMLElement | null {
      return element.querySelector('[data-testid="nothing-included"]');
    }

    function sendButton(element: HTMLElement): HTMLButtonElement {
      return element.querySelector('[data-testid="test-mail-send"] button') as HTMLButtonElement;
    }

    it('says to choose above, with no link, and blocks the send', () => {
      const element = mount(true).nativeElement as HTMLElement;

      expect(note(element)?.textContent).toContain(en.settings.emailDigest.nothingIncluded);
      expect(note(element)?.querySelector('a')).toBeNull();
      expect(sendButton(element).disabled).toBe(true);
    });

    it('is absent once something is included', () => {
      const element = mount().nativeElement as HTMLElement;

      expect(note(element)).toBeNull();
      expect(sendButton(element).disabled).toBe(false);
    });

    it('blocks the send without a note while the sources are loading', () => {
      const element = mount(false, true).nativeElement as HTMLElement;

      expect(note(element)).toBeNull();
      expect(sendButton(element).disabled).toBe(true);
    });
  });

  describe('test-mail row', () => {
    function daysInput(element: HTMLElement): HTMLInputElement {
      return element.querySelector('[data-testid="test-mail-days"]') as HTMLInputElement;
    }

    function sendButton(element: HTMLElement): HTMLButtonElement {
      return element.querySelector('[data-testid="test-mail-send"] button') as HTMLButtonElement;
    }

    it('defaults the days input to 7, with a 1-30 range', () => {
      const fixture = mount();
      const element = fixture.nativeElement as HTMLElement;
      const input = daysInput(element);

      expect(input.value).toBe('7');
      expect(input.min).toBe('1');
      expect(input.max).toBe('30');
    });

    it('sends the chosen number of days', () => {
      const fixture = mount();
      const element = fixture.nativeElement as HTMLElement;
      const sendTest = jest.spyOn(digest, 'sendTest').mockReturnValue(of('sent'));

      const input = daysInput(element);
      input.value = '14';
      input.dispatchEvent(new Event('change'));
      fixture.detectChanges();
      sendButton(element).click();
      fixture.detectChanges();

      expect(sendTest).toHaveBeenCalledWith(14);
    });

    it('flags an out-of-range day count and blocks the send', () => {
      const fixture = mount();
      const element = fixture.nativeElement as HTMLElement;

      const input = daysInput(element);
      input.value = '60';
      input.dispatchEvent(new Event('change'));
      fixture.detectChanges();

      expect(input.getAttribute('aria-invalid')).toBe('true');
      expect(sendButton(element).disabled).toBe(true);
      expect(element.textContent).toContain('Choose between');
    });

    it('clears the error and re-enables the send once the day count is back in range', () => {
      const fixture = mount();
      const element = fixture.nativeElement as HTMLElement;
      const input = daysInput(element);

      input.value = '60';
      input.dispatchEvent(new Event('change'));
      fixture.detectChanges();
      input.value = '20';
      input.dispatchEvent(new Event('change'));
      fixture.detectChanges();

      expect(input.getAttribute('aria-invalid')).toBe('false');
      expect(sendButton(element).disabled).toBe(false);
    });

    it('shows a confirmation on a successful send', () => {
      const fixture = mount();
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('sent' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      expect(element.textContent).toContain(en.settings.emailDigest.testMailSent);
    });

    it('shows the nothing-to-send message when the result is empty', () => {
      const fixture = mount();
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('empty' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      expect(element.textContent).toContain(en.settings.emailDigest.testMailEmpty);
    });

    it('shows the rate-limit message on a 429', () => {
      const fixture = mount();
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('rateLimited' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      expect(element.textContent).toContain(en.settings.emailDigest.testMailRateLimited);
    });

    it('never throws when the caller observable errors', () => {
      const fixture = mount();
      jest.spyOn(digest, 'sendTest').mockReturnValue(throwError(() => new Error('boom')));
      const element = fixture.nativeElement as HTMLElement;

      expect(() => {
        sendButton(element).click();
        fixture.detectChanges();
      }).not.toThrow();
    });

    it('styles a failed send as an error, not the neutral info callout', () => {
      const fixture = mount();
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('failed' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      const result = element.querySelector('[data-testid="test-mail-result"]') as HTMLElement;
      expect(result.classList).toContain('callout--error');
      expect(result.classList).not.toContain('callout--success');
    });

    it('styles a successful send as success', () => {
      const fixture = mount();
      jest.spyOn(digest, 'sendTest').mockReturnValue(of('sent' as DigestTestMailResult));
      const element = fixture.nativeElement as HTMLElement;

      sendButton(element).click();
      fixture.detectChanges();

      const result = element.querySelector('[data-testid="test-mail-result"]') as HTMLElement;
      expect(result.classList).toContain('callout--success');
      expect(result.classList).not.toContain('callout--error');
    });
  });
});
