import { Injectable, Signal, WritableSignal, inject, signal } from '@angular/core';
import { Subscription, asapScheduler, finalize, from, subscribeOn } from 'rxjs';
import { onIdentityChange } from '../../../core/auth/session-identity';
import { EntryRowCache } from '../../state/entry-row-cache';
import { ReaderApi } from '../../reader-api';
import { ArticleSiteDto, ChapterDto, EntryDetailDto, TranscriptDto } from '../../models';
import { OfflineReading } from '../../../offline/reading/offline-reading.service';
import { HttpErrorResponse } from '@angular/common/http';
import { injectOffline } from '../../../offline/connectivity.service';
import { SavedSummary } from '../summary/summary.models';

/** How many article bodies stay cached at once — one browsing session's worth
 *  of feed reading, not the whole account's history. */
const CACHE_CAP = 50;

export type BodyOfDetail = Pick<EntryDetailDto, 'contentHtml' | 'chapters' | 'transcript'> &
  Partial<Pick<EntryDetailDto, 'articleSite'>>;

/** A body the offline library holds, with the summary saved beside it. */
export interface StoredBody {
  detail: BodyOfDetail;
  aiSummary: SavedSummary | null;
}

export type EntryBodyState =
  | { status: 'loading' }
  | {
      status: 'ok';
      html: string | null;
      chapters: ChapterDto[];
      transcript: TranscriptDto | null;
      summary: SavedSummary | null;
      articleSite?: ArticleSiteDto | null;
    }
  | { status: 'error' };

function okBody(detail: BodyOfDetail, summary: SavedSummary | null): EntryBodyState {
  return {
    status: 'ok',
    html: detail.contentHtml,
    chapters: detail.chapters ?? [],
    transcript: detail.transcript,
    summary,
    articleSite: detail.articleSite ?? null,
  };
}

function showFailure(state: WritableSignal<EntryBodyState>): void {
  if (state().status !== 'ok') state.set({ status: 'error' });
}

/**
 * The reader's in-memory body cache — a `Map`, not `reader-cache.service`'s
 * IndexedDB store: bodies are cheap to refetch. Insertion order doubles as
 * recency: `touch` moves a hit to the end, evicting the oldest past `CACHE_CAP`.
 */
@Injectable({ providedIn: 'root' })
export class EntryBodyService {
  private readonly api = inject(ReaderApi);
  private readonly cache = new Map<number, WritableSignal<EntryBodyState>>();
  private readonly rows = inject(EntryRowCache);
  private readonly offlineReading = inject(OfflineReading);
  private readonly offline = injectOffline();
  private readonly inFlight = new Map<WritableSignal<EntryBodyState>, Subscription>();

  constructor() {
    onIdentityChange(() => this.clear());
  }

  /** The body for `id`, fetching it on first request. Safe to call from a
   *  `computed()`: every fetch subscribes past the current synchronous read,
   *  so a mocked observable that emits immediately can never write to the
   *  signal mid-computation. */
  body(id: number): Signal<EntryBodyState> {
    return this.stateFor(id).asReadonly();
  }

  /** Seed the cache from a detail response already in hand (a deep link's own
   *  fetch), skipping a redundant request. Writes the existing signal in
   *  place so a view already reading it for this id sees the update. */
  seed(id: number, detail: BodyOfDetail, summary: SavedSummary | null): void {
    const state = this.cache.get(id) ?? signal<EntryBodyState>({ status: 'loading' });
    state.set(okBody(detail, summary));
    this.touch(id, state);
  }

  /** Refetch a body that failed to load — the inline error's retry action.
   *  A no-op past an id nothing has ever requested: there is nothing to retry. */
  retry(id: number): void {
    const state = this.cache.get(id);
    if (!state) return;
    state.set({ status: 'loading' });
    this.fetch(id, state);
  }

  /** Refetch a body the server has since changed, keeping a shown one on screen until
   *  the new one lands, and for good if the refetch fails. A fetch still out is cancelled. */
  refresh(id: number): void {
    const state = this.cache.get(id);
    if (!state) return;
    this.fetch(id, state);
  }

  /** A summary just written shows the next time the entry opens, online or from the library. */
  keepSummary(id: number, summary: SavedSummary): void {
    const state = this.cache.get(id);
    const current = state?.();
    if (state && current?.status === 'ok') state.set({ ...current, summary });
    void this.offlineReading.keepSummary(id, summary);
  }

  /** Drop a cached body the server has since changed, so it is fetched afresh when next asked for. */
  forget(id: number): void {
    const state = this.cache.get(id);
    if (state) this.cancel(state);
    this.cache.delete(id);
  }

  private stateFor(id: number): WritableSignal<EntryBodyState> {
    const existing = this.cache.get(id);
    if (existing) {
      this.touch(id, existing);
      return existing;
    }
    const state = signal<EntryBodyState>({ status: 'loading' });
    this.touch(id, state);
    this.load(id, state);
    return state;
  }

  private load(id: number, state: WritableSignal<EntryBodyState>): void {
    if (this.offline()) this.serveStored(id, state, () => this.fetch(id, state));
    else this.fetch(id, state);
  }

  private serveStored(
    id: number,
    state: WritableSignal<EntryBodyState>,
    otherwise: () => void,
  ): void {
    this.cancel(state);
    const lookup = from(this.offlineReading.findBody(id))
      .pipe(finalize(() => this.inFlight.delete(state)))
      .subscribe((stored) => {
        if (stored) state.set(okBody(stored.detail, stored.aiSummary));
        else otherwise();
      });
    this.inFlight.set(state, lookup);
  }

  /** Records `id => state` as the most recently used, evicting the oldest
   *  entry once the cache grows past its cap. Map insertion order is the LRU
   *  order: re-setting an existing key moves it to the end. Eviction leaves a
   *  fetch running: a view may still hold the evicted signal. */
  private touch(id: number, state: WritableSignal<EntryBodyState>): void {
    this.cache.delete(id);
    this.cache.set(id, state);
    const oldest = this.cache.size > CACHE_CAP ? this.cache.keys().next().value : undefined;
    if (oldest !== undefined) this.cache.delete(oldest);
  }

  private fetch(id: number, state: WritableSignal<EntryBodyState>): void {
    this.cancel(state);
    const adoptState = this.rows.detailStateAdopter(id);
    const request = this.api
      .entry(id)
      .pipe(
        subscribeOn(asapScheduler),
        finalize(() => this.inFlight.delete(state)),
      )
      .subscribe({
        next: (response) => {
          state.set(okBody(response.entry, response.aiSummary));
          this.rows.mergeCompleted([response.completed]);
          adoptState(response.entry);
        },
        error: (error: HttpErrorResponse) => {
          if (error.status === 0) this.serveStored(id, state, () => showFailure(state));
          else showFailure(state);
        },
      });
    this.inFlight.set(state, request);
  }

  private cancel(state: WritableSignal<EntryBodyState>): void {
    this.inFlight.get(state)?.unsubscribe();
  }

  private clear(): void {
    this.inFlight.forEach((request) => request.unsubscribe());
    this.cache.clear();
  }
}
