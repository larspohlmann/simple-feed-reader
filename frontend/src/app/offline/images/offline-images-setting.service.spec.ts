import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';
import { OfflineImagesSetting } from './offline-images-setting.service';

describe('OfflineImagesSetting', () => {
  let userId: WritableSignal<number | null>;

  beforeEach(() => {
    localStorage.clear();
    userId = signal<number | null>(7);
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({ providers: [provideAccountIdentity(userId)] });
  });

  it('is off by default', () => {
    expect(TestBed.inject(OfflineImagesSetting).enabled()).toBe(false);
  });

  it('stores the choice for this account on this device', () => {
    const setting = TestBed.inject(OfflineImagesSetting);

    setting.setEnabled(true);
    expect(setting.enabled()).toBe(true);
    expect(localStorage.getItem('sfr.user.7.offlineImages')).toBe('on');

    setting.setEnabled(false);
    expect(setting.enabled()).toBe(false);
    expect(localStorage.getItem('sfr.user.7.offlineImages')).toBe('off');
  });

  it('reads anything but on as off', () => {
    localStorage.setItem('sfr.user.7.offlineImages', 'yes');

    expect(TestBed.inject(OfflineImagesSetting).enabled()).toBe(false);
  });
});
