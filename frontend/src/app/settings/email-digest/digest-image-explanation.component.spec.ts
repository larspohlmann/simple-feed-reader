import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { DigestImageExplanationComponent } from './digest-image-explanation.component';

describe('DigestImageExplanationComponent', () => {
  it('describes both choices', () => {
    TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] });
    const fixture = TestBed.createComponent(DigestImageExplanationComponent);
    fixture.detectChanges();

    const texts = (selector: string): (string | undefined)[] =>
      Array.from((fixture.nativeElement as HTMLElement).querySelectorAll(selector)).map((element) =>
        element.textContent?.trim(),
      );
    expect(texts('dl > dt')).toEqual(['In the email', 'From the server']);
    expect(texts('dl > dd')).toEqual([
      'Images always show, even offline. The email is larger and opens more slowly.',
      'The email is small and opens faster. Images only show if your mail app can reach this server. If it is only on Tailscale or your home network, they often stay missing, in Gmail always. Some mail apps ask before loading them. After 90 days they disappear from old emails.',
    ]);
  });
});
