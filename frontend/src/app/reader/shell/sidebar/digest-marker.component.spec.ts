import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { DigestMarkerComponent } from './digest-marker.component';

describe('DigestMarkerComponent (#3200)', () => {
  it('is an envelope image with its meaning as title and name, and nothing to focus', () => {
    TestBed.configureTestingModule({
      imports: [DigestMarkerComponent, provideTranslocoTesting()],
    });
    const fixture = TestBed.createComponent(DigestMarkerComponent);
    fixture.detectChanges();
    const marker = fixture.nativeElement as HTMLElement;

    expect(marker.getAttribute('role')).toBe('img');
    expect(marker.textContent?.trim()).toBe('mail');
    expect(marker.getAttribute('title')).toBe('In the digest');
    expect(marker.getAttribute('aria-label')).toBe('In the digest');
    expect(marker.querySelector('button, [tabindex]')).toBeNull();
  });
});
