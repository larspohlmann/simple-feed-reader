import { TestBed } from '@angular/core/testing';
import {
  provideTrendingCountStub,
  stubTrendingCount,
} from '../../../testing/trending-count-testing';
import { EntriesStore } from './entries.store';
import { HiddenEntriesReload } from './hidden-entries-reload.service';
import { ReadingCounts } from './reading-counts.service';

describe('HiddenEntriesReload', () => {
  it('reloads the open list, the sidebar counts with labels, and the trending count', () => {
    const entries = { reload: jest.fn() };
    const readingCounts = { reloadWithLabels: jest.fn() };
    const badge = stubTrendingCount();
    TestBed.configureTestingModule({
      providers: [
        { provide: EntriesStore, useValue: entries },
        { provide: ReadingCounts, useValue: readingCounts },
        provideTrendingCountStub(badge),
      ],
    });

    TestBed.inject(HiddenEntriesReload).reload();

    expect(entries.reload).toHaveBeenCalledTimes(1);
    expect(readingCounts.reloadWithLabels).toHaveBeenCalledTimes(1);
    expect(badge.load).toHaveBeenCalledTimes(1);
  });
});
