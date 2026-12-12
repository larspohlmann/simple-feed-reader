import { HttpErrorResponse, HttpStatusCode } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { UserDeviceStorage } from '../../core/preferences/user-device-storage';

export const FIRST_WAIT_MS = 60 * 60_000;
export const LONGEST_WAIT_MS = 7 * 24 * 60 * 60_000;

const STORAGE_NAME = 'offlineFetchBackoff';

interface Backoff {
  failures: number;
  until: number;
}

type Backoffs = Record<string, Backoff>;

/** Addresses whose download failed rest before the sync asks for them again; kept per account across restarts. */
@Injectable({ providedIn: 'root' })
export class FetchBackoff {
  private readonly storage = inject(UserDeviceStorage);

  isWaiting(key: string): boolean {
    const backoff = this.readAll()[key];
    return backoff !== undefined && backoff.until > Date.now();
  }

  noteFailure(key: string, error: unknown): void {
    if (isNotTheAddress(error)) return;
    this.holdBack(key, isNotFound(error) ? () => LONGEST_WAIT_MS : doublingWait);
  }

  noteUnextractable(key: string): void {
    this.holdBack(key, doublingWait);
  }

  noteSuccess(key: string): void {
    const backoffs = this.readAll();
    if (!(key in backoffs)) return;
    delete backoffs[key];
    this.writeAll(backoffs);
  }

  private holdBack(key: string, waitFor: (failures: number) => number): void {
    const backoffs = this.readAll();
    const failures = (backoffs[key]?.failures ?? 0) + 1;
    backoffs[key] = { failures, until: Date.now() + waitFor(failures) };
    this.writeAll(backoffs);
  }

  private readAll(): Backoffs {
    const stored = this.storage.read(STORAGE_NAME);
    if (stored === null) return {};
    try {
      const parsed: unknown = JSON.parse(stored);
      return isBackoffs(parsed) ? parsed : {};
    } catch {
      return {};
    }
  }

  /** A week after its wait ended an address starts over, so the store only holds recent failures. */
  private writeAll(backoffs: Backoffs): void {
    const forgetUntil = Date.now() - LONGEST_WAIT_MS;
    const kept = Object.entries(backoffs).filter(([, backoff]) => backoff.until > forgetUntil);
    this.storage.write(
      STORAGE_NAME,
      kept.length === 0 ? null : JSON.stringify(Object.fromEntries(kept)),
    );
  }
}

function doublingWait(failures: number): number {
  return Math.min(FIRST_WAIT_MS * 2 ** (failures - 1), LONGEST_WAIT_MS);
}

/** A lost connection says nothing about the address, and a rate limit has its own Retry-After wait. */
function isNotTheAddress(error: unknown): boolean {
  return (
    error instanceof HttpErrorResponse &&
    (error.status === 0 || error.status === HttpStatusCode.TooManyRequests)
  );
}

function isNotFound(error: unknown): boolean {
  return error instanceof HttpErrorResponse && error.status === HttpStatusCode.NotFound;
}

function isBackoffs(value: unknown): value is Backoffs {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) return false;
  return Object.values(value).every(
    (backoff: unknown) =>
      typeof backoff === 'object' &&
      backoff !== null &&
      typeof (backoff as Backoff).failures === 'number' &&
      typeof (backoff as Backoff).until === 'number',
  );
}
