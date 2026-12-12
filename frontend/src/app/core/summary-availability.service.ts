import { HttpClient } from '@angular/common/http';
import { Injectable, inject, signal } from '@angular/core';
import { API_BASE_URL } from './api';
import { CurrentUser } from './auth/auth.service';
import { onIdentityChange } from './auth/session-identity';

/** Whether an article summary can be written, and by which model; the server decides from the summaries setting. */
export interface SummaryAvailability {
  readonly available: boolean;
  readonly model: string | null;
}

export const NO_SUMMARY_AVAILABILITY: SummaryAvailability = { available: false, model: null };

/** The part of `GET /api/me/ai/summaries` this service reads; `/api/me` carries the same under `ai.summaries`. */
interface SummariesSettingsAnswer {
  readonly availability: SummaryAvailability;
}

/** Whether summaries can be written for the signed-in account; seeded from `/api/me`, unavailable until then. */
@Injectable({ providedIn: 'root' })
export class SummaryAvailabilityService {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly summariesSignal = signal<SummaryAvailability>(NO_SUMMARY_AVAILABILITY);

  readonly summaries = this.summariesSignal.asReadonly();

  constructor() {
    onIdentityChange(() => this.reset());
  }

  /** Take the account's values, right after `AuthService.loadMe()`. */
  adopt(user: CurrentUser): void {
    this.apply(user.ai.summaries);
  }

  /** Take an answer the server gave elsewhere, so it shows in the reader without a profile refetch. */
  apply(state: SummaryAvailability): void {
    this.summariesSignal.set(state);
  }

  reset(): void {
    this.apply(NO_SUMMARY_AVAILABILITY);
  }

  /** Rereads it for a change the reader learns of without the settings section; a failed read keeps it. */
  refresh(): void {
    this.http.get<SummariesSettingsAnswer>(`${this.base}/api/me/ai/summaries`).subscribe({
      next: (state) => this.apply(state.availability),
      error: () => undefined,
    });
  }
}
