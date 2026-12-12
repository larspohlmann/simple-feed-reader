import { Injectable } from '@angular/core';
import { SummaryAvailability } from '../../core/ai-availability.service';
import { DraftSettingsService } from '../../shared/settings/draft-settings.service';
import { ConnectionChoice } from '../connection-choice';

/** Mirrors `SummarySettingsJson`; `connection` is the one that writes, null when none can. */
export interface SummariesSettingsState {
  readonly enabled: boolean;
  readonly connectionId: number | null;
  readonly connection: ConnectionChoice | null;
  readonly candidates: readonly ConnectionChoice[];
}

export interface SaveSummariesSettings {
  readonly enabled: boolean;
  readonly connectionId: number | null;
}

/** The summary settings' state and writes: both controls save at once, so there is no draft. */
@Injectable()
export class SummariesSettingsService extends DraftSettingsService<
  SummariesSettingsState,
  SaveSummariesSettings,
  object
> {
  protected readonly endpoint = `${this.base}/api/me/ai/summaries`;

  protected bodyFromState(state: SummariesSettingsState): SaveSummariesSettings {
    return { enabled: state.enabled, connectionId: state.connectionId };
  }
}

/** What the app learns from the state: summaries are on and a connection can write them. */
export function summaryAvailability(state: SummariesSettingsState): SummaryAvailability {
  const writing = state.enabled ? state.connection : null;
  return { available: writing !== null, model: writing?.model ?? null };
}
