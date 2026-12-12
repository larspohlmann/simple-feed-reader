import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { AiAvailabilityService, SummaryAvailability } from './ai-availability.service';
import { API_BASE_URL } from './api';

/** The part of `GET /api/me/ai/summaries` that decides availability; `connection` is the one that writes. */
export interface SummariesSettingsAnswer {
  readonly enabled: boolean;
  readonly connection: { readonly model: string | null } | null;
}

/** What the app learns from the summaries setting: summaries are on and a connection can write them. */
export function summaryAvailability(state: SummariesSettingsAnswer): SummaryAvailability {
  const writing = state.enabled ? state.connection : null;
  return { available: writing !== null, model: writing?.model ?? null };
}

/** Rereads whether summaries can be written, for a change the reader learns of without the settings section. */
@Injectable({ providedIn: 'root' })
export class SummaryAvailabilityService {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly availability = inject(AiAvailabilityService);

  /** A failed read keeps the availability it had. */
  refresh(): void {
    this.http.get<SummariesSettingsAnswer>(`${this.base}/api/me/ai/summaries`).subscribe({
      next: (state) => this.availability.applySummaries(summaryAvailability(state)),
      error: () => undefined,
    });
  }
}
