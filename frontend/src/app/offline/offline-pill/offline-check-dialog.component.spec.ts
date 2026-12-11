import { DialogRef } from '@angular/cdk/dialog';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { ConnectivityService } from '../connectivity.service';
import { OfflineMode, OfflineSettings } from '../offline-settings.service';
import { OfflineCheckDialogComponent } from './offline-check-dialog.component';

describe('OfflineCheckDialogComponent', () => {
  const close = jest.fn();
  const mode = signal<OfflineMode>('automatic');
  const checkNow = jest.fn();
  const goOnline = jest.fn();
  const setMode = jest.fn();

  const render = async (reachable: boolean) => {
    checkNow.mockResolvedValue(reachable);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: DialogRef, useValue: { close } },
        { provide: ConnectivityService, useValue: { mode, checkNow, goOnline } },
        { provide: OfflineSettings, useValue: { setMode } },
      ],
    });
    const fixture = TestBed.createComponent(OfflineCheckDialogComponent);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  };

  const button = (element: HTMLElement, label: string): HTMLButtonElement =>
    Array.from(element.querySelectorAll('button')).find((candidate) =>
      candidate.textContent?.includes(label),
    )!;

  beforeEach(() => {
    mode.set('automatic');
    [close, checkNow, goOnline, setMode].forEach((mock) => mock.mockReset());
  });

  it('shows go online when the server answers', async () => {
    const element = await render(true);

    expect(element.textContent).toContain('The server answers again.');
    expect(button(element, 'Go online')).toBeTruthy();
    button(element, 'Go online').click();
    expect(goOnline).toHaveBeenCalledTimes(1);
    expect(setMode).not.toHaveBeenCalled();
    expect(close).toHaveBeenCalled();
  });

  it('offers check again when it does not', async () => {
    const element = await render(false);

    expect(element.textContent).toContain("The server still can't be reached.");
    expect(button(element, 'Go online')).toBeUndefined();
    checkNow.mockResolvedValue(true);
    button(element, 'Check again').click();
    expect(checkNow).toHaveBeenCalledTimes(2);
  });

  it('switches the mode to automatic when going online in on mode', async () => {
    mode.set('on');
    const element = await render(true);
    button(element, 'Go online').click();

    expect(setMode).toHaveBeenCalledWith('automatic');
    expect(setMode.mock.invocationCallOrder[0]).toBeLessThan(goOnline.mock.invocationCallOrder[0]);
  });

  it('keeps offline mode on close', async () => {
    const element = await render(true);
    button(element, 'Close').click();

    expect(close).toHaveBeenCalled();
    expect(goOnline).not.toHaveBeenCalled();
    expect(setMode).not.toHaveBeenCalled();
  });
});
