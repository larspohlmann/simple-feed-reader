import { Injectable, inject } from '@angular/core';
import { TrendingCountStore } from '../trending/trending-count.store';
import { EntriesStore } from './entries.store';
import { ReadingCounts } from './reading-counts.service';

/** Reloads the lists and counts after a rule or the Shorts switch changed what is hidden from them. */
@Injectable({ providedIn: 'root' })
export class HiddenEntriesReload {
  private readonly entries = inject(EntriesStore);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly trendingCount = inject(TrendingCountStore);

  reload(): void {
    this.entries.reload();
    this.readingCounts.reloadWithLabels();
    this.trendingCount.load();
  }
}
