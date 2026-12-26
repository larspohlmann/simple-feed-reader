import { HttpClient } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { Observable, finalize, of, shareReplay, tap } from 'rxjs';
import { AiAvailability, AiAvailabilityService } from '../ai-availability.service';
import { SummaryAvailability, SummaryAvailabilityService } from '../summary-availability.service';
import { API_BASE_URL } from '../api';
import { DigestService } from '../preferences/digest.service';
import { DigestConfig } from '../preferences/digest-writer';
import { HiddenTraits } from '../preferences/entry-trait';
import { FeedDirectoryScope } from '../preferences/feed-directory-scope';
import { LanguageService } from '../i18n/language.service';
import { HandednessService } from '../preferences/handedness.service';
import { MagazineStyleService } from '../preferences/magazine-style.service';
import { ReadingWidthService } from '../preferences/reading-width.service';
import { SidebarStyleService } from '../preferences/sidebar-style.service';
import { ThemeNameService } from '../preferences/theme-name.service';
import { PreferencesService } from '../preferences/preferences.service';
import { SharingSettings } from '../preferences/sharing';
import { SharingService } from '../preferences/sharing.service';
import { OfflineLibrary } from '../../offline/library/offline-library.service';
import { ReaderLocationService } from './reader-location.service';
import { TokenStore } from './token.store';

export interface UserDigestPreferences extends DigestConfig {
  /** The instance's `APP_TIMEZONE`, which the send hour is in; read-only, never PATCHed. */
  timezone: string;
  /** Where linked images load from while `imageBaseUrl` is null; read-only, never PATCHed. */
  imageBaseUrlDefault: string;
}

export interface UserPreferences {
  scrapeFallbackEnabled: boolean;
  digest: UserDigestPreferences;
  /** Whether the account has answered the first-login passkey offer --
   *  accepted, declined, or dismissed without either (#624 design spec §5).
   *  Never reset once true: the offer must never ask twice. */
  passkeyOfferAnswered: boolean;
  magazineStyle: string;
  sidebarStyle: string;
  theme: string;
  handedness: string;
  readingWidth: string;
  sharing: SharingSettings;
  trendingEnabled: boolean;
  confirmMarkRead: boolean;
  articleLinkMenu: boolean;
  hiddenTraits: HiddenTraits;
  feedDirectoryScope?: FeedDirectoryScope;
}

export interface CurrentUser {
  id: number;
  email: string;
  roles: string[];
  status: string;
  createdAt: string;
  locale: string;
  trialEndsAt: string | null;
  preferences: UserPreferences;
  ai: AiAvailability & { readonly summaries: SummaryAvailability };
  mail: { enabled: boolean };
  catalog: { hasEntries: boolean };
  emailVerified: boolean;
}

@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly tokens = inject(TokenStore);
  private readonly router = inject(Router);
  private readonly language = inject(LanguageService);
  private readonly preferences = inject(PreferencesService);
  private readonly magazineStyle = inject(MagazineStyleService);
  private readonly readingWidth = inject(ReadingWidthService);
  private readonly sidebarStyle = inject(SidebarStyleService);
  private readonly themeName = inject(ThemeNameService);
  private readonly handedness = inject(HandednessService);
  private readonly sharing = inject(SharingService);
  private readonly digest = inject(DigestService);
  private readonly ai = inject(AiAvailabilityService);
  private readonly summaryAvailability = inject(SummaryAvailabilityService);
  private readonly readerLocation = inject(ReaderLocationService);
  private readonly offlineLibrary = inject(OfflineLibrary);

  readonly user = signal<CurrentUser | null>(null);
  readonly accountLoadFailed = signal(false);
  readonly accountResolved = computed(() => this.user() !== null || this.accountLoadFailed());
  private userInFlight: Observable<CurrentUser> | null = null;

  login(email: string, password: string): Observable<{ token: string }> {
    return this.http
      .post<{ token: string }>(`${this.base}/api/auth/login`, { email, password })
      .pipe(tap((response) => this.tokens.set(response.token)));
  }

  loadMe(): Observable<CurrentUser> {
    return this.http.get<CurrentUser>(`${this.base}/api/me`).pipe(
      tap({
        next: (user) => this.adopt(user),
        error: () => this.accountLoadFailed.set(true),
      }),
    );
  }

  /** The single place the account's locale is adopted into the UI -- every
   *  caller (login, OAuth callback, the admin guard, a deep-link reader or
   *  settings mount, a saved profile) goes through here, so none of them touch
   *  `LanguageService` directly any more. */
  adopt(user: CurrentUser): void {
    this.accountLoadFailed.set(false);
    this.user.set(user);
    this.language.adopt(user.locale);
    this.preferences.adopt(user);
    this.magazineStyle.adopt(user);
    this.sidebarStyle.adopt(user);
    this.themeName.adopt(user);
    this.handedness.adopt(user);
    this.readingWidth.adopt(user);
    this.sharing.adopt(user);
    this.digest.adopt(user);
    this.ai.adopt(user);
    this.summaryAvailability.adopt(user);
  }

  /** The signed-in user, fetched only when none is loaded; concurrent callers share one request. */
  ensureUserLoaded(): Observable<CurrentUser> {
    const user = this.user();
    if (user) return of(user);
    this.userInFlight ??= this.loadMe().pipe(
      finalize(() => (this.userInFlight = null)),
      shareReplay({ bufferSize: 1, refCount: false }),
    );
    return this.userInFlight;
  }

  /** Loads the account, then lands the visitor on the reader location saved
   *  before sign-in (`/` when none). One-use, honoured on success or failure;
   *  password, passkey and OAuth sign-in all finish here. */
  finishSignIn(): void {
    const destination = this.readerLocation.consumeSignInReturnUrl();
    const land = (): void => void this.router.navigateByUrl(destination);
    this.loadMe().subscribe({ next: land, error: land });
  }

  logout(): void {
    this.tokens.clear();
    this.user.set(null);
    this.accountLoadFailed.set(false);
    // Per-account, unlike locale: leaving it set would let the next signed-in
    // account see the previous one's toggle state until (or unless) its own
    // loadMe() resolves.
    this.preferences.reset();
    this.sharing.reset();
    this.digest.reset();
    this.ai.reset();
    this.summaryAvailability.reset();
    this.readerLocation.clearSignInReturnUrl();
    void this.offlineLibrary.wipe();
    void this.router.navigate(['/login']);
  }

  isAdmin(): boolean {
    return this.user()?.roles.includes('ROLE_ADMIN') ?? false;
  }

  /** Deliberately does not call `logout()` itself: the caller decides what to
   *  do with a failure (e.g. show it inline), and `logout()` navigates. */
  deleteAccount(): Observable<void> {
    return this.http.delete<void>(`${this.base}/api/me`);
  }

  resendVerification(): Observable<void> {
    return this.http.post<void>(`${this.base}/api/me/resend-verification`, {});
  }

  /** Tells the server the first-login passkey offer was answered -- accepted,
   *  declined, or dismissed without either -- so it never asks again (#624
   *  design spec §5.4). `PasskeyOfferDialogComponent` is the only caller,
   *  from every path that closes it. A failed write (e.g. offline) is
   *  accepted: the offer simply returns on the next boot (design spec §5.4),
   *  so no retry lives here. */
  answerPasskeyOffer(): Observable<void> {
    return this.http
      .post<void>(`${this.base}/api/me/passkey-offer/answer`, {})
      .pipe(tap(() => this.markPasskeyOfferAnswered()));
  }

  /** Marks the offer answered in the local signal alone, with no request --
   *  for the one path that has already told the server: a successful passkey
   *  enrolment stamps the flag server-side as a side effect of enrolling
   *  (design spec §5.2), so calling `answerPasskeyOffer()` there too would be
   *  a redundant write. A re-render inside the same boot then reads the
   *  offer as already answered, rather than opening it a second time. */
  markPasskeyOfferAnswered(): void {
    const user = this.user();
    if (!user) return;
    this.user.set({ ...user, preferences: { ...user.preferences, passkeyOfferAnswered: true } });
  }
}
