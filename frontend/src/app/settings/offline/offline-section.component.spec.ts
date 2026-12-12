import { computed, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { OfflineImagesSetting } from '../../offline/images/offline-images-setting.service';
import { OfflineLibrary } from '../../offline/library/offline-library.service';
import { OfflineStats } from '../../offline/library/offline-records';
import { OfflineAfterChoice } from '../../offline/offline-after';
import {
  ImageCapChoice,
  OfflineMode,
  OfflineSettings,
} from '../../offline/offline-settings.service';
import { ConnectivityService } from '../../offline/connectivity.service';
import { OfflineSync } from '../../offline/sync/offline-sync.service';
import { SyncProgress, SyncProgressView } from '../../offline/sync/sync-progress.service';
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
  const setEnabled = jest.fn();
  const wipe = jest.fn(() => Promise.resolve());
  const ensureOpen = jest.fn(() => Promise.resolve());
  const requestPass = jest.fn();
  const syncNowCall = jest.fn();
  const shrinkImagesTo = jest.fn(() => Promise.resolve());
  const running = signal(false);
  const lastSyncAt = signal<number | null>(null);
  const progressView = signal<SyncProgressView | null>(null);
  const unreachable = signal(false);
  const mode = signal<OfflineMode>('automatic');
  const imageCap = signal<ImageCapChoice>('100');
  const offlineAfter = signal<OfflineAfterChoice>('60');
  const compressImages = signal(true);
  const offlineSettings = {
    compressImages,
    setCompressImages: jest.fn((next: boolean) => compressImages.set(next)),
    mode,
    imageCap,
    imageCapBytes: computed(() => Number(imageCap()) * MEGABYTE),
    offlineAfter,
    setMode: jest.fn((next: OfflineMode) => mode.set(next)),
    setImageCap: jest.fn((next: ImageCapChoice) => imageCap.set(next)),
    setOfflineAfter: jest.fn((next: OfflineAfterChoice) => offlineAfter.set(next)),
  };
  let confirmThen: jest.Mock;

  function mount() {
    TestBed.resetTestingModule();
    confirmThen = jest.fn();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: OfflineImagesSetting, useValue: { enabled, setEnabled } },
        { provide: OfflineLibrary, useValue: { stats, wipe, ensureOpen } },
        {
          provide: OfflineSync,
          useValue: { requestPass, syncNow: syncNowCall, shrinkImagesTo, running, lastSyncAt },
        },
        { provide: SyncProgress, useValue: { view: progressView } },
        { provide: OfflineSettings, useValue: offlineSettings },
        {
          provide: ConnectivityService,
          useValue: { unreachable: computed(() => mode() === 'on' || unreachable()) },
        },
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
    lastSyncAt.set(null);
    progressView.set(null);
    unreachable.set(false);
    mode.set('automatic');
    imageCap.set('100');
    offlineAfter.set('60');
    setSecureContext(true);
  });

  function setSecureContext(secure: boolean): void {
    Object.defineProperty(window, 'isSecureContext', { value: secure, configurable: true });
  }

  function option(element: HTMLElement, group: string, label: string): HTMLButtonElement {
    const buttons = element.querySelectorAll<HTMLButtonElement>(`.${group} button`);
    const match = Array.from(buttons).find((button) => button.textContent?.trim() === label);
    if (!match) throw new Error(`No option ${label} in ${group}`);
    return match;
  }

  function syncNow(element: HTMLElement): HTMLButtonElement {
    return element.querySelector<HTMLButtonElement>('.sync-now button')!;
  }

  function imagesToggle(element: HTMLElement): HTMLInputElement {
    return element.querySelector<HTMLInputElement>('#offline-images-toggle')!;
  }

  it('heads the controls group with the section title, the explanation untitled below it', () => {
    const element = mount().nativeElement as HTMLElement;
    const [controls, explanation] = Array.from(element.querySelectorAll('app-settings-group'));
    expect(controls.querySelector('.g-title')?.textContent?.trim()).toBe('Offline reading');
    expect(
      controls.querySelector('.panel')?.firstElementChild?.querySelector('.mode-choice'),
    ).not.toBeNull();
    expect(controls.querySelector('app-offline-explanation')).toBeNull();
    expect(explanation.querySelector('.g-head')).toBeNull();
    expect(explanation.querySelector('.panel app-offline-explanation')).not.toBeNull();
    expect(explanation.querySelector('app-settings-row')).toBeNull();
  });

  it('asks the library to open, so a direct load shows the stored counts', () => {
    mount();
    expect(ensureOpen).toHaveBeenCalledTimes(1);
  });

  it('stacks the mode, image cache and offline-after rows on narrow screens', () => {
    const element = mount().nativeElement as HTMLElement;
    const stackable = Array.from(element.querySelectorAll('app-settings-row'))
      .filter((row) => row.querySelector('.mode-choice, .cap-choice, .after-choice'))
      .map((row) => row.querySelector('.row')?.classList.contains('stackable'));
    expect(stackable).toEqual([true, true, true]);
  });

  it('marks the section experimental', () => {
    const element = mount().nativeElement as HTMLElement;
    const badge = element.querySelector('.g-title-line [data-testid="offline-experimental"]');
    expect(badge?.textContent?.trim()).toBe('Experimental');
  });

  it('switches the mode', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    expect(option(element, 'mode-choice', 'Automatic').getAttribute('aria-pressed')).toBe('true');

    option(element, 'mode-choice', 'On').click();
    fixture.detectChanges();

    expect(offlineSettings.setMode).toHaveBeenCalledWith('on');
    expect(option(element, 'mode-choice', 'On').getAttribute('aria-pressed')).toBe('true');
  });

  it('enables every control in automatic', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(imagesToggle(element).disabled).toBe(false);
    expect(option(element, 'cap-choice', '100').disabled).toBe(false);
    expect(option(element, 'after-choice', '15 s').disabled).toBe(false);
    expect(syncNow(element).disabled).toBe(false);
    expect(element.querySelector('#offline-unused')).toBeNull();
  });

  it('enables Sync now and the storing controls in off, and greys only offline-after out', () => {
    mode.set('off');
    const element = mount().nativeElement as HTMLElement;
    expect(imagesToggle(element).disabled).toBe(false);
    expect(imagesToggle(element).hasAttribute('aria-describedby')).toBe(false);
    expect(option(element, 'cap-choice', '100').disabled).toBe(false);
    expect(option(element, 'cap-choice', '300').disabled).toBe(false);
    expect(option(element, 'after-choice', '5 min').disabled).toBe(true);
    expect(
      element.querySelector('.cap-choice [role="group"]')?.getAttribute('aria-describedby'),
    ).toBeNull();
    expect(
      element.querySelector('.after-choice [role="group"]')?.getAttribute('aria-describedby'),
    ).toBe('offline-unused');
    expect(syncNow(element).disabled).toBe(false);
    expect(syncNow(element).hasAttribute('aria-describedby')).toBe(false);
    expect(element.querySelector<HTMLButtonElement>('.delete button')!.disabled).toBe(false);
  });

  it('clicking Sync now in off syncs by hand', () => {
    mode.set('off');
    const element = mount().nativeElement as HTMLElement;
    syncNow(element).click();
    expect(syncNowCall).toHaveBeenCalledTimes(1);
    expect(requestPass).not.toHaveBeenCalled();
  });

  it('greys the storing controls, offline-after and Sync now out in on', () => {
    mode.set('on');
    const element = mount().nativeElement as HTMLElement;
    expect(imagesToggle(element).disabled).toBe(true);
    expect(imagesToggle(element).getAttribute('aria-describedby')).toBe('offline-unused');
    expect(option(element, 'cap-choice', '100').disabled).toBe(true);
    expect(option(element, 'after-choice', '15 s').disabled).toBe(true);
    expect(
      element.querySelector('.cap-choice [role="group"]')?.getAttribute('aria-describedby'),
    ).toBe('offline-unused');
    expect(
      element.querySelector('.after-choice [role="group"]')?.getAttribute('aria-describedby'),
    ).toBe('offline-unused');
    expect(syncNow(element).disabled).toBe(true);
    expect(syncNow(element).getAttribute('aria-describedby')).toBe('offline-unused');
  });

  it('shows the new off explanation', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(element.textContent).toContain(
      'The app never switches to offline mode and syncs only when you tap Sync now. What is already saved stays until you delete it.',
    );
  });

  it('says once, under the mode, why greyed-out settings are unused', () => {
    mode.set('off');
    const element = mount().nativeElement as HTMLElement;
    const note = element.querySelector('#offline-unused');
    expect(note?.textContent?.trim()).toBe("Greyed-out settings aren't used in this mode.");
    expect(note?.previousElementSibling?.querySelector('.mode-choice')).not.toBeNull();
    const mentions = (element.textContent ?? '').split("aren't used in this mode").length - 1;
    expect(mentions).toBe(1);
  });

  it('sets the threshold', () => {
    const element = mount().nativeElement as HTMLElement;
    option(element, 'after-choice', '15 s').click();
    expect(offlineSettings.setOfflineAfter).toHaveBeenCalledWith('15');
  });

  it('shrinks images when a smaller cap is picked', () => {
    const element = mount().nativeElement as HTMLElement;
    option(element, 'cap-choice', '50').click();
    expect(offlineSettings.setImageCap).toHaveBeenCalledWith('50');
    expect(shrinkImagesTo).toHaveBeenCalledWith(50 * MEGABYTE);
  });

  it('offers None and the smaller sizes', () => {
    const element = mount().nativeElement as HTMLElement;
    const labels = Array.from(element.querySelectorAll('.cap-choice button')).map((button) =>
      button.textContent?.trim(),
    );
    expect(labels).toEqual(['None', '10', '25', '50', '100', '300']);
  });

  it('shows an empty meter with None', () => {
    imageCap.set('0');
    stats.set({ items: 1, itemsWithImages: 0, imageBytes: 0 });
    const element = mount().nativeElement as HTMLElement;
    expect(meterFill(element).style.width).toBe('0%');
    expect(meterFill(element).style.width).not.toContain('NaN');
  });

  it('lowering to None removes the stored images', () => {
    const element = mount().nativeElement as HTMLElement;
    option(element, 'cap-choice', 'None').click();
    expect(offlineSettings.setImageCap).toHaveBeenCalledWith('0');
    expect(shrinkImagesTo).toHaveBeenCalledWith(0);
  });

  it('does not shrink images when a larger cap is picked', () => {
    const element = mount().nativeElement as HTMLElement;
    option(element, 'cap-choice', '300').click();
    expect(offlineSettings.setImageCap).toHaveBeenCalledWith('300');
    expect(shrinkImagesTo).not.toHaveBeenCalled();
  });

  it('sync now syncs by hand and is disabled while one runs', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    syncNow(element).click();
    expect(syncNowCall).toHaveBeenCalledTimes(1);

    running.set(true);
    fixture.detectChanges();
    expect(syncNow(element).disabled).toBe(true);
  });

  it('disables sync now while the server is unreachable', () => {
    unreachable.set(true);
    const element = mount().nativeElement as HTMLElement;
    expect(syncNow(element).disabled).toBe(true);
  });

  describe('progress tile', () => {
    const FOREGROUND = 'keep the app open, syncing pauses in the background';

    function mountRunning(view: Partial<SyncProgressView>) {
      running.set(true);
      progressView.set({
        phase: 'articles',
        done: 30,
        total: 122,
        remainingMs: 120_000,
        waitingUntil: null,
        ...view,
      });
      return mount();
    }

    function tile(fixture: { nativeElement: unknown }): HTMLElement | null {
      return (fixture.nativeElement as HTMLElement).querySelector('.progress-tile');
    }

    function label(fixture: { nativeElement: unknown }): string {
      const text = tile(fixture)?.querySelector('.tile-label')?.textContent ?? '';
      return text.replace(/\s+/g, ' ').trim();
    }

    it('shows the progress tile while a pass runs', () => {
      const fixture = mountRunning({});
      const text = tile(fixture)?.textContent ?? '';
      expect(text).toContain('30 of 122');
      expect(text).toContain('articles');
      expect(label(fixture)).toBe(`About 2 min left \u00b7 ${FOREGROUND}`);
      const fill = tile(fixture)?.querySelector<HTMLElement>('.meter-fill');
      expect(parseFloat(fill?.style.width ?? '')).toBeCloseTo(24.59, 1);
    });

    it('is the first tile', () => {
      const fixture = mountRunning({});
      expect(
        (fixture.nativeElement as HTMLElement).querySelector('.tiles')?.firstElementChild,
      ).toBe(tile(fixture));
    });

    it('uses the singular unit for one', () => {
      expect(tile(mountRunning({ phase: 'images', done: 0, total: 1 }))?.textContent).toContain(
        '0 of 1 image',
      );
    });

    it('leaves the time out before there is an estimate', () => {
      expect(label(mountRunning({ remainingMs: null }))).toBe(FOREGROUND);
    });

    it('says under a minute', () => {
      expect(label(mountRunning({ remainingMs: 45_000 }))).toBe(
        `Under 1 min left \u00b7 ${FOREGROUND}`,
      );
    });

    it('shows a wait', () => {
      expect(label(mountRunning({ waitingUntil: Date.now() + 90_000 }))).toBe(
        `Waiting, continues in 2 min \u00b7 ${FOREGROUND}`,
      );
    });

    describe('while waiting', () => {
      beforeEach(() => jest.useFakeTimers());

      afterEach(() => jest.useRealTimers());

      it('counts the wait down as the progress republishes it', () => {
        const fixture = mountRunning({ waitingUntil: Date.now() + 150_000 });
        expect(label(fixture)).toBe(`Waiting, continues in 3 min \u00b7 ${FOREGROUND}`);

        jest.advanceTimersByTime(60_000);
        progressView.update((view) => (view === null ? null : { ...view }));
        fixture.detectChanges();

        expect(label(fixture)).toBe(`Waiting, continues in 2 min \u00b7 ${FOREGROUND}`);
      });

      it('runs no timer of its own', () => {
        const setInterval = jest.spyOn(globalThis, 'setInterval');

        mountRunning({ waitingUntil: Date.now() + 150_000 });

        expect(setInterval).not.toHaveBeenCalled();
      });
    });

    it('hides the tile without a running pass', () => {
      progressView.set({
        phase: 'texts',
        done: 1,
        total: 2,
        remainingMs: null,
        waitingUntil: null,
      });
      expect(tile(mount())).toBeNull();
    });

    it('hides the tile without a view', () => {
      running.set(true);
      expect(tile(mount())).toBeNull();
    });

    it('shows the last sync in the row while idle', () => {
      const element = mount().nativeElement as HTMLElement;
      expect(element.querySelector('.device .row-desc')?.textContent?.trim()).toBe(
        'Not synced yet',
      );
    });

    it('reads Syncing now\u2026 in the row while a pass runs', () => {
      const element = mountRunning({}).nativeElement as HTMLElement;
      expect(element.querySelector('.device .row-desc')?.textContent?.trim()).toBe(
        'Syncing now\u2026',
      );
    });

    it('no longer shows a downloading hint', () => {
      const element = mountRunning({ phase: 'images' }).nativeElement as HTMLElement;
      expect(element.querySelector('.downloading')).toBeNull();
    });
  });

  it('shows the insecure warning only without a secure context', () => {
    expect((mount().nativeElement as HTMLElement).querySelector('app-warning-box')).toBeNull();

    setSecureContext(false);
    const warning = (mount().nativeElement as HTMLElement).querySelector('app-warning-box');
    expect(warning?.textContent).toContain(
      "This connection isn't secure, so offline reading won't work on this device.",
    );
    const link = warning?.querySelector('a');
    expect(link?.getAttribute('href')).toBe('https://tailscale.com/kb/1153/enabling-https');
    expect(link?.getAttribute('target')).toBe('_blank');
    expect(link?.getAttribute('rel')).toBe('noopener noreferrer');
  });

  it('shows the last sync time', () => {
    const fixture = mount();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.device .row-desc')?.textContent?.trim()).toBe('Not synced yet');

    const time = new Date(2026, 11, 11, 9, 5).getTime();
    lastSyncAt.set(time);
    fixture.detectChanges();
    const expected = new Intl.DateTimeFormat('en', {
      dateStyle: 'long',
      timeStyle: 'short',
    }).format(time);
    expect(element.querySelector('.device .row-desc')?.textContent?.trim()).toBe(
      `Last sync: ${expected}`,
    );
  });

  describe('quota', () => {
    afterEach(() => {
      Reflect.deleteProperty(navigator, 'storage');
    });

    function reportQuota(estimate: StorageEstimate): void {
      Object.defineProperty(navigator, 'storage', {
        value: { estimate: () => Promise.resolve(estimate) },
        configurable: true,
      });
    }

    async function settle(fixture: ReturnType<typeof mount>): Promise<HTMLElement> {
      await fixture.whenStable();
      fixture.detectChanges();
      return fixture.nativeElement as HTMLElement;
    }

    it('shows the quota when the browser reports one', async () => {
      reportQuota({ quota: 2048 * MEGABYTE, usage: 0 });
      const element = await settle(mount());
      expect(element.querySelector('.device .tiles ~ .hint.quota')?.textContent?.trim()).toBe(
        'The browser allows this site up to 2 GB.',
      );
    });

    it('shows a fraction of a gigabyte with one decimal', async () => {
      reportQuota({ quota: 1536 * MEGABYTE });
      const element = await settle(mount());
      expect(element.querySelector('.quota')?.textContent?.trim()).toBe(
        'The browser allows this site up to 1.5 GB.',
      );
    });

    it('shows a quota under a gigabyte in megabytes', async () => {
      reportQuota({ quota: 500 * MEGABYTE });
      const element = await settle(mount());
      expect(element.querySelector('.quota')?.textContent?.trim()).toBe(
        'The browser allows this site up to 500 MB.',
      );
    });

    it('shows no quota line without one', async () => {
      reportQuota({ usage: 10 });
      expect((await settle(mount())).querySelector('.quota')).toBeNull();
    });

    it('shows no quota line when the storage API has no estimate', async () => {
      Object.defineProperty(navigator, 'storage', { value: {}, configurable: true });
      expect((await settle(mount())).querySelector('.quota')).toBeNull();
    });

    it('shows no quota line without the storage API', async () => {
      expect((await settle(mount())).querySelector('.quota')).toBeNull();
    });
  });

  function tiles(element: HTMLElement): { value: string; label: string }[] {
    return Array.from(element.querySelectorAll('.device .tile')).map((tile) => ({
      value: (tile.querySelector('.tile-value')?.textContent ?? '').replace(/\s+/g, ' ').trim(),
      label: tile.querySelector('.tile-label')?.textContent?.trim() ?? '',
    }));
  }

  function meterFill(element: HTMLElement): HTMLElement {
    return element.querySelector<HTMLElement>('.device .meter-fill')!;
  }

  it('heads the device block like a settings row, with Sync now as its control', () => {
    const element = mount().nativeElement as HTMLElement;
    const row = element.querySelector('.device app-settings-row')!;
    expect(row.querySelector('.row-title')?.textContent?.trim()).toBe('On this device');
    expect(row.querySelector('.row-control .sync-now')).not.toBeNull();
    const rows = Array.from(element.querySelectorAll('app-settings-row'));
    const device = element.querySelector('.device')!;
    const afterRow = rows.find((candidate) => candidate.querySelector('.after-choice'))!;
    expect(
      afterRow.compareDocumentPosition(device) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
    expect(
      device.compareDocumentPosition(element.querySelector('.delete')!) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
  });

  it('shows the stored counts and the used image space against the cap as tiles', () => {
    const element = mount().nativeElement as HTMLElement;
    expect(tiles(element)).toEqual([
      { value: '12', label: 'articles' },
      { value: '5', label: 'with images' },
      { value: '3.3 MB of 100 MB', label: 'Image space' },
    ]);
  });

  it('uses the singular labels for one', () => {
    stats.set({ items: 1, itemsWithImages: 1, imageBytes: 0 });
    const element = mount().nativeElement as HTMLElement;
    expect(tiles(element).map((tile) => tile.label)).toEqual([
      'article',
      'with image',
      'Image space',
    ]);
    expect(tiles(element)[2].value).toBe('0 MB of 100 MB');
  });

  it('rounds used space to whole megabytes from ten up', () => {
    stats.set({ items: 1, itemsWithImages: 1, imageBytes: 41.6 * MEGABYTE });
    const element = mount().nativeElement as HTMLElement;
    expect(tiles(element)[2].value).toBe('42 MB of 100 MB');
  });

  it('fills the image meter toward the cap, hidden from assistive technology', () => {
    stats.set({ items: 1, itemsWithImages: 1, imageBytes: 75 * MEGABYTE });
    const element = mount().nativeElement as HTMLElement;
    expect(meterFill(element).style.width).toBe('75%');
    expect(element.querySelector('.device .meter')?.getAttribute('aria-hidden')).toBe('true');
  });

  it('clamps the image meter at a full bar', () => {
    stats.set({ items: 1, itemsWithImages: 1, imageBytes: 450 * MEGABYTE });
    const element = mount().nativeElement as HTMLElement;
    expect(meterFill(element).style.width).toBe('100%');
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

  describe('compress images', () => {
    function compressToggle(element: HTMLElement): HTMLInputElement {
      return element.querySelector<HTMLInputElement>('#offline-compress-toggle')!;
    }

    beforeEach(() => compressImages.set(true));

    it('shows the compress toggle on by default', () => {
      const element = mount().nativeElement as HTMLElement;
      expect(compressToggle(element).checked).toBe(true);
      expect(element.textContent).toContain('Compress images');
    });

    it('switches compression off and on', () => {
      const element = mount().nativeElement as HTMLElement;
      compressToggle(element).click();
      expect(offlineSettings.setCompressImages).toHaveBeenLastCalledWith(false);
      compressToggle(element).click();
      expect(offlineSettings.setCompressImages).toHaveBeenLastCalledWith(true);
    });

    it('greys the toggle out in On mode', () => {
      mode.set('on');
      const element = mount().nativeElement as HTMLElement;
      expect(compressToggle(element).disabled).toBe(true);
      expect(compressToggle(element).getAttribute('aria-describedby')).toBe('offline-unused');
    });

    it('sits right after the images row', () => {
      const element = mount().nativeElement as HTMLElement;
      const images = imagesToggle(element).closest('app-settings-row')!;
      expect(images.nextElementSibling).toBe(compressToggle(element).closest('app-settings-row'));
    });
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
