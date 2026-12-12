import { Problem } from '../../../core/problem';

export type SummarySource = 'reader' | 'original' | 'transcript';

export interface SavedSummary {
  text: string;
  source: SummarySource | null;
  model: string | null;
  createdAt: string;
}

export type SummaryTarget =
  | { kind: 'entry'; entryId: number; source: SummarySource }
  | { kind: 'link'; url: string; token: string };

export type SummaryStreamEvent =
  | { type: 'delta'; text: string }
  | { type: 'done'; summary: SavedSummary }
  | { type: 'error'; problem: Problem };
