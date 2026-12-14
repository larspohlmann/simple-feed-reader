import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Problem, parseProblem } from '../../core/problem';
import { ReaderApi } from '../reader-api';
import { RefreshScope } from '../query/query';
import { RefreshProgress, RefreshReport } from '../models';

// About 30 s in all: long enough to outlast a typical worker refresh firing that holds the lock.
const BUSY_BACKOFF_MS = 1500;
const MAX_BUSY_RETRIES = 20;

/** Why a refresh ended without fetching what it was asked to fetch. A union
 *  rather than a `Problem` because two of the three aren't HTTP failures at all
 *  -- forcing them into problem+json would mean inventing a status for nothing. */
export type RefreshFailure =
  | { kind: 'busy' } // another refresh holds the lock, and outlasted our retries
  | { kind: 'aborted' } // the sweep stopped mid-way; feeds are still due
  | { kind: 'stalled' } // the sweep kept reporting the same feeds as still due
  | { kind: 'http'; problem: Problem };

@Injectable({ providedIn: 'root' })
export class RefreshService {
  private readonly api = inject(ReaderApi);

  readonly running = signal(false);
  /** The newest slice. Private: it describes ONE slice, and every consumer that
   *  did its own arithmetic over it got a different answer (#721). What callers
   *  want is `progress`, which describes the run. */
  private readonly report = signal<RefreshReport | null>(null);
  /** Null while a refresh is doing its job. Set exactly once per run, on the
   *  three paths that end it without the feeds being fetched. */
  readonly failure = signal<RefreshFailure | null>(null);

  /** Increments every time a report lands, including partial slices. Consumers watch
   *  this to refetch progressively — waiting for onDone would leave a new user
   *  staring at an empty list for the whole sweep. */
  readonly slice = signal(0);

  /** The `remaining` of the previous slice, so the loop can tell progress from
   *  a standstill. Reset per run; only one run is ever in flight. */
  private previousRemaining = Number.POSITIVE_INFINITY;

  /** The run's progress exactly as the server reports it. Nothing here recomputes
   *  it — that is the whole point of #721. */
  readonly progress = computed<RefreshProgress>(
    () => this.report()?.progress ?? { done: 0, total: 0 },
  );

  /** The same figure as a 0..1 fraction, for anything that draws a bar. Clamped
   *  only so a bar can never render past its own track. */
  readonly fraction = computed(() => {
    const { done, total } = this.progress();
    if (total <= 0) return 0;
    return Math.min(1, Math.max(0, done / total));
  });

  private lastRun: { onDone?: () => void; scope?: RefreshScope } | null = null;

  /** Pass a scope to narrow the sweep; omit it to sweep all the caller's due
   *  feeds. The scope holds across the whole poll loop. */
  run(onDone?: () => void, scope?: RefreshScope): void {
    if (this.running()) return;
    this.lastRun = { onDone, scope };
    this.running.set(true);
    this.report.set(null);
    this.failure.set(null);
    this.slice.set(0);
    this.previousRemaining = Number.POSITIVE_INFINITY;
    this.step(0, onDone, scope);
  }

  /** Repeats the last run exactly -- same scope, same completion callback -- so a
   *  failed list refresh is not answered with a sweep of every feed. */
  retry(): void {
    if (!this.lastRun) return;
    this.run(this.lastRun.onDone, this.lastRun.scope);
  }

  dismissFailure(): void {
    this.failure.set(null);
  }

  private step(busyRetries: number, onDone?: () => void, scope?: RefreshScope): void {
    this.api.refresh(scope).subscribe({
      next: (report) => {
        this.report.set(report);
        this.slice.update((slice) => slice + 1);
        if (report.status === 'partial' && report.remaining > 0) {
          // A slice that leaves as many feeds due as before did no work the next
          // slice would undo -- asking again is a hammer, not a poll: a feed whose
          // outcome writes no fetch time never leaves the due set (89 requests to
          // one rationed feed in production, #302). Without server progress, stop.
          if (report.remaining >= this.previousRemaining) {
            this.stopWith({ kind: 'stalled' }, onDone);
            return;
          }
          this.previousRemaining = report.remaining;
          this.step(0, onDone, scope);
        } else if (report.status === 'busy') {
          this.backOffWhileBusy(busyRetries, onDone, scope);
        } else if (report.status === 'aborted') {
          // The backend closed the EntityManager and stopped mid-sweep. Feeds
          // are unfetched and still due, so this is NOT `completed` (#119).
          this.stopWith({ kind: 'aborted' }, onDone);
        } else {
          this.finish(onDone);
        }
      },
      error: (error: HttpErrorResponse) => {
        this.stopWith({ kind: 'http', problem: parseProblem(error) }, onDone);
      },
    });
  }

  /** Another refresh holds the lock. Wait and ask again -- but only so long: a
   *  CLI sweep can hold it for its entire budget, far past the patience anyone
   *  has for a spinner. Retrying longer is not the fix; telling the user is. */
  private backOffWhileBusy(busyRetries: number, onDone?: () => void, scope?: RefreshScope): void {
    if (busyRetries >= MAX_BUSY_RETRIES) {
      this.stopWith({ kind: 'busy' }, onDone);
      return;
    }
    setTimeout(() => this.step(busyRetries + 1, onDone, scope), BUSY_BACKOFF_MS);
  }

  private stopWith(failure: RefreshFailure, onDone?: () => void): void {
    this.failure.set(failure);
    this.finish(onDone);
  }

  private finish(onDone?: () => void): void {
    this.running.set(false);
    onDone?.();
  }
}
