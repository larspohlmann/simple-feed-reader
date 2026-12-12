import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject, signal } from '@angular/core';
import { Subscription } from 'rxjs';
import { onIdentityChange } from '../../../core/auth/session-identity';
import { Problem, parseProblem } from '../../../core/problem';
import {
  NO_SUMMARY_AVAILABILITY,
  SummaryAvailabilityService,
} from '../../../core/summary-availability.service';
import { ArticleSummaryApi } from './article-summary-api';
import { SavedSummary, SummaryStreamEvent, SummaryTarget } from './summary.models';

export type SummaryStream =
  | { kind: 'writing'; text: string }
  | { kind: 'done'; summary: SavedSummary }
  | { kind: 'failed'; problem: Problem | null };

/** Which article a summary is of, whichever text of it the reader was shown. */
export function summaryStreamKey(target: SummaryTarget): string {
  return target.kind === 'entry' ? `entry-${target.entryId}` : `link-${target.url}`;
}

/**
 * The summaries being written, by article. A stream outlives the card that began it: the server
 * saves the summary whether or not anyone still listens, so a reader who leaves mid-way finds it
 * on return, and the card shown then reads how far it got.
 */
@Injectable({ providedIn: 'root' })
export class SummaryStreams {
  private readonly api = inject(ArticleSummaryApi);
  private readonly summaryAvailability = inject(SummaryAvailabilityService);
  private readonly streams = signal<ReadonlyMap<string, SummaryStream>>(new Map());
  private readonly subscriptions = new Map<string, Subscription>();

  constructor() {
    onIdentityChange(() => this.clear());
  }

  state(key: string): SummaryStream | null {
    return this.streams().get(key) ?? null;
  }

  /** `keep` takes the finished summary to where the article it is of is cached, whichever page shows then. */
  generate(target: SummaryTarget, text: string, keep: (summary: SavedSummary) => void): void {
    const key = summaryStreamKey(target);
    if (this.state(key)?.kind === 'writing') return;
    this.put(key, { kind: 'writing', text: '' });
    const subscription = this.api.generate(target, text).subscribe({
      next: (event) => this.take(key, event, keep),
      error: (error: unknown) =>
        this.fail(key, error instanceof HttpErrorResponse ? parseProblem(error) : null),
      complete: () => this.failUnfinished(key),
    });
    if (!subscription.closed) this.subscriptions.set(key, subscription);
  }

  /** Forgets how a stream ended; one still writing goes on. */
  release(key: string): void {
    const stream = this.state(key);
    if (stream === null || stream.kind === 'writing') return;
    const streams = new Map(this.streams());
    streams.delete(key);
    this.streams.set(streams);
  }

  private take(
    key: string,
    event: SummaryStreamEvent,
    keep: (summary: SavedSummary) => void,
  ): void {
    switch (event.type) {
      case 'delta':
        this.put(key, { kind: 'writing', text: event.text });
        return;
      case 'done':
        this.end(key, { kind: 'done', summary: event.summary });
        keep(event.summary);
        return;
      case 'error':
        this.fail(key, event.problem);
    }
  }

  private fail(key: string, problem: Problem | null): void {
    this.end(key, { kind: 'failed', problem });
    if (problem?.type === 'summaries_unavailable') {
      this.summaryAvailability.apply(NO_SUMMARY_AVAILABILITY);
    }
  }

  private failUnfinished(key: string): void {
    if (this.state(key)?.kind === 'writing') this.fail(key, null);
  }

  private end(key: string, stream: SummaryStream): void {
    this.subscriptions.get(key)?.unsubscribe();
    this.subscriptions.delete(key);
    this.put(key, stream);
  }

  private put(key: string, stream: SummaryStream): void {
    this.streams.set(new Map(this.streams()).set(key, stream));
  }

  private clear(): void {
    this.subscriptions.forEach((subscription) => subscription.unsubscribe());
    this.subscriptions.clear();
    this.streams.set(new Map());
  }
}
