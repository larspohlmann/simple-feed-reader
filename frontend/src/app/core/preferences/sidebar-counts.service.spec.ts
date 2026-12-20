import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { SidebarCountsService } from './sidebar-counts.service';
import { provideAccountIdentity } from '../../../testing/account-identity-testing';

describe('SidebarCountsService', () => {
  let userId: WritableSignal<number | null>;

  beforeEach(() => {
    localStorage.clear();
    userId = signal<number | null>(7);
    TestBed.configureTestingModule({ providers: [provideAccountIdentity(userId)] });
  });

  it('shows the counts by default', () => {
    expect(TestBed.inject(SidebarCountsService).visible()).toBe(true);
  });

  it('stores a switched-off choice for this account on this device', () => {
    const service = TestBed.inject(SidebarCountsService);

    service.setVisible(false);

    expect(service.visible()).toBe(false);
    expect(localStorage.getItem('sfr.user.7.sidebarCounts')).toBe('off');
  });

  it('shows them again once switched back on', () => {
    const service = TestBed.inject(SidebarCountsService);

    service.setVisible(false);
    service.setVisible(true);

    expect(service.visible()).toBe(true);
    expect(localStorage.getItem('sfr.user.7.sidebarCounts')).toBe('on');
  });

  it("keeps each account's choice apart", () => {
    const service = TestBed.inject(SidebarCountsService);
    service.setVisible(false);

    userId.set(8);

    expect(service.visible()).toBe(true);

    userId.set(7);

    expect(service.visible()).toBe(false);
  });
});
