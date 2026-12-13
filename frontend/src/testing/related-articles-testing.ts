import { computed, signal } from '@angular/core';
import { of } from 'rxjs';
import { EntryDto } from '../app/reader/models';
import { ReaderApi } from '../app/reader/reader-api';

/** A hand-driven stand-in for `RelatedArticles`: its signals are set directly. */
export class FakeRelatedArticles {
  readonly items = signal<EntryDto[]>([]);
  readonly memberCount = signal(0);
  readonly loadingMore = signal(false);
  readonly expanded = signal(false);
  readonly hasMore = signal(false);
  readonly shown = computed(() => this.memberCount() > 0);
  readonly show = jest.fn();
  readonly loadMore = jest.fn();

  expand(): void {
    this.expanded.set(true);
  }

  toggle(): void {
    this.expanded.update((expanded) => !expanded);
  }
}

/** A `ReaderApi` whose related-articles call answers an empty page, for article-view specs. */
export function provideNoRelatedArticles() {
  return {
    provide: ReaderApi,
    useValue: {
      relatedArticles: jest.fn(() => of({ entries: [], nextCursor: null, memberCount: 0 })),
    },
  };
}
