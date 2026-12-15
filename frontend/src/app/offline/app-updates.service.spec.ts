import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { SwUpdate, UnrecoverableStateEvent, VersionEvent } from '@angular/service-worker';
import { Subject, firstValueFrom } from 'rxjs';
import { PAGE_RELOAD } from '../core/page-reload';
import {
  AppUpdates,
  FRESH_FRONTEND_TIMEOUT_MS,
  UPDATE_CHECK_INTERVAL_MS,
} from './app-updates.service';
import { ConnectivityService } from './connectivity.service';

describe('AppUpdates', () => {
  let versionUpdates: Subject<VersionEvent>;
  let unrecoverable: Subject<UnrecoverableStateEvent>;
  let activateUpdate: jest.Mock<Promise<boolean>, []>;
  let checkForUpdate: jest.Mock<Promise<boolean>, []>;
  let reloadPage: jest.Mock<void, []>;
  let router: Router;
  let unreachable: WritableSignal<boolean>;

  const versionReady: VersionEvent = {
    type: 'VERSION_READY',
    currentVersion: { hash: 'old' },
    latestVersion: { hash: 'new' },
  };

  function setVisibility(state: DocumentVisibilityState): void {
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state });
    document.dispatchEvent(new Event('visibilitychange'));
  }

  function resume(): void {
    setVisibility('hidden');
    setVisibility('visible');
  }

  function startWith(isEnabled: boolean): void {
    TestBed.configureTestingModule({
      providers: [
        provideRouter([{ path: '**', children: [] }]),
        {
          provide: SwUpdate,
          useValue: { isEnabled, versionUpdates, unrecoverable, activateUpdate, checkForUpdate },
        },
        { provide: PAGE_RELOAD, useValue: reloadPage },
        { provide: ConnectivityService, useValue: { unreachable } },
      ],
    });
    router = TestBed.inject(Router);
    TestBed.inject(AppUpdates).start();
  }

  beforeEach(() => {
    versionUpdates = new Subject<VersionEvent>();
    unrecoverable = new Subject<UnrecoverableStateEvent>();
    activateUpdate = jest.fn(() => Promise.resolve(true));
    checkForUpdate = jest.fn(() => Promise.resolve(false));
    reloadPage = jest.fn();
    unreachable = signal(false);
    setVisibility('visible');
  });

  it('waits while the server is unreachable, then reloads at the next quiet moment', async () => {
    startWith(true);
    await router.navigateByUrl('/?view=kept');
    versionUpdates.next(versionReady);
    unreachable.set(true);
    setVisibility('hidden');
    setVisibility('visible');
    await router.navigateByUrl('/?view=all');
    await Promise.resolve();

    expect(activateUpdate).not.toHaveBeenCalled();
    expect(reloadPage).not.toHaveBeenCalled();

    unreachable.set(false);
    setVisibility('hidden');
    setVisibility('visible');
    await Promise.resolve();

    expect(reloadPage).toHaveBeenCalledTimes(1);
  });

  it('a version ready while an article is open does not reload', async () => {
    startWith(true);
    await router.navigateByUrl('/?view=kept&entry=12');
    versionUpdates.next(versionReady);
    await router.navigateByUrl('/?view=kept&entry=13');
    await Promise.resolve();

    expect(activateUpdate).not.toHaveBeenCalled();
    expect(reloadPage).not.toHaveBeenCalled();
  });

  it('activates and reloads on the next navigation without an article', async () => {
    startWith(true);
    await router.navigateByUrl('/?view=kept&entry=12');
    versionUpdates.next(versionReady);
    await router.navigateByUrl('/?view=kept');
    await Promise.resolve();

    expect(activateUpdate).toHaveBeenCalledTimes(1);
    expect(reloadPage).toHaveBeenCalledTimes(1);
  });

  it('the tab returning from hidden while an article is open does not reload', async () => {
    startWith(true);
    await router.navigateByUrl('/?view=kept&entry=12');
    versionUpdates.next(versionReady);
    setVisibility('hidden');
    setVisibility('visible');
    await Promise.resolve();

    expect(activateUpdate).not.toHaveBeenCalled();
    expect(reloadPage).not.toHaveBeenCalled();
  });

  it('activates and reloads when the tab returns from hidden on a list', async () => {
    startWith(true);
    await router.navigateByUrl('/?view=kept');
    versionUpdates.next(versionReady);
    setVisibility('hidden');
    expect(activateUpdate).not.toHaveBeenCalled();
    setVisibility('visible');
    await Promise.resolve();

    expect(activateUpdate).toHaveBeenCalledTimes(1);
    expect(reloadPage).toHaveBeenCalledTimes(1);
  });

  it('a failed activation waits for the next quiet moment instead of reloading', async () => {
    startWith(true);
    activateUpdate.mockRejectedValueOnce(new Error('activation failed'));
    await router.navigateByUrl('/?view=kept&entry=12');
    versionUpdates.next(versionReady);
    await router.navigateByUrl('/?view=kept');
    await Promise.resolve();
    await Promise.resolve();

    expect(activateUpdate).toHaveBeenCalledTimes(1);
    expect(reloadPage).not.toHaveBeenCalled();

    await router.navigateByUrl('/?view=unread');
    await Promise.resolve();
    await Promise.resolve();

    expect(activateUpdate).toHaveBeenCalledTimes(2);
    expect(reloadPage).toHaveBeenCalledTimes(1);
  });

  it('a navigation before any version is ready reloads nothing', async () => {
    startWith(true);
    await router.navigateByUrl('/?view=kept');
    versionUpdates.next({ type: 'VERSION_DETECTED', version: { hash: 'new' } });
    await router.navigateByUrl('/?view=unread');
    await Promise.resolve();

    expect(activateUpdate).not.toHaveBeenCalled();
    expect(reloadPage).not.toHaveBeenCalled();
  });

  it('reloads at once when the worker is unrecoverable', () => {
    startWith(true);
    unrecoverable.next({ type: 'UNRECOVERABLE_STATE', reason: 'cache gone' });

    expect(reloadPage).toHaveBeenCalledTimes(1);
  });

  it('checks for an update when the app is shown again, not when it is hidden', () => {
    startWith(true);
    setVisibility('hidden');
    expect(checkForUpdate).not.toHaveBeenCalled();

    setVisibility('visible');
    expect(checkForUpdate).toHaveBeenCalledTimes(1);
  });

  it('checks for an update even while an article is open', async () => {
    startWith(true);
    await router.navigateByUrl('/?view=kept&entry=12');
    resume();

    expect(checkForUpdate).toHaveBeenCalledTimes(1);
  });

  it('checks again only once the interval has passed', () => {
    jest.useFakeTimers();
    try {
      startWith(true);
      resume();
      jest.advanceTimersByTime(UPDATE_CHECK_INTERVAL_MS - 1);
      resume();
      expect(checkForUpdate).toHaveBeenCalledTimes(1);

      jest.advanceTimersByTime(1);
      resume();
      expect(checkForUpdate).toHaveBeenCalledTimes(2);
    } finally {
      jest.useRealTimers();
    }
  });

  it('an unreachable server is not asked, and does not use up the interval', () => {
    startWith(true);
    unreachable.set(true);
    resume();
    expect(checkForUpdate).not.toHaveBeenCalled();

    unreachable.set(false);
    resume();
    expect(checkForUpdate).toHaveBeenCalledTimes(1);
  });

  it('keeps checking after a check failed', async () => {
    jest.useFakeTimers();
    try {
      startWith(true);
      checkForUpdate.mockRejectedValueOnce(new Error('offline'));
      resume();
      await jest.advanceTimersByTimeAsync(UPDATE_CHECK_INTERVAL_MS);
      resume();

      expect(checkForUpdate).toHaveBeenCalledTimes(2);
    } finally {
      jest.useRealTimers();
    }
  });

  it('keeps checking after a check that never settled', () => {
    jest.useFakeTimers();
    try {
      startWith(true);
      checkForUpdate.mockReturnValueOnce(new Promise<boolean>(() => undefined));
      resume();
      jest.advanceTimersByTime(UPDATE_CHECK_INTERVAL_MS);
      resume();

      expect(checkForUpdate).toHaveBeenCalledTimes(2);
    } finally {
      jest.useRealTimers();
    }
  });

  describe('reloadOntoFreshFrontend', () => {
    beforeEach(() => jest.useFakeTimers());
    afterEach(() => jest.useRealTimers());

    it('reloads only once the worker holds the new frontend', async () => {
      startWith(true);
      const check = new Subject<boolean>();
      checkForUpdate.mockReturnValueOnce(firstValueFrom(check));
      TestBed.inject(AppUpdates).reloadOntoFreshFrontend();
      await jest.advanceTimersByTimeAsync(FRESH_FRONTEND_TIMEOUT_MS - 1);
      expect(reloadPage).not.toHaveBeenCalled();

      check.next(true);
      await jest.advanceTimersByTimeAsync(0);
      expect(reloadPage).toHaveBeenCalledTimes(1);

      await jest.advanceTimersByTimeAsync(FRESH_FRONTEND_TIMEOUT_MS);
      expect(reloadPage).toHaveBeenCalledTimes(1);
    });

    it('reloads when the check fails', async () => {
      startWith(true);
      checkForUpdate.mockRejectedValueOnce(new Error('check failed'));
      TestBed.inject(AppUpdates).reloadOntoFreshFrontend();
      await jest.advanceTimersByTimeAsync(0);

      expect(reloadPage).toHaveBeenCalledTimes(1);
    });

    it('reloads when the check takes too long', async () => {
      startWith(true);
      checkForUpdate.mockReturnValueOnce(new Promise<boolean>(() => undefined));
      TestBed.inject(AppUpdates).reloadOntoFreshFrontend();
      await jest.advanceTimersByTimeAsync(FRESH_FRONTEND_TIMEOUT_MS);

      expect(reloadPage).toHaveBeenCalledTimes(1);
    });

    it('reloads at once without a service worker', () => {
      startWith(false);
      TestBed.inject(AppUpdates).reloadOntoFreshFrontend();

      expect(checkForUpdate).not.toHaveBeenCalled();
      expect(reloadPage).toHaveBeenCalledTimes(1);
    });
  });

  it('subscribes to nothing when the service worker is disabled', () => {
    startWith(false);
    resume();

    expect(checkForUpdate).not.toHaveBeenCalled();

    expect(versionUpdates.observed).toBe(false);
    expect(unrecoverable.observed).toBe(false);
  });
});
