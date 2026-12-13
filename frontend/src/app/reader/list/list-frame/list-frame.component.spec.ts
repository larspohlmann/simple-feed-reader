import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { Problem } from '../../../core/problem';
import { installMockResizeObserver, resizeTo } from '../../../../testing/resize-observer-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ConnectivityService } from '../../../offline/connectivity.service';
import { OfflineLibrary } from '../../../offline/library/offline-library.service';
import { OfflineStats } from '../../../offline/library/offline-records';
import { OfflineMode, OfflineSettings } from '../../../offline/offline-settings.service';
import { ListFrameComponent } from './list-frame.component';

const connectivity = {
  offline: signal(false),
  mode: signal<OfflineMode>('automatic'),
  goOffline: jest.fn(),
};

const NOTHING_STORED: OfflineStats = { items: 0, itemsWithImages: 0, imageBytes: 0 };
const library = { stats: signal<OfflineStats>(NOTHING_STORED) };
const settings = { setMode: jest.fn() };

@Component({
  imports: [ListFrameComponent],
  template: `
    <app-list-frame
      [problem]="problem()"
      [collapsed]="collapsed()"
      (retry)="retries = retries + 1"
      (dismiss)="dismissals = dismissals + 1"
    >
      <h2 frameHeader>Title</h2>
      <p class="row">Row</p>
      <span frameTail>Corner</span>
    </app-list-frame>
  `,
})
class FrameHost {
  readonly problem = signal<Problem | null>(null);
  readonly collapsed = signal(false);
  retries = 0;
  dismissals = 0;
}

function mount() {
  installMockResizeObserver();
  connectivity.offline.set(false);
  connectivity.mode.set('automatic');
  connectivity.goOffline.mockReset();
  library.stats.set(NOTHING_STORED);
  settings.setMode.mockReset();
  TestBed.configureTestingModule({
    imports: [provideTranslocoTesting()],
    providers: [
      provideRouter([]),
      { provide: ConnectivityService, useValue: connectivity },
      { provide: OfflineLibrary, useValue: library },
      { provide: OfflineSettings, useValue: settings },
    ],
  });
  const fixture = TestBed.createComponent(FrameHost);
  fixture.detectChanges();
  const element = fixture.nativeElement as HTMLElement;
  return { fixture, element, host: fixture.componentInstance };
}

function problemWith(status: number): Problem {
  return { type: 'about:blank', title: 'Failed', status };
}

function resizeHeaderTo(element: HTMLElement, height: number): void {
  resizeTo(element.querySelector<HTMLElement>('.list-header')!, height);
}

describe('ListFrameComponent', () => {
  it('projects the header into the floating header', () => {
    const { element } = mount();

    expect(
      element.querySelector('.list-frame.lead > app-pane-bar.list-header > h2'),
    ).not.toBeNull();
  });

  it('projects rows between the frames and the tail into the tail frame', () => {
    const { element } = mount();

    expect(element.querySelector('.list-frame.tail > span')?.textContent).toBe('Corner');
    expect(element.querySelector('p.row')!.closest('.list-frame')).toBeNull();
  });

  it('shows the offline message for a status-0 problem', () => {
    const { fixture, element, host } = mount();
    host.problem.set(problemWith(0));
    fixture.detectChanges();

    expect(element.querySelector('app-error-banner')!.textContent).toContain(
      'Could not reach the server',
    );
  });

  it('shows the server message with the status', () => {
    const { fixture, element, host } = mount();
    host.problem.set(problemWith(503));
    fixture.detectChanges();

    expect(element.querySelector('app-error-banner')!.textContent).toContain('503');
  });

  it('emits retry and dismiss from the banner', () => {
    const { fixture, element, host } = mount();
    host.problem.set(problemWith(503));
    fixture.detectChanges();

    element.querySelector<HTMLButtonElement>('app-error-banner .action')!.click();
    element.querySelector<HTMLButtonElement>('app-error-banner .dismiss')!.click();

    expect([host.retries, host.dismissals]).toEqual([1, 1]);
  });

  describe('switching to offline mode by hand (#2830)', () => {
    const switchButton = (element: HTMLElement): HTMLButtonElement | null =>
      element.querySelector<HTMLButtonElement>('app-error-banner .secondary');

    it('offers the switch for a status-0 problem and goes offline on it', () => {
      const { fixture, element, host } = mount();
      host.problem.set(problemWith(0));
      fixture.detectChanges();

      expect(switchButton(element)?.textContent?.trim()).toBe('Switch to offline mode');
      switchButton(element)!.click();
      expect(connectivity.goOffline).toHaveBeenCalledTimes(1);
      expect(settings.setMode).not.toHaveBeenCalled();
    });

    it('opens the Kept list, the one stored on the device (#2880)', () => {
      const { fixture, element, host } = mount();
      const navigate = jest.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      host.problem.set(problemWith(0));
      fixture.detectChanges();

      switchButton(element)!.click();

      expect(navigate).toHaveBeenCalledWith(['/'], {
        queryParams: expect.objectContaining({ view: 'kept', subscription: null }),
        queryParamsHandling: 'merge',
      });
    });

    it('offers no switch for a server problem', () => {
      const { fixture, element, host } = mount();
      host.problem.set(problemWith(502));
      fixture.detectChanges();

      expect(switchButton(element)).toBeNull();
    });

    it('greys out Retry of a server problem once offline', () => {
      const { fixture, element, host } = mount();
      host.problem.set(problemWith(502));
      fixture.detectChanges();
      const retry = element.querySelector<HTMLButtonElement>('app-error-banner .action')!;
      expect(retry.disabled).toBe(false);

      connectivity.offline.set(true);
      fixture.detectChanges();
      expect(retry.disabled).toBe(true);
    });

    it('hides the switch in off mode while nothing is synced to the device', () => {
      const { fixture, element, host } = mount();
      connectivity.mode.set('off');
      host.problem.set(problemWith(0));
      fixture.detectChanges();

      expect(switchButton(element)).toBeNull();
    });

    it('offers the switch in off mode once the device holds synced posts, and turns offline mode on (#2880)', () => {
      const { fixture, element, host } = mount();
      connectivity.mode.set('off');
      library.stats.set({ ...NOTHING_STORED, items: 3 });
      host.problem.set(problemWith(0));
      fixture.detectChanges();

      switchButton(element)!.click();
      expect(settings.setMode).toHaveBeenCalledWith('on');
      expect(connectivity.goOffline).not.toHaveBeenCalled();
    });

    it('drops the connection banner once offline, the badge says it, and shows it back online', () => {
      const { fixture, element, host } = mount();
      host.problem.set(problemWith(0));
      fixture.detectChanges();
      switchButton(element)!.click();
      connectivity.offline.set(true);
      fixture.detectChanges();

      expect(element.querySelector('app-error-banner')).toBeNull();

      connectivity.offline.set(false);
      fixture.detectChanges();
      expect(element.querySelector('app-error-banner .action')?.textContent?.trim()).toBe('Retry');
    });
  });

  it('marks the header collapsed', () => {
    const { fixture, element, host } = mount();
    host.collapsed.set(true);
    fixture.detectChanges();

    expect(element.querySelector('.list-header')!.classList).toContain('collapsed');
  });

  it('publishes the header height only while expanded', () => {
    const { fixture, element, host } = mount();
    const frame = element.querySelector<HTMLElement>('app-list-frame')!;
    resizeHeaderTo(element, 40);
    expect(frame.style.getPropertyValue('--list-bar-h')).toBe('40px');

    host.collapsed.set(true);
    fixture.detectChanges();
    resizeHeaderTo(element, 20);

    expect(frame.style.getPropertyValue('--list-bar-h')).toBe('40px');
  });

  it('publishes the current header height, collapsed too, for what hangs below it (#2917)', () => {
    const { fixture, element, host } = mount();
    const frame = element.querySelector<HTMLElement>('app-list-frame')!;
    resizeHeaderTo(element, 40);
    expect(frame.style.getPropertyValue('--list-bar-current-h')).toBe('40px');

    host.collapsed.set(true);
    fixture.detectChanges();
    resizeHeaderTo(element, 20);

    expect(frame.style.getPropertyValue('--list-bar-current-h')).toBe('20px');
  });
});
