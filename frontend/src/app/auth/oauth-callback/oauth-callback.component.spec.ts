import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ActivatedRoute, Router, provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { jwtWith } from '../../../testing/jwt-testing';
import { ReaderLocationService } from '../../core/auth/reader-location.service';
import { TokenStore } from '../../core/auth/token.store';
import { OAuthCallbackComponent } from './oauth-callback.component';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';

const EXCHANGE = 'https://api.test/api/auth/oauth/exchange';

function setup(params: Record<string, string | null>) {
  TestBed.configureTestingModule({
    imports: [OAuthCallbackComponent, provideTranslocoTesting()],
    providers: [
      provideHttpClient(),
      provideHttpClientTesting(),
      // A real Router, not a { navigate } stub: the blocked/error branches
      // embed <a routerLink="/login">, so rendering them needs a configured
      // router. navigate is spied rather than stubbed away.
      provideRouter([]),
      { provide: API_BASE_URL, useValue: 'https://api.test' },
      {
        provide: ActivatedRoute,
        useValue: { queryParamMap: of({ get: (key: string) => params[key] ?? null }) },
      },
    ],
  });
  localStorage.clear();
  sessionStorage.clear();
  const navigateByUrl = jest.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
  const fixture = TestBed.createComponent(OAuthCallbackComponent);
  // detectChanges runs ngOnInit and renders, so the specs below assert the
  // strings on screen rather than only the signals behind them.
  fixture.detectChanges();
  const text = (): string => (fixture.nativeElement as HTMLElement).textContent ?? '';
  return { fixture, text, controller: TestBed.inject(HttpTestingController), navigateByUrl };
}

/** Blocks the exchange the way the API does for an account that may not sign in. */
function blockWith(accountStatus: string) {
  const { fixture, text, controller } = setup({ code: 'one-time' });
  controller.expectOne(EXCHANGE).flush(
    {
      type: 'account_not_active',
      title: 'Account not active',
      status: 403,
      detail: 'An administrator has not approved this account yet.',
      accountStatus,
    },
    { status: 403, statusText: 'Forbidden' },
  );
  fixture.detectChanges();
  return text();
}

describe('OAuthCallbackComponent', () => {
  it('restores the pending reader destination after OAuth sign-in', () => {
    const { controller, navigateByUrl } = setup({ code: 'one-time' });
    TestBed.inject(ReaderLocationService).rememberAttemptedReaderUrl('/?tag=17&entry=42-example');
    const testRequest = controller.expectOne(EXCHANGE);
    expect(testRequest.request.withCredentials).toBe(true);
    expect(testRequest.request.body).toEqual({ code: 'one-time' });
    testRequest.flush({ token: 'jwt-oauth' });
    expect(TestBed.inject(TokenStore).token()).toBe('jwt-oauth');
    controller.expectOne('https://api.test/api/me').flush({
      id: 1,
      email: 'a@b.c',
      roles: [],
      status: 'active',
      createdAt: 'x',
      locale: 'de',
    });
    expect(navigateByUrl).toHaveBeenCalledWith('/?tag=17&entry=42-example');
    expect(TestBed.inject(ReaderLocationService).consumeSignInReturnUrl()).toBe('/');
    // Proves the account's locale, not the cached one, drives the UI after login.
    expect(document.documentElement.lang).toBe('de');
    expect(localStorage.getItem('sfr.lang')).toBe('de');
  });

  it("does not return to another account's page after OAuth sign-in", () => {
    const { controller, navigateByUrl } = setup({ code: 'one-time' });
    const tokens = TestBed.inject(TokenStore);
    tokens.set(jwtWith({ userId: 1 }));
    TestBed.inject(ReaderLocationService).rememberAttemptedReaderUrl('/?tag=17&entry=42-example');
    tokens.clear();

    controller.expectOne(EXCHANGE).flush({ token: jwtWith({ userId: 2 }) });
    controller
      .expectOne('https://api.test/api/me')
      .flush(null, { status: 503, statusText: 'Unavailable' });

    expect(navigateByUrl).toHaveBeenCalledWith('/');
  });

  it('restores the pending reader destination when OAuth loadMe fails', () => {
    const { controller, navigateByUrl } = setup({ code: 'one-time' });
    TestBed.inject(ReaderLocationService).rememberAttemptedReaderUrl('/?tag=17&entry=42-example');
    controller.expectOne(EXCHANGE).flush({ token: 'jwt-oauth' });
    controller
      .expectOne('https://api.test/api/me')
      .flush(
        { type: 'unavailable', title: 'Unavailable', status: 503 },
        { status: 503, statusText: 'Unavailable' },
      );

    expect(navigateByUrl).toHaveBeenCalledWith('/?tag=17&entry=42-example');
  });

  it('shows the error and does not call exchange when the provider returned ?error', () => {
    const { text, controller } = setup({ error: 'access_denied' });
    controller.expectNone(EXCHANGE);
    expect(text()).toContain('Sign-in did not complete');
  });

  /**
   * #247: a 403 account_not_active/pending_approval is no retryable failure —
   * the account was created and awaits approval.
   */
  it('tells a new user their account awaits approval instead of showing a retry error', () => {
    const rendered = blockWith('pending_approval');
    expect(rendered).toContain('administrator');
    expect(rendered).toContain('approve');
    expect(rendered).not.toContain('Please try again');
  });

  it.each([
    ['pending_verification', 'Confirm your email address'],
    ['suspended', 'suspended'],
    ['rejected', 'rejected'],
    // A status this build has never heard of still gets a real sentence rather
    // than a retry prompt for something no retry can fix.
    ['some_future_status', 'cannot sign in'],
  ])('explains the blocked account when accountStatus is %s', (accountStatus, expected) => {
    const rendered = blockWith(accountStatus);
    expect(rendered).toContain(expected);
    expect(rendered).not.toContain('Please try again');
  });

  it('offers the way back to sign in from a blocked account', () => {
    const { fixture, controller } = setup({ code: 'one-time' });
    controller
      .expectOne(EXCHANGE)
      .flush(
        { type: 'account_not_active', title: 'x', status: 403, accountStatus: 'pending_approval' },
        { status: 403, statusText: 'Forbidden' },
      );
    fixture.detectChanges();
    const link = (fixture.nativeElement as HTMLElement).querySelector('a');
    expect(link?.getAttribute('href')).toBe('/login');
  });

  /**
   * A failure with no accountStatus is a genuine failure — a spent or expired
   * code, a missing flow cookie, a network error — and those ARE worth
   * retrying. The status-aware branch must not swallow them.
   */
  it('keeps the generic retry message for a failure that carries no account status', () => {
    const { fixture, text, controller } = setup({ code: 'one-time' });
    controller
      .expectOne(EXCHANGE)
      .flush(
        { type: 'invalid_token', title: 'Invalid token', status: 400 },
        { status: 400, statusText: 'Bad Request' },
      );
    fixture.detectChanges();
    expect(text()).toContain('Sign-in did not complete');
  });
});
