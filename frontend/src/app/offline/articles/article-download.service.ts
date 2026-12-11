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
import { sendWhileRateLimited } from '../sync/rate-limited';
import { SyncPhase, SyncProgress, UpcomingSteps } from '../sync/sync-progress.service';

interface DownloadPlan {
  texts: EntryDto[];
  articles: EntryDto[];
}

interface PlannedPhase {
  phase: SyncPhase;
  plan: readonly EntryDto[];
  upcoming: UpcomingSteps;
}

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
    const { texts, articles } = await this.plan(entries, pass);
    const textsPhase: PlannedPhase = {
      phase: 'texts',
      plan: texts,
      upcoming: { articles: articles.length, images: imagesAhead },
    };
    const articlesPhase: PlannedPhase = {
      phase: 'articles',
      plan: articles,
      upcoming: { images: imagesAhead },
    };
    await this.runPhase(textsPhase, pass, (entryId) => this.storeBody(entryId, pass));
    await this.runPhase(articlesPhase, pass, (entryId) => this.storeArticle(entryId, pass));
  }

  private async plan(entries: readonly EntryDto[], pass: DownloadPass): Promise<DownloadPlan> {
    const wanted = entries.filter((entry) => pass.isStillWanted(entry.id));
    const stored = await Promise.all(
      wanted.map((entry) =>
        Promise.all([this.library.findBody(entry.id), this.library.findArticle(entry.id)]),
      ),
    );
    return {
      texts: wanted.filter((_, index) => !stored[index][0]),
      articles: wanted.filter((entry, index) => this.isArticleMissing(entry, stored[index][1])),
    };
  }

  private isArticleMissing(entry: EntryDto, article: OfflineArticle | null): boolean {
    if (!entry.url || isPost(entry) || this.isKnownUnextractable(entry.id)) return false;
    return !this.isCurrent(article);
  }

  private async runPhase(
    { phase, plan, upcoming }: PlannedPhase,
    pass: DownloadPass,
    store: (entryId: number) => Promise<void>,
  ): Promise<void> {
    if (plan.length === 0 || pass.isInterrupted()) return;
    this.progress.startPhase(phase, plan.length, upcoming);
    for (const entry of plan) {
      if (pass.isInterrupted()) return;
      await store(entry.id).catch(() => undefined);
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

  private async storeArticle(entryId: number, pass: DownloadPass): Promise<void> {
    if (!pass.isStillWanted(entryId)) return;
    await this.readerQueue.next();
    if (pass.isInterrupted() || !pass.isStillWanted(entryId)) return;
    const content = await sendWhileRateLimited(() => this.fetchOfflineReaderContent(entryId), pass);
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
