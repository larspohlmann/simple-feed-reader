import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { IMAGE_CAP_CHOICES, OfflineSettings } from './offline-settings.service';
import { provideAccountIdentity } from '../../testing/account-identity-testing';

describe('OfflineSettings', () => {
  let userId: WritableSignal<number | null>;

  beforeEach(() => {
    localStorage.clear();
    userId = signal<number | null>(1);
    TestBed.configureTestingModule({ providers: [provideAccountIdentity(userId)] });
  });

  it('defaults to off', () => {
    expect(TestBed.inject(OfflineSettings).mode()).toBe('off');
  });

  it('keeps a stored automatic', () => {
    localStorage.setItem('sfr.user.1.offlineMode', 'automatic');
    expect(TestBed.inject(OfflineSettings).mode()).toBe('automatic');
  });

  it('defaults to 100 MB and one minute', () => {
    const settings = TestBed.inject(OfflineSettings);
    expect(settings.imageCap()).toBe('100');
    expect(settings.imageCapBytes()).toBe(100 * 1024 * 1024);
    expect(settings.offlineAfter()).toBe('60');
    expect(settings.offlineAfterMs()).toBe(60_000);
  });

  it('reads defaults for unknown values', () => {
    localStorage.setItem('sfr.user.1.offlineImageCap', 'lots');
    localStorage.setItem('sfr.user.1.offlineMode', 'sometimes');
    localStorage.setItem('sfr.user.1.offlineAfter', 'soon');
    const settings = TestBed.inject(OfflineSettings);
    expect(settings.mode()).toBe('off');
    expect(settings.imageCap()).toBe('100');
    expect(settings.offlineAfter()).toBe('60');
  });

  it('reads a stored 1000, a choice that no longer exists, as 100 MB', () => {
    localStorage.setItem('sfr.user.1.offlineImageCap', '1000');
    const settings = TestBed.inject(OfflineSettings);
    expect(settings.imageCap()).toBe('100');
  });

  it('stores and reads every cache size', () => {
    const settings = TestBed.inject(OfflineSettings);
    for (const choice of IMAGE_CAP_CHOICES) {
      settings.setImageCap(choice);
      expect(settings.imageCap()).toBe(choice);
      expect(settings.imageCapBytes()).toBe(Number(choice) * 1024 * 1024);
    }
    settings.setImageCap('0');
    expect(settings.imageCapBytes()).toBe(0);
    settings.setImageCap('10');
    expect(settings.imageCapBytes()).toBe(10 * 1024 * 1024);
  });

  it('writes and reads back each setting', () => {
    const settings = TestBed.inject(OfflineSettings);
    settings.setMode('on');
    settings.setImageCap('50');
    settings.setOfflineAfter('15');
    expect(settings.mode()).toBe('on');
    expect(settings.imageCap()).toBe('50');
    expect(settings.imageCapBytes()).toBe(50 * 1024 * 1024);
    expect(settings.offlineAfter()).toBe('15');
    expect(settings.offlineAfterMs()).toBe(15_000);
    expect(localStorage.getItem('sfr.user.1.offlineMode')).toBe('on');
  });

  it('compresses by default', () => {
    const settings = TestBed.inject(OfflineSettings);
    expect(settings.compressImages()).toBe(true);
  });

  it('stores off and on', () => {
    const settings = TestBed.inject(OfflineSettings);
    settings.setCompressImages(false);
    expect(settings.compressImages()).toBe(false);
    expect(localStorage.getItem('sfr.user.1.offlineImageCompression')).toBe('off');
    settings.setCompressImages(true);
    expect(settings.compressImages()).toBe(true);
    expect(localStorage.getItem('sfr.user.1.offlineImageCompression')).toBe('on');
  });
});
