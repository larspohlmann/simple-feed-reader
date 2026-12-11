import { Injectable, inject } from '@angular/core';
import { Observable, from, of, switchMap, tap, timeout } from 'rxjs';
import { ReaderApi } from '../../reader-api';
import { ReaderCacheService, ReaderTarget, readerCacheKey } from './reader-cache.service';
import { ReaderArticle, ReaderContent } from '../../models';
import { OfflineReading } from '../../../offline/reading/offline-reading.service';

/**
 * Library-first reader content: a Kept article stored for offline reading, else an
 * IndexedDB cache hit, resolves immediately; a miss calls the API and caches only
 * successful extractions (failures stay retryable). One method the reader view
 * subscribes to on each open.
 */
@Injectable({ providedIn: 'root' })
export class ReaderContentService {
  private static readonly CACHE_WAIT_MS = 2_000;
  /** The client-side backstop for a stalled connection; the backend caps a fetch at ~20 s. */
  private static readonly LOAD_TIMEOUT_MS = 30_000;

  private readonly api = inject(ReaderApi);
  private readonly cache = inject(ReaderCacheService);
  private readonly offlineReading = inject(OfflineReading);

  load(target: ReaderTarget): Observable<ReaderContent> {
    return this.waitFor(this.findKept(target)).pipe(
      switchMap((stored) =>
        stored ? of(stored) : this.waitFor(this.cache.get(readerCacheKey(target))),
      ),
      switchMap((found) => (found ? of<ReaderContent>(found) : this.fetchAndCache(target))),
    );
  }

  /** Past the library: drop the target's cached copy, then fetch and re-cache a fresh one, stored ones included. */
  reload(target: ReaderTarget): Observable<ReaderContent> {
    return from(this.cache.delete(readerCacheKey(target))).pipe(
      switchMap(() => this.fetchAndCache(target)),
      tap((content) => {
        if (content.status === 'ok' && typeof target === 'number') {
          void this.offlineReading.updateArticle(target, content);
        }
      }),
    );
  }

  /** A store stuck behind a blocked schema upgrade answers null instead of holding the article back (#814). */
  private waitFor(lookup: Promise<ReaderArticle | null>): Observable<ReaderArticle | null> {
    return from(lookup).pipe(
      timeout({ first: ReaderContentService.CACHE_WAIT_MS, with: () => of(null) }),
    );
  }

  private async findKept(target: ReaderTarget): Promise<ReaderArticle | null> {
    return typeof target === 'number' ? this.offlineReading.findArticle(target) : null;
  }

  private fetchAndCache(target: ReaderTarget): Observable<ReaderContent> {
    return this.fetch(target).pipe(
      timeout({ first: ReaderContentService.LOAD_TIMEOUT_MS }),
      tap((content) => {
        if (content.status === 'ok') void this.cache.put(readerCacheKey(target), content);
      }),
    );
  }

  private fetch(target: ReaderTarget): Observable<ReaderContent> {
    return typeof target === 'number'
      ? this.api.readerContent(target)
      : this.api.signedReaderContent(target);
  }
}
