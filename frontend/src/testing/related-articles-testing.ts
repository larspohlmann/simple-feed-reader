import { computed, signal } from '@angular/core';
import { Subject } from 'rxjs';
import { EntryDto } from '../app/reader/models';

/** A hand-driven stand-in for `RelatedArticles`: its signals are set directly. */
export class FakeRelatedArticles {
  readonly items = signal<EntryDto[]>([]);
  readonly memberCount = signal(0);
  readonly loadingMore = signal(false);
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
