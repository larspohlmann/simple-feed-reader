import { DestroyRef, Injectable, Signal, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { EMPTY, Subject, catchError, switchMap, tap } from 'rxjs';
import { EntryDto } from '../../models';
import { ReaderApi } from '../../reader-api';
import { EntryRowCache } from '../../state/entry-row-cache';
import { EntryStatesLoader } from '../../state/entry-states-loader';
import { HeldItem } from '../../state/held-item';
import { RelatedArticlesPage, RelatedTarget } from './related-articles.models';

interface PageRequest {
  target: RelatedTarget | null;
  cursor: string | null;
}

/** Holds its cards in the row cache, as a list does, so a card shows its state and the shell's actions on it. */
@Injectable()
export class RelatedArticles {
  private readonly api = inject(ReaderApi);
  private readonly rows = inject(EntryRowCache);
  private readonly states = inject(EntryStatesLoader);
  private readonly requests = new Subject<PageRequest>();
  private target: RelatedTarget | null = null;
  private readonly cursor = signal<string | null>(null);
  private readonly heldItems = signal<HeldItem<EntryDto>[]>([]);
  private readonly memberCountState = signal(0);
  private readonly loadingMoreState = signal(false);
  private readonly expandedState = signal(false);

  readonly items: Signal<EntryDto[]> = computed(() => this.heldItems().map((held) => held.item()));
  readonly memberCount: Signal<number> = this.memberCountState.asReadonly();
  readonly loadingMore: Signal<boolean> = this.loadingMoreState.asReadonly();
  readonly expanded: Signal<boolean> = this.expandedState.asReadonly();
  readonly hasMore = computed(() => this.cursor() !== null);
  readonly shown = computed(() => this.memberCountState() > 0);

  constructor() {
    const destroyRef = inject(DestroyRef);
    this.requests
      .pipe(
        switchMap((request) => this.fetchPage(request)),
        takeUntilDestroyed(destroyRef),
      )
      .subscribe();
    destroyRef.onDestroy(() => this.rows.release(this));
  }

  show(target: RelatedTarget | null): void {
    this.target = target;
    this.keep([]);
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
    const held = this.rows.cached(page.entries);
    this.keep(appending ? [...this.heldItems(), ...held] : held);
    this.states.load(held.flatMap((item) => item.ids));
    this.memberCountState.set(page.memberCount);
    this.cursor.set(page.nextCursor);
    this.loadingMoreState.set(false);
  }

  private keep(items: HeldItem<EntryDto>[]): void {
    this.heldItems.set(items);
    this.rows.hold(this, new Set(items.flatMap((item) => item.ids)));
  }
}
