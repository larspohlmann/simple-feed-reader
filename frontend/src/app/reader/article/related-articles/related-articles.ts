import {
  DestroyRef,
  Injectable,
  Signal,
  computed,
  effect,
  inject,
  signal,
  untracked,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { EMPTY, Observable, Subject, catchError, switchMap, tap } from 'rxjs';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { EntryDto } from '../../models';
import { EntryRowCache } from '../../state/entry-row-cache';
import { EntryStatesLoader } from '../../state/entry-states-loader';
import { HeldItem } from '../../state/held-item';
import { StoryRef } from '../../trending/trending.models';
import { RelatedArticlesApi } from './related-articles-api';
import { RelatedArticlesPage, RelatedTarget } from './related-articles.models';
import { RelatedTrail } from './related-trail';

interface PageRequest {
  target: RelatedTarget | null;
  cursor: string | null;
  countOnly: boolean;
}

/**
 * Holds its cards in the row cache, as a list does, so a card shows its state and the shell's actions on it.
 * A collapsed section only counts: the first page loads when it first opens.
 */
@Injectable()
export class RelatedArticles {
  private readonly api = inject(RelatedArticlesApi);
  private readonly rows = inject(EntryRowCache);
  private readonly states = inject(EntryStatesLoader);
  private readonly trail = inject(RelatedTrail);
  private readonly trendingEnabled = inject(PreferencesService).trendingEnabled;
  private readonly requests = new Subject<PageRequest>();
  private readonly revealRequests = new Subject<void>();
  private requested: RelatedTarget | null = null;
  private target: RelatedTarget | null = null;
  private revealPending = false;
  private readonly firstPage = signal<'unasked' | 'loading' | 'settled'>('unasked');
  private readonly countingState = signal(false);
  private readonly cursor = signal<string | null>(null);
  private readonly heldItems = signal<HeldItem<EntryDto>[]>([]);
  private readonly memberCountState = signal(0);
  private readonly storyState = signal<StoryRef | null>(null);
  private readonly loadingMoreState = signal(false);
  private readonly expandedState = signal(false);

  readonly items: Signal<EntryDto[]> = computed(() => this.heldItems().map((held) => held.item()));
  readonly memberCount: Signal<number> = this.memberCountState.asReadonly();
  readonly story: Signal<StoryRef | null> = this.storyState.asReadonly();
  readonly loadingMore: Signal<boolean> = this.loadingMoreState.asReadonly();
  readonly expanded: Signal<boolean> = this.expandedState.asReadonly();
  readonly hasMore = computed(() => this.cursor() !== null);
  readonly shown = computed(() => this.memberCountState() > 0);
  readonly loadingFirstPage = computed(() => this.firstPage() === 'loading');
  /** The count or the first page is still out, so whether the section shows is not known yet. */
  readonly answerPending = computed(() => this.countingState() || this.loadingFirstPage());
  readonly revealed: Observable<void> = this.revealRequests.asObservable();

  constructor() {
    const destroyRef = inject(DestroyRef);
    this.requests
      .pipe(
        switchMap((request) => this.fetchPage(request)),
        takeUntilDestroyed(destroyRef),
      )
      .subscribe();
    destroyRef.onDestroy(() => this.rows.release(this));
    effect(() => {
      const enabled = this.trendingEnabled();
      untracked(() => this.list(enabled ? this.requested : null));
    });
  }

  /** Lists the target's related articles while Trending is on; the target already shown keeps its state. */
  show(target: RelatedTarget | null): void {
    this.requested = target;
    this.list(this.trendingEnabled() ? target : null);
  }

  loadMore(): void {
    const cursor = this.cursor();
    if (cursor === null || this.loadingMoreState()) return;
    this.loadingMoreState.set(true);
    this.requests.next({ target: this.target, cursor, countOnly: false });
  }

  expand(): void {
    this.expandedState.set(true);
    this.requestFirstPage();
  }

  toggle(): void {
    if (this.expandedState()) this.expandedState.set(false);
    else this.expand();
  }

  /** Expands the section; it scrolls itself into view as soon as it shows, its first page loaded or not. */
  reveal(): void {
    this.revealPending = true;
    this.expand();
    this.revealOnceShown();
  }

  private list(target: RelatedTarget | null): void {
    if (sameTarget(target, this.target)) return;
    this.target = target;
    this.keep([]);
    this.memberCountState.set(0);
    this.storyState.set(null);
    this.cursor.set(null);
    this.loadingMoreState.set(false);
    this.expandedState.set(false);
    this.firstPage.set('unasked');
    this.revealPending = false;
    this.countingState.set(false);
    if (target !== null && this.trail.takeReturn()) this.reveal();
    else this.requestCount(target);
  }

  private requestCount(target: RelatedTarget | null): void {
    this.countingState.set(target !== null);
    this.requests.next({ target, cursor: null, countOnly: true });
  }

  private requestFirstPage(): void {
    if (this.firstPage() !== 'unasked' || this.target === null) return;
    this.firstPage.set('loading');
    this.requests.next({ target: this.target, cursor: null, countOnly: false });
  }

  private fetchPage(request: PageRequest) {
    if (request.target === null) return EMPTY;
    if (request.countOnly) return this.fetchCount(request.target);
    return this.api.page(request.target, request.cursor).pipe(
      tap((page) => this.apply(page, request.cursor !== null)),
      catchError(() => {
        this.loadingMoreState.set(false);
        this.settleFirstPage();
        return EMPTY;
      }),
    );
  }

  private fetchCount(target: RelatedTarget) {
    return this.api.page(target, null, 1).pipe(
      tap((page) => {
        this.memberCountState.set(page.memberCount);
        this.storyState.set(page.story);
        this.countingState.set(false);
      }),
      catchError(() => {
        this.countingState.set(false);
        return EMPTY;
      }),
    );
  }

  private apply(page: RelatedArticlesPage, appending: boolean): void {
    const held = this.rows.cached(page.entries);
    this.keep(appending ? [...this.heldItems(), ...held] : held);
    this.states.load(held.flatMap((item) => item.ids));
    this.memberCountState.set(page.memberCount);
    this.storyState.set(page.story);
    this.cursor.set(page.nextCursor);
    this.loadingMoreState.set(false);
    this.settleFirstPage();
  }

  private settleFirstPage(): void {
    this.firstPage.set('settled');
    this.revealOnceShown();
  }

  private revealOnceShown(): void {
    if (!this.revealPending || !(this.shown() || this.firstPage() === 'settled')) return;
    this.revealPending = false;
    this.revealRequests.next();
  }

  private keep(items: HeldItem<EntryDto>[]): void {
    this.heldItems.set(items);
    this.rows.hold(this, new Set(items.flatMap((item) => item.ids)));
  }
}

function sameTarget(left: RelatedTarget | null, right: RelatedTarget | null): boolean {
  if (left === null || right === null) return left === right;
  if (left.kind === 'entry') return right.kind === 'entry' && left.id === right.id;
  return right.kind === 'link' && left.url === right.url;
}
