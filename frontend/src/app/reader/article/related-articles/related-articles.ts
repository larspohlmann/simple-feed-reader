import { DestroyRef, Injectable, Signal, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { EMPTY, Subject, catchError, switchMap, tap } from 'rxjs';
import { EntryDto } from '../../models';
import { ReaderApi } from '../../reader-api';
import { RelatedArticlesPage, RelatedTarget } from './related-articles.models';

interface PageRequest {
  target: RelatedTarget | null;
  cursor: string | null;
}

@Injectable()
export class RelatedArticles {
  private readonly api = inject(ReaderApi);
  private readonly requests = new Subject<PageRequest>();
  private target: RelatedTarget | null = null;
  private readonly cursor = signal<string | null>(null);
  private readonly itemsState = signal<EntryDto[]>([]);
  private readonly memberCountState = signal(0);
  private readonly loadingMoreState = signal(false);
  private readonly expandedState = signal(false);

  readonly items: Signal<EntryDto[]> = this.itemsState.asReadonly();
  readonly memberCount: Signal<number> = this.memberCountState.asReadonly();
  readonly loadingMore: Signal<boolean> = this.loadingMoreState.asReadonly();
  readonly expanded: Signal<boolean> = this.expandedState.asReadonly();
  readonly hasMore = computed(() => this.cursor() !== null);
  readonly shown = computed(() => this.memberCountState() > 0);

  constructor() {
    this.requests
      .pipe(
        switchMap((request) => this.fetchPage(request)),
        takeUntilDestroyed(inject(DestroyRef)),
      )
      .subscribe();
  }

  show(target: RelatedTarget | null): void {
    this.target = target;
    this.itemsState.set([]);
    this.memberCountState.set(0);
    this.cursor.set(null);
    this.loadingMoreState.set(false);
    this.expandedState.set(false);
    this.requests.next({ target, cursor: null });
  }

  loadMore(): void {
    const cursor = this.cursor();
    if (cursor === null || this.loadingMoreState()) return;
    this.loadingMoreState.set(true);
    this.requests.next({ target: this.target, cursor });
  }

  expand(): void {
    this.expandedState.set(true);
  }

  toggle(): void {
    this.expandedState.update((expanded) => !expanded);
  }

  private fetchPage(request: PageRequest) {
    if (request.target === null) return EMPTY;
    return this.api.relatedArticles(request.target, request.cursor).pipe(
      tap((page) => this.apply(page, request.cursor !== null)),
      catchError(() => {
        this.loadingMoreState.set(false);
        return EMPTY;
      }),
    );
  }

  private apply(page: RelatedArticlesPage, appending: boolean): void {
    this.itemsState.update((items) => (appending ? [...items, ...page.entries] : page.entries));
    this.memberCountState.set(page.memberCount);
    this.cursor.set(page.nextCursor);
    this.loadingMoreState.set(false);
  }
}
