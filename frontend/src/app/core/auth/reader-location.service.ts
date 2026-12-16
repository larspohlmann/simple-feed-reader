import { DestroyRef, Injectable, inject, signal } from '@angular/core';
import { NavigationEnd, Router } from '@angular/router';
import { filter } from 'rxjs';
import { TokenStore } from './token.store';
import { userIdClaim } from './user-id-claim';

const READER_URL_KEY = 'sfr.reader-location.current';
const SIGN_IN_RETURN_URL_KEY = 'sfr.reader-location.sign-in-return';

/** A reader address and the account that was on it; null for one opened signed out, which is anyone's. */
interface ReaderLocation {
  readonly url: string;
  readonly userId: number | null;
}

@Injectable({ providedIn: 'root' })
export class ReaderLocationService {
  private readonly router = inject(Router);
  private readonly tokens = inject(TokenStore);
  private readonly destroyRef = inject(DestroyRef);
  private readonly current = signal(this.readLocation(READER_URL_KEY));
  private readonly signInReturn = signal(this.readLocation(SIGN_IN_RETURN_URL_KEY));

  constructor() {
    const subscription = this.router.events
      .pipe(filter((event): event is NavigationEnd => event instanceof NavigationEnd))
      .subscribe((event) => this.rememberReaderUrl(event.urlAfterRedirects));
    this.destroyRef.onDestroy(() => subscription.unsubscribe());
  }

  savedReaderUrl(): string {
    return this.urlForAccount(this.current());
  }

  rememberAttemptedReaderUrl(url: string): void {
    if (!isReaderUrl(url)) return;
    if (this.current()?.url !== url) this.rememberReaderUrl(url);
    this.rememberSavedReaderUrlForSignIn();
  }

  rememberSavedReaderUrlForSignIn(): void {
    const location = this.current();
    this.signInReturn.set(location);
    if (location === null) this.remove(SIGN_IN_RETURN_URL_KEY);
    else this.write(SIGN_IN_RETURN_URL_KEY, location);
  }

  /** Where the account that just signed in goes; another account's address is dropped. */
  consumeSignInReturnUrl(): string {
    const url = this.urlForAccount(this.signInReturn());
    this.clearSignInReturnUrl();
    return url;
  }

  clearSignInReturnUrl(): void {
    this.signInReturn.set(null);
    this.remove(SIGN_IN_RETURN_URL_KEY);
  }

  private rememberReaderUrl(url: string): void {
    if (!isReaderUrl(url)) return;
    const location = { url, userId: this.accountId() };
    this.current.set(location);
    this.write(READER_URL_KEY, location);
  }

  private urlForAccount(location: ReaderLocation | null): string {
    if (location === null) return '/';
    return location.userId === null || location.userId === this.accountId() ? location.url : '/';
  }

  private accountId(): number | null {
    return userIdClaim(this.tokens.token());
  }

  private readLocation(key: string): ReaderLocation | null {
    try {
      const stored = JSON.parse(sessionStorage.getItem(key) ?? 'null') as ReaderLocation | null;
      return stored !== null && isReaderUrl(stored.url) ? stored : null;
    } catch {
      return null;
    }
  }

  private write(key: string, location: ReaderLocation): void {
    try {
      sessionStorage.setItem(key, JSON.stringify(location));
    } catch {
      // Reader restoration remains usable in memory when browser storage is blocked.
    }
  }

  private remove(key: string): void {
    try {
      sessionStorage.removeItem(key);
    } catch {
      // Same in-memory fallback as write() above.
    }
  }
}

function isReaderUrl(url: string): boolean {
  return url === '/' || url.startsWith('/?') || url.startsWith('/#');
}
