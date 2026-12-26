import { Injectable, inject } from '@angular/core';
import { TrendingCountStore } from '../trending/trending-count.store';
import { EntriesStore } from './entries.store';
import { ReadingCounts } from './reading-counts.service';

/** For a change that alters which entries the lists and counts hold. */
@Injectable({ providedIn: 'root' })
export class ReaderListReload {
  private readonly entries = inject(EntriesStore);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly trendingCount = inject(TrendingCountStore);

  reload(): void {
    this.entries.reload();
    this.readingCounts.reloadWithLabels();
    this.trendingCount.load();
  }
}
