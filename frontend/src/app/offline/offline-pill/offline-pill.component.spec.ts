import { Dialog } from '@angular/cdk/dialog';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideConnectivityForTest } from '../../../testing/connectivity-testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { OfflineCheckDialogComponent } from './offline-check-dialog.component';
import { OfflinePillComponent } from './offline-pill.component';

describe('OfflinePillComponent', () => {
  const offline = signal(false);
  const open = jest.fn();

  const mount = () => {
    offline.set(false);
    open.mockReset();
    TestBed.configureTestingModule({
      imports: [OfflinePillComponent, provideTranslocoTesting()],
      providers: [...provideConnectivityForTest(offline), { provide: Dialog, useValue: { open } }],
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
    expect(host.querySelector('button.pill .label')?.textContent?.trim()).toBe('Offline');
  });

  it('leads with the cloud-off icon, hidden from assistive technology', () => {
    const fixture = mount();
    offline.set(true);
    fixture.detectChanges();
    const icon = (fixture.nativeElement as HTMLElement).querySelector('button.pill app-icon');
    expect(icon?.textContent?.trim()).toBe('cloud_off');
    expect(icon?.querySelector('[aria-hidden="true"]')).not.toBeNull();
  });

  it('opens the check dialog', () => {
    const fixture = mount();
    offline.set(true);
    fixture.detectChanges();
    (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('.pill')!.click();

    expect(open).toHaveBeenCalledWith(
      OfflineCheckDialogComponent,
      expect.objectContaining({ panelClass: 'app-dialog' }),
    );
  });
});
