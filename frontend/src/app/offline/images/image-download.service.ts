import { HttpClient, HttpErrorResponse, HttpStatusCode } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { API_BASE_URL } from '../../core/api';
import { OfflineLibrary } from '../library/offline-library.service';
import { OfflineSettings } from '../offline-settings.service';
import { ImageToStore, OfflineImageSummary, OfflineItem } from '../library/offline-records';
import { DownloadPass } from '../sync/download-pass';
import { IMAGES_PER_WINDOW, PACE_WINDOW_MS, PacedQueue } from '../sync/paced-queue';
import { sendWhileRateLimited } from '../sync/rate-limited';
import { SyncProgress } from '../sync/sync-progress.service';
import { collectEntryImageUrls } from './entry-image-urls';
import { ImageBytes, ImageCompressor } from './image-compressor.service';
import { OfflineImagesSetting } from './offline-images-setting.service';
import { entrySortTime } from '../entry-sort-time';

interface PlannedItem {
  item: OfflineItem;
  urls: string[];
}

class DownloadRun {
  private readonly counted = new Set<string>();
  private readonly attempted = new Set<string>();
  private readonly startCap: number;
  private bytes = 0;
  private exhausted = false;

  constructor(
    readonly pass: DownloadPass,
    private readonly liveCap: () => number,
  ) {
    this.startCap = liveCap();
  }

  /** A cap picked mid-run applies at once when smaller, and from the next run when larger. */
  capNow(): number {
    return Math.min(this.startCap, this.liveCap());
  }

  imagesThatFit(): number {
    const averageSize = this.bytes / this.counted.size;
    return Math.floor((this.capNow() - this.bytes) / averageSize);
  }

  isExhausted(): boolean {
    return this.exhausted;
  }

  /** False once an image would pass the cap: older items' images are not worth fetching any more. */
  claimRoom(size: number): boolean {
    this.exhausted = this.bytes + size > this.capNow();
    return !this.exhausted;
  }

  claimAttempt(url: string): boolean {
    if (this.attempted.has(url)) return false;
    this.attempted.add(url);
    return true;
  }

  count(url: string, size: number): void {
    if (this.counted.has(url)) return;
    this.counted.add(url);
    this.bytes += size;
  }
}

@Injectable({ providedIn: 'root' })
export class ImageDownload {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly library = inject(OfflineLibrary);
  private readonly setting = inject(OfflineImagesSetting);
  private readonly settings = inject(OfflineSettings);
  private readonly progress = inject(SyncProgress);
  private readonly compressor = inject(ImageCompressor);
  private readonly imageQueue = new PacedQueue(IMAGES_PER_WINDOW, PACE_WINDOW_MS);
  private readonly unavailable = new Set<string>();

  async run(items: OfflineItem[], pass: DownloadPass): Promise<void> {
    if (!this.isStoring()) return this.evictOverCap(0, pass);
    const ordered = [...items].sort(newestFirst);
    const planned = await this.planItems(ordered);
    const missing = await this.countMissing(planned);
    if (missing > 0 && !pass.isInterrupted()) this.progress.startPhase('images', missing, {});
    const run = new DownloadRun(pass, () => this.settings.imageCapBytes());
    await this.downloadPlanned(planned, run);
    await this.evictOverCap(run.capNow(), pass);
  }

  /** A lower bound before the pass stores this pass's texts and articles, whose images it cannot see yet. */
  async countMissingNow(items: readonly OfflineItem[]): Promise<number> {
    if (!this.isStoring()) return 0;
    return this.countMissing(await this.planItems(items));
  }

  private async planItems(ordered: readonly OfflineItem[]): Promise<PlannedItem[]> {
    return Promise.all(
      ordered.map(async (item) => {
        const [body, article] = await Promise.all([
          this.library.findBody(item.entryId),
          this.library.findArticle(item.entryId),
        ]);
        return { item, urls: collectEntryImageUrls(item, body, article) };
      }),
    );
  }

  private async countMissing(planned: readonly PlannedItem[]): Promise<number> {
    const stored = await this.library.listImageSummaries();
    const missing = new Set(
      planned
        .flatMap(({ urls }) => urls)
        .filter((url) => !stored.has(url) && !this.unavailable.has(url)),
    );
    return missing.size;
  }

  private async downloadPlanned(planned: readonly PlannedItem[], run: DownloadRun): Promise<void> {
    for (const { item, urls } of planned) {
      if (run.isExhausted() || !this.mayGoOn(run.pass)) return;
      if (!run.pass.isStillWanted(item.entryId)) continue;
      for (const url of urls) {
        if (!this.mayStore(run, item.entryId)) break;
        await this.downloadImage(url, item.entryId, run);
      }
    }
  }

  private async downloadImage(url: string, entryId: number, run: DownloadRun): Promise<void> {
    const stored = await this.library.findImageSummary(url);
    if (stored) {
      run.count(url, stored.size);
      if (!stored.entryIds.includes(entryId)) await this.library.addImageOwner(url, entryId);
      return;
    }
    if (!this.isWorthFetching(url, run)) return;
    await this.imageQueue.next();
    if (!this.mayStore(run, entryId)) return;
    const fetched = await this.fetchAvailable(url, run.pass);
    this.progress.stepDone();
    if (fetched === null || !this.mayStore(run, entryId)) return;
    const kept = await this.compressIfWanted(url, fetched);
    if (!this.mayStore(run, entryId)) return;
    const size = kept.bytes.byteLength;
    if (size > run.capNow() || !run.claimRoom(size)) return;
    await this.library.putImage(kept, [entryId]);
    run.count(url, size);
    this.progress.limitRemaining(run.imagesThatFit());
  }

  private isWorthFetching(url: string, run: DownloadRun): boolean {
    return !this.unavailable.has(url) && run.claimAttempt(url);
  }

  private async fetchAvailable(url: string, pass: DownloadPass): Promise<ImageBytes | null> {
    try {
      return await this.fetchImage(url, pass);
    } catch (error) {
      if (isNotFound(error)) this.unavailable.add(url);
      return null;
    }
  }

  private async compressIfWanted(url: string, image: ImageBytes): Promise<ImageToStore> {
    if (!this.settings.compressImages()) return { url, ...image };
    const copy = await this.compressor.compress(image).catch(() => null);
    return copy === null ? { url, ...image } : { url, ...copy, compressed: true };
  }

  private async fetchImage(url: string, pass: DownloadPass): Promise<ImageBytes> {
    const response = await sendWhileRateLimited(
      () =>
        firstValueFrom(
          this.http.get(`${this.base}/api/image-proxy`, {
            params: { url, for: 'offline' },
            responseType: 'arraybuffer',
            observe: 'response',
          }),
        ),
      pass,
    );
    if (response.body === null) throw new Error(`no image bytes for ${url}`);
    return {
      bytes: response.body,
      type: response.headers.get('Content-Type') ?? 'application/octet-stream',
    };
  }

  async evictOverCap(cap: number, pass: Pick<DownloadPass, 'isInterrupted'>): Promise<void> {
    await this.evictDownTo(cap, () => this.mayGoOn(pass));
  }

  /** Stored images still count against a lowered cap while downloading is switched off. */
  async shrinkTo(cap: number): Promise<void> {
    await this.evictDownTo(cap, () => true);
  }

  private async evictDownTo(cap: number, mayGoOn: () => boolean): Promise<void> {
    if (!mayGoOn() || this.library.stats().imageBytes <= cap) return;
    const [items, summaries] = await Promise.all([
      this.library.listItems(),
      this.library.listImageSummaries(),
    ]);
    const dropped = oldestGroupsOverCap([...items].sort(newestFirst), summaries, cap);
    if (dropped.length === 0 || !mayGoOn()) return;
    await this.library.removeImages(dropped);
  }

  private isStoring(): boolean {
    return this.setting.enabled() && this.settings.imageCapBytes() > 0;
  }

  private mayGoOn(pass: Pick<DownloadPass, 'isInterrupted'>): boolean {
    return this.setting.enabled() && !pass.isInterrupted();
  }

  private mayStore(run: DownloadRun, entryId: number): boolean {
    return (
      !run.isExhausted() &&
      this.isStoring() &&
      !run.pass.isInterrupted() &&
      run.pass.isStillWanted(entryId)
    );
  }
}

/** The proxy's 404 is final: the publisher has no such image, or it is a type the proxy never serves. */
function isNotFound(error: unknown): boolean {
  return error instanceof HttpErrorResponse && error.status === HttpStatusCode.NotFound;
}

function newestFirst(left: OfflineItem, right: OfflineItem): number {
  return right.enteredAt - left.enteredAt || entrySortTime(right.entry) - entrySortTime(left.entry);
}

function oldestGroupsOverCap(
  items: readonly OfflineItem[],
  summaries: ReadonlyMap<string, OfflineImageSummary>,
  cap: number,
): string[] {
  const rankOf = new Map(items.map((item, rank) => [item.entryId, rank]));
  const groups = new Map<number, OfflineImageSummary[]>();
  let bytes = 0;
  for (const summary of summaries.values()) {
    bytes += summary.size;
    const newestOwner = newestOwnerRank(summary, rankOf);
    if (newestOwner === null) continue;
    const group = groups.get(newestOwner) ?? [];
    group.push(summary);
    groups.set(newestOwner, group);
  }
  const dropped: string[] = [];
  for (const rank of [...groups.keys()].sort((left, right) => right - left)) {
    if (bytes <= cap) break;
    for (const summary of groups.get(rank) ?? []) {
      dropped.push(summary.url);
      bytes -= summary.size;
    }
  }
  return dropped;
}

function newestOwnerRank(
  summary: OfflineImageSummary,
  rankOf: ReadonlyMap<number, number>,
): number | null {
  let newest = Infinity;
  for (const entryId of summary.entryIds) {
    const rank = rankOf.get(entryId);
    if (rank === undefined) return null;
    newest = Math.min(newest, rank);
  }
  return newest;
}
