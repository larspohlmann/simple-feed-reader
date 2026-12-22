import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, InjectionToken, Signal, effect, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { onIdentityChange } from '../../core/auth/session-identity';
import { Problem, outcomeIsUnproven, parseProblem } from '../../core/problem';
import { RestoreCounts, RestoreResult } from '../settings.models';
import { SettingsApi } from '../settings-api';
import { BackupArchive } from './backup-archive';
import { CLIENT_CHECK_FAILED, clientCheckFailed, restoreErrorProblem } from './backup-problem';

export type RestoreRunOutcome =
  | { kind: 'completed'; loaded: RestoreCounts }
  | { kind: 'stopped'; problem: Problem; wiped: boolean }
  /** The account signed out mid-run; nothing is left to report to. */
  | { kind: 'abandoned' };

/** The one problem type the backend raises from an already-wiped account
 *  (BackupLoadFailedException) -- see backup-section.component.ts. */
const BACKUP_LOAD_FAILED = 'backup_load_failed';

export const RESTORE_RETRY_DELAYS_MS = [1000, 2000, 4000] as const;

export const RESTORE_WAIT = new InjectionToken<(ms: number) => Promise<void>>('RESTORE_WAIT', {
  factory: () => (ms: number) => new Promise((resolve) => setTimeout(resolve, ms)),
});

function zeroCounts(): RestoreCounts {
  return { tags: 0, savedSearches: 0, feeds: 0, subscriptions: 0, entries: 0, entryStates: 0 };
}

function addCounts(first: RestoreCounts, second: RestoreCounts): RestoreCounts {
  return {
    tags: first.tags + second.tags,
    savedSearches: first.savedSearches + second.savedSearches,
    feeds: first.feeds + second.feeds,
    subscriptions: first.subscriptions + second.subscriptions,
    entries: first.entries + second.entries,
    entryStates: first.entryStates + second.entryStates,
  };
}

function isRetryableProblem(problem: Problem): boolean {
  // A client-side archive failure would re-throw the same corrupt bytes, so it
  // never retries -- its status 0 must not read as an unproven server outcome.
  if (problem.type === CLIENT_CHECK_FAILED) return false;
  return problem.status === 408 || problem.status === 429 || outcomeIsUnproven(problem);
}

type RetryOutcome<T> = { ok: true; value: T } | { ok: false; problem: Problem };

/** Retries `action` after each of `RESTORE_RETRY_DELAYS_MS` in order, on a
 *  retryable failure only. A 4xx other than 408/429 stops on the first try:
 *  the same bytes would be refused again. */
async function withRetry<T>(
  action: () => Promise<T>,
  wait: (ms: number) => Promise<void>,
): Promise<RetryOutcome<T>> {
  for (let attempt = 0; ; attempt++) {
    try {
      return { ok: true, value: await action() };
    } catch (error) {
      const problem = restoreErrorProblem(error);
      if (!isRetryableProblem(problem) || attempt >= RESTORE_RETRY_DELAYS_MS.length) {
        return { ok: false, problem };
      }
      await wait(RESTORE_RETRY_DELAYS_MS[attempt]);
    }
  }
}

interface RestoreAttempt {
  readonly archive: BackupArchive;
  readonly total: number;
  nextIndex: number;
  counts: RestoreCounts;
}

/** Drives the account's one restore: `start` (never retried, pre-wipe), then every entry part
 *  with retry. It outlives the page that began it, so what a page shows of it is read from here. */
@Injectable({ providedIn: 'root' })
export class BackupRestoreRun {
  private readonly api = inject(SettingsApi);
  private readonly wait = inject(RESTORE_WAIT);

  private readonly runningSignal = signal(false);
  private readonly progressSignal = signal<{ done: number; total: number } | null>(null);
  private readonly canContinueSignal = signal(false);
  private readonly outcomeSignal = signal<RestoreRunOutcome | null>(null);
  private readonly failedAfterWipeSignal = signal(false);
  readonly running: Signal<boolean> = this.runningSignal;
  readonly progress: Signal<{ done: number; total: number } | null> = this.progressSignal;
  readonly canContinue: Signal<boolean> = this.canContinueSignal;
  readonly outcome: Signal<RestoreRunOutcome | null> = this.outcomeSignal;
  /** The rows are gone and no restore has completed since. A refusal that cost the account
   *  nothing must never set this, and only a completed run clears it. */
  readonly failedAfterWipe: Signal<boolean> = this.failedAfterWipeSignal;

  /** An abandoned attempt keeps its own object, so it can neither send another part nor report
   *  into the state of the one that replaced it. */
  private attempt: RestoreAttempt | null = null;

  constructor() {
    onIdentityChange(() => this.abandon());
    effect((onCleanup) => {
      if (!this.running()) return;
      const warn = (event: BeforeUnloadEvent): void => event.preventDefault();
      window.addEventListener('beforeunload', warn);
      onCleanup(() => window.removeEventListener('beforeunload', warn));
    });
  }

  async run(archive: BackupArchive): Promise<RestoreRunOutcome> {
    this.requireIdle();
    return this.drive(async () => {
      const attempt = this.beginAttempt(archive);
      return (await this.runStart(attempt)) ?? this.runEntryParts(attempt);
    });
  }

  async continue(): Promise<RestoreRunOutcome> {
    this.requireIdle();
    const attempt = this.attempt;
    if (!attempt) {
      throw new Error('BackupRestoreRun.continue() called with no run to continue.');
    }
    return this.drive(() => this.runEntryParts(attempt));
  }

  reset(): void {
    this.requireIdle();
    this.clearAttempt();
  }

  private requireIdle(): void {
    if (this.running()) {
      throw new Error('A restore is already running.');
    }
  }

  private abandon(): void {
    this.runningSignal.set(false);
    this.failedAfterWipeSignal.set(false);
    this.clearAttempt();
  }

  private clearAttempt(): void {
    this.attempt = null;
    this.progressSignal.set(null);
    this.canContinueSignal.set(false);
    this.outcomeSignal.set(null);
  }

  private beginAttempt(archive: BackupArchive): RestoreAttempt {
    const total = archive.entryPartCount + 1;
    const attempt = { archive, total, nextIndex: 1, counts: zeroCounts() };
    this.attempt = attempt;
    this.progressSignal.set({ done: 0, total });
    return attempt;
  }

  private async drive(action: () => Promise<RestoreRunOutcome>): Promise<RestoreRunOutcome> {
    this.runningSignal.set(true);
    this.canContinueSignal.set(false);
    this.outcomeSignal.set(null);
    const outcome = await this.settle(action);
    if (outcome.kind !== 'abandoned') this.finish(outcome);
    return outcome;
  }

  private async settle(action: () => Promise<RestoreRunOutcome>): Promise<RestoreRunOutcome> {
    try {
      return await action();
    } catch {
      // Every expected failure is already an outcome, so a throw here is a bug: surface it
      // rather than strand the page mid-restore.
      const problem = clientCheckFailed('settings.backup.unexpectedError');
      return { kind: 'stopped', problem, wiped: false };
    }
  }

  private finish(outcome: RestoreRunOutcome): void {
    this.runningSignal.set(false);
    this.outcomeSignal.set(outcome);
    if (outcome.kind === 'completed') this.failedAfterWipeSignal.set(false);
    if (outcome.kind === 'stopped' && outcome.wiped) this.failedAfterWipeSignal.set(true);
  }

  private async runStart(attempt: RestoreAttempt): Promise<RestoreRunOutcome | null> {
    try {
      const foundation = await attempt.archive.foundation();
      if (this.isAbandoned(attempt)) return { kind: 'abandoned' };
      const result = await firstValueFrom(this.api.startAccountRestore(foundation));
      this.recordLoaded(attempt, result, 1);
      return null;
    } catch (error) {
      if (this.isAbandoned(attempt)) return { kind: 'abandoned' };
      // A non-HTTP throw here is archive.foundation() failing before the start
      // request goes out, so the wipe never ran: invalid archive, not wiped.
      if (!(error instanceof HttpErrorResponse)) {
        return { kind: 'stopped', problem: restoreErrorProblem(error), wiped: false };
      }
      const problem = parseProblem(error);
      const wiped = outcomeIsUnproven(problem) || problem.type === BACKUP_LOAD_FAILED;
      return { kind: 'stopped', problem, wiped };
    }
  }

  private async runEntryParts(attempt: RestoreAttempt): Promise<RestoreRunOutcome> {
    while (attempt.nextIndex < attempt.total) {
      const sent = await withRetry(() => this.postEntryPart(attempt), this.wait);
      if (this.isAbandoned(attempt)) return { kind: 'abandoned' };
      if (!sent.ok) {
        this.canContinueSignal.set(true);
        return { kind: 'stopped', problem: sent.problem, wiped: true };
      }
      this.recordLoaded(attempt, sent.value, attempt.nextIndex + 1);
    }
    return this.isAbandoned(attempt)
      ? { kind: 'abandoned' }
      : { kind: 'completed', loaded: attempt.counts };
  }

  private async postEntryPart(attempt: RestoreAttempt): Promise<RestoreResult> {
    const part = await attempt.archive.entryPart(attempt.nextIndex);
    if (this.isAbandoned(attempt)) throw new Error('The restore was abandoned.');
    return firstValueFrom(this.api.restoreEntryPart(part));
  }

  private recordLoaded(attempt: RestoreAttempt, result: RestoreResult, done: number): void {
    attempt.counts = addCounts(attempt.counts, result.loaded);
    attempt.nextIndex = done;
    if (!this.isAbandoned(attempt)) this.progressSignal.set({ done, total: attempt.total });
  }

  private isAbandoned(attempt: RestoreAttempt): boolean {
    return this.attempt !== attempt;
  }
}
