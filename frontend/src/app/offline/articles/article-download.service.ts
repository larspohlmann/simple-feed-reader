import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { ReaderOutputVersion } from '../../core/http/reader-output-version';
import { isPost } from '../../reader/entry/entry-text';
import { LinkCardDto } from '../../reader/link-card/link-card';
import { EntryDto, ReaderArticle, ReaderContent } from '../../reader/models';
import { ReaderApi } from '../../reader/reader-api';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineLinkArticle, ReaderVersioned, isCurrentArticle } from '../library/offline-records';
import { DownloadPass } from '../sync/download-pass';
import { FetchBackoff } from '../sync/fetch-backoff.service';
import { PACE_WINDOW_MS, PacedQueue, READER_PER_WINDOW } from '../sync/paced-queue';
import { sendWhileRateLimited } from '../sync/rate-limited';
import { ARTICLE_WORKERS, Task, runConcurrently } from '../sync/run-concurrently';
import { SyncPhase, SyncProgress, UpcomingSteps } from '../sync/sync-progress.service';
import { linkedCards } from './linked-cards';

interface LinkToFetch {
  card: LinkCardDto;
  entryIds: number[];
}

interface DownloadPlan {
  texts: EntryDto[];
  articles: EntryDto[];
  links: LinkToFetch[];
}

interface PlannedPhase {
  phase: SyncPhase;
  steps: readonly Task[];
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
  private readonly backoff = inject(FetchBackoff);

  async run(entries: readonly EntryDto[], pass: DownloadPass, imagesAhead: number): Promise<void> {
    const { texts, articles, links } = await this.plan(entries, pass);
    const articleSteps = [
      ...articles.map((entry) => () => this.storeArticle(entry.id, pass)),
      ...links.map((link) => () => this.storeLinkArticle(link, pass)),
    ];
    const textsPhase: PlannedPhase = {
      phase: 'texts',
      steps: texts.map((entry) => () => this.storeBody(entry.id, pass)),
      upcoming: { articles: articleSteps.length, images: imagesAhead },
    };
    const articlesPhase: PlannedPhase = {
      phase: 'articles',
      steps: articleSteps,
      upcoming: { images: imagesAhead },
    };
    await this.runPhase(textsPhase, pass);
    await this.runPhase(articlesPhase, pass);
  }

  private async plan(entries: readonly EntryDto[], pass: DownloadPass): Promise<DownloadPlan> {
    const wanted = entries.filter((entry) => pass.isStillWanted(entry.id));
    const [stored, links] = await Promise.all([
      Promise.all(
        wanted.map((entry) =>
          Promise.all([this.library.findBody(entry.id), this.library.findArticle(entry.id)]),
        ),
      ),
      this.planLinks(wanted, pass),
    ]);
    return {
      texts: wanted.filter((_, index) => !stored[index][0]),
      articles: wanted.filter((entry, index) => this.isArticleMissing(entry, stored[index][1])),
      links,
    };
  }

  private async planLinks(wanted: readonly EntryDto[], pass: DownloadPass): Promise<LinkToFetch[]> {
    const links = groupLinksByUrl(wanted);
    const stored = await Promise.all(
      links.map(({ card }) => this.library.findLinkArticle(card.url)),
    );
    await Promise.all(links.map((link, index) => this.claim(link, stored[index], pass)));
    return links.filter(
      (link, index) =>
        !this.isCurrent(stored[index]) && !this.backoff.isWaiting(this.linkKey(link.card)),
    );
  }

  private async claim(
    { entryIds }: LinkToFetch,
    stored: OfflineLinkArticle | null,
    pass: DownloadPass,
  ): Promise<void> {
    if (stored === null) return;
    const claimants = wantedOf(entryIds, pass).filter(
      (entryId) => !stored.entryIds.includes(entryId),
    );
    if (claimants.length === 0) return;
    await this.library.addLinkArticleOwners(stored.url, claimants);
  }

  private isArticleMissing(entry: EntryDto, article: ReaderVersioned | null): boolean {
    if (!entry.url || isPost(entry) || this.backoff.isWaiting(this.articleKey(entry.id))) {
      return false;
    }
    return !this.isCurrent(article);
  }

  private async runPhase(
    { phase, steps, upcoming }: PlannedPhase,
    pass: DownloadPass,
  ): Promise<void> {
    if (steps.length === 0 || pass.isInterrupted()) return;
    this.progress.startPhase(phase, steps.length, upcoming);
    const counted = steps.map((step) => () => step().finally(() => this.progress.stepDone()));
    await runConcurrently(counted, ARTICLE_WORKERS, () => !pass.isInterrupted());
  }

  private async storeBody(entryId: number, pass: DownloadPass): Promise<void> {
    if (!pass.isStillWanted(entryId)) return;
    const { entry, aiSummary } = await firstValueFrom(this.api.entry(entryId));
    const { contentHtml, chapters, transcript } = entry;
    if (!pass.isStillWanted(entryId)) return;
    await this.library.putBody({
      entryId,
      detail: { contentHtml, chapters, transcript },
      aiSummary,
    });
  }

  private async storeArticle(entryId: number, pass: DownloadPass): Promise<void> {
    if (!pass.isStillWanted(entryId)) return;
    await this.readerQueue.next();
    if (pass.isInterrupted() || !pass.isStillWanted(entryId)) return;
    const content = await this.backoff.attempt(this.articleKey(entryId), () =>
      requireArticle(sendWhileRateLimited(() => this.fetchOfflineReaderContent(entryId), pass)),
    );
    if (content === null || !pass.isStillWanted(entryId)) return;
    await this.library.putArticle({
      entryId,
      content,
      readerVersion: this.readerVersion.current(),
    });
  }

  private async storeLinkArticle(
    { card, entryIds }: LinkToFetch,
    pass: DownloadPass,
  ): Promise<void> {
    const isWanted = () => entryIds.some((entryId) => pass.isStillWanted(entryId));
    if (!isWanted()) return;
    await this.readerQueue.next();
    if (pass.isInterrupted() || !isWanted()) return;
    const content = await this.backoff.attempt(this.linkKey(card), () =>
      requireArticle(sendWhileRateLimited(() => this.fetchOfflineLinkContent(card), pass)),
    );
    if (content === null) return;
    const owners = wantedOf(entryIds, pass);
    if (owners.length === 0) return;
    await this.library.putLinkArticle({
      url: card.url,
      content,
      readerVersion: this.readerVersion.current(),
      entryIds: owners,
    });
  }

  private fetchOfflineLinkContent(card: LinkCardDto): Promise<ReaderContent> {
    return firstValueFrom(
      this.http.post<ReaderContent>(`${this.base}/api/reader`, {
        url: card.url,
        token: card.readerToken,
        for: 'offline',
      }),
    );
  }

  private fetchOfflineReaderContent(entryId: number): Promise<ReaderContent> {
    return firstValueFrom(
      this.http.get<ReaderContent>(`${this.base}/api/entries/${entryId}/reader`, {
        params: { for: 'offline' },
      }),
    );
  }

  /** Keyed to the reader version: a new extractor deserves a fresh try at once. */
  private articleKey(entryId: number): string {
    return `article ${this.readerVersion.current()} ${entryId}`;
  }

  private linkKey(card: LinkCardDto): string {
    return `link ${this.readerVersion.current()} ${card.url}`;
  }

  private isCurrent(article: ReaderVersioned | null): boolean {
    return article !== null && isCurrentArticle(article, this.readerVersion.current());
  }
}

function wantedOf(entryIds: readonly number[], pass: DownloadPass): number[] {
  return entryIds.filter((entryId) => pass.isStillWanted(entryId));
}

function groupLinksByUrl(entries: readonly EntryDto[]): LinkToFetch[] {
  const byUrl = new Map<string, LinkToFetch>();
  for (const entry of entries) {
    for (const card of linkedCards(entry)) {
      const link = byUrl.get(card.url);
      if (link) link.entryIds.push(entry.id);
      else byUrl.set(card.url, { card, entryIds: [entry.id] });
    }
  }
  return [...byUrl.values()];
}

async function requireArticle(answer: Promise<ReaderContent>): Promise<ReaderArticle> {
  const content = await answer;
  if (content.status !== 'ok') throw new Error(`unextractable: ${content.reason}`);
  return content;
}
