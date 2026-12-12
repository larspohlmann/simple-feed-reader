import { HttpErrorResponse, HttpStatusCode } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { AccountIdentity } from '../../core/auth/account-identity';
import {
  readDeviceValue,
  userDeviceKey,
  writeDeviceValue,
} from '../../core/preferences/user-device-storage';
import { parseRetryAfterMs } from './rate-limited';

export const FIRST_WAIT_MS = 60 * 60_000;
export const LONGEST_WAIT_MS = 7 * 24 * 60 * 60_000;
export const FETCH_BACKOFF_NAME = 'offlineFetchBackoff';

interface Backoff {
  failures: number;
  until: number;
}

type Backoffs = Record<string, Backoff>;

interface LoadedBackoffs {
  userId: number;
  backoffs: Backoffs;
}

/** Addresses whose download failed rest before the sync asks for them again; kept per account across restarts. */
@Injectable({ providedIn: 'root' })
export class FetchBackoff {
  private readonly identity = inject(AccountIdentity);
  private loaded: LoadedBackoffs | null = null;

  isWaiting(key: string): boolean {
    const backoff = this.backoffs()[key];
    return backoff !== undefined && backoff.until > Date.now();
  }

  /** Null when `send` fails; any failure but a lost connection or a rate limit makes the address rest. */
  async attempt<T>(key: string, send: () => Promise<T>): Promise<T | null> {
    try {
      const value = await send();
      this.forget(key);
      return value;
    } catch (error) {
      this.holdBack(key, error);
      return null;
    }
  }

  private forget(key: string): void {
    const backoffs = this.backoffs();
    if (!(key in backoffs)) return;
    delete backoffs[key];
    this.save(backoffs);
  }

  private holdBack(key: string, error: unknown): void {
    const status = error instanceof HttpErrorResponse ? error.status : null;
    if (status === 0 || parseRetryAfterMs(error) !== null) return;
    const backoffs = this.backoffs();
    const failures = (backoffs[key]?.failures ?? 0) + 1;
    const wait =
      status === HttpStatusCode.NotFound
        ? LONGEST_WAIT_MS
        : Math.min(FIRST_WAIT_MS * 2 ** (failures - 1), LONGEST_WAIT_MS);
    backoffs[key] = { failures, until: Date.now() + wait };
    this.save(backoffs);
  }

  private backoffs(): Backoffs {
    const userId = this.identity.userId();
    if (userId === null) return {};
    if (this.loaded?.userId !== userId) this.loaded = { userId, backoffs: readStored(userId) };
    return this.loaded.backoffs;
  }

  /** A week after its wait ended an address starts over, which also bounds the stored map. */
  private save(backoffs: Backoffs): void {
    const userId = this.identity.userId();
    if (userId === null) return;
    const forgetUntil = Date.now() - LONGEST_WAIT_MS;
    for (const [key, backoff] of Object.entries(backoffs)) {
      if (backoff.until <= forgetUntil) delete backoffs[key];
    }
    const empty = Object.keys(backoffs).length === 0;
    writeDeviceValue(
      userDeviceKey(userId, FETCH_BACKOFF_NAME),
      empty ? null : JSON.stringify(backoffs),
    );
  }
}

function readStored(userId: number): Backoffs {
  const stored = readDeviceValue(userDeviceKey(userId, FETCH_BACKOFF_NAME));
  if (stored === null) return {};
  try {
    const parsed: unknown = JSON.parse(stored);
    return typeof parsed === 'object' && parsed !== null ? (parsed as Backoffs) : {};
  } catch {
    return {};
  }
}
