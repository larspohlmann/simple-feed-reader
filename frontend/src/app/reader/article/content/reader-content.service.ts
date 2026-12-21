import { Injectable, inject } from '@angular/core';
import {
  MonoTypeOperatorFunction,
  Observable,
  catchError,
  from,
  map,
  of,
  switchMap,
  tap,
  timeout,
} from 'rxjs';
import { ReaderApi } from '../../reader-api';
import { ReaderCacheService, ReaderTarget, readerCacheKey } from './reader-cache.service';
import { ReaderArticle, ReaderContent } from '../../models';
import { OfflineReading } from '../../../offline/reading/offline-reading.service';
import { SignedUrl } from '../../query/link-param';
import { SavedSummary } from '../summary/summary.models';
import { AccountIdentity } from '../../../core/auth/account-identity';
import { accountSignal } from '../../../core/auth/session-identity';

/**
 * Library-first reader content: a Kept article stored for offline reading, else an
 * IndexedDB cache hit, resolves immediately; a miss calls the API and caches only
 * successful extractions (failures stay retryable). One method the reader view
 * subscribes to on each open.
 */
@Injectable({ providedIn: 'root' })
export class ReaderContentService {
  /** A store stuck behind a blocked schema upgrade must not hold the article back (#814). */
  private static readonly CACHE_WAIT_MS = 2_000;
  /** The client-side backstop for a stalled connection; the backend caps a fetch at ~20 s. */
  private static readonly LOAD_TIMEOUT_MS = 30_000;

  private readonly api = inject(ReaderApi);
  private readonly cache = inject(ReaderCacheService);
  private readonly offlineReading = inject(OfflineReading);
  private readonly identity = inject(AccountIdentity);
  private readonly keptSummaries = accountSignal<ReadonlyMap<string, SavedSummary>>(new Map());

  load(target: ReaderTarget): Observable<ReaderContent> {
    return from(this.findLocal(target)).pipe(
      timeout({ first: ReaderContentService.CACHE_WAIT_MS, with: () => of(null) }),
      switchMap((found) => (found ? of<ReaderContent>(found) : this.fetchAndCache(target))),
    );
  }

  reload(target: ReaderTarget): Observable<ReaderContent> {
    return from(this.cache.delete(readerCacheKey(target))).pipe(
      switchMap(() => this.fetchAndCache(target)),
      this.storeForSameAccount((article) => this.updateStored(target, article)),
    );
  }

  /** Gives the entry saved from a link page that page's text unless it has one; never waits past the cache bound. */
  handToEntry(target: SignedUrl, entryId: number): Observable<void> {
    return from(this.copyToEntry(target, entryId)).pipe(
      timeout({ first: ReaderContentService.CACHE_WAIT_MS, with: () => of(undefined) }),
      catchError(() => of(undefined)),
      map(() => undefined),
    );
  }

  /** The summary kept for a link page this session, newer than any copy of the page loaded before it. */
  findKeptSummary(url: string): SavedSummary | null {
    return this.keptSummaries().get(url) ?? null;
  }

  /** A link page's summary shows at once, then rides on its cached and its stored copy, so the next open shows it. */
  async keepSummary(target: SignedUrl, summary: SavedSummary): Promise<void> {
    this.keptSummaries.update((kept) => new Map(kept).set(target.url, summary));
    const userId = this.identity.userId();
    const key = readerCacheKey(target);
    const cached = await this.cache.get(key);
    if (this.identity.userId() !== userId) return;
    if (cached) await this.cache.put(key, { ...cached, aiSummary: summary });
    if (this.identity.userId() !== userId) return;
    await this.offlineReading.keepLinkSummary(target.url, summary);
  }

  private async copyToEntry(target: SignedUrl, entryId: number): Promise<void> {
    const userId = this.identity.userId();
    const [page, own] = await Promise.all([this.findLocal(target), this.findLocal(entryId)]);
    if (!page || own || this.identity.userId() !== userId) return;
    await this.cache.put(entryId, page);
  }

  /** The stored Kept copy, else the cached one; both are asked at once, under one wait bound (#814). */
  private async findLocal(target: ReaderTarget): Promise<ReaderArticle | null> {
    const cached = this.cache.get(readerCacheKey(target));
    const stored = await this.findStored(target);
    return stored ?? (await cached);
  }

  private findStored(target: ReaderTarget): Promise<ReaderArticle | null> {
    return typeof target === 'number'
      ? this.offlineReading.findArticle(target)
      : this.offlineReading.findLinkArticle(target.url);
  }

  private updateStored(target: ReaderTarget, content: ReaderArticle): Promise<void> {
    return typeof target === 'number'
      ? this.offlineReading.updateArticle(target, content)
      : this.offlineReading.updateLinkArticle(target.url, content);
  }

  private fetchAndCache(target: ReaderTarget): Observable<ReaderContent> {
    return this.fetch(target).pipe(
      timeout({ first: ReaderContentService.LOAD_TIMEOUT_MS }),
      this.storeForSameAccount((article) => this.cache.put(readerCacheKey(target), article)),
    );
  }

  /** Stores a successful extraction, unless another account signed in since it was asked for. */
  private storeForSameAccount(
    store: (article: ReaderArticle) => Promise<void>,
  ): MonoTypeOperatorFunction<ReaderContent> {
    const userId = this.identity.userId();
    return tap((content) => {
      if (content.status === 'ok' && this.identity.userId() === userId) void store(content);
    });
  }

  private fetch(target: ReaderTarget): Observable<ReaderContent> {
    return typeof target === 'number'
      ? this.api.readerContent(target)
      : this.api.signedReaderContent(target);
  }
}
