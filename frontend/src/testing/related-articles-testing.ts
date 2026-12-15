import { computed, signal } from '@angular/core';
import { Subject } from 'rxjs';
import { EntryDto } from '../app/reader/models';
import { StoryRef } from '../app/reader/trending/trending.models';
import { RelatedTrail } from '../app/reader/article/related-articles/related-trail';

/** A `RelatedTrail` with no jump behind it, for hosts of a real `RelatedArticles`. */
export const provideNoRelatedTrail = () => ({
  provide: RelatedTrail,
  useValue: { takeReturn: () => false },
});

/** A hand-driven stand-in for `RelatedArticles`: its signals are set directly. */
export class FakeRelatedArticles {
  readonly items = signal<EntryDto[]>([]);
  readonly memberCount = signal(0);
  readonly story = signal<StoryRef | null>(null);
  readonly loadingMore = signal(false);
  readonly loadingFirstPage = signal(false);
  readonly expanded = signal(false);
  readonly hasMore = signal(false);
  readonly shown = computed(() => this.memberCount() > 0);
  readonly revealed = new Subject<void>();
  readonly show = jest.fn();
  readonly loadMore = jest.fn();
  readonly reveal = jest.fn(() => {
    this.expand();
    this.revealed.next();
  });

  expand(): void {
    this.expanded.set(true);
  }

  toggle(): void {
    this.expanded.update((expanded) => !expanded);
  }
}
