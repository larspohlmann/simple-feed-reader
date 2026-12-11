import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';
import { isPost } from '../../reader/entry/entry-text';
import { EntryDto, ReaderContent } from '../../reader/models';
import { ReaderApi } from '../../reader/reader-api';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineArticle, isCurrentArticle } from '../library/offline-records';
import { DownloadPass } from '../sync/download-pass';
import { PACE_WINDOW_MS, PacedQueue, READER_PER_WINDOW } from '../sync/paced-queue';
import { RateLimitWait, sendWhileRateLimited } from '../sync/rate-limited';
import { SyncProgress, UpcomingSteps } from '../sync/sync-progress.service';

@Injectable({ providedIn: 'root' })
export class ArticleDownload {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly api = inject(ReaderApi);
  private readonly library = inject(OfflineLibrary);
  private readonly readerVersion = inject(ReaderOutputVersion);
  private readonly progress = inject(SyncProgress);
  private readonly readerQueue = new PacedQueue(READER_PER_WINDOW, PACE_WINDOW_MS);
  private readonly unextractableUnder = new Map<number, string | null>();

  async run(entries: readonly EntryDto[], pass: DownloadPass, imagesAhead: number): Promise<void> {
    const texts = await this.planTexts(entries, pass);
    const articles = await this.planArticles(entries, pass);
    await this.downloadBodies(texts, { articles: articles.length, images: imagesAhead }, pass);
    await this.downloadArticles(articles, imagesAhead, pass);
  }

  private async planTexts(entries: readonly EntryDto[], pass: DownloadPass): Promise<EntryDto[]> {
    const plan: EntryDto[] = [];
    for (const entry of entries) {
      if (pass.isStillWanted(entry.id) && !(await this.library.findBody(entry.id))) {
        plan.push(entry);
      }
    }
    return plan;
  }

  private async planArticles(
    entries: readonly EntryDto[],
    pass: DownloadPass,
  ): Promise<EntryDto[]> {
    const plan: EntryDto[] = [];
    for (const entry of entries) {
      if (pass.isStillWanted(entry.id) && (await this.isArticleMissing(entry))) plan.push(entry);
    }
    return plan;
  }

  private async isArticleMissing(entry: EntryDto): Promise<boolean> {
    if (!entry.url || isPost(entry) || this.isKnownUnextractable(entry.id)) return false;
    return !this.isCurrent(await this.library.findArticle(entry.id));
  }

  private async downloadBodies(
    plan: readonly EntryDto[],
    upcoming: UpcomingSteps,
    pass: DownloadPass,
  ): Promise<void> {
    if (plan.length === 0 || pass.isInterrupted()) return;
    this.progress.startPhase('texts', plan.length, upcoming);
    for (const entry of plan) {
      if (pass.isInterrupted()) return;
      await this.storeBody(entry.id, pass).catch(() => undefined);
      this.progress.stepDone();
    }
  }

  private async storeBody(entryId: number, pass: DownloadPass): Promise<void> {
    if (!pass.isStillWanted(entryId)) return;
    const { contentHtml, chapters, transcript } = (await firstValueFrom(this.api.entry(entryId)))
      .entry;
    if (!pass.isStillWanted(entryId)) return;
    await this.library.putBody({ entryId, detail: { contentHtml, chapters, transcript } });
  }

  private async downloadArticles(
    plan: readonly EntryDto[],
    imagesAhead: number,
    pass: DownloadPass,
  ): Promise<void> {
    if (plan.length === 0 || pass.isInterrupted()) return;
    this.progress.startPhase('articles', plan.length, { images: imagesAhead });
    const wait: RateLimitWait = {
      isInterrupted: () => pass.isInterrupted(),
      waitUntil: (time) => this.progress.waitUntil(time),
    };
    for (const entry of plan) {
      if (pass.isInterrupted()) return;
      await this.storeArticle(entry.id, pass, wait).catch(() => undefined);
      this.progress.stepDone();
    }
  }

  private async storeArticle(
    entryId: number,
    pass: DownloadPass,
    wait: RateLimitWait,
  ): Promise<void> {
    if (!pass.isStillWanted(entryId)) return;
    await this.readerQueue.next();
    if (pass.isInterrupted() || !pass.isStillWanted(entryId)) return;
    const content = await sendWhileRateLimited(() => this.fetchOfflineReaderContent(entryId), wait);
    if (content.status !== 'ok') {
      this.unextractableUnder.set(entryId, this.readerVersion.current());
      return;
    }
    if (!pass.isStillWanted(entryId)) return;
    await this.library.putArticle({
      entryId,
      content,
      readerVersion: this.readerVersion.current(),
    });
  }

  private fetchOfflineReaderContent(entryId: number): Promise<ReaderContent> {
    return firstValueFrom(
      this.http.get<ReaderContent>(`${this.base}/api/entries/${entryId}/reader`, {
        params: { for: 'offline' },
      }),
    );
  }

  /** Until the reader version changes or the app reloads, a failed extraction would only fail again. */
  private isKnownUnextractable(entryId: number): boolean {
    return this.unextractableUnder.get(entryId) === this.readerVersion.current();
  }

  private isCurrent(article: OfflineArticle | null): boolean {
    return article !== null && isCurrentArticle(article, this.readerVersion.current());
  }
}
