import { TestBed } from '@angular/core/testing';
import { UrlTree, provideRouter } from '@angular/router';
import { firstValueFrom, isObservable, of, throwError } from 'rxjs';
import { adminGuard } from './admin.guard';
import { AuthService, CurrentUser } from './auth.service';
import { SHARING_EVERYTHING } from '../preferences/sharing';

// `locale` is a required field on CurrentUser (Task 9); the guard itself
// doesn't read it — AuthService.loadMe() adopts it in one place now.
const admin: CurrentUser = {
  id: 1,
  email: 'a',
  roles: ['ROLE_ADMIN', 'ROLE_USER'],
  status: 'active',
  createdAt: 'x',
  locale: 'en',
  trialEndsAt: null,
  preferences: {
    scrapeFallbackEnabled: false,
    digest: {
      enabled: false,
      cadence: 'daily',
      sendHour: 8,
      weekday: 1,
      format: 'html',
      imageDelivery: 'embedded',
      imageBaseUrl: null,
      imageBaseUrlDefault: 'https://reader.example.com',
      timezone: 'UTC',
    },
    passkeyOfferAnswered: true,
    magazineStyle: 'boxed',
    sidebarStyle: 'boxed',
    theme: 'graphite',
    handedness: 'right',
    readingWidth: 'standard',
    sharing: SHARING_EVERYTHING,
    trendingEnabled: true,
    confirmMarkRead: true,
    articleLinkMenu: false,
    hideShorts: false,
  },
  ai: {
    ready: false,
    model: null,
    capabilities: null,
    summaries: { available: false, model: null },
  },
  mail: { enabled: true },
  catalog: { hasEntries: true },
  emailVerified: true,
};
const plain: CurrentUser = { ...admin, roles: ['ROLE_USER'] };

function run() {
  return TestBed.runInInjectionContext(() =>
    adminGuard({} as never, { url: '/admin/users' } as never),
  );
}

describe('adminGuard', () => {
  let userSignal: () => CurrentUser | null;
  let ensureUserLoaded: jest.Mock;
  let isAdmin: jest.Mock;

  beforeEach(() => {
    ensureUserLoaded = jest.fn();
    isAdmin = jest.fn();
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        {
          provide: AuthService,
          useValue: {
            user: () => userSignal(),
            ensureUserLoaded: () => ensureUserLoaded(),
            isAdmin: () => isAdmin(),
          },
        },
      ],
    });
  });

  it('allows an already-loaded admin synchronously', () => {
    userSignal = () => admin;
    isAdmin.mockReturnValue(true);
    expect(run()).toBe(true);
  });

  it('redirects an already-loaded non-admin to /', () => {
    userSignal = () => plain;
    isAdmin.mockReturnValue(false);
    const result = run();
    expect(result instanceof UrlTree).toBe(true);
    expect((result as UrlTree).toString()).toBe('/');
  });

  it('loads the user first on a deep link, then allows an admin', async () => {
    userSignal = () => null;
    ensureUserLoaded.mockReturnValue(of(admin));
    isAdmin.mockReturnValue(true);
    const result = run();
    expect(isObservable(result)).toBe(true);
    await expect(firstValueFrom(result as never)).resolves.toBe(true);
  });

  it('redirects to / when the user load fails', async () => {
    userSignal = () => null;
    ensureUserLoaded.mockReturnValue(throwError(() => new Error('401')));
    const result = run();
    const value = await firstValueFrom(result as never);
    expect(value instanceof UrlTree).toBe(true);
  });
});
