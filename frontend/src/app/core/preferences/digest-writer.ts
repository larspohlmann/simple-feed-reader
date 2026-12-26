import { InjectionToken } from '@angular/core';
import { Observable, of } from 'rxjs';

export interface DigestConfig {
  enabled: boolean;
  cadence: 'daily' | 'weekly';
  sendHour: number;
  weekday: number;
  format: 'html' | 'text';
  imageDelivery: 'embedded' | 'linked';
  /** Where linked images load from; null is the instance's own address. */
  imageBaseUrl: string | null;
}

/** Outcome of a one-off test-digest send. `empty` is a successful request
 *  that matched nothing (the backend's `sent: false`); `rateLimited` is a 429;
 *  `failed` is anything else. */
export type DigestTestMailResult = 'sent' | 'empty' | 'rateLimited' | 'failed';

/** The server's verdict on an image address; `failed` when it gave none. */
export type DigestImageCheckResult =
  'works' | 'not_public' | 'no_answer' | 'wrong_answer' | 'failed';

/**
 * Writes the digest configuration to the account. Isolated behind a token for
 * the same reason `PREFERENCES_WRITER` is: the service is read by components
 * that must not pull in the HTTP layer, and their tests must not need an HTTP
 * provider.
 */
export interface DigestWriter {
  /** Resolves `true` on success, `false` on failure. Never errors. */
  write(config: DigestConfig): Observable<boolean>;

  /** Sends a one-off test digest covering the last `days` days. Never errors --
   *  a rate limit or any other failure resolves to a distinct result so the
   *  caller can show the right inline message. */
  sendTest(days: number): Observable<DigestTestMailResult>;

  /** Has the server load a test picture through the address. Never errors. */
  checkImageAddress(imageBaseUrl: string | null): Observable<DigestImageCheckResult>;
}

export const DIGEST_WRITER = new InjectionToken<DigestWriter>('DIGEST_WRITER', {
  providedIn: 'root',
  factory: (): DigestWriter => ({
    write: () => of(true),
    sendTest: () => of('sent'),
    checkImageAddress: () => of('works'),
  }),
});
