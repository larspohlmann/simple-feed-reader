import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { ConnectivityService } from '../connectivity.service';
import { OfflinePillComponent } from './offline-pill.component';

describe('OfflinePillComponent', () => {
  const offline = signal(false);

  const mount = () => {
    offline.set(false);
    TestBed.configureTestingModule({
      imports: [OfflinePillComponent, provideTranslocoTesting()],
      providers: [{ provide: ConnectivityService, useValue: { offline } }],
    });
    const fixture = TestBed.createComponent(OfflinePillComponent);
    fixture.detectChanges();
    return fixture;
  };

  it('shows nothing online', () => {
    const fixture = mount();
    const host = fixture.nativeElement as HTMLElement;
    expect(host.querySelector('.pill')).toBeNull();
    expect(host.textContent?.trim()).toBe('');
  });

  it('says Offline in a status region while offline', () => {
    const fixture = mount();
    offline.set(true);
    fixture.detectChanges();
    const host = fixture.nativeElement as HTMLElement;
    expect(host.getAttribute('role')).toBe('status');
    expect(host.querySelector('.pill')?.textContent?.trim()).toBe('Offline');
  });
});
