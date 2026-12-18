import { Location } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { AuthService, CurrentUser } from '../../core/auth/auth.service';
import { RefreshActions } from './refresh-actions.service';
import { SubscribeRequest } from './subscribe-request.service';

@Component({ template: '', providers: [SubscribeRequest] })
class ReaderStubComponent {
  readonly request = inject(SubscribeRequest);
}

const PAGE_URL = 'https://blog.example/post?id=7&x=a%20b';

describe('SubscribeRequest', () => {
  let discoverFeeds: jest.Mock;
  let navigate: jest.SpyInstance;
  let harness: RouterTestingHarness;
  let user: ReturnType<typeof signal<CurrentUser | null>>;

  const settle = async (): Promise<void> => {
    await harness.fixture.whenStable();
    harness.detectChanges();
    await harness.fixture.whenStable();
  };

  const visit = async (url: string): Promise<void> => {
    await harness.navigateByUrl(url, ReaderStubComponent);
    await settle();
  };

  beforeEach(async () => {
    discoverFeeds = jest.fn();
    user = signal<CurrentUser | null>({ id: 1 } as CurrentUser);
    TestBed.configureTestingModule({
      providers: [
        provideRouter([{ path: '', component: ReaderStubComponent }]),
        { provide: RefreshActions, useValue: { discoverFeeds } },
        { provide: AuthService, useValue: { user } },
      ],
    });
    TestBed.inject(Router).initialNavigation();
    navigate = jest.spyOn(TestBed.inject(Router), 'navigate');
    harness = await RouterTestingHarness.create();
  });

  it('opens discovery for the requested address and drops it from the history', async () => {
    await visit(`/?tag=3&subscribe=${encodeURIComponent(PAGE_URL)}`);

    expect(discoverFeeds).toHaveBeenCalledTimes(1);
    expect(discoverFeeds).toHaveBeenCalledWith(PAGE_URL);
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({
        queryParams: { subscribe: null },
        queryParamsHandling: 'merge',
        replaceUrl: true,
      }),
    );
    expect(TestBed.inject(Location).path()).toBe('?tag=3');
  });

  it('only clears an empty request', async () => {
    await visit('/?subscribe=');

    expect(discoverFeeds).not.toHaveBeenCalled();
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParams: { subscribe: null }, replaceUrl: true }),
    );
  });

  it('does nothing without the parameter', async () => {
    await visit('/?tag=3');

    expect(discoverFeeds).not.toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();
  });

  it('waits for the session to be proven before acting on the address', async () => {
    user.set(null);
    await visit(`/?subscribe=${encodeURIComponent(PAGE_URL)}`);

    expect(discoverFeeds).not.toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();

    user.set({ id: 1 } as CurrentUser);
    await settle();

    expect(discoverFeeds).toHaveBeenCalledWith(PAGE_URL);
    expect(TestBed.inject(Location).path()).toBe('');
  });
});
