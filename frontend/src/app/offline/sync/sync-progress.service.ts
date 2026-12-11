import { Injectable, Signal, signal } from '@angular/core';

export type SyncPhase = 'texts' | 'articles' | 'images';

export type UpcomingSteps = Partial<Record<SyncPhase, number>>;

export interface SyncProgressView {
  phase: SyncPhase;
  done: number;
  total: number;
  remainingMs: number | null;
  waitingUntil: number | null;
}

interface PhaseRun {
  phase: SyncPhase;
  total: number;
  done: number;
  spentMs: number;
  stepStartedAt: number;
  limit: number | null;
  waitingUntil: number | null;
  upcoming: UpcomingSteps;
}

@Injectable({ providedIn: 'root' })
export class SyncProgress {
  private readonly state = signal<SyncProgressView | null>(null);
  private readonly lastAverages = new Map<SyncPhase, number>();
  private run: PhaseRun | null = null;

  readonly view: Signal<SyncProgressView | null> = this.state.asReadonly();

  startPhase(phase: SyncPhase, total: number, upcoming: UpcomingSteps): void {
    this.run = {
      phase,
      total,
      done: 0,
      spentMs: 0,
      stepStartedAt: Date.now(),
      limit: null,
      waitingUntil: null,
      upcoming,
    };
    this.publish();
  }

  stepDone(): void {
    const run = this.run;
    if (run === null) return;
    const now = Date.now();
    run.spentMs += now - run.stepStartedAt;
    run.stepStartedAt = now;
    run.done += 1;
    this.lastAverages.set(run.phase, run.spentMs / run.done);
    this.publish();
  }

  limitRemaining(count: number): void {
    if (this.run === null) return;
    this.run.limit = count;
    this.publish();
  }

  waitUntil(time: number | null): void {
    if (this.run === null) return;
    this.run.waitingUntil = time;
    if (time === null) this.run.stepStartedAt = Date.now();
    this.publish();
  }

  clear(): void {
    this.run = null;
    this.state.set(null);
  }

  private publish(): void {
    const run = this.run;
    if (run === null) return;
    this.state.set({
      phase: run.phase,
      done: run.done,
      total: run.total,
      remainingMs: this.estimateRemainingMs(run),
      waitingUntil: run.waitingUntil,
    });
  }

  private estimateRemainingMs(run: PhaseRun): number | null {
    if (run.done < 2) return null;
    const steps = Math.min(run.total - run.done, run.limit ?? Infinity);
    const waitMs = run.waitingUntil === null ? 0 : Math.max(0, run.waitingUntil - Date.now());
    return steps * (run.spentMs / run.done) + this.estimateUpcomingMs(run) + waitMs;
  }

  private estimateUpcomingMs(run: PhaseRun): number {
    let sum = 0;
    for (const [phase, size] of Object.entries(run.upcoming) as [SyncPhase, number][]) {
      sum += size * (this.lastAverages.get(phase) ?? 0);
    }
    return sum;
  }
}
