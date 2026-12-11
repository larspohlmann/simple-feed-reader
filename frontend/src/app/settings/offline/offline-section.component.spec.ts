import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { OfflineImagesSetting } from '../../offline/images/offline-images-setting.service';
import { OfflineLibrary } from '../../offline/library/offline-library.service';
import { OfflineStats } from '../../offline/library/offline-records';
import { OfflineSync } from '../../offline/sync/offline-sync.service';
import { ConfirmService } from '../../shared/confirm-dialog/confirm.service';
import { SETTINGS_SECTIONS } from '../settings-sections';
import { OfflineSectionComponent } from './offline-section.component';

const MEGABYTE = 1024 * 1024;

describe('OfflineSectionComponent', () => {
  const stats = signal<OfflineStats>({
    items: 12,
    itemsWithImages: 5,
    imageBytes: 3.26 * MEGABYTE,
  });
  const enabled = signal(false);
  const running = signal(false);
  const setEnabled = jest.fn();
  const wipe = jest.fn(() => Promise.resolve());
  const requestPass = jest.fn();
  let confirmThen: jest.Mock;

  function mount() {
    TestBed.resetTestingModule();
    confirmThen = jest.fn();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: OfflineImagesSetting, useValue: { enabled, setEnabled } },
        { provide: OfflineLibrary, useValue: { stats, wipe } },
        { provide: OfflineSync, useValue: { running, requestPass } },
        { provide: ConfirmService, useValue: { confirmThen } },
      ],
    });
    const fixture = TestBed.createComponent(OfflineSectionComponent);
    fixture.detectChanges();
    return fixture;
  }

  beforeEach(() => {
    jest.clearAllMocks();
    stats.set({ items: 12, itemsWithImages: 5, imageBytes: 3.26 * MEGABYTE });
    enabled.set(false);
    running.set(false);
  });

  it('shows the stored counts and the used image space against the cap', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('.status')?.textContent?.trim()).toBe(
      '12 articles · 5 with images · 3.3 MB of 300 MB',
    );
  });

  it('uses the singular for one article', () => {
    stats.set({ items: 1, itemsWithImages: 0, imageBytes: 0 });
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('.status')?.textContent?.trim()).toBe(
      '1 article · 0 with images · 0.0 MB of 300 MB',
    );
  });

  it('rounds used space to whole megabytes from ten up', () => {
    stats.set({ items: 1, itemsWithImages: 1, imageBytes: 41.6 * MEGABYTE });
    const element = mount().nativeElement as HTMLElement;
    expect(element.querySelector('.status')?.textContent).toContain('42 MB of 300 MB');
  });

  it('shows the downloading line only while a pass runs', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.downloading')).toBeNull();
    running.set(true);
    fixture.detectChanges();
    expect(element.querySelector('.downloading')?.textContent?.trim()).toBe('Downloading…');
  });

  it('turns image downloads on and asks for a pass at once', () => {
    const element = mount().nativeElement as HTMLElement;
    element.querySelector<HTMLInputElement>('#offline-images-toggle')!.click();
    expect(setEnabled).toHaveBeenCalledWith(true);
    expect(requestPass).toHaveBeenCalledTimes(1);
  });

  it('turns image downloads off without asking for a pass', () => {
    enabled.set(true);
    const element = mount().nativeElement as HTMLElement;
    element.querySelector<HTMLInputElement>('#offline-images-toggle')!.click();
    expect(setEnabled).toHaveBeenCalledWith(false);
    expect(requestPass).not.toHaveBeenCalled();
  });

  it('asks before deleting and then wipes and requests a pass', async () => {
    const element = mount().nativeElement as HTMLElement;
    element.querySelector<HTMLButtonElement>('.delete button')!.click();
    expect(wipe).not.toHaveBeenCalled();
    const [data, action] = confirmThen.mock.calls[0];
    expect(data).toMatchObject({ confirmLabel: 'Delete offline copies', danger: true });
    action();
    await new Promise((resolve) => setTimeout(resolve));
    expect(wipe).toHaveBeenCalledTimes(1);
    expect(requestPass).toHaveBeenCalledTimes(1);
    expect(wipe.mock.invocationCallOrder[0]).toBeLessThan(requestPass.mock.invocationCallOrder[0]);
  });

  it('is listed in the settings sections after preferences', () => {
    const paths = SETTINGS_SECTIONS.map((section) => section.path);
    expect(paths[paths.indexOf('preferences') + 1]).toBe('offline');
  });
});
