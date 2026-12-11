import { WritableSignal, signal } from '@angular/core';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { API_BASE_URL } from '../core/api';
import { provideAccountIdentity } from '../../testing/account-identity-testing';
import { ConnectivityService } from './connectivity.service';
import { startConnectivitySettings } from './connectivity-settings';

describe('startConnectivitySettings', () => {
  let userId: WritableSignal<number | null>;

  beforeEach(() => {
    localStorage.clear();
    userId = signal<number | null>(null);
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
        provideAccountIdentity(userId),
      ],
    });
  });

  it('applies the stored mode once the account is known', () => {
    localStorage.setItem('sfr.user.1.offlineMode', 'on');
    TestBed.runInInjectionContext(() => startConnectivitySettings());
    const connectivity = TestBed.inject(ConnectivityService);
    TestBed.flushEffects();
    expect(connectivity.mode()).toBe('automatic');
    expect(connectivity.offline()).toBe(false);

    userId.set(1);
    TestBed.flushEffects();
    expect(connectivity.mode()).toBe('on');
    expect(connectivity.offline()).toBe(true);
  });
});
